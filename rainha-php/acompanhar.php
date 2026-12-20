<?php
// ACOMPANHAR PEDIDO (sem login): o cliente informa o número do pedido + o telefone usado no pedido.
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';
require __DIR__ . '/includes/webpush.php';
require __DIR__ . '/includes/cartao.php';
require_once __DIR__ . '/includes/provas.php';
require_once __DIR__ . '/includes/eventos.php';
require __DIR__ . '/includes/cancelamento.php';
require_once __DIR__ . '/includes/avaliacoes.php';

$loja = 'Rainha dos Personalizados';
$numero = (int)($_POST['numero'] ?? $_GET['n'] ?? 0);
$tel = post('telefone');
$erro = ''; $okMsg = ''; $cancErro = ''; $cancMsg = ''; $avalMsg = ''; $avalErro = ''; $o = null; $itens = []; $px = null; $pixMsg = ''; $pixErro = ''; $pagtos = [];
try { $conta = contas_ligadas($pdo) ? conta_atual($pdo) : null; } catch (Throwable) { $conta = null; }   // login opcional
if ($conta && $tel === '') $tel = (string)$conta['telefone'];
$contaPedidos = []; if ($conta) { try { $contaPedidos = conta_pedidos($pdo, (int)$conta['id'], 8); } catch (Throwable) {} }

