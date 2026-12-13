<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';

$p = in_array($_GET['p'] ?? '', ['mes', 'passado', '30', 'tudo'], true) ? $_GET['p'] : 'mes';
[$ini, $fim] = [
    'mes' => [date('Y-m-01'), date('Y-m-t')],
    'passado' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    '30' => [date('Y-m-d', strtotime('-30 days')), date('Y-m-d')],
    'tudo' => ['1970-01-01', '2999-12-31'],
][$p];

// Entradas: vendas diretas + pagamentos de pedidos. Saídas: despesas.
// (A venda gerada por um pedido não entra de novo: o dinheiro já veio pelos pagamentos do pedido.)
// Pagamentos devolvidos (pedido cancelado) não entram. Pedidos cancelados/excluídos sem entrega aparecem como "Controle": listados, mas nunca somados.
$base = "SELECT v.data_venda AS dia, 'E' AS tipo, CONCAT('Venda #', v.id, IF(c.nome IS NULL, '', CONCAT(' – ', c.nome))) AS descr, v.forma_pagamento AS forma, v.total AS valor, v.id AS ordem, NULL AS pago, NULL AS devolvido, NULL AS quem, NULL AS obs
      FROM vendas v LEFT JOIN clientes c ON c.id = v.cliente_id LEFT JOIN pedidos po ON po.venda_id = v.id WHERE po.id IS NULL
    UNION ALL
    SELECT g.data_pagamento, 'E', CONCAT('Pedido #', g.pedido_id, ' – ', p.cliente_nome), g.forma, g.valor, g.id, NULL, NULL, NULL, NULL
      FROM pedido_pagamentos g JOIN pedidos p ON p.id = g.pedido_id WHERE g.estornado = 0
    UNION ALL
    SELECT d.data_despesa, 'S', CONCAT(d.categoria, ': ', d.descricao), d.forma, d.valor, d.id, NULL, NULL, NULL, NULL FROM despesas d";
$ctrl = "
    UNION ALL
    SELECT b.data, 'C', CONCAT(b.motivo, ': pedido', IF(b.pedido_id IS NULL, '', CONCAT(' #', b.pedido_id)), ' – ', b.cliente_nome, IF(b.descricao IS NULL OR b.descricao = '', '', CONCAT(' (', b.descricao, ')'))), '', b.valor, b.id, b.pago, b.devolvido, b.quem, b.obs FROM pedido_baixas b";
try {
    $s = $pdo->prepare("SELECT * FROM ($base $ctrl) m WHERE m.dia BETWEEN ? AND ? ORDER BY m.dia, m.tipo, m.ordem");
    $s->execute([$ini, $fim]);
} catch (Throwable) {   // banco ainda sem as colunas novas (a atualização roda sozinha no próximo acesso): lista como antes
    $s = $pdo->prepare("SELECT * FROM (SELECT * FROM (" . str_replace(["WHERE g.estornado = 0", ", NULL AS pago, NULL AS devolvido, NULL AS quem, NULL AS obs", ", NULL, NULL, NULL, NULL"], ["", "", ""], $base) . ") x) m WHERE m.dia BETWEEN ? AND ? ORDER BY m.dia, m.tipo, m.ordem");
    $s->execute([$ini, $fim]);
}
$mov = $s->fetchAll();
$ent = 0; $sai = 0; $saldo = 0; $nCtrl = 0; $vCtrl = 0.0;
foreach ($mov as &$x) {
    if ($x['tipo'] === 'C') { $nCtrl++; $vCtrl += (float)$x['valor']; $x['saldo'] = null; continue; }   // controle: não entra em nenhuma soma
    if ($x['tipo'] === 'E') { $ent += $x['valor']; $saldo += $x['valor']; } else { $sai += $x['valor']; $saldo -= $x['valor']; }
    $x['saldo'] = $saldo;
}
unset($x);
$mov = array_reverse($mov);

