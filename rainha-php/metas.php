<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require __DIR__ . '/includes/metas.php';

$m = mes_valido($_GET['m'] ?? '') ? $_GET['m'] : date('Y-m');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('acao') === 'salvar') {
        $mes = post('mes');
        $vendas = (float)post('valor_vendas');
        $lucro = post('valor_lucro') === '' ? null : (float)post('valor_lucro');
        if (!mes_valido($mes) || $vendas <= 0 || ($lucro !== null && $lucro < 0)) { flash('Escolha o mês e informe uma meta de vendas maior que zero.', 'danger'); go('metas.php?m=' . $m); }
        $pdo->prepare('REPLACE INTO metas (mes, valor_vendas, valor_lucro) VALUES (?,?,?)')->execute([$mes, $vendas, $lucro]);
        $extra = 0;
        if (post('repetir') === '1') {                                   // copia para os próximos 11 meses que ainda não têm meta
            $tem = $pdo->query('SELECT mes FROM metas')->fetchAll(PDO::FETCH_COLUMN);
            $d = new DateTime("$mes-01");
            for ($i = 1; $i <= 11; $i++) {
                $d->modify('+1 month');
                if (in_array($d->format('Y-m'), $tem, true)) continue;
                $pdo->prepare('INSERT INTO metas (mes, valor_vendas, valor_lucro) VALUES (?,?,?)')->execute([$d->format('Y-m'), $vendas, $lucro]);
                $extra++;
            }
        }
        flash('Meta de ' . mes_extenso($mes) . ' salva.' . ($extra ? " Repetida em mais $extra mês(es)." : ''));
        go('metas.php?m=' . $mes);
    } elseif (post('acao') === 'excluir' && mes_valido(post('id'))) {
        $pdo->prepare('DELETE FROM metas WHERE mes = ?')->execute([post('id')]);
        flash('Meta excluída.');
    }
    go('metas.php?m=' . $m);
}

$resumo = meta_resumo($pdo, $m);
$todas = $pdo->query('SELECT mes, valor_vendas, valor_lucro FROM metas ORDER BY mes')->fetchAll();
$hoje = date('Y-m');
$passadas = array_reverse(array_values(array_filter($todas, fn($x) => $x['mes'] <= $hoje)));            // mês atual e anteriores, do mais novo para o mais antigo
$futuras = array_values(array_filter($todas, fn($x) => $x['mes'] > $hoje));
$mostrar = array_slice($futuras, 0, 3);
$metas = array_merge(array_slice($passadas, 0, 24), $mostrar);
$ocultas = count($futuras) - count($mostrar);
$real = $metas ? realizado_por_mes($pdo, min(array_column($metas, 'mes')) . '-01', date('Y-m-t', strtotime(max(array_column($metas, 'mes')) . '-01'))) : [];
$atual = $resumo['meta'] === null ? ['mes' => $m, 'valor_vendas' => '', 'valor_lucro' => ''] : ['mes' => $m, 'valor_vendas' => $resumo['meta'], 'valor_lucro' => $resumo['meta_lucro'] ?? ''];

page_start('Metas de vendas', 'metas');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Metas de vendas</h1>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mMeta" data-json="<?= js(['id' => $resumo['meta'] === null ? '' : $m] + $atual) ?>"><i class="bi bi-bullseye" aria-hidden="true"></i> <?= $resumo['meta'] === null ? 'Definir meta' : 'Alterar meta' ?></button>
</div>
<div class="row g-3 mb-3">
  <div class="col-12 col-lg-4"><div class="cardx stat h-100"><small>Mês</small>
    <form class="mt-2"><label class="visually-hidden" for="mes">Mês</label><input class="form-control" id="mes" type="month" name="m" value="<?= e($m) ?>" onchange="this.form.submit()"></form>
    <p class="form-text mb-0 mt-2">O vendido é o total das vendas lançadas no mês (pedidos entram quando são entregues).</p></div></div>
  <div class="col-12 col-lg-8"><?= meta_card_html($resumo, false) ?></div>
</div>