// Quem entrou na conta abre os próprios pedidos sem digitar o telefone (também por link: acompanhar.php?n=12)
if ($_SERVER['REQUEST_METHOD'] === 'POST' || ($conta && $numero > 0)) {
    try {
        $loja = config_wa($pdo)['loja'];
        if (loja_limite_estourou($pdo, 'acompanhar', 10, 15)) {
            $erro = 'Muitas tentativas seguidas. Aguarde 15 minutos e tente de novo, ou fale conosco pelo WhatsApp.';
        } elseif ($numero < 1 || (strlen(so_digitos($tel)) < 8 && !$conta)) {
            $erro = 'Informe o número do pedido e o telefone que você usou ao fazer o pedido.';
        } else {
            $s = $pdo->prepare("SELECT p.id, p.cliente_nome, p.status, p.valor, p.desconto, p.data_entrega, p.criado_em, p.telefone_contato, p.entrega_tipo, p.arte_arquivo, p.arte_status, p.arte_visao, p.pgto_forma, p.pgto_status, p.email_contato, p.conta_id, p.cancel_pedido_em, p.cancel_motivo, p.cancel_resposta, p.cancelado_em, p.cancelado_por, c.telefone AS tel_cliente,
                COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago
                FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.id = ? AND p.excluido_em IS NULL");
            $s->execute([$numero]);
            $r = $s->fetch();
            $donoConta = $r && $conta && (int)$r['conta_id'] === (int)$conta['id'];
            $telOk = $r && (tel_confere($tel, (string)$r['telefone_contato']) || tel_confere($tel, (string)$r['tel_cliente']));
            if ($r && ($telOk || $donoConta)) {
                if ($conta && empty($r['conta_id']) && $telOk) {   // pedido de antes da conta: confirmado pelo número + telefone, passa a fazer parte da conta
                    try { $pdo->prepare('UPDATE pedidos SET conta_id = ? WHERE id = ? AND conta_id IS NULL')->execute([$conta['id'], $numero]); $r['conta_id'] = $conta['id']; } catch (Throwable) {}
                }
                // Pagamento por Pix: confere no Mercado Pago (no máximo a cada 10 s) ou gera um novo Pix do que falta pagar, e lê o pedido de novo
                try {
                    if (post('acao') === 'novo_pix') {
                        $emOk = filter_var((string)$r['email_contato'], FILTER_VALIDATE_EMAIL);
                        if (!$emOk) {   // pedido feito sem e-mail (pagar depois): o Mercado Pago exige o e-mail para gerar o Pix
                            $em = mb_strtolower(mb_substr(post('email'), 0, 120)); if ($em === '' && $conta) $em = mb_strtolower((string)$conta['email']);
                            if (filter_var($em, FILTER_VALIDATE_EMAIL)) { $pdo->prepare('UPDATE pedidos SET email_contato = ? WHERE id = ?')->execute([$em, $numero]); $emOk = true; }
                            else $pixErro = 'Informe um e-mail válido. O Mercado Pago exige o e-mail para gerar o Pix.';
                        }
                        if ($emOk) {
                            if (loja_limite_estourou($pdo, 'pix', 8, 60)) $pixErro = 'Você pediu muitos Pix em pouco tempo. Aguarde alguns minutos ou fale conosco pelo WhatsApp.';
                            else { loja_limite_marcar($pdo, 'pix'); $g = mp_novo_pix($pdo, $numero); if ($g['ok']) $pixMsg = 'Pronto! Este é o seu Pix.'; else $pixErro = (string)$g['erro']; }
                        }
                    } elseif (in_array($r['pgto_status'], ['Aguardando', 'Em análise'], true)) mp_conferir_online($pdo, $numero);
                    $s->execute([$numero]); $r = $s->fetch();
                } catch (Throwable) { /* o acompanhamento continua funcionando sem o Pix */ }
                if (post('acao') === 'cancelar_pedido') {   // a cliente cancela (pedido ainda sem pagamento e sem produção) ou pede o cancelamento à loja
                    try {
                        $motivoC = mb_substr(trim((string)post('motivo')), 0, 300);
                        if (!pedido_cancelavel($r)) $cancErro = $r['status'] === 'Cancelado' ? 'Este pedido já está cancelado.' : 'Este pedido já saiu da produção e não pode mais ser cancelado por aqui. Fale com a loja pelo WhatsApp.';
                        elseif (pedido_cancel_pendente($r)) $cancErro = 'Você já pediu o cancelamento deste pedido. A loja vai responder em breve.';
                        elseif ($r['status'] === 'Novo' && pedido_pago_ativo($pdo, $numero) <= 0.009) {
                            $rc = pedido_cancelar($pdo, $numero, 'Cliente', $motivoC, false);
                            if ($rc['ok']) { $cancMsg = 'Pedido cancelado. Se mudar de ideia, é só fazer um novo pedido.'; evento_registrar($pdo, 'cancelado', $numero, 'Pedido nº ' . $numero . ' cancelado pela cliente', $r['cliente_nome'] . ($motivoC !== '' ? ' · ' . $motivoC : '')); }
                            else $cancErro = $rc['msg'];
                        } else {
                            if (pedido_pedir_cancelamento($pdo, $numero, $motivoC)) { $cancMsg = 'Pedido de cancelamento enviado. A loja vai analisar e responder aqui nesta página.'; evento_registrar($pdo, 'cancel_pedido', $numero, 'Cancelamento solicitado · pedido nº ' . $numero, $r['cliente_nome'] . ' pediu para cancelar' . ($motivoC !== '' ? ': ' . $motivoC : '. Aceite ou recuse.')); }
                            else $cancErro = 'Não foi possível pedir o cancelamento agora. Fale com a loja pelo WhatsApp.';
                        }
                    } catch (Throwable) { $cancErro = 'Não foi possível cancelar agora. Tente de novo ou fale com a loja pelo WhatsApp.'; }
                    $s->execute([$numero]); $r = $s->fetch();
                }
                if (post('acao') === 'aprovar' && $r['arte_status'] === 'Enviada') {   // a cliente aprova uma arte (ou todas, sem "prova")
                    try { $nAp = provas_aprovar($pdo, $numero, (int)post('prova') ?: null); } catch (Throwable) { $nAp = 0; }
                    if ($nAp) {
                        $s->execute([$numero]); $r = $s->fetch();
                        evento_registrar($pdo, 'arte', $numero, ($nAp > 1 ? $nAp . ' artes aprovadas' : 'Arte aprovada') . ' · pedido nº ' . $numero, $r['cliente_nome'] . ($r['arte_status'] === 'Aprovada' ? ' aprovou. Pode seguir com a produção.' : ' aprovou. Ainda falta aprovar outras artes.'));
                        $okMsg = $r['arte_status'] === 'Aprovada' ? ($nAp > 1 ? 'Artes aprovadas! Obrigada. Já podemos seguir com a produção.' : 'Arte aprovada! Obrigada. Já podemos seguir com a produção.') : 'Arte aprovada! Falta aprovar as outras artes abaixo.';
                    }
                }
                if (post('acao') === 'avaliar') {   // a cliente avalia um item do pedido entregue (corações, comentário e foto opcional)
                    try {
                        if ($r['status'] !== 'Entregue') $avalErro = 'Dá para avaliar depois que o pedido for entregue.';
                        elseif (loja_limite_estourou($pdo, 'avaliar', 12, 60)) $avalErro = 'Muitas avaliações em pouco tempo. Tente de novo mais tarde.';
                        else {
                            $ra = aval_salvar($pdo, $r, (int)post('item'), (int)post('nota'), (string)($_POST['texto'] ?? ''), post('autoriza') === '1', $_FILES['foto'] ?? null);
                            if ($ra['ok']) {
                                loja_limite_marcar($pdo, 'avaliar'); $avalMsg = $ra['msg'];
                                evento_registrar($pdo, 'avaliacao', $numero, 'Nova avaliação · ' . (int)post('nota') . ' ♥ · pedido nº ' . $numero, $r['cliente_nome'] . ' · ' . $ra['item'] . ($ra['status'] === 'Privada' ? ' (só para a loja)' : ''));
                            } else $avalErro = $ra['msg'];
                        }
                    } catch (Throwable) { $avalErro = 'Não foi possível enviar a avaliação agora. Tente de novo.'; }
                }
                $o = $r;
                $provasCli = []; try { $provasCli = provas_do_pedido($pdo, $numero, true); } catch (Throwable) {}
                try { $px = pix_do_pedido($pdo, $numero); } catch (Throwable) { $px = null; }
                $q = $pdo->prepare('SELECT id, descricao, quantidade, valor_unit, produto_id FROM pedido_itens WHERE pedido_id=? ORDER BY id');
                $q->execute([$numero]);
                $itens = $q->fetchAll();
                try { $gq = $pdo->prepare('SELECT id, valor, forma, data_pagamento, mp_order FROM pedido_pagamentos WHERE pedido_id = ? ORDER BY id'); $gq->execute([$numero]); $pagtos = $gq->fetchAll(); } catch (Throwable) { $pagtos = []; }
            } else {
                loja_limite_marcar($pdo, 'acompanhar');   // só tentativas erradas contam
                $erro = 'Não encontramos um pedido com esse número e telefone. Confira os dados e tente de novo.';
            }
        }
    } catch (Throwable) { $erro = 'O acompanhamento está indisponível no momento. Tente novamente mais tarde.'; }
} else {
    try { $loja = config_wa($pdo)['loja']; } catch (Throwable) {}
}
try { $zapLoja = loja_whatsapp($pdo); $cfgE = loja_entrega_cfg($pdo); } catch (Throwable) { $zapLoja = ''; $cfgE = ['info_retirada' => '']; }
try { $vapid = $o ? (wp_chaves($pdo)['pub'] ?? '') : ''; } catch (Throwable) { $vapid = ''; }

loja_pagina_inicio('Acompanhar pedido · ' . $loja, '<meta name="robots" content="noindex">');
loja_cabecalho('acompanhar');
?>
<main class="lj-main">
<div class="lj-pagina">
  <div class="lj-pagina-cab"><h1>Acompanhe seu pedido</h1><p>Veja em que etapa está o seu pedido, o valor, os comprovantes e a arte. Esta página se atualiza sozinha.</p></div>

  <?php if ($conta): ?>
  <section class="lj-cartao" aria-labelledby="hConta">
    <div class="lj-cartao-cab"><h2 id="hConta"><i class="bi bi-person-check" aria-hidden="true"></i> Olá, <?= e(explode(' ', trim((string)$conta['nome']))[0]) ?>! Seus pedidos</h2><span class="espaco"></span><a class="small fw-bold" href="minha_conta.php?voltar=acompanhar">Minha conta</a></div>
    <?php if ($contaPedidos): ?><div class="lj-chips-pedidos"><?php foreach ($contaPedidos as $cp): ?><a class="lj-chip-pedido<?= $o && (int)$o['id'] === (int)$cp['id'] ? ' ativo' : '' ?>" href="acompanhar.php?n=<?= (int)$cp['id'] ?>">Pedido nº <?= (int)$cp['id'] ?> · <?= e($cp['status'] === 'Novo' ? 'Recebido' : $cp['status']) ?></a><?php endforeach; ?></div>
    <?php else: ?><p class="lj-sub">Os pedidos que você fizer com a conta aparecem aqui, sem precisar digitar nada.</p><?php endif; ?>
  </section>
  <?php endif; ?>
  <form method="post" class="lj-cartao" id="formAcomp" autocomplete="on">
    <?= csrf_field() ?>
    <h2><?= $conta ? 'Buscar outro pedido' : 'Buscar meu pedido' ?></h2>
    <p class="lj-sub mb-3">Digite o número do seu pedido e o telefone que você informou ao fazer o pedido.</p>
    <div class="row g-3">
      <div class="col-12 col-sm-5"><label class="form-label" for="aNum">Número do pedido</label><input class="form-control" id="aNum" name="numero" type="number" inputmode="numeric" min="1" value="<?= $numero > 0 ? (int)$numero : '' ?>" required></div>
      <div class="col-12 col-sm-7"><label class="form-label" for="aTel">Telefone (com DDD)</label><input class="form-control" id="aTel" name="telefone" type="tel" inputmode="tel" autocomplete="tel" placeholder="(98) 91234-5678" value="<?= e($tel) ?>" required></div>
    </div>
    <button class="btn btn-primary btn-lg w-100 mt-3"><i class="bi bi-search" aria-hidden="true"></i> Ver meu pedido</button>
    <div id="meus" hidden><div class="lj-recentes">Pedidos feitos neste aparelho:</div><div class="lj-chips-pedidos" style="margin-top:0" id="meusLista"></div></div>
  </form>

  <?php if ($erro): ?><div class="alert alert-danger" role="alert"><?= e($erro) ?></div><?php endif; ?>

  <div id="resultado">
  <?php if ($o):
      $passo = LOJA_STATUS_PASSO[$o['status']] ?? 0;
      $rotulos = LOJA_PASSOS;
      if ($o['status'] === 'Aguardando retirada') $rotulos[3] = 'Aguardando retirada';
      elseif ($o['status'] === 'Saiu para entrega') $rotulos[3] = 'Saiu para entrega';
      $saldo = round((float)$o['valor'] - (float)$o['pago'], 2);
      $cancelado = $o['status'] === 'Cancelado';
      $pagoEstornado = 0.0; try { $eq = $pdo->prepare('SELECT COALESCE(SUM(valor),0) FROM pedido_pagamentos WHERE pedido_id = ? AND estornado = 1'); $eq->execute([$numero]); $pagoEstornado = (float)$eq->fetchColumn(); } catch (Throwable) {}
      $pixPronto = false; $cfgCart = ['pronto' => false, 'parcelas' => 1, 'acrescimo' => 0]; $ct = null;
      try { $pixPronto = mp_cfg($pdo)['pronto']; $cfgCart = cartao_cfg($pdo); $ct = cartao_do_pedido($pdo, (int)$o['id']); } catch (Throwable) {}
      $stPix = $px ? ($px['status'] === 'Aguardando' && pix_vencido($px) ? 'Expirado' : $px['status']) : ((string)$o['pgto_status'] ?: '');
  ?>
  <section class="lj-cartao" aria-labelledby="hPed" data-pag="<?= e(number_format((float)$o['valor'], 2, '.', '') . '|' . number_format((float)$o['pago'], 2, '.', '') . '|' . $stPix) ?>" data-status="<?= e($o['status']) ?>" data-rotulo="<?= e($o['status'] === 'Novo' ? 'Recebido' : $o['status']) ?>" data-texto="<?= e(LOJA_STATUS_TEXTO[$o['status']] ?? '') ?>" data-canc="<?= e(pedido_cancel_pendente($o) ? 'pedido' : substr(md5((string)($o['cancel_resposta'] ?? '')), 0, 6)) ?>" data-numero="<?= (int)$o['id'] ?>" data-arte="<?= e(!empty($provasCli) ? $o['arte_status'] . '|' . implode(',', array_map(fn($x) => $x['id'] . substr($x['status'], 0, 1) . substr((string)$x['arquivo'], 0, 4), $provasCli)) : '') ?>">
    <div class="lj-cartao-cab">
      <h2 id="hPed">Pedido nº <?= (int)$o['id'] ?></h2><span class="espaco"></span>
      <span class="lj-selo-status <?= LOJA_ST_CLASSE[$o['status']] ?? 'st-recebido' ?>"><?= e($o['status'] === 'Novo' ? 'Recebido' : $o['status']) ?></span>
    </div>
    <p class="lj-sub">Feito em <?= dt(substr((string)$o['criado_em'], 0, 10)) ?> · <?= e(explode(' ', trim($o['cliente_nome']))[0]) ?></p>
    <?php if (!$cancelado): ?><div class="lj-msg-status" role="status"><?= e(LOJA_STATUS_TEXTO[$o['status']] ?? '') ?></div><?php endif; ?>
    <?php if ($cancMsg): ?><div class="alert alert-success py-2 mt-3" role="status"><?= e($cancMsg) ?></div><?php endif; ?>
    <?php if ($cancErro): ?><div class="alert alert-danger py-2 mt-3" role="alert"><?= e($cancErro) ?></div><?php endif; ?>
    <?php if ($cancelado): ?>
      <div class="lj-aviso-cancel mt-3" role="status"><b><i class="bi bi-x-circle" aria-hidden="true"></i> Pedido cancelado<?= $o['cancelado_em'] ? ' em ' . e(date('d/m/Y', strtotime((string)$o['cancelado_em']))) : '' ?>.</b>
        <?php if ((string)$o['cancel_motivo'] !== ''): ?><div class="small">Motivo: <?= e($o['cancel_motivo']) ?></div><?php endif; ?>
        <?php if ($o['pago'] > 0 || $pagoEstornado > 0): ?><div class="small mt-1"><?= $pagoEstornado > 0 ? 'O valor que você pagou (' . brl($pagoEstornado) . ') foi devolvido pela loja.' : 'Você pagou ' . brl($o['pago']) . '. A loja combina com você o que fazer com esse valor: fale com a gente pelo WhatsApp.' ?></div><?php endif; ?></div>
    <?php else: ?>
    <?php if ($o['data_entrega']): ?><div class="lj-previsao"><i class="bi bi-calendar-check" aria-hidden="true"></i> Previsão: <?= dt($o['data_entrega']) ?></div><?php endif; ?>
    <ol class="lj-linha-tempo" aria-label="Etapas do pedido">
      <?php foreach ($rotulos as $n => $r): $cl = $n < $passo || ($n === $passo && $o['status'] === 'Entregue') ? 'feita' : ($n === $passo ? 'atual' : ''); ?>
        <li class="<?= $cl ?>"<?= $n === $passo ? ' aria-current="step"' : '' ?>><span class="lj-etapa-icone" aria-hidden="true"><?= $cl === 'feita' ? '✓' : $n + 1 ?></span><div class="lj-etapa-texto"><b><?= e($r) ?></b><?= $cl === 'feita' ? '<span class="visually-hidden"> (concluído)</span>' : '' ?></div></li>
      <?php endforeach; ?>
    </ol>
    <?php endif; ?>
    <h3 class="lj-itens-titulo">Itens do pedido</h3>
    <div class="mb-2">
      <?php foreach ($itens as $i): ?><div class="lj-item-pedido"><span><?= (int)$i['quantidade'] ?>× <?= e($i['descricao']) ?></span><b><?= $i['valor_unit'] > 0 ? brl($i['quantidade'] * $i['valor_unit']) : 'a combinar' ?></b></div><?php endforeach; ?>
    </div>
    <div class="lj-resumo-pedido">
      <?php if ($o['desconto'] > 0): ?><div class="lj-rl"><span class="rotulo">Desconto</span><span class="valor verde">-<?= brl($o['desconto']) ?></span></div><?php endif; ?>
      <div class="lj-rl total"><span class="rotulo">Total</span><span class="valor"><?= $o['valor'] > 0 ? brl($o['valor']) : 'a combinar' ?></span></div>
      <?php if ($o['valor'] > 0 && $o['pago'] > 0): ?><div class="lj-rl"><span class="rotulo">Já pago</span><span class="valor verde"><?= brl($o['pago']) ?></span></div>
        <div class="lj-rl"><span class="rotulo">Falta pagar</span><span class="valor<?= $saldo > 0 ? ' vermelho' : '' ?>"><?= $saldo > 0 ? brl($saldo) : 'nada, está tudo pago' ?></span></div><?php endif; ?>
      <?php if ($o['entrega_tipo']): ?><div class="lj-rl"><span class="rotulo">Entrega</span><span class="valor"><?= $o['entrega_tipo'] === 'Delivery' ? 'Delivery' : 'Retirada na loja' ?></span></div>
        <?php if ($o['entrega_tipo'] === 'Retirada' && !empty($cfgE['info_retirada'])): ?><div class="small text-secondary text-end"><?= e($cfgE['info_retirada']) ?></div><?php endif; ?><?php endif; ?>
      <div class="lj-rl"><span class="rotulo">Previsão</span><span class="valor"><?= $o['data_entrega'] ? dt($o['data_entrega']) : 'a combinar' ?></span></div>
    </div>
    <?php if ($zapLoja !== ''): ?><a class="btn btn-success w-100 mt-3" href="<?= e(wa_link($zapLoja, 'Olá! Gostaria de falar sobre o meu pedido nº ' . (int)$o['id'] . '.')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Falar sobre este pedido</a><?php endif; ?>
    <?php if (pedido_cancel_pendente($o)): ?>
      <div class="alert alert-warning mt-3 mb-0" role="status" id="cancPend"><b><i class="bi bi-hourglass-split" aria-hidden="true"></i> Cancelamento solicitado.</b> A loja vai analisar o seu pedido e responder aqui nesta página.<?= (string)$o['cancel_motivo'] !== '' ? '<div class="small">Seu motivo: ' . e($o['cancel_motivo']) . '</div>' : '' ?></div>
    <?php elseif (pedido_cancelavel($o)): $direto = $o['status'] === 'Novo' && $o['pago'] <= 0.009; ?>
      <?php if ((string)($o['cancel_resposta'] ?? '') !== ''): ?><div class="alert alert-info mt-3 mb-0 small" role="status"><b>Resposta da loja ao seu pedido de cancelamento:</b> <?= e($o['cancel_resposta']) ?></div><?php endif; ?>
      <div class="lj-cancelar-box" id="cancBox">
        <button type="button" class="btn btn-link text-danger p-0" id="btnCancAbrir" aria-expanded="false" aria-controls="cancForm"><i class="bi bi-x-circle" aria-hidden="true"></i> <?= $direto ? 'Cancelar este pedido' : 'Pedir o cancelamento deste pedido' ?></button>
        <form method="post" id="cancForm" class="lj-cartao mt-2 mb-0" hidden><?= csrf_field() ?><input type="hidden" name="acao" value="cancelar_pedido"><input type="hidden" name="numero" value="<?= (int)$o['id'] ?>"><input type="hidden" name="telefone" value="<?= e($tel) ?>">
          <p class="small mb-2"><?= $direto ? 'Seu pedido ainda não foi pago nem começou a ser produzido, então ele é cancelado na hora.' : ($o['pago'] > 0.009 ? 'Seu pedido já tem pagamento. A loja vai analisar o seu pedido de cancelamento e combinar com você o valor já pago.' : 'Seu pedido já está em produção. A loja vai analisar o seu pedido de cancelamento e responder aqui.') ?></p>
          <label class="form-label small" for="cancMotivo">Quer contar o motivo? <span class="text-secondary">(opcional)</span></label><textarea class="form-control" id="cancMotivo" name="motivo" rows="2" maxlength="300"></textarea>
          <div class="d-flex flex-wrap gap-2 mt-3"><button class="btn btn-danger"><?= $direto ? 'Cancelar o pedido' : 'Enviar pedido de cancelamento' ?></button><button type="button" class="btn btn-outline-secondary" id="btnCancFechar">Voltar</button></div>
        </form>
      </div>
    <?php endif; ?>
  </section>
  <?php
      $temPag = $o['valor'] > 0 || $o['pgto_forma'] || $pagtos;
      $pixAtual = $px && $stPix === 'Aguardando' && abs((float)$px['valor'] - $saldo) < 0.01;      // Pix que ainda vale e cobra o valor certo
      $pixAntigo = $px && $stPix === 'Aguardando' && !$pixAtual;                                    // o valor do pedido mudou depois que ele foi gerado
      $imgPix = $px ? pix_img_src($px) : '';
      $podePix = $pixPronto && $saldo >= PIX_MINIMO;
      $podeCartao = $cfgCart['pronto'] && $saldo >= CARTAO_MINIMO;
      $cartAnalise = $ct && $ct['status'] === 'Em análise';
      $corPix = $saldo <= 0.009 && $o['valor'] > 0 ? 'success' : ($pixAtual ? 'warning' : 'secondary');
      if ($temPag && !$cancelado):
  ?>
  <section class="lj-cartao" id="secPix" aria-labelledby="hPix" data-pix="<?= e($stPix) ?>">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
      <h2 id="hPix"><i class="bi bi-wallet2" aria-hidden="true"></i> Pagamento</h2>
      <span class="lj-selo-status <?= $corPix === 'success' ? 'selo-pago' : 'selo-pendente' ?>"><?= $o['valor'] <= 0 ? 'Valor a combinar' : ($saldo <= 0.009 ? 'Pago' : ($pixAtual ? 'Aguardando o Pix' : ($cartAnalise ? 'Pagamento em análise' : ($o['pago'] > 0 ? 'Pagamento parcial' : 'A pagar')))) ?></span>
    </div>
    <?php if ($pixMsg): ?><div class="alert alert-success py-2" role="status"><?= e($pixMsg) ?></div><?php endif; ?>
    <?php if ($pixErro): ?><div class="alert alert-danger py-2" role="alert"><?= e($pixErro) ?></div><?php endif; ?>
    <?php if ($o['valor'] <= 0): ?>
      <p class="mb-0 small text-secondary">O valor deste pedido ainda será confirmado pela loja. Quando ele for definido, aparece aqui e você poderá pagar <?= $pixPronto && $cfgCart['pronto'] ? 'por Pix ou cartão' : ($pixPronto ? 'por Pix' : ($cfgCart['pronto'] ? 'com cartão' : 'combinando com a loja')) ?>. Esta página se atualiza sozinha.</p>
    <?php elseif ($saldo <= 0.009): ?>
      <p class="mb-0"><i class="bi bi-check-circle-fill text-success" aria-hidden="true"></i> <b>Pagamento confirmado!</b> Recebemos <?= brl($o['pago']) ?> deste pedido. Obrigada!<?= $saldo < -0.009 ? ' O valor do pedido ficou menor que o que você pagou (diferença de ' . brl(-$saldo) . '): a loja vai acertar com você.' : '' ?></p>
    <?php elseif ($pixAtual): ?>
      <p class="small text-secondary mb-2">Abra o app do seu banco, escolha <b>Pix</b> e pague <b><?= brl($px['valor']) ?></b> com o QR Code ou com o código copiado. Vale até <b><?= date('d/m H:i', strtotime((string)$px['expira'])) ?></b>. Esta página confirma sozinha quando o pagamento cair.</p>
      <?php if ($imgPix): ?><div class="text-center"><img class="lj-pix-qr" src="<?= e($imgPix) ?>" alt="QR Code do Pix" width="240" height="240"></div><?php endif; ?>
      <label class="form-label small mt-2 mb-1" for="pixCopia">Pix copia e cola</label>
      <div class="input-group"><input class="form-control lj-pix-cod" id="pixCopia" value="<?= e($px['qr']) ?>" readonly><button type="button" class="btn btn-primary" data-copiar="pixCopia"><i class="bi bi-clipboard" aria-hidden="true"></i> Copiar</button></div>
      <?php if ($px['url']): ?><a class="small d-inline-block mt-2" href="<?= e($px['url']) ?>" target="_blank" rel="noopener">Abrir a página do Pix no Mercado Pago</a><?php endif; ?>
      <div class="lj-selos mt-3"><span><img src="assets/pix.svg" alt="" width="16" height="16"> Pix</span><span><img src="assets/mercadopago.svg" alt="" width="20" height="20"> Pagamento processado pelo Mercado Pago</span></div>
    <?php else: ?>
      <dl class="row small mb-2">
        <dt class="col-6 col-sm-4">Total do pedido</dt><dd class="col-6 col-sm-8 mb-1"><?= brl($o['valor']) ?></dd>
        <?php if ($o['pago'] > 0): ?><dt class="col-6 col-sm-4">Já pago</dt><dd class="col-6 col-sm-8 mb-1"><?= brl($o['pago']) ?></dd><?php endif; ?>
        <dt class="col-6 col-sm-4">Falta pagar</dt><dd class="col-6 col-sm-8 mb-0 fs-6"><b style="color:var(--pri)"><?= brl($saldo) ?></b></dd>
      </dl>
      <?php if ($pixAntigo): ?><p class="small text-secondary mb-2">O valor do pedido mudou depois que o Pix anterior foi gerado. Gere um novo para pagar o valor certo (o antigo será cancelado).</p>
      <?php elseif ($stPix === 'Expirado'): ?><p class="small text-secondary mb-2">O prazo do Pix anterior acabou. Se você ainda não pagou, gere um novo. Se já pagou, aguarde um instante: a confirmação pode demorar um pouco.</p>
      <?php elseif ($stPix === 'Erro'): ?><p class="small text-secondary mb-2">Não foi possível gerar o Pix quando você fez o pedido. Toque abaixo para tentar de novo.</p>
      <?php elseif ($stPix === 'Recusado' || $stPix === 'Cancelado'): ?><p class="small text-secondary mb-2">O Pix anterior não está mais valendo. Gere um novo para pagar.</p>
      <?php elseif ($o['pago'] > 0): ?><p class="small text-secondary mb-2">O valor do pedido foi atualizado pela loja. Você pode pagar a diferença agora com Pix.</p>
      <?php else: ?><p class="small text-secondary mb-2">A loja confirmou o valor do seu pedido. Você pode pagar agora<?= $podePix && $podeCartao ? ' com Pix ou cartão' : ($podePix ? ' com Pix' : ($podeCartao ? ' com cartão' : '')) ?> ou combinar o pagamento com a loja.</p><?php endif; ?>
      <?php if ($podePix): ?>
      <form method="post" class="row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="acao" value="novo_pix"><input type="hidden" name="numero" value="<?= (int)$o['id'] ?>"><input type="hidden" name="telefone" value="<?= e($tel) ?>">
        <?php if (!filter_var((string)$o['email_contato'], FILTER_VALIDATE_EMAIL)): ?><div class="col-12"><label class="form-label small mb-1" for="pixEmail">Seu e-mail <span class="text-secondary">(o Mercado Pago exige para gerar o Pix)</span></label><input class="form-control" id="pixEmail" name="email" type="email" inputmode="email" autocomplete="email" maxlength="120" value="<?= e($conta['email'] ?? '') ?>" placeholder="voce@exemplo.com" required></div><?php endif; ?>
        <div class="col-12"><button class="btn btn-primary"><i class="bi bi-qr-code" aria-hidden="true"></i> Pagar <?= brl($saldo) ?> com Pix</button></div>
      </form>
      <div class="lj-selos mt-3"><span><img src="assets/pix.svg" alt="" width="16" height="16"> Pix</span><span><img src="assets/mercadopago.svg" alt="" width="20" height="20"> Pagamento processado pelo Mercado Pago</span></div>
      <?php elseif (!$podeCartao): ?><p class="small mb-0">Combine o pagamento com a loja<?= $zapLoja !== '' ? ' pelo botão do WhatsApp acima' : '' ?>.</p><?php endif; ?>
    <?php endif; ?>
    <?php if ($o['valor'] > 0 && $saldo > 0.009 && $podeCartao): $cobCart = cartao_cobranca($cfgCart, $saldo); ?>
      <div class="lj-cartao-op<?= $podePix ? ' com-pix' : '' ?>" id="opCartao">
        <?php if ($podePix): ?><div class="lj-ou"><span>ou</span></div><?php endif; ?>
        <h3 class="fs-6 fw-bold mb-1"><i class="bi bi-credit-card-2-front" aria-hidden="true"></i> Pagar com cartão</h3>
        <?php if ($cartAnalise): ?>
          <p class="small mb-0" role="status"><span class="spinner-border spinner-border-sm" style="color:var(--magenta)" aria-hidden="true"></span> Há um pagamento <b>em análise</b> no Mercado Pago. Assim que ele for aprovado, aparece aqui. Não é preciso pagar de novo.</p>
        <?php else: ?>
          <p class="small text-secondary mb-2">Na página segura do Mercado Pago<?= $cfgCart['parcelas'] > 1 ? ', em até <b>' . (int)$cfgCart['parcelas'] . 'x</b> no crédito' : '' ?>.<?= $cobCart['acrescimo'] > 0 ? ' No cartão o valor é <b>' . brl($cobCart['total']) . '</b> (inclui acréscimo de ' . brl($cobCart['acrescimo']) . ').' : '' ?></p>
          <form method="post" action="<?= e('pagar.php?p=' . (int)$o['id'] . '&k=' . pagar_token($pdo, (int)$o['id'])) ?>" class="d-grid"><?= csrf_field() ?><input type="hidden" name="acao" value="cartao">
            <button class="btn <?= $podePix ? 'btn-outline-primary' : 'btn-primary' ?>"><i class="bi bi-credit-card" aria-hidden="true"></i> Pagar <?= brl($cobCart['total']) ?> com cartão</button></form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if ($pagtos): ?>
      <h3 class="lj-itens-titulo">Comprovantes de pagamento</h3>
      <ul class="list-unstyled small mb-0">
        <?php foreach ($pagtos as $pg): ?><li class="d-flex flex-wrap justify-content-between align-items-center gap-2 py-1 border-bottom"><span><?= brl($pg['valor']) ?> · <?= e($pg['forma']) ?> · <?= dt($pg['data_pagamento']) ?></span><a class="btn btn-outline-primary btn-sm" href="<?= e(comprovante_url($pdo, (int)$pg['id'])) ?>" target="_blank" rel="noopener"><i class="bi bi-receipt" aria-hidden="true"></i> Ver comprovante</a></li><?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <?php
    $temArte = !empty($provasCli);
    if ($temArte && !$cancelado):
        $nEnvC = count(array_filter($provasCli, fn($x) => $x['status'] === 'Enviada'));
        $varias = count($provasCli) > 1; $algum3d = false;
  ?>
  <section class="lj-cartao" id="secArte" aria-labelledby="hArte">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
      <h2 id="hArte"><i class="bi bi-palette" aria-hidden="true"></i> <?= $varias ? 'Artes do seu pedido' : 'Arte do seu pedido' ?></h2>
      <?= $nEnvC === 0 ? '<span class="lj-selo-status selo-pago"><i class="bi bi-check-lg" aria-hidden="true"></i> ' . ($varias ? 'Artes aprovadas' : 'Arte aprovada') . '</span>' : '<span class="lj-selo-status selo-pendente">' . ($varias ? $nEnvC . ' aguardando a sua aprovação' : 'Aguardando a sua aprovação') . '</span>' ?>
    </div>
    <?php if ($okMsg): ?><div class="alert alert-success py-2" role="status"><?= e($okMsg) ?></div><?php endif; ?>
    <p class="small text-secondary mb-2"><?= $nEnvC === 0 ? ($varias ? 'Você aprovou todas as artes.' : 'Você aprovou esta arte.') . ' Se precisar de qualquer ajuste, fale com a gente.' : 'Veja com atenção: nome, cores e textos. Se estiver tudo certo, toque em “Aprovar”. Se quiser mudar algo, toque em “Pedir ajuste”.' ?></p>
    <div class="lj-provas">
    <?php foreach ($provasCli as $i => $x):
        $urlArte = 'arte_publica.php?f=' . rawurlencode($x['arquivo']) . '&g=1';
        $em3d = isset(LOJA_VISOES[$x['visao']]) && $x['visao'] !== 'foto'; if ($em3d) $algum3d = true;
        $nm = prova_nome($x, $i); ?>
      <article class="lj-prova" aria-label="<?= e($nm) ?>">
        <?php if ($varias): ?><div class="d-flex justify-content-between align-items-center gap-2 mb-2"><h3 class="fs-6 fw-bold mb-0"><?= e($nm) ?></h3><?= $x['status'] === 'Aprovada' ? '<span class="lj-selo-status selo-pago"><i class="bi bi-check-lg" aria-hidden="true"></i> Aprovada</span>' : '<span class="lj-selo-status selo-pendente">Para aprovar</span>' ?></div><?php endif; ?>
        <button type="button" class="lj-arte-img" data-ampliar="<?= e($urlArte) ?>" aria-label="Ampliar: <?= e($nm) ?>"><img src="<?= e($urlArte) ?>" alt="<?= e($nm) ?> do pedido nº <?= (int)$o['id'] ?>" loading="lazy"></button>
        <div class="d-flex flex-wrap gap-2 mt-2">
          <?php if ($em3d): ?><button type="button" class="btn btn-primary btn-sm" data-ver3d data-src="<?= e($urlArte) ?>" data-modelo="<?= e($x['visao']) ?>"><i class="bi bi-badge-3d" aria-hidden="true"></i> Ver em 3D</button><?php endif; ?>
          <?php if ($x['status'] === 'Enviada'): ?>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="acao" value="aprovar"><input type="hidden" name="prova" value="<?= (int)$x['id'] ?>"><input type="hidden" name="numero" value="<?= (int)$o['id'] ?>"><input type="hidden" name="telefone" value="<?= e($tel) ?>">
              <button class="btn btn-success btn-sm"><i class="bi bi-check-circle" aria-hidden="true"></i> <?= $varias ? 'Aprovar esta arte' : 'Aprovar arte' ?></button></form>
            <?php if ($zapLoja !== ''): ?><a class="btn btn-outline-secondary btn-sm" href="<?= e(wa_link($zapLoja, 'Olá! Sobre a arte do meu pedido nº ' . (int)$o['id'] . ($varias ? ' (' . $nm . ')' : '') . ': gostaria de pedir um ajuste. ')) ?>" target="_blank" rel="noopener"><i class="bi bi-chat-dots" aria-hidden="true"></i> Pedir ajuste</a><?php endif; ?>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
    </div>
    <?php if ($nEnvC > 1): ?>
      <form method="post" class="mt-3"><?= csrf_field() ?><input type="hidden" name="acao" value="aprovar"><input type="hidden" name="numero" value="<?= (int)$o['id'] ?>"><input type="hidden" name="telefone" value="<?= e($tel) ?>">
        <button class="btn btn-success w-100"><i class="bi bi-check2-all" aria-hidden="true"></i> Aprovar todas as <?= $nEnvC ?> artes</button></form>
    <?php endif; ?>
    <?php if ($algum3d): ?><div class="form-text mt-2">A visão em 3D é uma simulação para você imaginar o resultado. Pode haver pequenas diferenças no produto final.</div><?php endif; ?>
  </section>
  <?php endif; ?>
  <?php if ($o['status'] === 'Entregue' && $itens):
      $avals = aval_do_pedido($pdo, (int)$o['id']); $faltamAv = count(array_filter($itens, fn($i) => !isset($avals[(int)$i['id']]))); ?>
  <section class="lj-cartao lj-avaliar" id="avaliar" aria-labelledby="hAval">
    <div class="lj-cartao-cab"><h2 id="hAval"><?= coracao_svg(1) ?> <?= $faltamAv ? 'Avalie sua compra' : 'Sua avaliação' ?></h2></div>
    <?php if ($avalMsg): ?><div class="alert alert-success py-2" role="status"><?= e($avalMsg) ?></div><?php endif; ?>
    <?php if ($avalErro): ?><div class="alert alert-danger py-2" role="alert"><?= e($avalErro) ?></div><?php endif; ?>
    <?php if ($faltamAv): ?><p class="lj-sub">Conta pra gente o que achou! Leva um minutinho e ajuda muito outras clientes a escolher.</p><?php endif; ?>
    <?php foreach ($itens as $k => $i): $a = $avals[(int)$i['id']] ?? null; $iid = (int)$i['id']; ?>
    <div class="lj-aval-item">
      <div class="lj-aval-item-cab"><b><?= (int)$i['quantidade'] ?>× <?= e($i['descricao']) ?></b><?= $a ? coracoes_html((float)$a['nota'], 'pequenos') : '' ?></div>
      <?php if ($a): ?>
        <?php if (trim((string)$a['texto']) !== ''): ?><p class="mb-1">“<?= e($a['texto']) ?>”</p><?php endif; ?>
        <p class="small text-secondary mb-0"><?= ['Publicada' => 'Obrigada! Sua avaliação aparece na loja.', 'Pendente' => 'Obrigada! A loja vai conferir antes de mostrar na loja.', 'Oculta' => 'Obrigada! A loja recebeu a sua avaliação.', 'Privada' => 'Obrigada! Como você escolheu, só a loja vê esta avaliação.'][$a['status']] ?? 'Obrigada pela avaliação!' ?><?= $a['foto'] ? ' (com foto)' : '' ?></p>
        <?php if (trim((string)$a['resposta']) !== ''): ?><div class="lj-aval-resposta"><b>Resposta da loja:</b> <?= e($a['resposta']) ?></div><?php endif; ?>
      <?php else: ?>
      <form method="post" enctype="multipart/form-data" class="lj-aval-form" novalidate>
        <?= csrf_field() ?><input type="hidden" name="acao" value="avaliar"><input type="hidden" name="numero" value="<?= (int)$o['id'] ?>"><input type="hidden" name="telefone" value="<?= e($tel) ?>"><input type="hidden" name="item" value="<?= $iid ?>">
        <fieldset class="mb-3"><legend class="form-label mb-1">Quantos corações? <span class="text-danger" aria-hidden="true">*</span></legend>
          <div class="aval-coracoes" role="radiogroup" aria-label="Nota de 1 a 5 corações">
            <?php for ($v = 1; $v <= 5; $v++): ?><input class="visually-hidden" type="radio" id="nt<?= $iid ?>_<?= $v ?>" name="nota" value="<?= $v ?>" required><label for="nt<?= $iid ?>_<?= $v ?>" title="<?= $v ?> de 5"><?= coracao_svg(0) ?><span class="visually-hidden"><?= $v ?> <?= $v === 1 ? 'coração' : 'corações' ?></span></label><?php endfor; ?>
            <span class="aval-rotulo" aria-hidden="true"></span>
          </div>
        </fieldset>
        <div class="mb-3"><label class="form-label" for="tx<?= $iid ?>">O que achou? <span class="text-secondary fw-normal">(opcional)</span></label><textarea class="form-control" id="tx<?= $iid ?>" name="texto" rows="3" maxlength="<?= AVAL_TEXTO_MAX ?>" placeholder="Ex.: ficou linda, chegou no prazo, minha mãe amou!"></textarea></div>
        <div class="mb-3"><label class="form-label" for="ft<?= $iid ?>">Foto do produto <span class="text-secondary fw-normal">(opcional)</span></label><input class="form-control" id="ft<?= $iid ?>" name="foto" type="file" accept="image/jpeg,image/png,image/webp" data-zona-titulo="Arraste a foto aqui"></div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="au<?= $iid ?>" name="autoriza" value="1"><label class="form-check-label" for="au<?= $iid ?>">Pode mostrar esta avaliação<?= '' ?> e a foto na loja, com meu primeiro nome. <a href="privacidade.php#quais" target="_blank" rel="noopener">Saiba mais</a></label></div>
        <button class="btn btn-primary w-100"><?= coracao_svg(1, 'btn-cor') ?> Enviar avaliação</button>
        <div class="alert alert-danger mt-2 mb-0 py-2 small" role="alert" hidden></div>
      </form>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>
  <?php endif; ?>
  </div>
  <?php $acompanhando = $o && $o['status'] !== 'Cancelado' && ($o['status'] !== 'Entregue' || round((float)$o['valor'] - (float)$o['pago'], 2) > 0.009 || (isset($stPix) && $stPix === 'Aguardando') || !empty($cartAnalise)); ?>
  <?php if ($acompanhando): ?>
  <div class="lj-cartao" id="avisosBox">
    <div class="alert alert-success py-2 mb-2" id="mudou" role="status" hidden></div>
    <div class="d-flex flex-wrap align-items-center gap-2">
      <i class="bi bi-bell fs-5" style="color:var(--pri)" aria-hidden="true"></i>
      <div class="flex-grow-1 small" id="notifInfo">Esta página se atualiza sozinha enquanto estiver aberta.</div>
      <button type="button" class="btn btn-outline-primary btn-sm" id="btnNotif" hidden><i class="bi bi-bell-fill" aria-hidden="true"></i> Avisar quando mudar</button>
    </div>
  </div>
  <?php endif; ?>
  <p class="text-center"><a class="lj-voltar" href="loja.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar para a loja</a></p>
</div>
</main>
<?php loja_rodape('acompanhar'); ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Cancelar pedido: abre/fecha o formulário (delegado: continua funcionando quando a área do pedido se atualiza sozinha)
document.addEventListener('click', ev => {
  const a = ev.target.closest('#btnCancAbrir, #btnCancFechar'); if (!a) return;
  const f = document.getElementById('cancForm'), b = document.getElementById('btnCancAbrir'); if (!f) return;
  f.hidden = a.id === 'btnCancFechar'; b.setAttribute('aria-expanded', String(!f.hidden)); if (!f.hidden) document.getElementById('cancMotivo').focus();
});
// Copiar o Pix "copia e cola" (delegado: continua funcionando quando a área do pedido se atualiza sozinha)
document.addEventListener('click', async ev => {
  const b = ev.target.closest('[data-copiar]'); if (!b) return;
  const campo = document.getElementById(b.dataset.copiar); if (!campo) return;
  try { await navigator.clipboard.writeText(campo.value); } catch (e) { campo.select(); try { document.execCommand('copy'); } catch (e2) {} }
  const antes = b.innerHTML; b.innerHTML = '<i class="bi bi-check-lg" aria-hidden="true"></i> Copiado'; setTimeout(() => { b.innerHTML = antes; }, 2000);
});
</script>
<script>
// Pedidos feitos neste aparelho: toque para preencher (o telefone só fica guardado neste navegador)
(() => {
  try {
    const l = JSON.parse(localStorage.getItem('rainha_pedidos') || '[]'); if (!l.length) return;
    const box = document.getElementById('meusLista'); document.getElementById('meus').hidden = false;
    l.forEach(p => { const b = document.createElement('button'); b.type = 'button'; b.className = 'lj-chip-pedido'; b.textContent = 'Pedido nº ' + p.n;
      b.onclick = () => { document.getElementById('aNum').value = p.n; document.getElementById('aTel').value = p.t; document.getElementById('formAcomp').submit(); }; box.appendChild(b); });
  } catch (e) {}
})();
</script>
<?php if ($o): ?>
<!-- Arte ampliada / em 3D (fica fora da área que se atualiza sozinha) -->
<div class="modal fade" id="mArte" tabindex="-1" aria-labelledby="mArteT" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable modal-fullscreen-sm-down"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="mArteT">Arte do pedido</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
    <div class="modal-body">
      <div id="arteImgBox" class="text-center"><img id="arteGrande" class="img-fluid" alt="Arte do pedido ampliada"></div>
      <div id="arte3dBox" hidden>
        <div id="cena3d" class="rounded-3 overflow-hidden" style="height:min(60vh,440px);background:#fdeeea;touch-action:none" role="img" aria-label="Simulação em 3D da arte no produto. Arraste para girar."></div>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
          <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="auto3d" checked><label class="form-check-label" for="auto3d">Girar sozinho</label></div>
          <div class="form-text mb-0" id="msg3d" role="status">Arraste para girar o produto.</div>
        </div>
      </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button></div>
  </div></div>
</div>
<script>
// Arte: ampliar a imagem ou ver em 3D (o 3D só é carregado quando a cliente toca em "Ver em 3D")
(() => {
  const $ = id => document.getElementById(id), modal = $('mArte'), M = new bootstrap.Modal(modal);
  let mock = null, abrindo = false;
  const carregarScript = src => new Promise((ok, no) => { if (window.RainhaMockup3D) return ok(); const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = () => no(new Error('Não consegui carregar o 3D.')); document.head.append(s); });
  const fechar3d = () => { if (mock) { try { mock.destruir(); } catch (e) {} mock = null; } };
  modal.addEventListener('hidden.bs.modal', fechar3d);
  $('auto3d').onchange = () => mock && mock.girarSozinho($('auto3d').checked);
  document.addEventListener('click', async ev => {
    const a = ev.target.closest('[data-ampliar]');
    if (a) { fechar3d(); $('arteGrande').src = a.dataset.ampliar; $('arteImgBox').hidden = false; $('arte3dBox').hidden = true; $('mArteT').textContent = 'Arte do pedido'; M.show(); return; }
    const b = ev.target.closest('[data-ver3d]');
    if (!b || abrindo) return;
    abrindo = true; fechar3d();
    $('arteGrande').src = b.dataset.src; $('mArteT').textContent = 'Sua arte em 3D';
    $('arteImgBox').hidden = true; $('arte3dBox').hidden = false; $('msg3d').textContent = 'Carregando o 3D…';
    M.show();
    try {
      const c = document.createElement('canvas');
      if (!(c.getContext('webgl2') || c.getContext('webgl'))) throw new Error('Este aparelho não liberou o 3D.');
      await carregarScript('assets/mockup3d.bundle.js');
      await new Promise(r => { if (modal.classList.contains('show')) setTimeout(r, 250); else modal.addEventListener('shown.bs.modal', () => setTimeout(r, 100), {once: true}); });
      mock = await window.RainhaMockup3D.criarMockup($('cena3d'), {src: b.dataset.src, modelo: b.dataset.modelo, cor: '#ffffff'});
      mock.girarSozinho($('auto3d').checked); $('msg3d').textContent = 'Arraste para girar o produto.';
    } catch (e) {   // sem 3D: mostra a imagem
      $('arteImgBox').hidden = false; $('arte3dBox').hidden = true; $('mArteT').textContent = 'Arte do pedido';
    }
    abrindo = false;
  });
})();
</script>
<?php endif; ?>
<?php if ($acompanhando): ?>
<script>
// Avisos: a página se atualiza sozinha (30 s) e, se a cliente ativar, recebe notificação push do navegador mesmo com a página fechada
(() => {
  const box = document.getElementById('resultado'), form = document.getElementById('formAcomp');
  let sec = box.querySelector('[data-status]'); if (!sec) return;
  const pagDe = r => { const x = r.querySelector('[data-status]'); return x ? (x.dataset.pag || '') : ''; };   // "valor|pago|situação do Pix"
  const nums = k => { const p = k.split('|'); return {valor: parseFloat(p[0]) || 0, pago: parseFloat(p[1]) || 0, pix: p[2] || ''}; };
  const reais = v => v.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
  let status = sec.dataset.status, arte = sec.dataset.arte || '', canc = sec.dataset.canc || '', pag = pagDe(box), tentativas = 0, parar = false;
  const dados = new FormData(form);                       // número + telefone (+ token) do momento em que a página abriu
  const VAPID = <?= json_encode($vapid) ?>;
  const btn = document.getElementById('btnNotif'), info = document.getElementById('notifInfo'), mudou = document.getElementById('mudou');
  const temNotif = 'Notification' in window;
  const sw = ('serviceWorker' in navigator) ? navigator.serviceWorker.register('assets/loja-sw.js').catch(() => null) : Promise.resolve(null);
  let pushOk = false;

  const b64ParaBytes = s => { const p = '='.repeat((4 - s.length % 4) % 4), r = atob((s + p).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(r, c => c.charCodeAt(0)); };
  // O service worker fica em assets/, fora do "escopo" desta página: por isso espera ele ativar em vez de usar serviceWorker.ready
  async function swPronto() {
    const reg = await sw; if (!reg) return null;
    if (reg.active) return reg;
    const w = reg.installing || reg.waiting; if (!w) return null;
    return new Promise(res => { const t = setTimeout(() => res(null), 5000); w.addEventListener('statechange', () => { if (w.state === 'activated') { clearTimeout(t); res(reg); } }); });
  }
  function estadoAvisos() {
    if (!temNotif) { btn.hidden = true; info.textContent = 'Este navegador não permite notificações. A página continua se atualizando sozinha enquanto estiver aberta.'; return; }
    const p = Notification.permission;
    btn.hidden = p !== 'default';
    if (p === 'granted') info.textContent = pushOk ? 'Avisos ativados neste aparelho: você recebe uma notificação quando o status mudar ou a arte ficar pronta, mesmo com esta página fechada.' : 'Avisos ligados: você recebe uma notificação enquanto esta página estiver aberta.';
    else if (p === 'denied') info.textContent = 'As notificações estão bloqueadas neste navegador. A página continua se atualizando sozinha enquanto estiver aberta.';
  }
  async function inscrever() {                            // registra este aparelho no servidor (push de verdade)
    if (!VAPID || !('PushManager' in window)) return;
    try {
      const reg = await swPronto(); if (!reg) return;
      const sub = (await reg.pushManager.getSubscription()) || await reg.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: b64ParaBytes(VAPID)});
      const fd = new FormData(); fd.set('csrf', dados.get('csrf')); fd.set('numero', dados.get('numero')); fd.set('telefone', dados.get('telefone')); fd.set('sub', JSON.stringify(sub));
      const r = await fetch('push_inscrever.php', {method: 'POST', body: fd, credentials: 'same-origin'});
      pushOk = r.ok && (await r.json()).ok === true;
    } catch (e) { pushOk = false; }
    estadoAvisos();
  }
  btn.onclick = async () => { try { await Notification.requestPermission(); } catch (e) {} estadoAvisos(); if (temNotif && Notification.permission === 'granted') inscrever(); };
  estadoAvisos();
  if (temNotif && Notification.permission === 'granted') inscrever();

  async function notificar(titulo, corpo) {              // aviso com a página aberta (com push ligado, o mesmo "tag" evita aviso repetido)
    if (!temNotif || Notification.permission !== 'granted') return;
    const op = {body: corpo, icon: 'icons/icon-192.png', badge: 'icons/favicon-32.png', tag: 'pedido-' + sec.dataset.numero, data: {url: location.href}};
    try { const reg = await swPronto(); if (reg && reg.showNotification) { await reg.showNotification(titulo, op); return; } } catch (e) {}
    try { new Notification(titulo, op); } catch (e) {}
  }
  async function conferir() {
    if (parar || ++tentativas > 360) return;              // para depois de ~3 horas com a página aberta
    try {
      const r = await fetch(location.pathname, {method: 'POST', body: dados, credentials: 'same-origin', headers: {'Accept': 'text/html'}});
      if (!r.ok) { if (r.status === 419) parar = true; return; }
      const doc = new DOMParser().parseFromString(await r.text(), 'text/html');
      const novo = doc.querySelector('#resultado [data-status]');
      if (novo && (novo.dataset.status !== status || (novo.dataset.arte || '') !== arte || (novo.dataset.canc || '') !== canc || pagDe(doc) !== pag)) {
        if (document.activeElement && document.activeElement.id === 'cancMotivo' && novo.dataset.status === status) { setTimeout(conferir, 30000); return; }   // não atrapalha quem está escrevendo o motivo
        const statusMudou = novo.dataset.status !== status, pagNovo = pagDe(doc), antes = nums(pag), agora = nums(pagNovo);
        const pagou = agora.pago > antes.pago + 0.009, valorMudou = Math.abs(agora.valor - antes.valor) > 0.009;
        const cancMudou = (novo.dataset.canc || '') !== canc; status = novo.dataset.status; arte = novo.dataset.arte || ''; canc = novo.dataset.canc || ''; pag = pagNovo;
        box.innerHTML = doc.getElementById('resultado').innerHTML; sec = box.querySelector('[data-status]');
        const falta = Math.max(0, agora.valor - agora.pago);
        let msg, titulo, corpo;
        if (pagou) { msg = 'Pagamento confirmado! Recebemos ' + reais(agora.pago - antes.pago) + '. Obrigada!'; titulo = 'Pedido nº ' + sec.dataset.numero + ': pagamento confirmado!'; corpo = 'Recebemos o seu pagamento. Obrigada!'; }
        else if (valorMudou) { msg = 'O valor do seu pedido foi atualizado: ' + reais(agora.valor) + (falta > 0.009 ? '. Falta pagar ' + reais(falta) + ' (veja abaixo).' : '.'); titulo = 'Pedido nº ' + sec.dataset.numero + ': valor atualizado'; corpo = 'Novo valor: ' + reais(agora.valor) + (falta > 0.009 ? '. Falta pagar ' + reais(falta) + '.' : '.'); }
        else if (!statusMudou && cancMudou) { msg = canc === 'pedido' ? 'Pedido de cancelamento enviado.' : 'A loja respondeu ao seu pedido de cancelamento. Veja abaixo.'; titulo = 'Pedido nº ' + sec.dataset.numero + ': ' + (canc === 'pedido' ? 'cancelamento solicitado' : 'resposta da loja'); corpo = 'Toque para ver.'; }
        else if (statusMudou) { msg = 'Novidade no seu pedido: ' + sec.dataset.rotulo + '. ' + sec.dataset.texto; titulo = 'Pedido nº ' + sec.dataset.numero + ': ' + sec.dataset.rotulo; corpo = sec.dataset.texto; }
        else if (arte.startsWith('Enviada')) { msg = 'Sua arte está pronta! Veja abaixo e aprove.'; titulo = 'Pedido nº ' + sec.dataset.numero + ': sua arte está pronta!'; corpo = 'Toque para ver e aprovar.'; }
        else { msg = 'Seu pedido foi atualizado.'; titulo = 'Pedido nº ' + sec.dataset.numero + ': atualizado'; corpo = 'Toque para ver.'; }
        mudou.textContent = msg; mudou.hidden = false;
        notificar(titulo, corpo);
        if ((status === 'Entregue' && agora.valor - agora.pago <= 0.009 && agora.pix !== 'Aguardando') || status === 'Cancelado') parar = true;
      }
    } catch (e) { /* sem internet agora: tenta de novo no próximo ciclo */ }
    if (!parar) setTimeout(conferir, 30000);
  }
  setTimeout(conferir, 30000);
})();
</script>
<?php endif; ?>
<script>
// Avaliação: os corações enchem de líquido até a nota escolhida; sem nota, avisa em vez de enviar
document.querySelectorAll('.aval-coracoes').forEach(g => {
  const rot = g.querySelector('.aval-rotulo'), nomes = ['', 'Não gostei', 'Poderia ser melhor', 'Gostei', 'Gostei muito', 'Amei!'];
  const pintar = (v, anim) => g.querySelectorAll('label').forEach((l, i) => {
    const svg = l.querySelector('svg'), on = i < v;
    if (svg.classList.contains('cheio') === on) return;
    svg.classList.toggle('cheio', on);
    if (anim && window.RainhaCoracaoEncher) setTimeout(() => RainhaCoracaoEncher(svg, on), on ? i * 90 : 0); else svg.style.setProperty('--nivel', on ? 1 : 0);
  });
  g.addEventListener('change', e => { const v = +e.target.value; pintar(v, true); rot.textContent = nomes[v] || ''; const al = g.closest('form').querySelector('.alert'); if (al) al.hidden = true; });
});
document.querySelectorAll('.lj-aval-form').forEach(f => f.addEventListener('submit', e => {
  const al = f.querySelector('.alert');
  if (!f.querySelector('input[name=nota]:checked')) { e.preventDefault(); al.textContent = 'Escolha de 1 a 5 corações.'; al.hidden = false; f.querySelector('input[name=nota]').focus(); }
  else al.hidden = true;
}));
</script>
</body>
</html>
