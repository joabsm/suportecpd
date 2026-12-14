<?php
// COMPROVANTE DE PAGAMENTO (página pública, aberta por um link assinado: só quem recebe o link consegue abrir).
// Gerado pelo próprio sistema para qualquer pagamento registrado no pedido (Pix pelo site, dinheiro, cartão…).
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';
require __DIR__ . '/includes/contas.php';

$id = (int)($_GET['p'] ?? 0);
$k = (string)($_GET['k'] ?? '');
$g = null;
try {
    if (loja_limite_estourou($pdo, 'comprovante', 30, 15)) { http_response_code(429); $msg = 'Muitas tentativas seguidas. Aguarde alguns minutos.'; }
    elseif ($id < 1 || !hash_equals(comprovante_token($pdo, $id), $k)) { loja_limite_marcar($pdo, 'comprovante'); http_response_code(404); $msg = 'Não encontramos este comprovante. Confira o link que você recebeu.'; }
    else {
        $q = $pdo->prepare('SELECT g.*, p.cliente_nome, p.valor AS total, p.desconto, p.entrega_tipo, p.criado_em AS pedido_em FROM pedido_pagamentos g JOIN pedidos p ON p.id = g.pedido_id WHERE g.id = ?');
        $q->execute([$id]); $g = $q->fetch() ?: null;
        if (!$g) { http_response_code(404); $msg = 'Este comprovante não existe mais (o pagamento foi removido).'; }
    }
} catch (Throwable) { http_response_code(500); $msg = 'O comprovante está indisponível no momento. Tente novamente mais tarde.'; }

$loja = 'Rainha dos Personalizados';
try { $loja = config_wa($pdo)['loja']; } catch (Throwable) {}
loja_pagina_inicio('Comprovante de pagamento · ' . $loja, '<meta name="robots" content="noindex,nofollow"><style>@media print{.lj-top,.no-print,.lj-rodape{display:none!important}body{background:#fff!important}.lj-main{padding:0!important}.cardx{box-shadow:none!important;border:1px solid #ccc!important}}</style>');
loja_cabecalho('');
?>
<main class="container lj-main" style="max-width:600px">
<?php if (!$g): ?>
  <div class="cardx text-center p-4 my-4"><i class="bi bi-receipt fs-1 text-secondary" aria-hidden="true"></i><h1 class="fs-5 mt-2">Comprovante indisponível</h1><p class="text-secondary mb-0"><?= e($msg ?? '') ?></p></div>
<?php else:
  $pedido = (int)$g['pedido_id'];
  $its = $pdo->prepare('SELECT descricao, quantidade, valor_unit FROM pedido_itens WHERE pedido_id = ? ORDER BY id'); $its->execute([$pedido]); $itens = $its->fetchAll();
  $ate = $pdo->prepare('SELECT COALESCE(SUM(valor),0) FROM pedido_pagamentos WHERE pedido_id = ? AND id <= ?'); $ate->execute([$pedido, $id]); $pagoAte = (float)$ate->fetchColumn();
  $tot = $pdo->prepare('SELECT COALESCE(SUM(valor),0) FROM pedido_pagamentos WHERE pedido_id = ?'); $tot->execute([$pedido]); $pagoTotal = (float)$tot->fetchColumn();
  $quando = '';
  if ($g['mp_order']) {   // Pix pelo site: a hora exata em que o Mercado Pago confirmou
    try { $h = $pdo->prepare('SELECT pago_em FROM pedido_pix WHERE mp_order = ?'); $h->execute([$g['mp_order']]); $pe = $h->fetchColumn(); if ($pe) $quando = date('d/m/Y \à\s H:i', strtotime((string)$pe)); } catch (Throwable) {}
  }
  if ($quando === '') $quando = dt($g['data_pagamento']);
  $saldoApos = round((float)$g['total'] - $pagoAte, 2);
  $forma = $g['forma'] . ($g['mp_order'] ? ' · Mercado Pago' : '');
  $numero = str_pad((string)$id, 6, '0', STR_PAD_LEFT);
