<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('acao');
    if ($a === 'salvar') {
        $ps = (array)($_POST['p'] ?? []);
        $qs = (array)($_POST['q'] ?? []);
        $pdo->beginTransaction();
        try {
            $need = [];
            foreach ($ps as $i => $pid) {
                $pid = (int)$pid; $q = (int)($qs[$i] ?? 0);
                if ($pid && $q > 0) $need[$pid] = ($need[$pid] ?? 0) + $q;
            }
            if (!$need) throw new RuntimeException('Adicione ao menos um item.');
            $sel = $pdo->prepare('SELECT * FROM produtos WHERE id=? FOR UPDATE');
            $itens = []; $tot = 0; $cus = 0;
            foreach ($need as $pid => $q) {
                $sel->execute([$pid]);
                $p = $sel->fetch();
                if (!$p) throw new RuntimeException('Produto não encontrado.');
                if ($q > $p['estoque']) throw new RuntimeException("Estoque insuficiente de {$p['nome']} (restam {$p['estoque']}).");
                $itens[] = [$p, $q];
                $tot += $q * $p['valor_venda']; $cus += $q * $p['valor_custo'];
            }
            $pdo->prepare('INSERT INTO vendas (cliente_id, data_venda, forma_pagamento, total, custo_total) VALUES (?,?,?,?,?)')
                ->execute([(int)post('cliente_id') ?: null, post('data_venda') ?: date('Y-m-d'), post('forma_pagamento') ?: 'Pix', $tot, $cus]);
            $vid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO venda_itens (venda_id, produto_id, produto_nome, quantidade, valor_unit, custo_unit) VALUES (?,?,?,?,?,?)');
            $upd = $pdo->prepare('UPDATE produtos SET estoque = estoque - ? WHERE id=?');
            foreach ($itens as [$p, $q]) {
                $ins->execute([$vid, $p['id'], $p['nome'], $q, $p['valor_venda'], $p['valor_custo']]);
                $upd->execute([$q, $p['id']]);
            }
            $pdo->commit();
            flash('Venda registrada: ' . brl($tot) . '.');
        } catch (RuntimeException $x) {
            $pdo->rollBack(); flash($x->getMessage(), 'danger');
        } catch (Throwable $x) {
            $pdo->rollBack(); flash('Não foi possível registrar a venda.', 'danger');
        }
    } elseif ($a === 'excluir') {
        $pdo->beginTransaction();
        try {
            $id = (int)post('id');
            $pdo->prepare('UPDATE produtos p JOIN venda_itens i ON i.produto_id = p.id SET p.estoque = p.estoque + i.quantidade WHERE i.venda_id=?')->execute([$id]);
            $pdo->prepare('UPDATE pedidos SET venda_id = NULL WHERE venda_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM vendas WHERE id=?')->execute([$id]);
            $pdo->commit();
            flash('Venda excluída e estoque devolvido.');
        } catch (Throwable $x) {
            $pdo->rollBack(); flash('Não foi possível excluir a venda.', 'danger');
        }
    }
    go('vendas.php');
}
$vendas = $pdo->query("SELECT v.*, c.nome AS cliente,
    (SELECT GROUP_CONCAT(CONCAT(i.quantidade,'× ',i.produto_nome) SEPARATOR ', ') FROM venda_itens i WHERE i.venda_id = v.id) AS itens
    FROM vendas v LEFT JOIN clientes c ON c.id = v.cliente_id ORDER BY v.data_venda DESC, v.id DESC LIMIT 200")->fetchAll();
$produtos = $pdo->query('SELECT id, nome, estoque, valor_venda FROM produtos ORDER BY nome')->fetchAll();
$clientes = $pdo->query('SELECT id, nome FROM clientes ORDER BY nome')->fetchAll();

page_start('Vendas', 'vendas');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Vendas</h1>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mVenda"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nova venda</button>
</div>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Data</th><th>Cliente</th><th>Itens</th><th>Pagamento</th><th>Total</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($vendas as $v): ?>
    <tr><td data-label="Data"><?= dt($v['data_venda']) ?></td><td data-label="Cliente"><?= e($v['cliente'] ?? 'Sem cadastro') ?></td><td data-label="Itens"><?= e($v['itens']) ?><?= $v['pedido_id'] ? ' <a class="badge text-bg-light text-decoration-none" href="pedido_detalhe.php?id=' . (int)$v['pedido_id'] . '" title="Ver os detalhes do pedido">Pedido #' . (int)$v['pedido_id'] . '</a>' : '' ?></td><td data-label="Pagamento"><?= e($v['forma_pagamento']) ?></td><td data-label="Total"><b><?= brl($v['total']) ?></b></td>
      <td class="text-end ac-cell"><button class="btn btn-icon" aria-label="Excluir venda de <?= dt($v['data_venda']) ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $v['id']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button></td></tr>
  <?php endforeach; if (!$vendas) echo '<tr><td colspan="6" class="text-secondary p-3">Nenhuma venda registrada ainda.</td></tr>'; ?>
  </tbody></table></div>

<?php modal_head('mVenda', 'Nova venda', 'Nova venda'); ?>
  <div class="mb-3"><label class="form-label" for="vCli">Cliente (opcional)</label>
    <select class="form-select" id="vCli" name="cliente_id"><option value="">Sem cadastro</option>
      <?php foreach ($clientes as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['nome']) ?></option><?php endforeach; ?></select></div>
  <div class="row g-3 mb-3">
    <div class="col-6"><label class="form-label" for="vPag">Pagamento</label><select class="form-select" id="vPag" name="forma_pagamento"><?php foreach (['Pix', 'Dinheiro', 'Cartão', 'Transferência'] as $f): ?><option><?= $f ?></option><?php endforeach; ?></select></div>
    <div class="col-6"><label class="form-label" for="vData">Data</label><input class="form-control" id="vData" name="data_venda" type="date" value="<?= date('Y-m-d') ?>" required></div>
  </div>
  <div id="rows"></div>
  <button type="button" class="btn btn-outline-primary" id="addRow"><i class="bi bi-plus-lg" aria-hidden="true"></i> Adicionar item</button>
<?php modal_foot('Registrar venda'); delete_modal('Excluir venda?'); ?>
<template id="tplRow">
  <div class="row g-2 mb-2 align-items-center">
    <div class="col"><select class="form-select" name="p[]" aria-label="Produto" required>
      <?php foreach ($produtos as $p): ?><option value="<?= $p['id'] ?>"<?= $p['estoque'] < 1 ? ' disabled' : '' ?>><?= e($p['nome']) ?> — <?= brl($p['valor_venda']) ?> (<?= $p['estoque'] < 1 ? 'sem estoque' : (int)$p['estoque'] . ' em estoque' ?>)</option><?php endforeach; ?></select></div>
    <div class="col-3 col-sm-2"><input class="form-control" name="q[]" type="number" min="1" value="1" aria-label="Quantidade" required></div>
    <div class="col-auto"><button type="button" class="btn btn-icon" aria-label="Remover item" onclick="this.closest('.row').remove()"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
  </div>
</template>
<script>
const rows = document.getElementById('rows'), tpl = document.getElementById('tplRow');
const addRow = () => rows.appendChild(tpl.content.cloneNode(true));
document.getElementById('addRow').onclick = addRow;
document.getElementById('mVenda').addEventListener('show.bs.modal', () => { rows.innerHTML = ''; addRow(); });
</script>
<?php page_end();
