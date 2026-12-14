<?php
// PEDIDOS CANCELADOS: ficam fora do quadro de Pedidos. Daqui a Rainha consulta, reabre ou exclui.
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';

$lista = $pdo->query("SELECT p.*, COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago
    FROM pedidos p WHERE p.status = 'Cancelado' ORDER BY p.cancelado_em IS NULL, p.cancelado_em DESC, p.id DESC")->fetchAll();
$devolvidos = [];
try { foreach ($pdo->query('SELECT pedido_id, SUM(valor) t FROM pedido_pagamentos WHERE estornado = 1 GROUP BY pedido_id') as $dv) $devolvidos[$dv['pedido_id']] = (float)$dv['t']; } catch (Throwable) {}
$itens = [];
foreach ($pdo->query("SELECT i.pedido_id, i.descricao, i.quantidade FROM pedido_itens i JOIN pedidos p ON p.id = i.pedido_id WHERE p.status = 'Cancelado' ORDER BY i.id") as $i)
    $itens[$i['pedido_id']][] = (int)$i['quantidade'] . '× ' . $i['descricao'];
$totalValor = array_sum(array_column($lista, 'valor'));
$porCliente = count(array_filter($lista, fn($c) => $c['cancelado_por'] === 'Cliente'));

page_start('Pedidos cancelados', 'cancelados');
?>
<div class="adm-cab">
  <div><h1 class="mb-0">Pedidos cancelados</h1><p>Ficam guardados aqui, fora do quadro. No <a href="fluxo.php">Fluxo de caixa</a> eles aparecem só como controle: o valor não entra nas somas.</p></div>
  <div class="acoes"><a class="btn btn-outline-primary" href="pedidos.php"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Voltar para Pedidos</a></div>
</div>
<div class="totais-linha">
  <div class="total-chip">Cancelados<b><?= count($lista) ?></b></div>
  <div class="total-chip">Valor dos pedidos<b><?= brl($totalValor) ?></b></div>
  <div class="total-chip">Pela cliente / por você<b><?= $porCliente ?> / <?= count($lista) - $porCliente ?></b></div>
</div>
<?php if ($lista): ?>
<div class="ped-filtros"><div class="ped-busca"><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" type="search" id="cBusca" placeholder="Buscar por cliente, número ou motivo…" aria-label="Buscar pedidos cancelados"></div></div>
<div class="canc-grade" id="cLista">
<?php foreach ($lista as $c): $dvl = $devolvidos[$c['id']] ?? 0; $its = $itens[$c['id']] ?? []; $resumo = $its ? implode(' + ', $its) : trim((string)$c['descricao']); ?>
  <article class="pedido-adm" id="ped-<?= (int)$c['id'] ?>" data-busca="<?= e(mb_strtolower('#' . $c['id'] . ' ' . $c['cliente_nome'] . ' ' . $resumo . ' ' . $c['cancel_motivo'])) ?>">
    <h3>Pedido nº <?= (int)$c['id'] ?> · <?= e($c['cliente_nome']) ?></h3>
    <div class="pedido-selos"><span class="selo selo-cancel"><i class="bi bi-x-circle" aria-hidden="true"></i> Cancelado <?= $c['cancelado_por'] === 'Cliente' ? 'pela cliente' : 'por você' ?></span><?php if (($c['origem'] ?? '') === 'Site'): ?><span class="selo selo-site"><i class="bi bi-shop" aria-hidden="true"></i> Site</span><?php endif; ?></div>
    <?php if ($resumo !== ''): ?><p class="pedido-itens"><?= e(mb_substr($resumo, 0, 180)) ?></p><?php endif; ?>
    <p class="pedido-prazo"><i class="bi bi-calendar-x" aria-hidden="true"></i> Cancelado em <b><?= $c['cancelado_em'] ? e(date('d/m/Y H:i', strtotime((string)$c['cancelado_em']))) : '—' ?></b></p>
    <?php if ((string)$c['cancel_motivo'] !== ''): ?><p class="pedido-desc">Motivo: <?= e($c['cancel_motivo']) ?></p><?php endif; ?>
    <div class="pedido-valores">
      <span><small>Total</small><b><?= brl($c['valor']) ?></b></span>
      <span><small>Pago</small><b><?= brl($c['pago']) ?></b></span>
      <span><small>Dinheiro</small><b class="<?= $c['pago'] > 0 ? ($dvl > 0 ? 'ok' : 'falta') : '' ?>"><?= $c['pago'] > 0 ? ($dvl > 0 ? 'devolvido' : 'mantido') : '—' ?></b></span>
    </div>
    <div class="acoes-avancar">
      <form method="post" action="pedidos.php" onsubmit="return confirm('Reabrir o pedido nº <?= (int)$c['id'] ?> como Novo? Os pagamentos dele voltam a contar no caixa.')"><?= csrf_field() ?><input type="hidden" name="acao" value="reabrir"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="voltar" value="cancelados.php"><button class="btn btn-outline-primary"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Reabrir pedido</button></form>
      <form method="post" action="pedidos.php" onsubmit="return confirm('Excluir de vez o pedido nº <?= (int)$c['id'] ?>? Ele continua no Fluxo de caixa só como controle. Não dá para desfazer.')"><?= csrf_field() ?><input type="hidden" name="acao" value="excluir"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="voltar" value="cancelados.php"><button class="btn btn-outline-danger"><i class="bi bi-trash" aria-hidden="true"></i> Excluir</button></form>
    </div>
  </article>
<?php endforeach; ?>
</div>
<p class="lj-vazio-txt text-secondary mt-3" id="cVazio" hidden>Nenhum pedido cancelado com essa busca.</p>
<script>
(() => {
  const inp = document.getElementById('cBusca'), cards = [...document.querySelectorAll('#cLista .pedido-adm')];
  const norm = t => String(t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  inp.addEventListener('input', () => { const t = norm(inp.value.trim()); let n = 0; cards.forEach(c => { c.hidden = !!t && !norm(c.dataset.busca).includes(t); if (!c.hidden) n++; }); document.getElementById('cVazio').hidden = n > 0; });
  const alvo = location.hash && document.getElementById(location.hash.slice(1));
  if (alvo) { alvo.scrollIntoView({block: 'center'}); alvo.style.boxShadow = '0 0 0 3px var(--pri)'; setTimeout(() => { alvo.style.boxShadow = ''; }, 2600); }
})();
</script>
<?php else: ?>
<div class="cardx text-center py-5"><i class="bi bi-emoji-smile fs-1" style="color:var(--pri)" aria-hidden="true"></i><h2 class="fs-5 mt-2">Nenhum pedido cancelado</h2><p class="text-secondary mb-0">Quando um pedido for cancelado (por você ou pela cliente), ele aparece aqui.</p></div>
<?php endif; ?>
<?php page_end();
