<?php
// LINK DE PAGAMENTO (página pública, aberta por um link assinado que a Rainha envia para a cliente).
// Mostra o pedido e a cliente, gera o Pix na hora ou leva ao cartão no Mercado Pago (Checkout Pro) e confirma sozinho quando o pagamento cai.
// É também para onde a cliente volta depois de pagar com cartão (?cartao=volta).
// Sem o Pix automático ligado, mostra a chave Pix da loja para a cliente pagar e mandar o comprovante.
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';
require __DIR__ . '/includes/webpush.php';
require __DIR__ . '/includes/cartao.php';

$id = (int)($_GET['p'] ?? $_POST['p'] ?? 0);
$k = (string)($_GET['k'] ?? $_POST['k'] ?? '');
$o = null; $msg = ''; $pixErro = ''; $pixMsg = ''; $cartErro = ''; $cartMsg = '';
$carregar = function () use ($pdo, $id) {
    $q = $pdo->prepare('SELECT p.*, COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago FROM pedidos p WHERE p.id = ?');
    $q->execute([$id]); return $q->fetch() ?: null;
};
try {
    if (loja_limite_estourou($pdo, 'pagar_link', 40, 15)) { http_response_code(429); $msg = 'Muitas tentativas seguidas. Aguarde alguns minutos e abra o link de novo.'; }
    elseif ($id < 1 || !hash_equals(pagar_token($pdo, $id), $k)) { loja_limite_marcar($pdo, 'pagar_link'); http_response_code(404); $msg = 'Não encontramos este link de pagamento. Confira se ele foi copiado inteiro ou peça um novo à loja.'; }
    elseif (!($o = $carregar()) || !empty($o['excluido_em'])) { $o = null; http_response_code(404); $msg = 'Este pedido não está mais disponível para pagamento. Fale com a loja.'; }
} catch (Throwable) { http_response_code(500); $msg = 'O pagamento está indisponível no momento. Tente de novo em instantes.'; }

// Consulta rápida da situação (a página pergunta sozinha enquanto o Pix está na tela)
if ($o && isset($_GET['situacao'])) {
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    try { mp_conferir_online($pdo, $id); } catch (Throwable) {}
    $o = $carregar();
    $px = pix_do_pedido($pdo, $id); $ct = null; try { $ct = cartao_do_pedido($pdo, $id); } catch (Throwable) {}
    echo json_encode(['falta' => round((float)$o['valor'] - (float)$o['pago'], 2), 'pix' => $px ? $px['status'] : '', 'cartao' => $ct ? $ct['status'] : '', 'status' => $o['status']]);
    exit;
}

$cfgPix = ['pronto' => false]; $cfgCart = ['pronto' => false, 'acrescimo' => 0, 'parcelas' => 1, 'debito' => false, 'boleto' => false];
try { $cfgPix = mp_cfg($pdo); $cfgCart = cartao_cfg($pdo); } catch (Throwable) {}
// Pagar com cartão: cria (ou reaproveita) o pagamento no Mercado Pago e leva a cliente para lá
if ($o && $_SERVER['REQUEST_METHOD'] === 'POST' && post('acao') === 'cartao') {
    if (loja_limite_estourou($pdo, 'pagar_cartao', 10, 15)) $cartErro = 'Muitas tentativas seguidas. Aguarde alguns minutos.';
    elseif ($o['status'] === 'Cancelado') $cartErro = 'Este pedido foi cancelado.';
    elseif (!$cfgCart['pronto']) $cartErro = 'O pagamento com cartão não está disponível agora.';
    else {
        loja_limite_marcar($pdo, 'pagar_cartao');
        try { $r = mp_criar_cartao($pdo, $id); } catch (Throwable) { $r = ['ok' => false, 'erro' => 'Não foi possível abrir o pagamento com cartão agora. Tente de novo em instantes.']; }
        if ($r['ok']) { header('Location: ' . $r['url'], true, 303); exit; }
        $cartErro = (string)$r['erro'];
    }
    $o = $carregar();
}
// Voltou do Mercado Pago: confere na hora
$voltou = $o && ($_GET['cartao'] ?? '') === 'volta';
if ($voltou) {
    try { mp_conferir_cartao($pdo, $id, true); } catch (Throwable) {}
    $o = $carregar();
    $volta = (string)($_GET['collection_status'] ?? $_GET['status'] ?? '');
    if (round((float)$o['valor'] - (float)$o['pago'], 2) > 0.009) {
        if ($volta === 'approved') $cartMsg = 'Pagamento aprovado! Estamos confirmando com o Mercado Pago… esta página se atualiza sozinha.';
        elseif (in_array($volta, ['pending', 'in_process'], true)) $cartMsg = 'O seu pagamento está em análise no Mercado Pago. Assim que for aprovado, ele aparece aqui.';
        elseif (in_array($volta, ['rejected', 'failure'], true)) $cartErro = 'O pagamento não foi aprovado. Você pode tentar de novo com outro cartão' . ($cfgPix['pronto'] ? ' ou pagar com Pix' : '') . '.';
    }
}
if ($o && $_SERVER['REQUEST_METHOD'] === 'POST' && post('acao') === 'gerar') {
    if (loja_limite_estourou($pdo, 'pagar_pix', 8, 15)) $pixErro = 'Muitas tentativas de gerar o Pix. Aguarde alguns minutos.';
    elseif ($o['status'] === 'Cancelado') $pixErro = 'Este pedido foi cancelado.';
    elseif (!$cfgPix['pronto']) $pixErro = 'O Pix automático não está disponível agora. Use a chave Pix abaixo.';
    else {
        loja_limite_marcar($pdo, 'pagar_pix');
        $em = mb_substr(trim((string)post('email')), 0, 120);
        if ($em !== '' && !filter_var($em, FILTER_VALIDATE_EMAIL)) $pixErro = 'Confira o seu e-mail: ele parece incompleto.';
        else {
            if ($em !== '') $pdo->prepare('UPDATE pedidos SET email_contato = ? WHERE id = ?')->execute([$em, $id]);
            $r = mp_novo_pix($pdo, $id);
            if ($r['ok']) $pixMsg = 'Pix gerado! Pague pelo app do seu banco.'; else $pixErro = (string)$r['erro'];
        }
    }
    $o = $carregar();
}

