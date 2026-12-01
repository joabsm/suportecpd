<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/whats.php';
require_once __DIR__ . '/includes/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('acao') === 'estoque_set') {            // contagem de estoque (chamada pelo JavaScript)
        header('Content-Type: application/json; charset=utf-8');
        $n = max(0, (int)post('valor'));
        $pdo->prepare('UPDATE produtos SET estoque=? WHERE id=?')->execute([$n, (int)post('id')]);
        echo json_encode(['ok' => true, 'estoque' => $n]);
        exit;
    }
    go('scanner.php');
}
$clientes = $pdo->query('SELECT id, nome FROM clientes ORDER BY nome')->fetchAll();

page_start('Scanner', 'scanner');
?>
<h1 class="mb-3">Scanner</h1>
<div class="btn-group w-100 mb-3" role="group" aria-label="O que você quer fazer">
  <button type="button" class="btn btn-outline-primary active" data-modo="consultar" aria-pressed="true"><i class="bi bi-search" aria-hidden="true"></i> Consultar</button>
  <button type="button" class="btn btn-outline-primary" data-modo="vender" aria-pressed="false"><i class="bi bi-cart3" aria-hidden="true"></i> Vender</button>
  <button type="button" class="btn btn-outline-primary" data-modo="cadastrar" aria-pressed="false"><i class="bi bi-plus-circle" aria-hidden="true"></i> Cadastrar</button>
</div>
<p class="text-secondary small" id="dica">Escaneie um produto para ver o preço e conferir ou ajustar o estoque.</p>
<div class="row g-3">
  <div class="col-lg-5"><div class="cardx">
    <div id="view" class="mb-2"></div>
    <div class="alert alert-warning" id="camMsg" role="alert" hidden></div>
    <button type="button" class="btn btn-primary w-100 mb-3" id="btnCam"><i class="bi bi-camera" aria-hidden="true"></i> <span>Abrir câmera</span></button>
    <button type="button" class="btn btn-outline-secondary w-100 mb-3" id="btnTroca" hidden><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Trocar câmera (se a imagem estiver aberta demais, toque aqui)</button>
    <label class="form-label" for="manual">Ou digite o código / use o leitor USB ou Bluetooth</label>
    <div class="input-group"><input class="form-control" id="manual" inputmode="numeric" autocomplete="off" placeholder="Código de barras"><button type="button" class="btn btn-outline-primary" id="btnOk">OK</button></div>
    <div class="small mt-2" id="status" role="status" aria-live="polite"></div>
  </div></div>
  <div class="col-lg-7">
    <div class="cardx mb-3" id="res" aria-live="polite"><p class="text-secondary mb-0">O resultado aparece aqui.</p></div>
    <div class="cardx" id="carrinho" hidden></div>
  </div>
</div>
<p class="text-secondary small mt-3">Ao cadastrar um produto pelo código de barras, o sistema tenta preencher nome, descrição e foto nas bases abertas e gratuitas Open Food Facts, Open Products Facts, Open Beauty Facts e Open Pet Food Facts. Elas cobrem sobretudo alimentos, cosméticos e alguns produtos gerais; se o código não existir lá, o cadastro é manual.</p>

<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script src="assets/scanner.js"></script>
<script>
const CSRF = '<?= csrf() ?>', CLIENTES = <?= json_encode($clientes, JSON_UNESCAPED_UNICODE) ?>, FORMAS = <?= json_encode(FORMAS) ?>;
const $ = s => document.querySelector(s);
const money = v => Number(v).toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
const h = (tag, props = {}, ...kids) => {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) { if (k === 'class') e.className = v; else if (k.startsWith('on')) e[k] = v; else e.setAttribute(k, v); }
  kids.flat().forEach(c => e.append(c));
  return e;
};
const DICAS = {
  consultar: 'Escaneie um produto para ver o preço e conferir ou ajustar o estoque.',
  vender: 'Cada leitura adiciona o produto à venda. Escaneie de novo para somar mais uma unidade.',
  cadastrar: 'Escaneie o código de um produto novo: o cadastro abre já preenchido, quando o código existir na base.'
};
let modo = 'consultar', leitor = null;
const cart = new Map();
const res = $('#res'), status = $('#status');

