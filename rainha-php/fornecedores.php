<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/whats.php';
require __DIR__ . '/includes/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)post('id');
    if (post('acao') === 'salvar') {
        if (post('nome') === '') { flash('Informe o nome do fornecedor.', 'danger'); go('fornecedores.php'); }
        $v = [post('nome'), post('telefone'), post('observacoes')];
        if ($id) $pdo->prepare('UPDATE fornecedores SET nome=?, telefone=?, observacoes=? WHERE id=?')->execute([...$v, $id]);
        else $pdo->prepare('INSERT INTO fornecedores (nome, telefone, observacoes) VALUES (?,?,?)')->execute($v);
        flash('Fornecedor salvo.');
    } elseif (post('acao') === 'excluir') {
        $n = $pdo->prepare('SELECT COUNT(*) FROM compras WHERE fornecedor_id=?'); $n->execute([$id]);
        if ((int)$n->fetchColumn() > 0) flash('Este fornecedor tem compras registradas e não pode ser excluído.', 'danger');
        else { $pdo->prepare('DELETE FROM fornecedores WHERE id=?')->execute([$id]); flash('Fornecedor excluído.'); }
    }
    go('fornecedores.php');
}
$q = trim($_GET['q'] ?? '');
$s = $pdo->prepare('SELECT f.*, COUNT(c.id) AS n_compras, COALESCE(SUM(c.total), 0) AS total, MAX(c.data_compra) AS ultima
    FROM fornecedores f LEFT JOIN compras c ON c.fornecedor_id = f.id
    WHERE f.nome LIKE ? OR f.telefone LIKE ? GROUP BY f.id ORDER BY f.nome');
$s->execute(["%$q%", "%$q%"]);
$lista = $s->fetchAll();

page_start('Fornecedores', 'fornecedores');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Fornecedores</h1>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mForn"><i class="bi bi-plus-lg" aria-hidden="true"></i> Novo fornecedor</button>
</div>
<form class="mb-3"><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Buscar por nome ou telefone" aria-label="Buscar fornecedor"></form>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Fornecedor</th><th>Telefone</th><th>Compras</th><th>Total comprado</th><th>Última compra</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($lista as $f): ?>
    <tr><td data-label="Fornecedor"><a class="fw-bold" href="fornecedor.php?id=<?= (int)$f['id'] ?>"><?= e($f['nome']) ?></a></td>
      <td data-label="Telefone"><?= e($f['telefone']) ?></td><td data-label="Compras"><?= (int)$f['n_compras'] ?></td>
      <td data-label="Total comprado"><?= brl($f['total']) ?></td><td data-label="Última compra"><?= dt($f['ultima']) ?></td>
      <td class="text-nowrap text-end ac-cell">
        <a class="btn btn-icon" href="fornecedor.php?id=<?= (int)$f['id'] ?>" aria-label="Abrir <?= e($f['nome']) ?>"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i></a>
        <?php if ($f['telefone']): ?><a class="btn btn-icon" href="<?= e(wa_link($f['telefone'], '')) ?>" target="_blank" rel="noopener" aria-label="Chamar <?= e($f['nome']) ?> no WhatsApp"><i class="bi bi-whatsapp" aria-hidden="true"></i></a><?php endif; ?>
        <button class="btn btn-icon" aria-label="Editar <?= e($f['nome']) ?>" data-bs-toggle="modal" data-bs-target="#mForn" data-json="<?= js($f) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button>
        <button class="btn btn-icon" aria-label="Excluir <?= e($f['nome']) ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $f['id']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
      </td></tr>
  <?php endforeach; if (!$lista) echo '<tr><td colspan="6" class="text-secondary p-3">Nenhum fornecedor cadastrado.</td></tr>'; ?>
  </tbody></table></div>

<?php modal_head('mForn', 'Novo fornecedor', 'Editar fornecedor'); ?>
  <div class="mb-3"><label class="form-label" for="fNome">Nome</label><input class="form-control" id="fNome" name="nome" required></div>
  <div class="mb-3"><label class="form-label" for="fTel">Telefone / WhatsApp</label><input class="form-control" id="fTel" name="telefone" type="tel"></div>
  <div><label class="form-label" for="fObs">Observações <span class="text-secondary fw-normal">(o que fornece, prazo, condições…)</span></label><textarea class="form-control" id="fObs" name="observacoes" rows="3"></textarea></div>
<?php modal_foot(); delete_modal('Excluir fornecedor?'); page_end();
