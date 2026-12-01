<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/whats.php';
require __DIR__ . '/includes/layout.php';

$id = (int)($_GET['id'] ?? 0);
$s = $pdo->prepare('SELECT * FROM fornecedores WHERE id=?');
$s->execute([$id]);
if (!($f = $s->fetch())) { flash('Fornecedor não encontrado.', 'danger'); go('fornecedores.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('acao');
    if ($a === 'compra_salvar') {
        $ps = (array)($_POST['p'] ?? []); $ds = (array)($_POST['d'] ?? []); $qs = (array)($_POST['q'] ?? []); $vs = (array)($_POST['v'] ?? []);
        $ids = $pdo->query('SELECT id FROM produtos')->fetchAll(PDO::FETCH_COLUMN);
        $itens = []; $total = 0;
        foreach ($ds as $i => $d) {
            $d = trim((string)$d); $q = (int)($qs[$i] ?? 0); $v = max(0, (float)($vs[$i] ?? 0)); $p = (int)($ps[$i] ?? 0);
            if ($p && !in_array($p, $ids)) $p = 0;
            if ($d === '' || $q < 1) continue;
            $itens[] = [$p ?: null, mb_substr($d, 0, 160), $q, $v];
            $total += $q * $v;
        }
        if (!$itens) { flash('Adicione ao menos um item com descrição e quantidade.', 'danger'); go("fornecedor.php?id=$id"); }
        $entrada = post('entrada_estoque') === '1';
        $custo = post('atualizar_custo') === '1';
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO compras (fornecedor_id, data_compra, observacoes, total) VALUES (?,?,?,?)')
                ->execute([$id, post('data_compra') ?: date('Y-m-d'), mb_substr(post('observacoes'), 0, 255), $total]);
            $cid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO compra_itens (compra_id, produto_id, descricao, quantidade, valor_unit, estoque_ok) VALUES (?,?,?,?,?,?)');
            foreach ($itens as [$p, $d, $q, $v]) {
                $ins->execute([$cid, $p, $d, $q, $v, ($entrada && $p) ? 1 : 0]);
                if ($entrada && $p) $pdo->prepare('UPDATE produtos SET estoque = estoque + ? WHERE id=?')->execute([$q, $p]);
                if ($custo && $p) $pdo->prepare('UPDATE produtos SET valor_custo = ? WHERE id=?')->execute([$v, $p]);
            }
            $pdo->commit();
            flash('Compra registrada: ' . brl($total) . ($entrada ? ' (estoque atualizado).' : '.'));
        } catch (Throwable $x) {
            $pdo->rollBack(); flash('Não foi possível registrar a compra.', 'danger');
        }
    } elseif ($a === 'excluir') {
        $pdo->beginTransaction();
        try {
            $cid = (int)post('id');
            // desfaz a entrada no estoque feita por esta compra
            $pdo->prepare('UPDATE produtos p JOIN compra_itens i ON i.produto_id = p.id SET p.estoque = GREATEST(0, p.estoque - i.quantidade)
                WHERE i.compra_id=? AND i.estoque_ok=1 AND (SELECT fornecedor_id FROM compras WHERE id=i.compra_id) = ?')->execute([$cid, $id]);
            $pdo->prepare('DELETE FROM compras WHERE id=? AND fornecedor_id=?')->execute([$cid, $id]);
            $pdo->commit();
            flash('Compra excluída e entrada de estoque desfeita.');
        } catch (Throwable $x) {
            $pdo->rollBack(); flash('Não foi possível excluir a compra.', 'danger');
        }
    }
    go("fornecedor.php?id=$id");
}

$s = $pdo->prepare("SELECT c.*, (SELECT GROUP_CONCAT(CONCAT(i.quantidade, '× ', i.descricao) SEPARATOR ', ') FROM compra_itens i WHERE i.compra_id = c.id) AS itens,
    (SELECT MAX(i.estoque_ok) FROM compra_itens i WHERE i.compra_id = c.id) AS estoque
    FROM compras c WHERE c.fornecedor_id=? ORDER BY c.data_compra DESC, c.id DESC LIMIT 200");
$s->execute([$id]);
$compras = $s->fetchAll();
$s = $pdo->prepare('SELECT COUNT(*) n, COALESCE(SUM(total),0) t, MAX(data_compra) u FROM compras WHERE fornecedor_id=?');
$s->execute([$id]);
$res = $s->fetch();

// Último preço pago por item (e o anterior, para ver a variação)
$s = $pdo->prepare('SELECT i.descricao, i.produto_id, i.valor_unit, c.data_compra FROM compra_itens i JOIN compras c ON c.id = i.compra_id
    WHERE c.fornecedor_id=? ORDER BY c.data_compra DESC, i.id DESC');
$s->execute([$id]);
$ult = [];
foreach ($s as $r) {
    $k = $r['produto_id'] ? 'p' . $r['produto_id'] : 'd' . mb_strtolower($r['descricao']);
    if (!isset($ult[$k])) $ult[$k] = ['atual' => $r, 'anterior' => null];
    elseif ($ult[$k]['anterior'] === null) $ult[$k]['anterior'] = $r;
}
$produtos = $pdo->query('SELECT id, nome, valor_custo FROM produtos ORDER BY nome')->fetchAll();

page_start($f['nome'], 'fornecedores');
?>
<a class="btn btn-outline-secondary btn-sm mb-3 d-print-none" href="fornecedores.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Fornecedores</a>
<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
  <div><h1 class="mb-0"><?= e($f['nome']) ?></h1>
    <div class="text-secondary"><?= e($f['telefone']) ?></div>
    <?php if (trim((string)$f['observacoes']) !== ''): ?><div class="small mt-1" style="white-space:pre-wrap"><?= e($f['observacoes']) ?></div><?php endif; ?></div>
  <div class="d-flex flex-wrap gap-2">
    <?php if ($f['telefone']): ?><a class="btn btn-outline-success" href="<?= e(wa_link($f['telefone'], '')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> WhatsApp</a><?php endif; ?>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mCompra"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nova compra</button>
  </div>
</div>
<div class="row g-3 mb-3">
  <?php foreach ([['Total comprado', brl($res['t'])], ['Compras', (int)$res['n']], ['Última compra', dt($res['u'])]] as [$l, $v]): ?>
    <div class="col-12 col-md-4"><div class="cardx stat"><small><?= $l ?></small><b><?= $v ?></b></div></div>
  <?php endforeach; ?>
</div>

<h2 class="fs-5">Último preço pago</h2>
<div class="tablex mb-4"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Item</th><th>Último preço (unid.)</th><th>Data</th><th>Preço anterior</th><th>Variação</th></tr></thead>
  <tbody>
  <?php foreach ($ult as $u): $a = $u['atual']; $b = $u['anterior'];
      $var = ($b && $b['valor_unit'] > 0) ? ($a['valor_unit'] - $b['valor_unit']) / $b['valor_unit'] * 100 : null; ?>
    <tr><td data-label="Item"><b><?= e($a['descricao']) ?></b></td><td data-label="Último preço"><?= brl($a['valor_unit']) ?></td><td data-label="Data"><?= dt($a['data_compra']) ?></td>
      <td data-label="Anterior"><?= $b ? brl($b['valor_unit']) . ' <small class="text-secondary">(' . dt($b['data_compra']) . ')</small>' : '—' ?></td>
      <td data-label="Variação"><?php if ($var === null) echo '—'; elseif (abs($var) < 0.05) echo 'Igual';
          else echo '<span class="' . ($var > 0 ? 'text-danger' : 'text-success') . '">' . ($var > 0 ? '▲ +' : '▼ −') . number_format(abs($var), 1, ',', '.') . '%</span>'; ?></td></tr>
  <?php endforeach; if (!$ult) echo '<tr><td colspan="5" class="text-secondary p-3">Nenhuma compra registrada com este fornecedor.</td></tr>'; ?>
  </tbody></table></div>

<h2 class="fs-5">Histórico de compras</h2>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Data</th><th>Itens</th><th>Observações</th><th>Total</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($compras as $c): ?>
    <tr><td data-label="Data"><?= dt($c['data_compra']) ?></td>
      <td data-label="Itens"><?= e($c['itens']) ?><?= $c['estoque'] ? ' <span class="badge text-bg-light">Entrou no estoque</span>' : '' ?></td>
      <td data-label="Observações"><?= e($c['observacoes']) ?></td><td data-label="Total"><b><?= brl($c['total']) ?></b></td>
      <td class="text-end ac-cell"><button class="btn btn-icon" aria-label="Excluir compra de <?= dt($c['data_compra']) ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $c['id']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button></td></tr>
  <?php endforeach; if (!$compras) echo '<tr><td colspan="5" class="text-secondary p-3">Nenhuma compra registrada.</td></tr>'; ?>
  </tbody></table></div>

<?php modal_head('mCompra', 'Nova compra', 'Nova compra', 'compra_salvar'); ?>
  <div class="row g-3 mb-3">
    <div class="col-12 col-sm-5"><label class="form-label" for="cData">Data da compra</label><input class="form-control" id="cData" name="data_compra" type="date" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-12 col-sm-7"><label class="form-label" for="cObs">Observações</label><input class="form-control" id="cObs" name="observacoes" maxlength="255" placeholder="Nota, prazo, frete…"></div>
  </div>
  <h3 class="fs-6 fw-bold">Itens comprados</h3>
  <div id="compraRows"></div>
  <button type="button" class="btn btn-outline-primary mb-3" id="addItem"><i class="bi bi-plus-lg" aria-hidden="true"></i> Adicionar item</button>
  <div class="fs-5 mb-3">Total: <b id="compraTotal">R$ 0,00</b></div>
  <div class="form-check mb-1"><input class="form-check-input" type="checkbox" name="entrada_estoque" value="1" id="cEst" checked><label class="form-check-label" for="cEst">Dar entrada no estoque dos produtos vinculados</label></div>
  <div class="form-check"><input class="form-check-input" type="checkbox" name="atualizar_custo" value="1" id="cCusto"><label class="form-check-label" for="cCusto">Atualizar o custo do produto para o preço desta compra</label></div>
<?php modal_foot('Registrar compra'); delete_modal('Excluir compra? A entrada de estoque dela será desfeita.'); ?>
<script>
const PROD = <?= json_encode($produtos, JSON_UNESCAPED_UNICODE) ?>;
const rows = document.getElementById('compraRows'), totEl = document.getElementById('compraTotal');
const fmt = v => Number(v).toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
function calc() {
  let s = 0;
  rows.querySelectorAll('.item').forEach(r => { s += (+r.querySelector('[name="q[]"]').value || 0) * (+r.querySelector('[name="v[]"]').value || 0); });
  totEl.textContent = fmt(s);
}
function addRow() {
  const el = document.createElement('div'); el.className = 'row g-2 border rounded-3 p-2 mb-2 mx-0 item';
  el.innerHTML = '<div class="col-12"><select class="form-select" name="p[]" aria-label="Produto vinculado"><option value="">Item avulso ou insumo (sem produto)</option>' +
    PROD.map(p => '<option value="' + p.id + '"></option>').join('') + '</select></div>' +
    '<div class="col-12"><input class="form-control" name="d[]" placeholder="Descrição do item" aria-label="Descrição do item" maxlength="160"></div>' +
    '<div class="col-5"><input class="form-control" name="q[]" type="number" min="1" value="1" placeholder="Qtd" aria-label="Quantidade"></div>' +
    '<div class="col-5"><input class="form-control" name="v[]" type="number" min="0" step="0.01" placeholder="Valor unit." aria-label="Valor unitário pago"></div>' +
    '<div class="col-2 d-flex justify-content-end"><button type="button" class="btn btn-icon" aria-label="Remover item"><i class="bi bi-trash" aria-hidden="true"></i></button></div>';
  const sel = el.querySelector('select');
  PROD.forEach((p, i) => { sel.options[i + 1].textContent = p.nome; });   // nomes como texto (sem HTML)
  sel.onchange = () => {
    const p = PROD.find(x => x.id == sel.value); if (!p) return;
    el.querySelector('[name="d[]"]').value = p.nome;
    const v = el.querySelector('[name="v[]"]'); if (!v.value) v.value = p.valor_custo;
    calc();
  };
  el.querySelector('button').onclick = () => { el.remove(); calc(); };
  el.oninput = calc;
  rows.appendChild(el); calc();
}
document.getElementById('addItem').onclick = addRow;
document.getElementById('mCompra').addEventListener('show.bs.modal', () => setTimeout(() => { rows.innerHTML = ''; addRow(); calc(); }));
</script>
<?php page_end();
