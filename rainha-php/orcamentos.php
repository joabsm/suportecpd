<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/loja.php';

function orc_itens_post(): array {
    $d = (array)($_POST['d'] ?? []); $q = (array)($_POST['q'] ?? []); $v = (array)($_POST['v'] ?? []); $p = (array)($_POST['p'] ?? []);
    $out = [];
    foreach ($d as $i => $desc) {
        $desc = trim((string)$desc); $qt = (int)($q[$i] ?? 0);
        if ($desc === '' || $qt < 1) continue;
        $out[] = ['descricao' => mb_substr($desc, 0, 200), 'quantidade' => $qt, 'valor_unit' => max(0, (float)($v[$i] ?? 0)), 'produto_id' => (int)($p[$i] ?? 0) ?: null];
    }
    return $out;
}
function orc_badge(array $o): string {
    if ($o['status'] === 'Aberto' && $o['validade'] && $o['validade'] < date('Y-m-d')) return '<span class="badge text-bg-warning">Vencido</span>';
    $c = ['Aberto' => 'text-bg-secondary', 'Aprovado' => 'text-bg-success', 'Recusado' => 'text-bg-danger', 'Convertido' => 'text-bg-dark'][$o['status']];
    return '<span class="badge ' . $c . '">' . e($o['status']) . '</span>';
}
function st_btn(int $id, string $st, string $rotulo, string $cls): string {
    return '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="acao" value="status"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="status" value="' . $st . '"><button class="btn btn-sm ' . $cls . '">' . $rotulo . '</button></form>';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)post('id');
    $a = post('acao');
    if ($a === 'salvar') {
        $nome = post('cliente_nome');
        $itens = orc_itens_post();
        if ($nome === '' || !$itens) { flash('Informe o cliente e ao menos um item com descrição e quantidade.', 'danger'); go('orcamentos.php'); }
        if ($id) {
            $st = $pdo->prepare('SELECT status FROM orcamentos WHERE id=?'); $st->execute([$id]);
            if ($st->fetchColumn() === 'Convertido') { flash('Orçamento já convertido em pedido não pode ser editado.', 'danger'); go('orcamentos.php'); }
        }
        $sub = array_sum(array_map(fn($i) => $i['quantidade'] * $i['valor_unit'], $itens));
        $dv = max(0, (float)post('desconto'));
        $desc = round(min(post('desconto_tipo') === '%' ? $sub * min($dv, 100) / 100 : $dv, $sub), 2);   // guardado sempre em R$
        $c = $pdo->prepare('SELECT id FROM clientes WHERE nome=? LIMIT 1'); $c->execute([$nome]);
        $v = [$c->fetchColumn() ?: null, $nome, post('validade') ?: null, $desc, post('observacoes')];
        $ids = $pdo->query('SELECT id FROM produtos')->fetchAll(PDO::FETCH_COLUMN);
        $pdo->beginTransaction();
        try {
            if ($id) {
                $pdo->prepare('UPDATE orcamentos SET cliente_id=?, cliente_nome=?, validade=?, desconto=?, observacoes=? WHERE id=?')->execute([...$v, $id]);
                $pdo->prepare('DELETE FROM orcamento_itens WHERE orcamento_id=?')->execute([$id]);
            } else {
                $pdo->prepare('INSERT INTO orcamentos (cliente_id, cliente_nome, validade, desconto, observacoes) VALUES (?,?,?,?,?)')->execute($v);
                $id = (int)$pdo->lastInsertId();
            }
            $ins = $pdo->prepare('INSERT INTO orcamento_itens (orcamento_id, produto_id, descricao, quantidade, valor_unit) VALUES (?,?,?,?,?)');
            foreach ($itens as $i) $ins->execute([$id, in_array($i['produto_id'], $ids) ? $i['produto_id'] : null, $i['descricao'], $i['quantidade'], $i['valor_unit']]);
            $pdo->commit();
            flash('Orçamento salvo.');
        } catch (Throwable $x) {
            $pdo->rollBack(); flash('Não foi possível salvar o orçamento.', 'danger');
        }
    } elseif ($a === 'status' && in_array(post('status'), ['Aberto', 'Aprovado', 'Recusado'], true)) {
        $pdo->prepare("UPDATE orcamentos SET status=? WHERE id=? AND status <> 'Convertido'")->execute([post('status'), $id]);
        flash('Status atualizado.');
    } elseif ($a === 'converter') {
        $pdo->beginTransaction();
        try {
            $s = $pdo->prepare('SELECT * FROM orcamentos WHERE id=? FOR UPDATE'); $s->execute([$id]);
            if (!($o = $s->fetch())) throw new RuntimeException('Orçamento não encontrado.');
            if ($o['status'] === 'Convertido') throw new RuntimeException('Este orçamento já virou pedido.');
            $s = $pdo->prepare('SELECT * FROM orcamento_itens WHERE orcamento_id=? ORDER BY id'); $s->execute([$id]);
            $it = $s->fetchAll();
            $sub = array_sum(array_map(fn($i) => $i['quantidade'] * $i['valor_unit'], $it));
            $desc = min((float)$o['desconto'], $sub);
            $total = max(0, $sub - $desc);
            $texto = trim((string)$o['observacoes']) !== '' ? 'Obs.: ' . trim($o['observacoes']) : '';   // os itens vão para a lista de produtos do pedido
            // o estoque só baixa quando o pedido for ENTREGUE; aqui só avisamos se hoje não cobre
            $precisa = [];
            foreach ($it as $i) if ($i['produto_id']) $precisa[$i['produto_id']] = ($precisa[$i['produto_id']] ?? 0) + $i['quantidade'];
            $falta = [];
            $q = $pdo->prepare('SELECT nome, estoque FROM produtos WHERE id=?');
            foreach ($precisa as $pid => $n) { $q->execute([$pid]); if (($pr = $q->fetch()) && $n > $pr['estoque']) $falta[] = $pr['nome'] . ' (precisa de ' . $n . ', tem ' . $pr['estoque'] . ')'; }
            $aviso = $falta ? ' Atenção: o estoque de hoje não cobre: ' . implode('; ', $falta) . '.' : '';
            $pdo->prepare('INSERT INTO pedidos (cliente_id, cliente_nome, descricao, valor, desconto) VALUES (?,?,?,?,?)')
                ->execute([$o['cliente_id'], $o['cliente_nome'], $texto, $total, $desc]);
            $novo = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO pedido_itens (pedido_id, produto_id, descricao, quantidade, valor_unit) VALUES (?,?,?,?,?)');
            foreach ($it as $i) $ins->execute([$novo, $i['produto_id'], $i['descricao'], $i['quantidade'], $i['valor_unit']]);
            $pdo->prepare("UPDATE orcamentos SET status='Convertido', pedido_id=? WHERE id=?")->execute([$novo, $id]);
            $pdo->commit();
            flash("Orçamento convertido no pedido #$novo.$aviso");
        } catch (RuntimeException $x) {
            $pdo->rollBack(); flash($x->getMessage(), 'danger');
        } catch (Throwable $x) {
            $pdo->rollBack(); flash('Não foi possível converter o orçamento.', 'danger');
        }
    } elseif ($a === 'excluir') {
        $pdo->prepare('DELETE FROM orcamentos WHERE id=?')->execute([$id]);
        flash('Orçamento excluído.');
    }
    go('orcamentos.php');
}
$lista = $pdo->query('SELECT o.*, (SELECT COALESCE(SUM(i.quantidade * i.valor_unit),0) FROM orcamento_itens i WHERE i.orcamento_id = o.id) AS subtotal
    FROM orcamentos o ORDER BY o.id DESC LIMIT 200')->fetchAll();
$itens = [];
foreach ($pdo->query('SELECT orcamento_id, produto_id, descricao, quantidade, valor_unit FROM orcamento_itens ORDER BY id') as $i)
    $itens[$i['orcamento_id']][] = ['descricao' => $i['descricao'], 'quantidade' => (int)$i['quantidade'], 'valor_unit' => $i['valor_unit'], 'produto_id' => $i['produto_id']];
try { $produtos = $pdo->query('SELECT id, nome, estoque, valor_venda, foto, preco_promo, promo_ate FROM produtos ORDER BY nome')->fetchAll(); }
catch (Throwable) { $produtos = $pdo->query('SELECT id, nome, estoque, valor_venda, foto FROM produtos ORDER BY nome')->fetchAll(); }
foreach ($produtos as &$pp0) {   // promoção de Minha loja: vale também no pedido/orçamento feito aqui (enquanto estiver no prazo)
    $pl = preco_loja($pp0);
    $pp0['valor_venda'] = $pl['preco']; $pp0['de'] = $pl['de']; $pp0['ate'] = $pl['ate'];
    unset($pp0['preco_promo'], $pp0['promo_ate']);
} unset($pp0);
foreach ($produtos as &$pr) { $pr['foto'] = $pr['foto'] ? substr($pr['foto'], 0, 8) : null; $pr['id'] = (int)$pr['id']; } unset($pr);
$clientes = $pdo->query('SELECT id, nome, telefone, foto FROM clientes ORDER BY nome')->fetchAll();
foreach ($clientes as &$cl) { $cl['foto'] = $cl['foto'] ? substr($cl['foto'], 0, 8) : null; $cl['id'] = (int)$cl['id']; } unset($cl);

page_start('Orçamentos', 'orcamentos');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Orçamentos</h1>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mOrc"><i class="bi bi-plus-lg" aria-hidden="true"></i> Novo orçamento</button>
</div>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Nº</th><th>Cliente</th><th>Validade</th><th>Total</th><th>Status</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($lista as $o): $total = max(0, $o['subtotal'] - $o['desconto']); $conv = $o['status'] === 'Convertido'; ?>
    <tr><td data-label="Nº">#<?= (int)$o['id'] ?></td><td data-label="Cliente"><b><?= e($o['cliente_nome']) ?></b></td><td data-label="Validade"><?= dt($o['validade']) ?></td>
      <td data-label="Total"><b><?= brl($total) ?></b></td><td data-label="Status"><?= orc_badge($o) ?><?= $conv && $o['pedido_id'] ? ' <small class="text-secondary">pedido #' . (int)$o['pedido_id'] . '</small>' : '' ?></td>
      <td class="ac-cell"><div class="d-flex flex-wrap justify-content-end align-items-center gap-1">
        <?php if ($o['status'] === 'Aberto') echo st_btn((int)$o['id'], 'Aprovado', 'Aprovar', 'btn-outline-success') . st_btn((int)$o['id'], 'Recusado', 'Recusar', 'btn-outline-danger');
              elseif (!$conv) echo st_btn((int)$o['id'], 'Aberto', 'Reabrir', 'btn-outline-secondary'); ?>
        <a class="btn btn-icon" href="orcamento_ver.php?id=<?= (int)$o['id'] ?>" aria-label="Ver e imprimir orçamento #<?= (int)$o['id'] ?>"><i class="bi bi-printer" aria-hidden="true"></i></a>
        <?php if (!$conv): ?>
          <button class="btn btn-icon" aria-label="Editar orçamento #<?= (int)$o['id'] ?>" data-bs-toggle="modal" data-bs-target="#mOrc" data-json="<?= js($o + ['itens' => $itens[$o['id']] ?? []]) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button>
          <form method="post" class="d-inline" onsubmit="return confirm('Converter este orçamento em pedido?')"><?= csrf_field() ?><input type="hidden" name="acao" value="converter"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn-icon" aria-label="Converter orçamento #<?= (int)$o['id'] ?> em pedido"><i class="bi bi-arrow-right-circle" aria-hidden="true"></i></button></form>
        <?php endif; ?>
        <button class="btn btn-icon" aria-label="Excluir orçamento #<?= (int)$o['id'] ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $o['id']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
      </div></td></tr>
  <?php endforeach; if (!$lista) echo '<tr><td colspan="6" class="text-secondary p-3">Nenhum orçamento ainda.</td></tr>'; ?>
  </tbody></table></div>

<?php modal_head('mOrc', 'Novo orçamento', 'Editar orçamento'); ?>
  <div class="row g-3 mb-3">
    <div class="col-12 col-sm-7"><label class="form-label" id="oCliLb">Cliente</label>
      <input type="hidden" id="oCli" name="cliente_nome">
      <button type="button" class="sel-campo" id="oCliBtn" aria-labelledby="oCliLb oCliTxt"><span id="oCliAv"></span><span class="sel-txt" id="oCliTxt"></span><i class="bi bi-search text-secondary" aria-hidden="true"></i></button></div>
    <div class="col-12 col-sm-5"><label class="form-label" for="oVal">Válido até</label><input class="form-control" id="oVal" name="validade" type="date"></div>
  </div>
  <h3 class="fs-6 fw-bold">Itens</h3>
  <div id="orcRows"></div>
  <div class="d-flex flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-outline-primary" id="addProd"><i class="bi bi-grid" aria-hidden="true"></i> Escolher produtos</button>
    <button type="button" class="btn btn-outline-secondary" id="addLinha"><i class="bi bi-plus-lg" aria-hidden="true"></i> Item personalizado</button>
  </div>
  <div class="row g-3 mb-3">
    <div class="col-7"><label class="form-label" for="oDesc">Desconto</label>
      <div class="input-group"><input class="form-control" id="oDesc" name="desconto" type="number" min="0" step="0.01" value="0" inputmode="decimal">
        <select class="form-select flex-grow-0" style="width:5.5rem" name="desconto_tipo" id="oDescTipo" aria-label="Tipo do desconto"><option value="R$">R$</option><option value="%">%</option></select></div></div>
    <div class="col-5"><div class="form-label">Total</div><div class="fs-4 fw-bold" id="orcTotal" aria-live="polite">R$ 0,00</div></div>
  </div>
  <div><label class="form-label" for="oObs">Observações <span class="text-secondary fw-normal">(prazo, forma de pagamento…)</span></label><textarea class="form-control" id="oObs" name="observacoes" rows="3"></textarea></div>
<?php modal_foot(); delete_modal('Excluir orçamento?'); ?>
<script src="assets/seletor.js?v=<?= e(is_file(__DIR__ . '/VERSION') ? trim((string)file_get_contents(__DIR__ . '/VERSION')) : '0') ?>"></script>
<script>
const PROD = <?= json_encode($produtos, JSON_UNESCAPED_UNICODE) ?>;
const CLIS = <?= json_encode($clientes, JSON_UNESCAPED_UNICODE) ?>;
const rows = document.getElementById('orcRows'), totEl = document.getElementById('orcTotal'), descEl = document.getElementById('oDesc'), tipoEl = document.getElementById('oDescTipo');
const fmt = v => Number(v).toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
function calc() {
  let s = 0;
  rows.querySelectorAll('.item').forEach(r => { s += (+r.querySelector('[name="q[]"]').value || 0) * (+r.querySelector('[name="v[]"]').value || 0); });
  const d = Math.max(0, +descEl.value || 0), desc = Math.min(s, tipoEl.value === '%' ? s * Math.min(d, 100) / 100 : d);
  totEl.textContent = fmt(Math.max(0, s - desc));
}
function addRow(d = {}) {
  const el = document.createElement('div'); el.className = 'row g-2 mb-2 item align-items-center';
  el.innerHTML = '<input type="hidden" name="p[]">' +
    '<div class="col-12 col-md-5 d-flex align-items-center gap-2"><span class="thumb"></span><input class="form-control" name="d[]" placeholder="Descrição" aria-label="Descrição do item" maxlength="200"></div>' +
    '<div class="col-4 col-md-2"><input class="form-control" name="q[]" type="number" min="1" value="1" placeholder="Qtd" aria-label="Quantidade"></div>' +
    '<div class="col-5 col-md-3"><input class="form-control" name="v[]" type="number" min="0" step="0.01" placeholder="Valor unit." aria-label="Valor unitário"></div>' +
    '<div class="col-3 col-md-2 d-flex justify-content-end"><button type="button" class="btn btn-icon" aria-label="Remover item"><i class="bi bi-trash" aria-hidden="true"></i></button></div>';
  const prod = PROD.find(x => x.id == d.produto_id) || null;
  el.querySelector('[name="p[]"]').value = prod ? prod.id : '';
  el.querySelector('.thumb').innerHTML = prod ? RainhaSel.miniProduto(prod, 44) : '<span class="pt pt-vazio" style="width:44px;height:44px" title="Item personalizado"><i class="bi bi-pencil-square"></i></span>';
  el.querySelector('[name="d[]"]').value = d.descricao ?? '';
  el.querySelector('[name="q[]"]').value = d.quantidade ?? 1;
  el.querySelector('[name="v[]"]').value = d.valor_unit ?? '';
  el.querySelector('button').onclick = () => { el.remove(); calc(); };
  el.oninput = calc;
  rows.appendChild(el); calc();
}
function qtdDoProduto(id) { let n = 0; rows.querySelectorAll('.item').forEach(r => { if (r.querySelector('[name="p[]"]').value == id) n += +r.querySelector('[name="q[]"]').value || 0; }); return n; }
function adicionarProduto(p) {   // tocar de novo no mesmo produto soma 1 na quantidade
  const vazio = [...rows.querySelectorAll('.item')];
  if (vazio.length === 1 && !vazio[0].querySelector('[name="d[]"]').value && !vazio[0].querySelector('[name="v[]"]').value) vazio[0].remove();   // tira a linha em branco inicial
  const linha = [...rows.querySelectorAll('.item')].find(r => r.querySelector('[name="p[]"]').value == p.id);
  if (linha) { const q = linha.querySelector('[name="q[]"]'); q.value = (+q.value || 0) + 1; calc(); }
  else addRow({descricao: p.nome, quantidade: 1, valor_unit: p.valor_venda, produto_id: p.id});
}
const modalOrc = document.getElementById('mOrc'), hostOrc = modalOrc.querySelector('.modal-content');
document.getElementById('addLinha').onclick = () => addRow();
document.getElementById('addProd').onclick = () => RainhaSel.escolherProdutos(hostOrc, PROD, {qtd: qtdDoProduto, adicionar: adicionarProduto});
descEl.oninput = calc; tipoEl.onchange = calc;
const oCli = document.getElementById('oCli'), oCliBtn = document.getElementById('oCliBtn');
function mostrarCliente() {
  const nome = oCli.value.trim(), c = CLIS.find(x => x.nome.toLowerCase() === nome.toLowerCase());
  document.getElementById('oCliAv').innerHTML = nome ? RainhaSel.avatar(c || {nome, id: 0}, 40) : '<span class="av av-ini" style="width:40px;height:40px;--h:330"><i class="bi bi-person"></i></span>';
  document.getElementById('oCliTxt').innerHTML = nome ? '<b></b><small></small>' : '<span class="vazio">Buscar cliente…</span>';
  if (nome) { document.querySelector('#oCliTxt b').textContent = nome; document.querySelector('#oCliTxt small').textContent = c ? (c.telefone || 'Cliente cadastrado') : 'Sem cadastro'; }
}
oCliBtn.onclick = () => RainhaSel.escolherCliente(hostOrc, CLIS, oCli.value, c => { oCli.value = c.nome; mostrarCliente(); });
modalOrc.querySelector('form').addEventListener('submit', ev => { if (!oCli.value.trim()) { ev.preventDefault(); oCliBtn.click(); } });
modalOrc.addEventListener('show.bs.modal', ev => {
  const rt = ev.relatedTarget, d = rt && rt.dataset.json ? JSON.parse(rt.dataset.json) : null;
  setTimeout(() => { // depois do preenchimento padrão dos campos
    rows.innerHTML = '';
    (d && d.itens && d.itens.length ? d.itens : [{}]).forEach(addRow);
    if (!d) document.getElementById('oVal').value = '<?= date('Y-m-d', strtotime('+7 days')) ?>';
    tipoEl.value = 'R$'; mostrarCliente(); calc();
  });
});
</script>
<?php page_end();
