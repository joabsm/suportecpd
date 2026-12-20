<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/whats.php';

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
$base = "SELECT v.data_venda AS dia, 'E' AS tipo, CONCAT('Venda #', v.id, IF(c.nome IS NULL, '', CONCAT(' – ', c.nome))) AS descr, v.forma_pagamento AS forma, v.total AS valor, v.id AS ordem, NULL AS pago, NULL AS devolvido, NULL AS quem, NULL AS obs, NULL AS pid
      FROM vendas v LEFT JOIN clientes c ON c.id = v.cliente_id WHERE v.pedido_id IS NULL
    UNION ALL
    SELECT g.data_pagamento, 'E', CONCAT('Pedido #', g.pedido_id, ' – ', p.cliente_nome, IF(p.excluido_em IS NULL, '', ' (pedido excluído)')), g.forma, g.valor, g.id, NULL, NULL, NULL, NULL, g.pedido_id
      FROM pedido_pagamentos g JOIN pedidos p ON p.id = g.pedido_id WHERE g.estornado = 0
    UNION ALL
    SELECT d.data_despesa, 'S', CONCAT(d.categoria, ': ', d.descricao), d.forma, d.valor, d.id, NULL, NULL, NULL, NULL, NULL FROM despesas d";
$ctrl = "
    UNION ALL
    SELECT b.data, 'C', CONCAT('Pedido', IF(b.pedido_id IS NULL, '', CONCAT(' #', b.pedido_id)), ' – ', b.cliente_nome, IF(b.descricao IS NULL OR b.descricao = '', '', CONCAT(' (', b.descricao, ')'))), b.motivo, b.valor, b.id, b.pago, b.devolvido, b.quem, b.obs, b.pedido_id FROM pedido_baixas b";