$loja = 'Rainha dos Personalizados';
try { $cfgw = config_wa($pdo); $loja = $cfgw['loja']; } catch (Throwable) { $cfgw = ['loja' => $loja, 'pix' => '']; }
$zap = '';
try { $zap = loja_whatsapp($pdo); } catch (Throwable) {}
$itens = []; $pagtos = []; $px = null; $ct = null; $saldo = 0.0;
if ($o) {
    $q = $pdo->prepare('SELECT descricao, quantidade, valor_unit FROM pedido_itens WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]); $itens = $q->fetchAll();
    $q = $pdo->prepare('SELECT id, valor, forma, data_pagamento FROM pedido_pagamentos WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]); $pagtos = $q->fetchAll();
    $px = pix_do_pedido($pdo, $id);
    try { $ct = cartao_do_pedido($pdo, $id); } catch (Throwable) { $ct = null; }
    $saldo = round((float)$o['valor'] - (float)$o['pago'], 2);
}
$pixAtual = $px && $px['status'] === 'Aguardando' && !pix_vencido($px) && abs((float)$px['valor'] - $saldo) < 0.01 && $saldo > 0.009;
$podeCartao = $cfgCart['pronto'] && $saldo >= CARTAO_MINIMO;
$cartAnalise = $ct && $ct['status'] === 'Em análise';
$cartEspera = $saldo > 0.009 && ($cartAnalise || ($voltou && ($cartMsg !== '' && $cartErro === '')));   // a página confere sozinha
$cobCart = $podeCartao ? cartao_cobranca($cfgCart, $saldo) : null;
$formas = array_filter([$cfgPix['pronto'] ? 'Pix' : '', $cfgCart['pronto'] ? 'cartão' : '']);
$chavePix = trim((string)($cfgw['pix'] ?? ''));
if (strcasecmp($chavePix, 'a combinar') === 0) $chavePix = '';
$pri = $o ? explode(' ', trim((string)$o['cliente_nome']))[0] : '';

loja_pagina_inicio('Pagamento do pedido · ' . $loja, '<meta name="robots" content="noindex,nofollow">');
loja_cabecalho('');
?>
<main class="lj-main">
<div class="lj-pagina" style="max-width:640px">
<?php if (!$o): ?>
  <div class="lj-cartao text-center"><i class="bi bi-link-45deg fs-1" style="color:var(--magenta)" aria-hidden="true"></i><h1 class="fs-4 mt-2">Link de pagamento indisponível</h1><p class="text-secondary mb-0"><?= e($msg) ?></p></div>
<?php else: ?>
  <div class="lj-pagina-cab"><h1>Olá, <?= e($pri) ?>! 💖</h1><p>Este é o link de pagamento do seu pedido na <?= e($loja) ?>. Confira os detalhes e pague com <?= e($formas ? implode(' ou ', $formas) : 'Pix') ?>.</p></div>
  <section class="lj-cartao" aria-labelledby="hPed">
    <div class="lj-cartao-cab"><h2 id="hPed">Pedido nº <?= (int)$o['id'] ?></h2><span class="espaco"></span>
      <span class="lj-selo-status <?= LOJA_ST_CLASSE[$o['status']] ?? 'st-recebido' ?>"><?= e($o['status'] === 'Novo' ? 'Recebido' : $o['status']) ?></span></div>
    <p class="lj-sub">Para <b><?= e($o['cliente_nome']) ?></b><?= $o['data_entrega'] ? ' · previsão ' . dt($o['data_entrega']) : '' ?></p>
    <h3 class="lj-itens-titulo">Itens do pedido</h3>
    <?php foreach ($itens as $i): ?><div class="lj-item-pedido"><span><?= (int)$i['quantidade'] ?>× <?= e($i['descricao']) ?></span><b><?= $i['valor_unit'] > 0 ? brl($i['quantidade'] * $i['valor_unit']) : 'a combinar' ?></b></div><?php endforeach; ?>
    <?php if (!$itens && trim((string)$o['descricao']) !== ''): ?><p class="small text-secondary" style="white-space:pre-line"><?= e(mb_substr((string)$o['descricao'], 0, 400)) ?></p><?php endif; ?>
    <div class="lj-resumo-pedido">
      <?php if ($o['desconto'] > 0): ?><div class="lj-rl"><span class="rotulo">Desconto</span><span class="valor verde">-<?= brl($o['desconto']) ?></span></div><?php endif; ?>
      <div class="lj-rl total"><span class="rotulo">Total</span><span class="valor"><?= $o['valor'] > 0 ? brl($o['valor']) : 'a combinar' ?></span></div>
      <?php if ($o['pago'] > 0): ?><div class="lj-rl"><span class="rotulo">Já pago</span><span class="valor verde"><?= brl($o['pago']) ?></span></div><?php endif; ?>
      <?php if ($o['valor'] > 0): ?><div class="lj-rl"><span class="rotulo">Falta pagar</span><span class="valor<?= $saldo > 0.009 ? ' vermelho' : '' ?>"><?= $saldo > 0.009 ? brl($saldo) : 'nada, está tudo pago' ?></span></div><?php endif; ?>
    </div>
  </section>

  <section class="lj-cartao" id="secPagar" aria-labelledby="hPag" data-pix="<?= $pixAtual ? '1' : '0' ?>" data-cartao="<?= e($ct['status'] ?? '') ?>">
    <h2 id="hPag"><i class="bi bi-wallet2" aria-hidden="true"></i> Pagamento</h2>
    <?php if ($pixMsg): ?><div class="alert alert-success py-2 mt-3" role="status"><?= e($pixMsg) ?></div><?php endif; ?>
    <?php if ($pixErro): ?><div class="alert alert-danger py-2 mt-3" role="alert"><?= e($pixErro) ?></div><?php endif; ?>
    <?php if ($cartMsg && $saldo > 0.009): ?><div class="alert alert-info py-2 mt-3" role="status"><span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> <?= e($cartMsg) ?></div><?php endif; ?>
    <?php if ($cartErro): ?><div class="alert alert-danger py-2 mt-3" role="alert"><?= e($cartErro) ?></div><?php endif; ?>
    <?php if ($o['status'] === 'Cancelado'): ?>
      <div class="lj-aviso-cancel mt-3"><b>Este pedido foi cancelado.</b> Não é preciso pagar. Se tiver dúvida, fale com a loja.</div>
    <?php elseif ($o['valor'] <= 0): ?>
      <p class="text-secondary mt-3 mb-0">O valor deste pedido ainda será confirmado pela loja. Abra este link de novo depois da confirmação.</p>
    <?php elseif ($saldo <= 0.009): ?>
      <div class="alert alert-success mt-3 mb-2" role="status"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> <b>Pagamento confirmado!</b> Recebemos <?= brl($o['pago']) ?>. Obrigada! 💖</div>
      <?php foreach ($pagtos as $g): ?><div class="lj-comprovante"><span><?= dt($g['data_pagamento']) ?> · <?= e($g['forma']) ?> · <b><?= brl($g['valor']) ?></b></span><span class="espaco"></span><a class="btn btn-outline-primary btn-sm" href="<?= e(comprovante_url($pdo, (int)$g['id'])) ?>"><i class="bi bi-receipt" aria-hidden="true"></i> Ver comprovante</a></div><?php endforeach; ?>
    <?php else: ?>
      <?php if ($pixAtual): $img = pix_img_src($px); ?>
      <p class="small text-secondary mt-3 mb-2">Abra o app do seu banco, escolha <b>Pix</b> e pague <b><?= brl($px['valor']) ?></b> com o QR Code ou com o código copiado. Vale até <b><?= date('d/m H:i', strtotime((string)$px['expira'])) ?></b>.</p>
      <?php if ($img): ?><div class="text-center"><img class="lj-pix-qr" src="<?= e($img) ?>" alt="QR Code do Pix" width="240" height="240"></div><?php endif; ?>
      <label class="form-label small mt-3 mb-1" for="pixCopia">Pix copia e cola</label>
      <div class="input-group"><input class="form-control lj-pix-cod" id="pixCopia" value="<?= e($px['qr']) ?>" readonly><button type="button" class="btn btn-primary" data-copiar="pixCopia"><i class="bi bi-clipboard" aria-hidden="true"></i> Copiar</button></div>
      <p class="small mt-3 mb-0" role="status" id="pixAguarde"><span class="spinner-border spinner-border-sm" style="color:var(--magenta)" aria-hidden="true"></span> Aguardando o pagamento. Esta página confirma sozinha quando o Pix cair.</p>
      <div class="lj-selos mt-3"><span><img src="assets/pix.svg" alt="" width="16" height="16"> Pix</span><span><img src="assets/mercadopago.svg" alt="" width="20" height="20"> Pagamento processado pelo Mercado Pago</span></div>
      <?php elseif ($cfgPix['pronto']): ?>
      <p class="small text-secondary mt-3 mb-3">Toque no botão para gerar o Pix de <b><?= brl($saldo) ?></b>. O pagamento é confirmado na hora.</p>
      <form method="post" action="pagar.php?p=<?= (int)$id ?>&amp;k=<?= e($k) ?>" class="d-grid gap-2"><?= csrf_field() ?><input type="hidden" name="acao" value="gerar">
        <?php if (!filter_var((string)$o['email_contato'], FILTER_VALIDATE_EMAIL)): ?><div><label class="form-label small mb-1" for="pixEmail">Seu e-mail <span class="text-secondary">(o Mercado Pago exige para gerar o Pix)</span></label><input class="form-control" id="pixEmail" name="email" type="email" inputmode="email" autocomplete="email" required maxlength="120"></div><?php endif; ?>
        <button class="btn btn-primary btn-lg"><i class="bi bi-qr-code" aria-hidden="true"></i> Gerar Pix de <?= brl($saldo) ?></button>
      </form>
      <div class="lj-selos mt-3"><span><img src="assets/pix.svg" alt="" width="16" height="16"> Pix</span><span><img src="assets/mercadopago.svg" alt="" width="20" height="20"> Pagamento processado pelo Mercado Pago</span></div>
      <?php elseif (!$podeCartao): ?>
      <p class="small text-secondary mt-3 mb-2">Pague <b><?= brl($saldo) ?></b> por Pix usando a chave da loja e envie o comprovante pelo WhatsApp.</p>
      <?php if ($chavePix !== ''): ?><label class="form-label small mb-1" for="chavePix">Chave Pix da loja</label>
        <div class="input-group mb-3"><input class="form-control" id="chavePix" value="<?= e($chavePix) ?>" readonly><button type="button" class="btn btn-primary" data-copiar="chavePix"><i class="bi bi-clipboard" aria-hidden="true"></i> Copiar</button></div><?php endif; ?>
      <?php if ($zap !== ''): ?><a class="btn btn-success w-100" href="<?= e(wa_link($zap, 'Olá! Paguei o pedido nº ' . (int)$o['id'] . ' (' . brl($saldo) . '). Segue o comprovante.')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Enviar o comprovante no WhatsApp</a><?php endif; ?>
      <?php endif; ?>
      <?php if ($podeCartao): ?>
      <div class="lj-cartao-op<?= $cfgPix['pronto'] ? ' com-pix' : '' ?>" id="opCartao">
        <?php if ($cfgPix['pronto']): ?><div class="lj-ou"><span>ou</span></div><?php endif; ?>
        <h3 class="fs-6 fw-bold mb-1"><i class="bi bi-credit-card-2-front" aria-hidden="true"></i> Pagar com cartão</h3>
        <?php if ($cartAnalise): ?>
          <p class="small mb-0" role="status"><span class="spinner-border spinner-border-sm" style="color:var(--magenta)" aria-hidden="true"></span> Há um pagamento <b>em análise</b> no Mercado Pago. Assim que ele for aprovado, aparece aqui. Não é preciso pagar de novo.</p>
        <?php else: ?>
          <?php if (($ct['detalhe'] ?? '') === 'recusado' && !$cartErro && $ct['status'] === 'Aguardando'): ?><p class="small text-danger mb-2">A última tentativa com cartão não foi aprovada. Você pode tentar de novo com outro cartão.</p><?php endif; ?>
          <p class="small text-secondary mb-2">Você vai para a página segura do Mercado Pago, paga <?= $cfgCart['parcelas'] > 1 ? 'em até <b>' . (int)$cfgCart['parcelas'] . 'x</b> no crédito' : 'no crédito' ?><?= $cfgCart['debito'] ? ', no débito' : '' ?><?= $cfgCart['boleto'] ? ', no boleto' : '' ?> e volta para cá com a confirmação.</p>
          <?php if ($cobCart['acrescimo'] > 0): ?><p class="small mb-2">No cartão o valor é <b><?= brl($cobCart['total']) ?></b> (inclui acréscimo de <?= e(rtrim(rtrim(number_format($cfgCart['acrescimo'], 2, ',', ''), '0'), ',')) ?>%: <?= brl($cobCart['acrescimo']) ?>)<?= $cfgPix['pronto'] ? '. No Pix é ' . brl($saldo) . '.' : '.' ?></p><?php endif; ?>
          <form method="post" action="pagar.php?p=<?= (int)$id ?>&amp;k=<?= e($k) ?>" class="d-grid"><?= csrf_field() ?><input type="hidden" name="acao" value="cartao">
            <button class="btn btn-lg <?= $cfgPix['pronto'] ? 'btn-outline-primary' : 'btn-primary' ?>"><i class="bi bi-credit-card" aria-hidden="true"></i> Pagar <?= brl($cobCart['total']) ?> com cartão</button></form>
        <?php endif; ?>
        <div class="lj-selos mt-3"><span><i class="bi bi-lock-fill" aria-hidden="true"></i> Os dados do cartão ficam só com o Mercado Pago</span><span><img src="assets/mercadopago.svg" alt="" width="20" height="20"> Checkout Mercado Pago</span></div>
      </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <p class="text-center small text-secondary">Link seguro gerado pela loja <?= e($loja) ?>. Só quem recebeu o link consegue abrir esta página.</p>
<?php endif; ?>
</div>
</main>
<?php loja_rodape(''); ?>
<script>
document.addEventListener('click', async ev => {
  const b = ev.target.closest('[data-copiar]'); if (!b) return;
  const campo = document.getElementById(b.dataset.copiar); if (!campo) return;
  try { await navigator.clipboard.writeText(campo.value); } catch (e) { campo.select(); try { document.execCommand('copy'); } catch (e2) {} }
  const antes = b.innerHTML; b.innerHTML = '<i class="bi bi-check-lg" aria-hidden="true"></i> Copiado'; setTimeout(() => { b.innerHTML = antes; }, 2000);
});
<?php if ($o && ($pixAtual || $cartEspera)): ?>
// Enquanto o Pix está na tela, pergunta a cada 6 s se o pagamento caiu (o servidor confere no Mercado Pago)
(() => {
  const url = 'pagar.php?p=<?= (int)$id ?>&k=<?= e($k) ?>&situacao=1';
  const PIX = <?= $pixAtual ? 'true' : 'false' ?>, CARTAO = <?= json_encode($ct['status'] ?? '') ?>;
  let vezes = 0;
  async function conferir() {
    if (document.hidden) { setTimeout(conferir, 6000); return; }
    try {
      const r = await fetch(url, {cache: 'no-store'}); const j = await r.json();
      if (j.falta <= 0.009 || j.status === 'Cancelado' || (PIX && j.pix !== 'Aguardando') || (!PIX && CARTAO !== '' && j.cartao !== CARTAO)) { location.replace(location.pathname + '?p=<?= (int)$id ?>&k=<?= e($k) ?>'); return; }
    } catch (e) {}
    if (++vezes < 400) setTimeout(conferir, 6000);
  }
  setTimeout(conferir, 5000);
})();
<?php endif; ?>
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
