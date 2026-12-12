<?php
// ACOMPANHAR PEDIDO (sem login): o cliente informa o número do pedido + o telefone usado no pedido.
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';

$loja = 'Rainha dos Personalizados';
$numero = (int)($_POST['numero'] ?? $_GET['n'] ?? 0);
$tel = post('telefone');
$erro = ''; $o = null; $itens = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $loja = config_wa($pdo)['loja'];
        if (loja_limite_estourou($pdo, 'acompanhar', 10, 15)) {
            $erro = 'Muitas tentativas seguidas. Aguarde 15 minutos e tente de novo, ou fale conosco pelo WhatsApp.';
        } elseif ($numero < 1 || strlen(so_digitos($tel)) < 8) {
            $erro = 'Informe o número do pedido e o telefone que você usou ao fazer o pedido.';
        } else {
            $s = $pdo->prepare("SELECT p.id, p.cliente_nome, p.status, p.valor, p.data_entrega, p.criado_em, p.telefone_contato, c.telefone AS tel_cliente,
                COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago
                FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.id = ?");
            $s->execute([$numero]);
            $r = $s->fetch();
            if ($r && (tel_confere($tel, (string)$r['telefone_contato']) || tel_confere($tel, (string)$r['tel_cliente']))) {
                $o = $r;
                $q = $pdo->prepare('SELECT descricao, quantidade, valor_unit FROM pedido_itens WHERE pedido_id=? ORDER BY id');
                $q->execute([$numero]);
                $itens = $q->fetchAll();
            } else {
                loja_limite_marcar($pdo, 'acompanhar');   // só tentativas erradas contam
                $erro = 'Não encontramos um pedido com esse número e telefone. Confira os dados e tente de novo.';
            }
        }
    } catch (Throwable) { $erro = 'O acompanhamento está indisponível no momento. Tente novamente mais tarde.'; }
} else {
    try { $loja = config_wa($pdo)['loja']; } catch (Throwable) {}
}
try { $zapLoja = loja_whatsapp($pdo); } catch (Throwable) { $zapLoja = ''; }