document.querySelectorAll('[data-modo]').forEach(b => b.onclick = () => {
  modo = b.dataset.modo;
  document.querySelectorAll('[data-modo]').forEach(x => { x.classList.toggle('active', x === b); x.setAttribute('aria-pressed', x === b); });
  $('#dica').textContent = DICAS[modo];
  $('#carrinho').hidden = modo !== 'vender';
  res.replaceChildren(h('p', {class: 'text-secondary mb-0'}, 'O resultado aparece aqui.'));
  if (modo === 'vender') renderCarrinho();
});

async function onCode(cod) {
  cod = cod.trim(); if (!cod) return;
  status.textContent = 'Buscando ' + cod + '…';
  let j;
  try { j = await (await fetch('api_produto.php?codigo=' + encodeURIComponent(cod))).json(); }
  catch (e) { status.textContent = 'Não foi possível consultar agora.'; return; }
  status.textContent = '';
  if (modo === 'cadastrar') {
    if (j.local) { mostrarProduto(j.local, 'Este código já está cadastrado.'); return; }
    location.href = 'produtos.php?novo=' + encodeURIComponent(cod); return;
  }
  if (!j.local) { naoEncontrado(cod); return; }
  if (modo === 'vender') adicionar(j.local); else mostrarProduto(j.local);
}

function naoEncontrado(cod) {
  res.replaceChildren(h('p', {class: 'mb-2'}, 'Código ', h('b', {}, cod), ' não está cadastrado.'),
    h('a', {class: 'btn btn-primary', href: 'produtos.php?novo=' + encodeURIComponent(cod)}, 'Cadastrar este produto'));
}

function mostrarProduto(p, aviso) {
  const inp = h('input', {class: 'form-control text-center', type: 'number', min: '0', value: String(p.estoque), 'aria-label': 'Contagem física do estoque', style: 'max-width:110px'});
  const msg = h('div', {class: 'small mt-2', role: 'status'});
  const ajustar = d => { inp.value = Math.max(0, (+inp.value || 0) + d); };
  const salvar = async () => {
    const fd = new FormData(); fd.append('csrf', CSRF); fd.append('acao', 'estoque_set'); fd.append('id', p.id); fd.append('valor', inp.value);
    try { const r = await (await fetch('scanner.php', {method: 'POST', body: fd})).json(); p.estoque = r.estoque; inp.value = r.estoque; msg.textContent = 'Estoque atualizado para ' + r.estoque + '.'; }
    catch (e) { msg.textContent = 'Não foi possível salvar.'; }
  };
  res.replaceChildren(
    aviso ? h('div', {class: 'alert alert-info py-2'}, aviso) : '',
    h('div', {class: 'd-flex gap-3 mb-3'},
      p.foto ? h('img', {class: 'arte-thumb', src: 'arte.php?produto=' + p.id, alt: ''}) : '',
      h('div', {},
        h('h2', {class: 'fs-5 mb-0'}, p.nome),
        h('div', {class: 'small text-secondary'}, [p.codigo_barras, p.fornecedor].filter(Boolean).join(' · ')),
        h('div', {class: 'fw-bold', style: 'color:var(--gold)'}, 'Venda ' + money(p.valor_venda) + ' · custo ' + money(p.valor_custo)))),
    h('div', {class: 'fw-bold mb-1'}, 'Estoque no sistema: ' + p.estoque),
    h('div', {class: 'd-flex flex-wrap align-items-center gap-2'},
      h('button', {class: 'btn btn-outline-secondary', type: 'button', 'aria-label': 'Diminuir contagem', onclick: () => ajustar(-1)}, '−'),
      inp,
      h('button', {class: 'btn btn-outline-secondary', type: 'button', 'aria-label': 'Aumentar contagem', onclick: () => ajustar(1)}, '+'),
      h('button', {class: 'btn btn-primary', type: 'button', onclick: salvar}, 'Salvar contagem')),
    msg,
    h('div', {class: 'd-flex flex-wrap gap-2 mt-3'},
      h('a', {class: 'btn btn-outline-primary', href: 'produtos.php?q=' + encodeURIComponent(p.codigo_barras || p.nome)}, 'Editar produto'),
      h('button', {class: 'btn btn-outline-success', type: 'button', onclick: () => { document.querySelector('[data-modo="vender"]').click(); adicionar(p); }}, 'Adicionar à venda')));
}

function adicionar(p) {
  const it = cart.get(p.id) || {p, q: 0};
  it.q++; cart.set(p.id, it);
  renderCarrinho();
  status.textContent = p.nome + ' adicionado.';
}

