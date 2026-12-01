<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';

$per = in_array($_GET['p'] ?? '', ['mes', '3', '6', '12'], true) ? $_GET['p'] : 'mes';
$aba = in_array($_GET['aba'] ?? '', ['resumo', 'produtos', 'semgiro', 'clientes'], true) ? $_GET['aba'] : 'resumo';
$ord = ($_GET['o'] ?? '') === 'q' ? 'q' : 't';
$ini = ['mes' => date('Y-m-01'), '3' => date('Y-m-d', strtotime('-3 months')), '6' => date('Y-m-d', strtotime('-6 months')), '12' => date('Y-m-d', strtotime('-1 year'))][$per];
$periodos = ['mes' => 'Mês', '3' => '3 meses', '6' => '6 meses', '12' => '1 ano'];
$abas = ['resumo' => ['graph-up', 'Resumo'], 'produtos' => ['trophy', 'Mais vendidos'], 'semgiro' => ['hourglass-split', 'Sem giro'], 'clientes' => ['people', 'Clientes']];
$url = fn(array $m) => 'relatorios.php?' . http_build_query(array_merge(['aba' => $aba, 'p' => $per, 'o' => $ord], $m));
$run = function (string $sql) use ($pdo, $ini) { $s = $pdo->prepare($sql); $s->execute([$ini]); return $s->fetchAll(); };

page_start('Relatórios', 'relatorios');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Relatórios</h1>
  <div class="d-flex flex-wrap gap-2 d-print-none">
    <div class="btn-group" role="group" aria-label="Período">
      <?php foreach ($periodos as $k => $l): ?><a class="btn btn-outline-primary<?= $k === $per ? ' active' : '' ?>" href="<?= e($url(['p' => $k])) ?>"<?= $k === $per ? ' aria-current="true"' : '' ?>><?= $l ?></a><?php endforeach; ?>
    </div>
    <button class="btn btn-outline-secondary" onclick="print()"><i class="bi bi-printer" aria-hidden="true"></i> Imprimir</button>
  </div>
</div>
<nav class="nav nav-pills flex-nowrap overflow-auto mb-2 d-print-none" aria-label="Relatórios">
  <?php foreach ($abas as $k => [$ico, $l]): ?><a class="nav-link<?= $k === $aba ? ' active' : '' ?>" href="<?= e($url(['aba' => $k])) ?>"<?= $k === $aba ? ' aria-current="page"' : '' ?>><i class="bi bi-<?= $ico ?>" aria-hidden="true"></i><?= $l ?></a><?php endforeach; ?>
</nav>
<p class="text-secondary small">Período: <?= dt($ini) ?> até hoje</p>

<?php if ($aba === 'resumo'):
    $t = $run('SELECT COUNT(*) n, COALESCE(SUM(total),0) fat, COALESCE(SUM(total-custo_total),0) luc FROM vendas WHERE data_venda >= ?')[0];
    $desp = (float)$run('SELECT COALESCE(SUM(valor),0) v FROM despesas WHERE data_despesa >= ?')[0]['v'];
    $porMes = $per !== 'mes';
    $dias = array_reverse($run('SELECT ' . ($porMes ? "DATE_FORMAT(data_venda, '%Y-%m')" : 'data_venda') . ' d, SUM(total) v FROM vendas WHERE data_venda >= ? GROUP BY d ORDER BY d DESC LIMIT 14'));
    $pag = $run('SELECT forma_pagamento n, SUM(total) v FROM vendas WHERE data_venda >= ? GROUP BY forma_pagamento ORDER BY v DESC');
    $max = max(1, ...array_map(fn($x) => (float)$x['v'], $dias ?: [['v' => 1]])); ?>
<div class="row g-3 mb-3">
  <?php foreach ([['Faturamento', brl($t['fat'])], ['Lucro das vendas', brl($t['luc'])], ['Despesas', brl($desp)], ['Resultado', ($t['luc'] - $desp < 0 ? '− ' : '') . brl(abs($t['luc'] - $desp))], ['Vendas', $t['n']], ['Ticket médio', brl($t['n'] ? $t['fat'] / $t['n'] : 0)]] as [$l, $v]): ?>
    <div class="col-6 col-md-4 col-xl-2"><div class="cardx stat"><small><?= $l ?></small><b><?= $v ?></b></div></div>
  <?php endforeach; ?>
