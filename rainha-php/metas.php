<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require __DIR__ . '/includes/metas.php';

// Período mostrado: mensal (padrão), semanal ou diária
$t = meta_tipo_valido($_GET['t'] ?? '') ? $_GET['t'] : 'mes';
$ref = (string)($_GET['r'] ?? ($t === 'mes' ? ($_GET['m'] ?? '') : ''));
$chave = meta_chave($t, $ref) ?? periodo_atual($t);
$url = fn(?string $k = null, ?string $tipo = null) => 'metas.php?t=' . ($tipo ?? $t) . '&r=' . ($k ?? $chave);
const REPETIR = ['mes' => 11, 'semana' => 11, 'dia' => 29];
const UNID = ['mes' => 'mês(es)', 'semana' => 'semana(s)', 'dia' => 'dia(s)'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('acao') === 'salvar') {
        $k = meta_chave($t, post('ref'));
        $vendas = (float)post('valor_vendas');
        $lucro = post('valor_lucro') === '' ? null : (float)post('valor_lucro');
        if ($k === null || $vendas <= 0 || ($lucro !== null && $lucro < 0)) { flash('Escolha o período e informe uma meta de vendas maior que zero.', 'danger'); go($url()); }
        $grava = function (string $kk, bool $sobrescrever) use ($pdo, $t, $vendas, $lucro): bool {
            if ($t === 'mes') { $pdo->prepare(($sobrescrever ? 'REPLACE' : 'INSERT') . ' INTO metas (mes, valor_vendas, valor_lucro) VALUES (?,?,?)')->execute([$kk, $vendas, $lucro]); }
            else { $pdo->prepare(($sobrescrever ? 'REPLACE' : 'INSERT') . ' INTO metas_periodo (tipo, chave, valor_vendas, valor_lucro) VALUES (?,?,?,?)')->execute([$t, $kk, $vendas, $lucro]); }
            return true;
        };
        $grava($k, true);
        $extra = 0;
        if (post('repetir') === '1') {                                   // copia para os próximos períodos que ainda não têm meta
            for ($i = 1; $i <= REPETIR[$t]; $i++) {
                $kk = periodo_proximo($t, $k, $i);
                if (meta_buscar($pdo, $t, $kk) === null) { $grava($kk, false); $extra++; }
            }
        }
        flash('Meta (' . strtolower(META_TIPOS[$t]) . ') de ' . periodo_rotulo($t, $k) . ' salva.' . ($extra ? " Repetida em mais $extra " . UNID[$t] . '.' : ''));
        go($url($k));
    } elseif (post('acao') === 'excluir') {
        $k = meta_chave($t, post('id'));
        if ($k !== null) {
            if ($t === 'mes') $pdo->prepare('DELETE FROM metas WHERE mes = ?')->execute([$k]);
            else $pdo->prepare('DELETE FROM metas_periodo WHERE tipo = ? AND chave = ?')->execute([$t, $k]);
            flash('Meta excluída.');
        }
    }
    go($url());
}

$resumo = meta_resumo($pdo, $chave, $t);
if ($t === 'mes') $todas = $pdo->query('SELECT mes AS chave, valor_vendas, valor_lucro FROM metas ORDER BY mes')->fetchAll();
else { $s = $pdo->prepare('SELECT chave, valor_vendas, valor_lucro FROM metas_periodo WHERE tipo = ? ORDER BY chave'); $s->execute([$t]); $todas = $s->fetchAll(); }
$agora = periodo_atual($t);
$passadas = array_reverse(array_values(array_filter($todas, fn($x) => $x['chave'] <= $agora)));            // período atual e anteriores, do mais novo para o mais antigo
$futuras = array_values(array_filter($todas, fn($x) => $x['chave'] > $agora));
$mostrar = array_slice($futuras, 0, 3);
$limite = ['mes' => 24, 'semana' => 26, 'dia' => 31][$t];
$linhas = array_merge(array_slice($passadas, 0, $limite), $mostrar);
$ocultas = count($futuras) - count($mostrar);
foreach ($linhas as &$x) { [$i, $f] = periodo_limites($t, $x['chave']); $x += ['rotulo' => periodo_rotulo($t, $x['chave'])] + realizado_periodo($pdo, $i, $f); } unset($x);
$atual = ['id' => $resumo['meta'] === null ? '' : $chave, 'ref' => $chave, 'valor_vendas' => $resumo['meta'] ?? '', 'valor_lucro' => $resumo['meta_lucro'] ?? ''];
$nomeP = ['mes' => 'Mês', 'semana' => 'Semana', 'dia' => 'Dia'][$t];

page_start('Metas de vendas', 'metas');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Metas de vendas</h1>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mMeta" data-json="<?= js($atual) ?>"><i class="bi bi-bullseye" aria-hidden="true"></i> <?= $resumo['meta'] === null ? 'Definir meta' : 'Alterar meta' ?></button>
</div>
<ul class="nav nav-pills mb-3 meta-tabs" aria-label="Período da meta">
  <?php foreach (META_TIPOS as $k => $rot): ?>
    <li class="nav-item"><a class="nav-link<?= $k === $t ? ' active' : '' ?>"<?= $k === $t ? ' aria-current="page"' : '' ?> href="metas.php?t=<?= $k ?>"><i class="bi bi-<?= ['mes' => 'calendar3', 'semana' => 'calendar-week', 'dia' => 'calendar-day'][$k] ?>" aria-hidden="true"></i> <?= $rot ?></a></li>
  <?php endforeach; ?>