function renderCarrinho() {
  const box = $('#carrinho');
  let total = 0;
  const linhas = [...cart.values()].map(it => {
    total += it.q * it.p.valor_venda;
    const aviso = it.q > it.p.estoque ? h('div', {class: 'small text-danger'}, 'Estoque: ' + it.p.estoque + ' (insuficiente)') : '';
    return h('div', {class: 'li'},
      h('div', {}, h('b', {}, it.p.nome), h('div', {class: 'small text-secondary'}, money(it.p.valor_venda) + ' cada'), aviso),
      h('div', {class: 'd-flex align-items-center gap-1'},
        h('button', {class: 'btn btn-outline-secondary', type: 'button', 'aria-label': 'Diminuir quantidade de ' + it.p.nome, onclick: () => { if (--it.q < 1) cart.delete(it.p.id); renderCarrinho(); }}, '−'),
        h('span', {class: 'px-2 fw-bold'}, String(it.q)),
        h('button', {class: 'btn btn-outline-secondary', type: 'button', 'aria-label': 'Aumentar quantidade de ' + it.p.nome, onclick: () => { it.q++; renderCarrinho(); }}, '+'),
        h('button', {class: 'btn btn-icon', type: 'button', 'aria-label': 'Remover ' + it.p.nome, onclick: () => { cart.delete(it.p.id); renderCarrinho(); }}, h('i', {class: 'bi bi-trash', 'aria-hidden': 'true'}))));
  });
  const cli = h('select', {class: 'form-select', id: 'vCli', 'aria-label': 'Cliente'}, h('option', {value: ''}, 'Sem cadastro'), CLIENTES.map(c => { const o = h('option', {value: c.id}); o.textContent = c.nome; return o; }));
  const pag = h('select', {class: 'form-select', id: 'vPag', 'aria-label': 'Forma de pagamento'}, FORMAS.map(f => h('option', {}, f)));
  const fim = h('button', {class: 'btn btn-primary w-100', type: 'button', onclick: finalizar}, 'Finalizar venda');
  fim.disabled = !cart.size;
  box.replaceChildren(h('h2', {class: 'fs-6 fw-bold'}, 'Venda atual'),
    cart.size ? linhas : h('p', {class: 'text-secondary'}, 'Nenhum item ainda. Escaneie um produto.'),
    h('div', {class: 'fs-4 fw-bold my-2'}, 'Total: ' + money(total)),
    h('div', {class: 'row g-2 mb-2'}, h('div', {class: 'col-12 col-sm-6'}, cli), h('div', {class: 'col-12 col-sm-6'}, pag)), fim);
}

function finalizar() {
  const f = h('form', {method: 'post', action: 'vendas.php'});
  const add = (n, v) => f.append(h('input', {type: 'hidden', name: n, value: v}));
  add('csrf', CSRF); add('acao', 'salvar'); add('cliente_id', $('#vCli').value); add('forma_pagamento', $('#vPag').value);
  cart.forEach(it => { add('p[]', it.p.id); add('q[]', it.q); });
  document.body.append(f); f.submit();   // a página Vendas confere o estoque e registra
}

// Câmera
$('#btnCam').onclick = async () => {
  const btn = $('#btnCam'), txt = btn.querySelector('span'), msg = $('#camMsg');
  if (leitor) { await leitor.parar(); leitor = null; txt.textContent = 'Abrir câmera'; $('#btnTroca').hidden = true; return; }
  msg.hidden = true;
  leitor = new RainhaScanner.Leitor('view', onCode);
  try { await leitor.iniciar(); txt.textContent = 'Fechar câmera'; $('#btnTroca').hidden = leitor.cams.length < 2; }
  catch (e) { msg.textContent = RainhaScanner.msgErro(e); msg.hidden = false; leitor = null; }
};
$('#btnTroca').onclick = async () => { if (leitor) await leitor.trocar(); };
// Digitação ou leitor USB/Bluetooth (termina com Enter)
const manual = $('#manual');
const enviar = () => { const c = manual.value; manual.value = ''; onCode(c); };
manual.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); enviar(); } });
$('#btnOk').onclick = enviar;
if (matchMedia('(pointer:fine)').matches) manual.focus();   // no computador, o leitor USB já digita aqui
</script>
<?php page_end();