</div>
<div class="row g-3">
  <div class="col-lg-6"><div class="cardx h-100"><h2 class="fs-6 fw-bold">Vendas por <?= $porMes ? 'mês' : 'dia' ?></h2>
    <?php foreach ($dias as $x): ?><div class="bar"><span><?= $porMes ? date('m/Y', strtotime($x['d'] . '-01')) : date('d/m', strtotime($x['d'])) ?></span><i style="width:<?= $x['v'] / $max * 100 ?>%"></i><b><?= brl($x['v']) ?></b></div><?php endforeach;
    if (!$dias) echo '<p class="text-secondary mb-0">Sem vendas no período.</p>'; ?></div></div>
  <div class="col-lg-6"><div class="cardx h-100"><h2 class="fs-6 fw-bold">Formas de pagamento</h2>
    <?php foreach ($pag as $x): ?><div class="li"><span><?= e($x['n']) ?></span><b><?= brl($x['v']) ?></b></div><?php endforeach;
    if (!$pag) echo '<p class="text-secondary mb-0">Sem vendas no período.</p>'; ?></div></div>
</div>

<?php elseif ($aba === 'produtos'):
    $rank = $run('SELECT i.produto_nome n, SUM(i.quantidade) q, SUM(i.quantidade * i.valor_unit) t, SUM(i.quantidade * (i.valor_unit - i.custo_unit)) lucro
        FROM venda_itens i JOIN vendas v ON v.id = i.venda_id WHERE v.data_venda >= ? GROUP BY i.produto_nome
        ORDER BY ' . ($ord === 'q' ? 'q DESC, t DESC' : 't DESC, q DESC') . ' LIMIT 50');
    $soma = max(0.01, array_sum(array_column($rank, 't'))); ?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h2 class="fs-5 mb-0">Produtos que mais vendem</h2>
  <div class="btn-group btn-group-sm d-print-none" role="group" aria-label="Ordenar por">
    <a class="btn btn-outline-primary<?= $ord === 't' ? ' active' : '' ?>" href="<?= e($url(['o' => 't'])) ?>">Por valor</a>
    <a class="btn btn-outline-primary<?= $ord === 'q' ? ' active' : '' ?>" href="<?= e($url(['o' => 'q'])) ?>">Por quantidade</a>
  </div>
</div>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>#</th><th>Produto</th><th>Qtd vendida</th><th>Faturamento</th><th>Lucro</th><th>Participação</th></tr></thead>
  <tbody>
  <?php foreach ($rank as $i => $x): $pc = $x['t'] / $soma * 100; ?>
    <tr><td data-label="Posição"><b><?= $i + 1 ?>º</b></td><td data-label="Produto"><b><?= e($x['n']) ?></b></td><td data-label="Qtd vendida"><?= (int)$x['q'] ?></td>
      <td data-label="Faturamento"><?= brl($x['t']) ?></td><td data-label="Lucro"><?= brl($x['lucro']) ?></td>
      <td data-label="Participação"><span><?= round($pc) ?>%</span><div class="progress mt-1 d-none d-md-flex" style="height:6px;min-width:90px" role="img" aria-label="<?= round($pc) ?>% do faturamento"><div class="progress-bar" style="width:<?= $pc ?>%;background:var(--pri)"></div></div></td></tr>
  <?php endforeach; if (!$rank) echo '<tr><td colspan="6" class="text-secondary p-3">Sem vendas no período.</td></tr>'; ?>
  </tbody></table></div>

<?php elseif ($aba === 'semgiro'):
    $parados = $run('SELECT p.nome, p.estoque, p.valor_custo, p.valor_venda,
        (SELECT MAX(v.data_venda) FROM venda_itens i JOIN vendas v ON v.id = i.venda_id WHERE i.produto_id = p.id) ultima
        FROM produtos p WHERE p.estoque > 0
        AND NOT EXISTS (SELECT 1 FROM venda_itens i JOIN vendas v ON v.id = i.venda_id WHERE i.produto_id = p.id AND v.data_venda >= ?)
        ORDER BY p.estoque * p.valor_custo DESC');
    $parado = array_sum(array_map(fn($x) => $x['estoque'] * $x['valor_custo'], $parados)); ?>
<div class="row g-3 mb-3">
  <div class="col-6 col-md-4"><div class="cardx stat"><small>Produtos sem giro</small><b><?= count($parados) ?></b></div></div>
  <div class="col-6 col-md-4"><div class="cardx stat"><small>Dinheiro parado no estoque (custo)</small><b><?= brl($parado) ?></b></div></div>
</div>
<p class="text-secondary small">Produtos com estoque que não tiveram nenhuma venda no período. Considere promoção, kit ou parar de comprar.</p>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Produto</th><th>Estoque</th><th>Custo parado</th><th>Preço de venda</th><th>Última venda</th></tr></thead>
  <tbody>
  <?php foreach ($parados as $x): $dias = $x['ultima'] ? (new DateTime('today'))->diff(new DateTime($x['ultima']))->days : null; ?>
    <tr><td data-label="Produto"><b><?= e($x['nome']) ?></b></td><td data-label="Estoque"><?= (int)$x['estoque'] ?></td>
      <td data-label="Custo parado"><?= brl($x['estoque'] * $x['valor_custo']) ?></td><td data-label="Preço de venda"><?= brl($x['valor_venda']) ?></td>
      <td data-label="Última venda"><?= $x['ultima'] ? dt($x['ultima']) . " <small class=\"text-secondary\">(há $dias dias)</small>" : '<span class="badge text-bg-secondary">Nunca vendeu</span>' ?></td></tr>
  <?php endforeach; if (!$parados) echo '<tr><td colspan="5" class="text-secondary p-3">Todos os produtos com estoque tiveram venda no período.</td></tr>'; ?>
  </tbody></table></div>

<?php else:
    $clis = $run('SELECT c.id, c.nome, COUNT(*) n, SUM(v.total) t, MAX(v.data_venda) ultima
        FROM vendas v JOIN clientes c ON c.id = v.cliente_id WHERE v.data_venda >= ? GROUP BY c.id, c.nome ORDER BY t DESC, n DESC LIMIT 50');
    $sem = $run('SELECT COUNT(*) n, COALESCE(SUM(total),0) t FROM vendas WHERE data_venda >= ? AND cliente_id IS NULL')[0];
    $somaC = max(0.01, array_sum(array_column($clis, 't'))); ?>
<h2 class="fs-5 mb-3">Clientes que mais compram</h2>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>#</th><th>Cliente</th><th>Compras</th><th>Total gasto</th><th>Ticket médio</th><th>Última compra</th></tr></thead>
  <tbody>
  <?php foreach ($clis as $i => $x): ?>
    <tr><td data-label="Posição"><b><?= $i + 1 ?>º</b></td><td data-label="Cliente"><b><?= e($x['nome']) ?></b></td><td data-label="Compras"><?= (int)$x['n'] ?></td>
      <td data-label="Total gasto"><b><?= brl($x['t']) ?></b> <small class="text-secondary">(<?= round($x['t'] / $somaC * 100) ?>%)</small></td>
      <td data-label="Ticket médio"><?= brl($x['t'] / $x['n']) ?></td><td data-label="Última compra"><?= dt($x['ultima']) ?></td></tr>
  <?php endforeach; if (!$clis) echo '<tr><td colspan="6" class="text-secondary p-3">Nenhuma venda para clientes cadastrados no período.</td></tr>'; ?>
  </tbody></table></div>
<?php if ($sem['n'] > 0): ?><p class="text-secondary small mt-2">Não entram no ranking: <?= (int)$sem['n'] ?> venda(s) sem cliente cadastrado, somando <?= brl($sem['t']) ?>. Escolha o cliente ao registrar a venda para ele aparecer aqui.</p><?php endif; ?>
<?php endif; ?>
<?php page_end();
