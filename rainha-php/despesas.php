<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';

const CATEGORIAS = ['Insumos', 'Embalagem', 'Frete', 'Energia e internet', 'Marketing', 'Equipamentos', 'Impostos e taxas', 'Outros'];
$m = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $_GET['m'] ?? '') ? $_GET['m'] : date('Y-m');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)post('id');
    if (post('acao') === 'salvar') {
        $data = post('data_despesa') ?: date('Y-m-d');
        $valor = (float)post('valor');
        if (post('descricao') === '' || $valor <= 0) { flash('Informe a descrição e um valor maior que zero.', 'danger'); go('despesas.php?m=' . $m); }
        $v = [post('descricao'), in_array(post('categoria'), CATEGORIAS, true) ? post('categoria') : 'Outros', $valor, $data, in_array(post('forma'), FORMAS, true) ? post('forma') : 'Pix'];
        if ($id) $pdo->prepare('UPDATE despesas SET descricao=?, categoria=?, valor=?, data_despesa=?, forma=? WHERE id=?')->execute([...$v, $id]);
        else $pdo->prepare('INSERT INTO despesas (descricao, categoria, valor, data_despesa, forma) VALUES (?,?,?,?,?)')->execute($v);
        flash('Despesa salva.');
        go('despesas.php?m=' . substr($data, 0, 7));
    } elseif (post('acao') === 'excluir') {
        $pdo->prepare('DELETE FROM despesas WHERE id=?')->execute([$id]);
        flash('Despesa excluída.');
    }
    go('despesas.php?m=' . $m);
}
$ini = "$m-01"; $fim = date('Y-m-t', strtotime($ini));
$s = $pdo->prepare('SELECT * FROM despesas WHERE data_despesa BETWEEN ? AND ? ORDER BY data_despesa DESC, id DESC');
$s->execute([$ini, $fim]);
$lista = $s->fetchAll();
$total = array_sum(array_column($lista, 'valor'));
$porCat = [];
foreach ($lista as $d) $porCat[$d['categoria']] = ($porCat[$d['categoria']] ?? 0) + $d['valor'];
arsort($porCat);

page_start('Despesas', 'despesas');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Despesas</h1>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mDesp"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nova despesa</button>
</div>
<div class="row g-3 mb-3">
  <div class="col-12 col-md-4"><div class="cardx stat h-100"><small>Total do mês</small><b><?= brl($total) ?></b>
    <form class="mt-2"><label class="visually-hidden" for="mes">Mês</label><input class="form-control" id="mes" type="month" name="m" value="<?= e($m) ?>" onchange="this.form.submit()"></form></div></div>
  <div class="col-12 col-md-8"><div class="cardx h-100"><h2 class="fs-6 fw-bold">Por categoria</h2>
    <?php foreach ($porCat as $cat => $v): ?><div class="li"><span><?= e($cat) ?></span><b><?= brl($v) ?></b></div><?php endforeach;
    if (!$porCat) echo '<p class="text-secondary mb-0">Nenhuma despesa neste mês.</p>'; ?></div></div>
</div>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Data</th><th>Descrição</th><th>Categoria</th><th>Pagamento</th><th>Valor</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($lista as $d): ?>
    <tr><td data-label="Data"><?= dt($d['data_despesa']) ?></td><td data-label="Descrição"><b><?= e($d['descricao']) ?></b></td><td data-label="Categoria"><?= e($d['categoria']) ?></td><td data-label="Pagamento"><?= e($d['forma']) ?></td><td data-label="Valor"><b><?= brl($d['valor']) ?></b></td>
      <td class="text-nowrap text-end ac-cell">
        <button class="btn btn-icon" aria-label="Editar <?= e($d['descricao']) ?>" data-bs-toggle="modal" data-bs-target="#mDesp" data-json="<?= js($d) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button>
        <button class="btn btn-icon" aria-label="Excluir <?= e($d['descricao']) ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $d['id']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
      </td></tr>
  <?php endforeach; if (!$lista) echo '<tr><td colspan="6" class="text-secondary p-3">Nenhuma despesa neste mês.</td></tr>'; ?>
  </tbody></table></div>

<?php modal_head('mDesp', 'Nova despesa', 'Editar despesa'); ?>
  <div class="mb-3"><label class="form-label" for="dDesc">Descrição</label><input class="form-control" id="dDesc" name="descricao" required></div>
  <div class="row g-3 mb-3">
    <div class="col-6"><label class="form-label" for="dCat">Categoria</label><select class="form-select" id="dCat" name="categoria"><?php foreach (CATEGORIAS as $c): ?><option><?= $c ?></option><?php endforeach; ?></select></div>
    <div class="col-6"><label class="form-label" for="dForma">Pagamento</label><select class="form-select" id="dForma" name="forma"><?php foreach (FORMAS as $f): ?><option><?= $f ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="row g-3">
    <div class="col-6"><label class="form-label" for="dVal">Valor (R$)</label><input class="form-control" id="dVal" name="valor" type="number" min="0.01" step="0.01" required></div>
    <div class="col-6"><label class="form-label" for="dData">Data</label><input class="form-control" id="dData" name="data_despesa" type="date" value="<?= date('Y-m-d') ?>" required></div>
  </div>
  <p class="form-text mt-3 mb-0">Não lance aqui a compra de produtos que você revende: o custo deles já entra no lucro de cada venda.</p>
<?php modal_foot(); delete_modal('Excluir despesa?'); page_end();