// Taxas dos pagamentos (Mercado Pago, maquininha) como saída, se ligado em Minha loja; o acréscimo pago pela cliente no cartão entra como entrada
$taxasFluxo = config_get($pdo, 'taxas_fluxo', '1') === '1';
$txs = "
    UNION ALL
    SELECT g.data_pagamento, 'E', CONCAT('Acréscimo do cartão – pedido #', g.pedido_id, ' – ', p.cliente_nome), g.forma, g.acrescimo, g.id, NULL, NULL, NULL, NULL, g.pedido_id
      FROM pedido_pagamentos g JOIN pedidos p ON p.id = g.pedido_id WHERE g.estornado = 0 AND g.acrescimo > 0"
    . ($taxasFluxo ? "
    UNION ALL
    SELECT g.data_pagamento, 'S', CONCAT('Taxa', IF(g.taxa_estimada = 1, ' (estimada)', ''), ' – pedido #', g.pedido_id, ' – ', p.cliente_nome), g.forma, g.taxa, g.id, NULL, NULL, NULL, NULL, g.pedido_id
      FROM pedido_pagamentos g JOIN pedidos p ON p.id = g.pedido_id WHERE g.estornado = 0 AND g.taxa > 0" : '');
try {
    $s = $pdo->prepare("SELECT * FROM ($base $txs $ctrl) m WHERE m.dia BETWEEN ? AND ? ORDER BY m.dia, m.tipo, m.ordem");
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
<?php
// Gráfico por dia (até 31 dias do período; em períodos longos agrupa por mês)
$porDia = [];
foreach ($mov as $x) { if ($x['tipo'] === 'C') continue; $kd = substr((string)$x['dia'], 0, 10); $porDia[$kd]['e'] = ($porDia[$kd]['e'] ?? 0) + ($x['tipo'] === 'E' ? (float)$x['valor'] : 0); $porDia[$kd]['s'] = ($porDia[$kd]['s'] ?? 0) + ($x['tipo'] === 'S' ? (float)$x['valor'] : 0); }
ksort($porDia);
$porMes = count($porDia) > 31;
if ($porMes) { $pm = []; foreach ($porDia as $kd => $v) { $km = substr($kd, 0, 7); $pm[$km]['e'] = ($pm[$km]['e'] ?? 0) + $v['e']; $pm[$km]['s'] = ($pm[$km]['s'] ?? 0) + $v['s']; } $porDia = array_slice($pm, -12, null, true); }
$maxG = max(1, ...array_map(fn($v) => max($v['e'], $v['s']), array_values($porDia) ?: [['e' => 0, 's' => 0]]));
?>
<div class="adm-cab">
  <div><h1 class="mb-0">Fluxo de caixa</h1><p>Entradas, saídas e o saldo acumulado, sem esconder nada.</p></div>
  <div class="acoes">
    <form><select class="form-select" name="p" aria-label="Período" onchange="this.form.submit()">
      <?php foreach (['mes' => 'Este mês', 'passado' => 'Mês passado', '30' => 'Últimos 30 dias', 'tudo' => 'Tudo'] as $k => $l): ?><option value="<?= $k ?>"<?= $k === $p ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
    </select></form>
    <button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer" aria-hidden="true"></i> Imprimir</button>
  </div>
</div>
<div class="totais-linha">
  <div class="total-chip">Entradas<b class="verde"><?= brl($ent) ?></b></div>
  <div class="total-chip">Saídas<b class="vermelho"><?= brl($sai) ?></b></div>
  <div class="total-chip">Saldo do período<b<?= $saldo < 0 ? ' class="vermelho"' : '' ?>><?= ($saldo < 0 ? '− ' : '') . brl(abs($saldo)) ?></b></div>
</div>
<?php if ($porDia): ?>
<section class="cardx mb-3" aria-labelledby="hGrafF"><h2 class="fs-5" id="hGrafF"><i class="bi bi-bar-chart-line" aria-hidden="true"></i> Entradas × Saídas <?= $porMes ? 'por mês' : 'por dia' ?></h2>
  <div class="grafico" role="img" aria-label="Gráfico de entradas e saídas <?= $porMes ? 'por mês' : 'por dia' ?> no período">
    <?php foreach ($porDia as $kd => $v): ?><div class="dia"><div class="barras"><div class="barra entrada" style="height:<?= max(2, round($v['e'] / $maxG * 100)) ?>%" title="Entradas <?= e(brl($v['e'])) ?>"></div><div class="barra saida" style="height:<?= max(2, round($v['s'] / $maxG * 100)) ?>%" title="Saídas <?= e(brl($v['s'])) ?>"></div></div><span><?= $porMes ? date('m/y', strtotime($kd . '-01')) : date('d/m', strtotime($kd)) ?></span></div><?php endforeach; ?>
  </div>
  <div class="legenda"><span><i style="background:var(--pri)"></i>Entradas</span><span><i style="background:var(--dourado)"></i>Saídas</span></div>
</section>
<?php endif; ?>
<p class="text-secondary small">Entradas = vendas diretas e pagamentos recebidos de pedidos. Valores a receber de pedidos só entram quando forem pagos.</p>
<?php if ($nCtrl): ?><p class="small mb-3"><span class="badge text-bg-secondary">Cancelado</span> <span class="badge selo-excl">Excluído</span> <?= $nCtrl ?> pedido(s) neste período, somando <?= brl($vCtrl) ?>. Aparecem na lista só para você ter controle e <b>não entram</b> em Entradas, Saídas nem no Saldo. Toque em <b>Detalhes</b> para ver o pedido completo.</p><?php endif; ?>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Data</th><th>Tipo</th><th>Descrição</th><th>Pagamento</th><th>Valor</th><th>Saldo acumulado</th></tr></thead>
  <tbody>
  <?php foreach (array_slice($mov, 0, 500) as $x): $e = $x['tipo'] === 'E'; $ct = $x['tipo'] === 'C'; ?>
    <?php if ($ct): ?>
    <tr class="text-secondary linha-controle"><td data-label="Data"><?= dt($x['dia']) ?></td>
      <?php $exc = $x['forma'] === 'Excluído'; ?>
      <td data-label="Tipo"><span class="badge <?= $exc ? 'selo-excl' : 'text-bg-secondary' ?>" title="Não entra nas somas"><?= $exc ? 'Excluído' : 'Cancelado' ?></span></td>
      <td data-label="Descrição"><div class="fx-desc"><?= e($x['descr']) ?><?php if ((float)$x['pago'] > 0): ?><div class="small">Pago <?= brl($x['pago']) ?> · <?= $x['devolvido'] ? 'devolvido à cliente (fora do caixa)' : 'valor mantido (continua como entrada)' ?></div><?php endif; ?><?php if ((string)$x['obs'] !== ''): ?><div class="small"><?= $exc ? '' : 'Motivo: ' ?><?= e($x['obs']) ?></div><?php endif; ?>
        <button type="button" class="btn-mini mt-1" data-detalhe="<?= $x['pid'] ? 'id=' . (int)$x['pid'] : 'baixa=' . (int)$x['ordem'] ?>"><i class="bi bi-eye" aria-hidden="true"></i> Detalhes</button></div></td>
      <td data-label="Pagamento">—</td>
      <td data-label="Valor"><s><?= brl($x['valor']) ?></s> <small>(<?= $exc && (float)$x['pago'] >= 0 && str_starts_with((string)$x['obs'], 'Entregue') ? 'faltou receber, ' : '' ?>não soma)</small></td>
      <td data-label="Saldo">—</td></tr>
    <?php else: ?>
    <tr><td data-label="Data"><?= dt($x['dia']) ?></td>
      <td data-label="Tipo"><span class="badge <?= $e ? 'text-bg-success' : 'text-bg-danger' ?>"><?= $e ? 'Entrada' : 'Saída' ?></span></td>
      <td data-label="Descrição"><div class="fx-desc"><?= e($x['descr']) ?><?php if ($x['pid']): ?> <button type="button" class="btn-mini btn-det" data-detalhe="id=<?= (int)$x['pid'] ?>" aria-label="Detalhes do pedido nº <?= (int)$x['pid'] ?>"><i class="bi bi-eye" aria-hidden="true"></i> Detalhes</button><?php endif; ?></div></td><td data-label="Pagamento"><?= e($x['forma']) ?></td>
      <td data-label="Valor"><b><?= $e ? '+ ' : '− ' ?><?= brl($x['valor']) ?></b></td>
      <td data-label="Saldo"><?= ($x['saldo'] < 0 ? '− ' : '') . brl(abs($x['saldo'])) ?></td></tr>
    <?php endif; ?>
  <?php endforeach; if (!$mov) echo '<tr><td colspan="6" class="text-secondary p-3">Nenhuma movimentação no período.</td></tr>'; ?>
  </tbody></table></div>
<?php if (count($mov) > 500) echo '<p class="text-secondary small mt-2">Mostrando as 500 movimentações mais recentes.</p>'; ?>
<div class="modal fade" id="mDetPed" tabindex="-1" aria-labelledby="mDetPedT" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title fs-5" id="mDetPedT">Detalhes do pedido</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
  <div class="modal-body" aria-live="polite"></div>
</div></div></div>
<script>
(() => {   // Detalhes: abre o pedido completo (também o excluído ou cancelado) sem sair do Fluxo
  const m = document.getElementById('mDetPed'), corpo = m.querySelector('.modal-body');
  document.addEventListener('click', async ev => {
    const b = ev.target.closest('[data-detalhe]'); if (!b) return;
    corpo.innerHTML = window.RainhaEsqueleto ? RainhaEsqueleto(6) : '<div class="text-center text-secondary py-5"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Carregando…</div>';
    bootstrap.Modal.getOrCreateInstance(m).show();
    try {
      const r = await fetch('pedido_detalhe.php?parcial=1&' + b.dataset.detalhe, {credentials: 'same-origin'});
      corpo.innerHTML = r.ok ? await r.text() : '<div class="alert alert-warning mb-0">Não foi possível abrir os detalhes.</div>';
      corpo.firstElementChild && corpo.classList.remove('revelando'); void corpo.offsetWidth; corpo.classList.add('revelando');
      const t = corpo.querySelector('[data-titulo]'); if (t) document.getElementById('mDetPedT').textContent = t.dataset.titulo;
    } catch (e) { corpo.innerHTML = '<div class="alert alert-warning mb-0">Não foi possível abrir os detalhes agora.</div>'; }
  });
})();
</script>
<?php page_end();