<h2 class="fs-5 fw-bold mb-2">Histórico de metas</h2>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Mês</th><th>Meta de vendas</th><th>Vendido</th><th>%</th><th>Meta de lucro</th><th>Lucro</th><th>Resultado</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($metas as $x):
      $v = $real[$x['mes']]['v'] ?? 0; $l = $real[$x['mes']]['l'] ?? 0; $pct = $x['valor_vendas'] > 0 ? $v / $x['valor_vendas'] * 100 : 0;
      $batida = $v >= $x['valor_vendas']; ?>
    <tr><td data-label="Mês"><b><?= e(mes_extenso($x['mes'])) ?></b></td>
      <td data-label="Meta de vendas" class="text-nowrap"><?= brl($x['valor_vendas']) ?></td><td data-label="Vendido" class="text-nowrap"><?= brl($v) ?></td><td data-label="%"><?= number_format($pct, 0, ',', '.') ?>%</td>
      <td data-label="Meta de lucro" class="text-nowrap"><?= $x['valor_lucro'] === null ? '—' : brl($x['valor_lucro']) ?></td><td data-label="Lucro" class="text-nowrap"><?= $x['valor_lucro'] === null ? '—' : brl($l) ?></td>
      <td data-label="Resultado"><?php
          if ($batida) echo '<span class="badge text-bg-success"><i class="bi bi-trophy-fill" aria-hidden="true"></i> Batida</span>';
          elseif ($x['mes'] >= $hoje) echo '<span class="badge text-bg-light border">' . ($x['mes'] > $hoje ? 'Futuro' : 'Em andamento') . '</span>';
          else echo '<span class="badge text-bg-secondary">Não atingida</span>'; ?></td>
      <td class="text-nowrap text-end ac-cell">
        <a class="btn btn-icon" aria-label="Ver <?= e(mes_extenso($x['mes'])) ?>" href="metas.php?m=<?= e($x['mes']) ?>"><i class="bi bi-eye" aria-hidden="true"></i></a>
        <button class="btn btn-icon" aria-label="Editar meta de <?= e(mes_extenso($x['mes'])) ?>" data-bs-toggle="modal" data-bs-target="#mMeta" data-json="<?= js(['id' => $x['mes'], 'mes' => $x['mes'], 'valor_vendas' => $x['valor_vendas'], 'valor_lucro' => $x['valor_lucro'] ?? '']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button>
        <button class="btn btn-icon" aria-label="Excluir meta de <?= e(mes_extenso($x['mes'])) ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $x['mes']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
      </td></tr>
  <?php endforeach; if (!$metas) echo '<tr><td colspan="8" class="text-secondary p-3">Nenhuma meta definida ainda. Toque em “Definir meta”.</td></tr>'; ?>
  </tbody></table></div>
<?php if ($ocultas > 0): ?><p class="form-text mt-2">Mais <?= $ocultas ?> mês(es) futuro(s) já têm meta. Use o seletor de mês acima para ver ou alterar.</p><?php endif; ?>

<?php modal_head('mMeta', 'Definir meta', 'Alterar meta'); ?>
  <div class="mb-3"><label class="form-label" for="mtMes">Mês</label><input class="form-control" id="mtMes" name="mes" type="month" value="<?= e($m) ?>" required></div>
  <div class="mb-3"><label class="form-label" for="mtV">Meta de vendas (R$)</label><input class="form-control" id="mtV" name="valor_vendas" type="number" min="0.01" step="0.01" inputmode="decimal" required></div>
  <div class="mb-3"><label class="form-label" for="mtL">Meta de lucro (R$) <span class="text-secondary fw-normal">— opcional</span></label><input class="form-control" id="mtL" name="valor_lucro" type="number" min="0" step="0.01" inputmode="decimal"></div>
  <div class="form-check"><input class="form-check-input" type="checkbox" name="repetir" value="1" id="mtRep"><label class="form-check-label" for="mtRep">Repetir esta meta nos próximos 11 meses que ainda não têm meta</label></div>
<?php modal_foot(); delete_modal('Excluir meta?'); page_end();