</ul>
<div class="row g-3 mb-3">
  <div class="col-12 col-lg-4"><div class="cardx stat h-100"><small><?= $nomeP ?></small>
    <form class="mt-2"><input type="hidden" name="t" value="<?= e($t) ?>"><label class="visually-hidden" for="ref"><?= $nomeP ?></label>
      <div class="input-group">
        <a class="btn btn-outline-secondary" href="<?= e($url(periodo_proximo($t, $chave, -1))) ?>" aria-label="Período anterior"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
        <input class="form-control" id="ref" type="<?= $t === 'mes' ? 'month' : 'date' ?>" name="r" value="<?= e($chave) ?>" onchange="this.form.submit()">
        <a class="btn btn-outline-secondary" href="<?= e($url(periodo_proximo($t, $chave, 1))) ?>" aria-label="Próximo período"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
      </div></form>
    <p class="form-text mb-0 mt-2"><?php if ($t === 'semana'): ?>A semana vai de segunda a domingo: escolha qualquer dia dela. <?php elseif ($t === 'dia'): ?>Meta de um único dia. <?php endif; ?>O vendido é o total das vendas lançadas no período (pedidos entram quando são entregues).</p></div></div>
  <div class="col-12 col-lg-8"><?= meta_card_html($resumo, false) ?></div>
</div>

<h2 class="fs-5 fw-bold mb-2">Histórico de metas <?= ['mes' => 'mensais', 'semana' => 'semanais', 'dia' => 'diárias'][$t] ?></h2>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th><?= $nomeP ?></th><th>Meta de vendas</th><th>Vendido</th><th>%</th><th>Meta de lucro</th><th>Lucro</th><th>Resultado</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($linhas as $x):
      $v = $x['v']; $l = $x['l']; $pct = $x['valor_vendas'] > 0 ? $v / $x['valor_vendas'] * 100 : 0;
      $batida = $v >= $x['valor_vendas']; ?>
    <tr><td data-label="<?= $nomeP ?>"><b><?= e($x['rotulo']) ?></b></td>
      <td data-label="Meta de vendas" class="text-nowrap"><?= brl($x['valor_vendas']) ?></td><td data-label="Vendido" class="text-nowrap"><?= brl($v) ?></td><td data-label="%"><?= number_format($pct, 0, ',', '.') ?>%</td>
      <td data-label="Meta de lucro" class="text-nowrap"><?= $x['valor_lucro'] === null ? '—' : brl($x['valor_lucro']) ?></td><td data-label="Lucro" class="text-nowrap"><?= $x['valor_lucro'] === null ? '—' : brl($l) ?></td>
      <td data-label="Resultado"><?php
          if ($batida) echo '<span class="badge text-bg-success"><i class="bi bi-trophy-fill" aria-hidden="true"></i> Batida</span>';
          elseif ($x['chave'] >= $agora) echo '<span class="badge text-bg-light border">' . ($x['chave'] > $agora ? 'Futuro' : 'Em andamento') . '</span>';
          else echo '<span class="badge text-bg-secondary">Não atingida</span>'; ?></td>
      <td class="text-nowrap text-end ac-cell">
        <a class="btn btn-icon" aria-label="Ver <?= e($x['rotulo']) ?>" href="<?= e($url($x['chave'])) ?>"><i class="bi bi-eye" aria-hidden="true"></i></a>
        <button class="btn btn-icon" aria-label="Editar meta de <?= e($x['rotulo']) ?>" data-bs-toggle="modal" data-bs-target="#mMeta" data-json="<?= js(['id' => $x['chave'], 'ref' => $x['chave'], 'valor_vendas' => $x['valor_vendas'], 'valor_lucro' => $x['valor_lucro'] ?? '']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button>
        <button class="btn btn-icon" aria-label="Excluir meta de <?= e($x['rotulo']) ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $x['chave']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
      </td></tr>
  <?php endforeach; if (!$linhas) echo '<tr><td colspan="8" class="text-secondary p-3">Nenhuma meta ' . e(strtolower(META_TIPOS[$t])) . ' definida ainda. Toque em “Definir meta”.</td></tr>'; ?>
  </tbody></table></div>
<?php if ($ocultas > 0): ?><p class="form-text mt-2">Mais <?= $ocultas ?> período(s) futuro(s) já têm meta. Use o seletor acima para ver ou alterar.</p><?php endif; ?>

<?php modal_head('mMeta', 'Definir meta ' . strtolower(META_TIPOS[$t]), 'Alterar meta ' . strtolower(META_TIPOS[$t])); ?>
  <div class="mb-3"><label class="form-label" for="mtRef"><?= $t === 'semana' ? 'Um dia da semana' : $nomeP ?></label>
    <input class="form-control" id="mtRef" name="ref" type="<?= $t === 'mes' ? 'month' : 'date' ?>" value="<?= e($chave) ?>" required>
    <?php if ($t === 'semana'): ?><div class="form-text">A meta vale de segunda a domingo da semana desse dia.</div><?php endif; ?></div>
  <div class="mb-3"><label class="form-label" for="mtV">Meta de vendas (R$)</label><input class="form-control" id="mtV" name="valor_vendas" type="number" min="0.01" step="0.01" inputmode="decimal" required></div>
  <div class="mb-3"><label class="form-label" for="mtL">Meta de lucro (R$) <span class="text-secondary fw-normal">— opcional</span></label><input class="form-control" id="mtL" name="valor_lucro" type="number" min="0" step="0.01" inputmode="decimal"></div>
  <div class="form-check"><input class="form-check-input" type="checkbox" name="repetir" value="1" id="mtRep"><label class="form-check-label" for="mtRep">Repetir esta meta nos próximos <?= REPETIR[$t] ?> <?= UNID[$t] ?> que ainda não têm meta</label></div>
<?php modal_foot(); delete_modal('Excluir meta?'); page_end();