loja_pagina_inicio('Acompanhar pedido · ' . $loja, '<meta name="robots" content="noindex">');
loja_cabecalho('acompanhar');
?>
<main class="container lj-main" style="max-width:640px">
  <h1 class="fs-3 fw-bold mb-1">Acompanhar pedido</h1>
  <p class="text-secondary">Digite o número do seu pedido e o telefone que você informou ao fazer o pedido.</p>

  <form method="post" class="cardx mb-3" id="formAcomp" autocomplete="on">
    <?= csrf_field() ?>
    <div class="row g-3">
      <div class="col-12 col-sm-5"><label class="form-label" for="aNum">Número do pedido</label><input class="form-control form-control-lg" id="aNum" name="numero" type="number" inputmode="numeric" min="1" value="<?= $numero > 0 ? (int)$numero : '' ?>" required></div>
      <div class="col-12 col-sm-7"><label class="form-label" for="aTel">Telefone (com DDD)</label><input class="form-control form-control-lg" id="aTel" name="telefone" type="tel" inputmode="tel" autocomplete="tel" placeholder="(98) 91234-5678" value="<?= e($tel) ?>" required></div>
    </div>
    <button class="btn btn-primary btn-lg w-100 mt-3"><i class="bi bi-search" aria-hidden="true"></i> Ver meu pedido</button>
    <div id="meus" class="mt-3" hidden><div class="form-text mb-1">Pedidos feitos neste aparelho:</div><div class="d-flex flex-wrap gap-2" id="meusLista"></div></div>
  </form>

  <?php if ($erro): ?><div class="alert alert-danger" role="alert"><?= e($erro) ?></div><?php endif; ?>

  <?php if ($o):
      $passo = LOJA_STATUS_PASSO[$o['status']] ?? 0;
      $rotulos = LOJA_PASSOS;
      if ($o['status'] === 'Aguardando retirada') $rotulos[3] = 'Aguardando retirada';
      elseif ($o['status'] === 'Saiu para entrega') $rotulos[3] = 'Saiu para entrega';
      $saldo = round((float)$o['valor'] - (float)$o['pago'], 2);
  ?>
  <section class="cardx" aria-labelledby="hPed">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
      <div><h2 class="fs-5 fw-bold mb-0" id="hPed">Pedido nº <?= (int)$o['id'] ?></h2><div class="small text-secondary">Feito em <?= dt(substr((string)$o['criado_em'], 0, 10)) ?> · <?= e(explode(' ', trim($o['cliente_nome']))[0]) ?></div></div>
      <span class="badge text-bg-<?= $o['status'] === 'Entregue' ? 'success' : 'primary' ?> fs-6"><?= e($o['status'] === 'Novo' ? 'Recebido' : $o['status']) ?></span>
    </div>
    <p class="mb-3" role="status"><?= e(LOJA_STATUS_TEXTO[$o['status']] ?? '') ?></p>
    <ol class="lj-trilha mb-4" aria-label="Etapas do pedido">
      <?php foreach ($rotulos as $n => $r): $cl = $n < $passo ? 'ok' : ($n === $passo ? 'ok atual' : ''); ?>
        <li class="<?= $cl ?>"<?= $n === $passo ? ' aria-current="step"' : '' ?>><span class="pt-n" aria-hidden="true"><?= $n < $passo || ($n === $passo && $o['status'] === 'Entregue') ? '<i class="bi bi-check-lg"></i>' : $n + 1 ?></span><div><b><?= e($r) ?></b><?= $n < $passo ? '<span class="visually-hidden"> (concluído)</span>' : '' ?></div></li>
      <?php endforeach; ?>
    </ol>
    <h3 class="fs-6 fw-bold">Itens</h3>
    <ul class="list-unstyled mb-3">
      <?php foreach ($itens as $i): ?><li class="d-flex justify-content-between gap-2 py-1 border-bottom"><span><?= (int)$i['quantidade'] ?>× <?= e($i['descricao']) ?></span><span class="text-nowrap"><?= $i['valor_unit'] > 0 ? brl($i['quantidade'] * $i['valor_unit']) : 'a combinar' ?></span></li><?php endforeach; ?>
    </ul>
    <dl class="row mb-0 small">
      <dt class="col-6 col-sm-4">Total</dt><dd class="col-6 col-sm-8 mb-1"><?= $o['valor'] > 0 ? '<b>' . brl($o['valor']) . '</b>' : 'a combinar' ?></dd>
      <?php if ($o['valor'] > 0 && $o['pago'] > 0): ?><dt class="col-6 col-sm-4">Já pago</dt><dd class="col-6 col-sm-8 mb-1"><?= brl($o['pago']) ?></dd>
        <dt class="col-6 col-sm-4">Falta pagar</dt><dd class="col-6 col-sm-8 mb-1"><?= $saldo > 0 ? '<b>' . brl($saldo) . '</b>' : 'nada, está tudo pago' ?></dd><?php endif; ?>
      <dt class="col-6 col-sm-4">Previsão</dt><dd class="col-6 col-sm-8 mb-0"><?= $o['data_entrega'] ? dt($o['data_entrega']) : 'a combinar' ?></dd>
    </dl>
    <?php if ($zapLoja !== ''): ?><a class="btn btn-success w-100 mt-3" href="<?= e(wa_link($zapLoja, 'Olá! Gostaria de falar sobre o meu pedido nº ' . (int)$o['id'] . '.')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Falar sobre este pedido</a><?php endif; ?>
  </section>
  <?php endif; ?>
  <p class="text-center mt-4"><a href="loja.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar para a loja</a></p>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Pedidos feitos neste aparelho: toque para preencher (o telefone só fica guardado neste navegador)
(() => {
  try {
    const l = JSON.parse(localStorage.getItem('rainha_pedidos') || '[]'); if (!l.length) return;
    const box = document.getElementById('meusLista'); document.getElementById('meus').hidden = false;
    l.forEach(p => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-outline-primary btn-sm'; b.textContent = 'Pedido nº ' + p.n;
      b.onclick = () => { document.getElementById('aNum').value = p.n; document.getElementById('aTel').value = p.t; document.getElementById('formAcomp').submit(); }; box.appendChild(b); });
  } catch (e) {}
})();
</script>
</body>
</html>