page_start('Fluxo de caixa', 'fluxo');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Fluxo de caixa</h1>
  <form><select class="form-select" name="p" aria-label="Período" onchange="this.form.submit()">
    <?php foreach (['mes' => 'Este mês', 'passado' => 'Mês passado', '30' => 'Últimos 30 dias', 'tudo' => 'Tudo'] as $k => $l): ?><option value="<?= $k ?>"<?= $k === $p ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
  </select></form>
</div>
<div class="row g-3 mb-3">
  <?php foreach ([['Entradas', brl($ent)], ['Saídas', brl($sai)], ['Saldo do período', ($saldo < 0 ? '− ' : '') . brl(abs($saldo))]] as [$l, $v]): ?>
    <div class="col-12 col-md-4"><div class="cardx stat"><small><?= $l ?></small><b><?= $v ?></b></div></div>
  <?php endforeach; ?>
</div>
<p class="text-secondary small">Entradas = vendas diretas e pagamentos recebidos de pedidos. Valores a receber de pedidos só entram quando forem pagos.</p>
<?php if ($nCtrl): ?><p class="small mb-3"><span class="badge text-bg-secondary">Controle</span> <?= $nCtrl ?> pedido(s) cancelado(s) ou excluído(s) sem entrega neste período, somando <?= brl($vCtrl) ?> em pedidos. Eles aparecem na lista só para você ter controle e <b>não entram</b> em Entradas, Saídas nem no Saldo.</p><?php endif; ?>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Data</th><th>Tipo</th><th>Descrição</th><th>Pagamento</th><th>Valor</th><th>Saldo acumulado</th></tr></thead>
  <tbody>
  <?php foreach (array_slice($mov, 0, 500) as $x): $e = $x['tipo'] === 'E'; $ct = $x['tipo'] === 'C'; ?>
    <?php if ($ct): ?>
    <tr class="text-secondary" style="background:var(--bg2)"><td data-label="Data"><?= dt($x['dia']) ?></td>
      <td data-label="Tipo"><span class="badge text-bg-secondary" title="Só controle: não entra nas somas">Controle</span></td>
      <td data-label="Descrição"><?= e($x['descr']) ?><?php if ((float)$x['pago'] > 0): ?><div class="small">Pago <?= brl($x['pago']) ?> · <?= $x['devolvido'] ? 'devolvido à cliente (fora do caixa)' : 'valor mantido (continua como entrada)' ?></div><?php endif; ?><?php if ((string)$x['obs'] !== ''): ?><div class="small">Motivo: <?= e($x['obs']) ?></div><?php endif; ?></td>
      <td data-label="Pagamento">—</td>
      <td data-label="Valor"><s><?= brl($x['valor']) ?></s> <small>(não soma)</small></td>
      <td data-label="Saldo">—</td></tr>
    <?php else: ?>
    <tr><td data-label="Data"><?= dt($x['dia']) ?></td>
      <td data-label="Tipo"><span class="badge <?= $e ? 'text-bg-success' : 'text-bg-danger' ?>"><?= $e ? 'Entrada' : 'Saída' ?></span></td>
      <td data-label="Descrição"><?= e($x['descr']) ?></td><td data-label="Pagamento"><?= e($x['forma']) ?></td>
      <td data-label="Valor"><b><?= $e ? '+ ' : '− ' ?><?= brl($x['valor']) ?></b></td>
      <td data-label="Saldo"><?= ($x['saldo'] < 0 ? '− ' : '') . brl(abs($x['saldo'])) ?></td></tr>
    <?php endif; ?>
  <?php endforeach; if (!$mov) echo '<tr><td colspan="6" class="text-secondary p-3">Nenhuma movimentação no período.</td></tr>'; ?>
  </tbody></table></div>
<?php if (count($mov) > 500) echo '<p class="text-secondary small mt-2">Mostrando as 500 movimentações mais recentes.</p>'; ?>
<?php page_end();