?>
  <article class="cardx p-4 my-3" id="comprovante" aria-labelledby="hComp">
    <div class="text-center mb-3">
      <div class="d-inline-grid rounded-circle bg-success-subtle text-success mb-2" style="width:56px;height:56px;place-items:center"><i class="bi bi-check-lg fs-2" aria-hidden="true"></i></div>
      <h1 class="fs-4 fw-bold mb-0" id="hComp">Comprovante de pagamento</h1>
      <div class="fw-bold" style="color:var(--pri)">Pedido nº <?= $pedido ?></div>
      <div class="text-secondary small"><?= e($loja) ?></div>
    </div>
    <div class="text-center mb-3"><div class="text-secondary small">Valor recebido</div><div class="fs-1 fw-bold" style="color:var(--pri)"><?= brl($g['valor']) ?></div><span class="badge text-bg-success">Pagamento confirmado</span></div>
    <dl class="row small mb-3">
      <dt class="col-5">Pedido</dt><dd class="col-7 mb-1"><b>nº <?= $pedido ?></b></dd>
      <dt class="col-5">Nº do comprovante</dt><dd class="col-7 mb-1"><?= e($numero) ?> <span class="text-secondary">(número deste pagamento)</span></dd>
      <dt class="col-5">Cliente</dt><dd class="col-7 mb-1"><?= e($g['cliente_nome']) ?></dd>
      <dt class="col-5">Forma</dt><dd class="col-7 mb-1"><?= e($forma) ?></dd>
      <dt class="col-5">Data</dt><dd class="col-7 mb-1"><?= e($quando) ?></dd>
      <?php if ((float)($g['acrescimo'] ?? 0) > 0): ?><dt class="col-5">Acréscimo do cartão</dt><dd class="col-7 mb-1"><?= brl($g['acrescimo']) ?> <span class="text-secondary">(total cobrado no cartão: <?= brl((float)$g['valor'] + (float)$g['acrescimo']) ?>)</span></dd><?php endif; ?>
      <?php if ($g['mp_pagamento']): ?><dt class="col-5">Código da transação</dt><dd class="col-7 mb-1 text-break"><?= e($g['mp_pagamento']) ?></dd><?php endif; ?>
      <?php if ($g['mp_order']): ?><dt class="col-5">Código da order (Mercado Pago)</dt><dd class="col-7 mb-1 text-break"><?= e($g['mp_order']) ?></dd><?php endif; ?>
    </dl>
    <h2 class="fs-6 fw-bold">Itens do pedido</h2>
    <ul class="list-unstyled small mb-3">
      <?php foreach ($itens as $i): ?><li class="d-flex justify-content-between gap-2 py-1 border-bottom"><span><?= (int)$i['quantidade'] ?>× <?= e($i['descricao']) ?></span><span class="text-nowrap"><?= $i['valor_unit'] > 0 ? brl($i['quantidade'] * $i['valor_unit']) : 'a combinar' ?></span></li><?php endforeach; ?>
      <?php if (!$itens): ?><li class="text-secondary">Pedido personalizado nº <?= $pedido ?></li><?php endif; ?>
    </ul>
    <dl class="row small mb-3">
      <?php if ($g['desconto'] > 0): ?><dt class="col-7">Desconto</dt><dd class="col-5 text-end mb-1 text-success">-<?= brl($g['desconto']) ?></dd><?php endif; ?>
      <dt class="col-7">Total do pedido</dt><dd class="col-5 text-end mb-1"><?= brl($g['total']) ?></dd>
      <dt class="col-7">Pago até este comprovante</dt><dd class="col-5 text-end mb-1"><?= brl($pagoAte) ?></dd>
      <dt class="col-7">Falta pagar</dt><dd class="col-5 text-end mb-0"><b><?= $saldoApos > 0.009 ? brl($saldoApos) : 'nada, pedido quitado' ?></b></dd>
    </dl>
    <?php if ($pagoTotal > $pagoAte + 0.009): ?><p class="small text-secondary">Este pedido recebeu outros pagamentos depois deste. Cada pagamento tem o seu comprovante.</p><?php endif; ?>
    <p class="text-secondary mb-0" style="font-size:.75rem">Comprovante gerado automaticamente por <?= e($loja) ?> em <?= date('d/m/Y \à\s H:i') ?>. Ele confirma o recebimento deste pagamento no pedido e não substitui nota fiscal.</p>
  </article>
  <div class="d-flex flex-wrap gap-2 justify-content-center no-print mb-4">
    <button type="button" class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer" aria-hidden="true"></i> Imprimir / salvar em PDF</button>
    <button type="button" class="btn btn-outline-primary" id="btnCompart" hidden><i class="bi bi-share" aria-hidden="true"></i> Compartilhar</button>
    <button type="button" class="btn btn-outline-secondary" id="btnLink"><i class="bi bi-link-45deg" aria-hidden="true"></i> Copiar link</button>
  </div>
  <div class="text-center small text-secondary no-print" id="avisoLink" role="status"></div>
  <script>
  (() => {
    const url = location.href, aviso = document.getElementById('avisoLink');
    const cp = document.getElementById('btnCompart');
    if (navigator.share) { cp.hidden = false; cp.onclick = () => navigator.share({title: 'Comprovante de pagamento do pedido nº <?= $pedido ?>', url}).catch(() => {}); }
    document.getElementById('btnLink').onclick = async () => {
      try { await navigator.clipboard.writeText(url); aviso.textContent = 'Link copiado! Quem receber o link consegue ver este comprovante.'; }
      catch (e) { aviso.textContent = 'Copie o endereço da barra do navegador.'; }
    };
  })();
  </script>
<?php endif; ?>
  <p class="text-center mt-3 no-print"><a href="acompanhar.php"><i class="bi bi-search" aria-hidden="true"></i> Acompanhar pedido</a></p>
</main>
</body>
</html>
