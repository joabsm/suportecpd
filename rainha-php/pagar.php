<?php
// LINK DE PAGAMENTO (página pública, aberta por um link assinado que a Rainha envia para a cliente).
// Mostra o pedido e a cliente, gera o Pix na hora (Mercado Pago) e confirma sozinho quando o pagamento cai.
// Sem o Pix automático ligado, mostra a chave Pix da loja para a cliente pagar e mandar o comprovante.
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';
require __DIR__ . '/includes/webpush.php';
require __DIR__ . '/includes/mercadopago.php';
require __DIR__ . '/includes/contas.php';

$id = (int)($_GET['p'] ?? $_POST['p'] ?? 0);
$k = (string)($_GET['k'] ?? $_POST['k'] ?? '');
$o = null; $msg = ''; $pixErro = ''; $pixMsg = '';
$carregar = function () use ($pdo, $id) {
    $q = $pdo->prepare('SELECT p.*, COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago FROM pedidos p WHERE p.id = ?');
    $q->execute([$id]); return $q->fetch() ?: null;
};
try {
    if (loja_limite_estourou($pdo, 'pagar_link', 40, 15)) { http_response_code(429); $msg = 'Muitas tentativas seguidas. Aguarde alguns minutos e abra o link de novo.'; }
    elseif ($id < 1 || !hash_equals(pagar_token($pdo, $id), $k)) { loja_limite_marcar($pdo, 'pagar_link'); http_response_code(404); $msg = 'Não encontramos este link de pagamento. Confira se ele foi copiado inteiro ou peça um novo à loja.'; }
    elseif (!($o = $carregar())) { http_response_code(404); $msg = 'Este pedido não existe mais. Fale com a loja.'; }
} catch (Throwable) { http_response_code(500); $msg = 'O pagamento está indisponível no momento. Tente de novo em instantes.'; }

// Consulta rápida da situação (a página pergunta sozinha enquanto o Pix está na tela)
if ($o && isset($_GET['situacao'])) {
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    try { mp_conferir_pedido($pdo, $id); } catch (Throwable) {}
    $o = $carregar();
    $px = pix_do_pedido($pdo, $id);
    echo json_encode(['falta' => round((float)$o['valor'] - (float)$o['pago'], 2), 'pix' => $px ? $px['status'] : '', 'status' => $o['status']]);
    exit;
}

$cfgPix = ['pronto' => false];
try { $cfgPix = mp_cfg($pdo); } catch (Throwable) {}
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
$itens = []; $pagtos = []; $px = null; $saldo = 0.0;
if ($o) {
    $q = $pdo->prepare('SELECT descricao, quantidade, valor_unit FROM pedido_itens WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]); $itens = $q->fetchAll();
    $q = $pdo->prepare('SELECT id, valor, forma, data_pagamento FROM pedido_pagamentos WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]); $pagtos = $q->fetchAll();
    $px = pix_do_pedido($pdo, $id);
    $saldo = round((float)$o['valor'] - (float)$o['pago'], 2);
}
$pixAtual = $px && $px['status'] === 'Aguardando' && !pix_vencido($px) && abs((float)$px['valor'] - $saldo) < 0.01 && $saldo > 0.009;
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
  <div class="lj-pagina-cab"><h1>Olá, <?= e($pri) ?>! 💖</h1><p>Este é o link de pagamento do seu pedido na <?= e($loja) ?>. Confira os detalhes e pague com Pix.</p></div>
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

  <section class="lj-cartao" id="secPagar" aria-labelledby="hPag" data-pix="<?= $pixAtual ? '1' : '0' ?>">
    <h2 id="hPag"><i class="bi bi-wallet2" aria-hidden="true"></i> Pagamento</h2>
    <?php if ($pixMsg): ?><div class="alert alert-success py-2 mt-3" role="status"><?= e($pixMsg) ?></div><?php endif; ?>
    <?php if ($pixErro): ?><div class="alert alert-danger py-2 mt-3" role="alert"><?= e($pixErro) ?></div><?php endif; ?>
    <?php if ($o['status'] === 'Cancelado'): ?>
      <div class="lj-aviso-cancel mt-3"><b>Este pedido foi cancelado.</b> Não é preciso pagar. Se tiver dúvida, fale com a loja.</div>
    <?php elseif ($o['valor'] <= 0): ?>
      <p class="text-secondary mt-3 mb-0">O valor deste pedido ainda será confirmado pela loja. Abra este link de novo depois da confirmação.</p>
    <?php elseif ($saldo <= 0.009): ?>
      <div class="alert alert-success mt-3 mb-2" role="status"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> <b>Pagamento confirmado!</b> Recebemos <?= brl($o['pago']) ?>. Obrigada! 💖</div>
      <?php foreach ($pagtos as $g): ?><div class="lj-comprovante"><span><?= dt($g['data_pagamento']) ?> · <?= e($g['forma']) ?> · <b><?= brl($g['valor']) ?></b></span><span class="espaco"></span><a class="btn btn-outline-primary btn-sm" href="<?= e(comprovante_url($pdo, (int)$g['id'])) ?>"><i class="bi bi-receipt" aria-hidden="true"></i> Ver comprovante</a></div><?php endforeach; ?>
    <?php elseif ($pixAtual): $img = pix_img_src($px); ?>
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
    <?php else: ?>
      <p class="small text-secondary mt-3 mb-2">Pague <b><?= brl($saldo) ?></b> por Pix usando a chave da loja e envie o comprovante pelo WhatsApp.</p>
      <?php if ($chavePix !== ''): ?><label class="form-label small mb-1" for="chavePix">Chave Pix da loja</label>
        <div class="input-group mb-3"><input class="form-control" id="chavePix" value="<?= e($chavePix) ?>" readonly><button type="button" class="btn btn-primary" data-copiar="chavePix"><i class="bi bi-clipboard" aria-hidden="true"></i> Copiar</button></div><?php endif; ?>
      <?php if ($zap !== ''): ?><a class="btn btn-success w-100" href="<?= e(wa_link($zap, 'Olá! Paguei o pedido nº ' . (int)$o['id'] . ' (' . brl($saldo) . '). Segue o comprovante.')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Enviar o comprovante no WhatsApp</a><?php endif; ?>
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
<?php if ($o && $pixAtual): ?>
// Enquanto o Pix está na tela, pergunta a cada 6 s se o pagamento caiu (o servidor confere no Mercado Pago)
(() => {
  const url = 'pagar.php?p=<?= (int)$id ?>&k=<?= e($k) ?>&situacao=1';
  let vezes = 0;
  async function conferir() {
    if (document.hidden) { setTimeout(conferir, 6000); return; }
    try {
      const r = await fetch(url, {cache: 'no-store'}); const j = await r.json();
      if (j.falta <= 0.009 || j.pix !== 'Aguardando' || j.status === 'Cancelado') { location.replace(location.pathname + '?p=<?= (int)$id ?>&k=<?= e($k) ?>'); return; }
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
