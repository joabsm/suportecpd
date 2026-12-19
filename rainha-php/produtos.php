<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require __DIR__ . '/includes/arte.php';
require_once __DIR__ . '/includes/codigo.php';
require_once __DIR__ . '/includes/provas.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)post('id');
    if (post('acao') === 'salvar') {
        if (post('nome') === '') { flash('Informe o nome do produto.', 'danger'); go('produtos.php'); }
        $cod = trim((string)preg_replace('/[^0-9A-Za-z._\- ]/', '', post('codigo_barras'))) ?: null;
        if ($cod) {
            $q = $pdo->prepare('SELECT nome FROM produtos WHERE codigo_barras=? AND id<>?'); $q->execute([$cod, $id]);
            if ($outro = $q->fetchColumn()) { flash("O código $cod já está cadastrado em: $outro.", 'danger'); go('produtos.php'); }
        }
        $antiga = null;
        $credito = null; $falhaFoto = false;
        if ($id) { $q = $pdo->prepare('SELECT foto, foto_credito FROM produtos WHERE id=?'); $q->execute([$id]); $row = $q->fetch(); $antiga = $row['foto'] ?? null; $credito = $row['foto_credito'] ?? null; }
        $foto = $antiga;
        try {
            if (!empty($_FILES['foto']['name'])) { $foto = arte_salvar($_FILES['foto']); $credito = null; }                 // foto própria: sem crédito
            elseif ($antiga && post('foto_remover') === '1') { $foto = null; $credito = null; }
            elseif (post('foto_web') !== '') {                                                                          // foto escolhida na internet (Pixabay)
                if ($novaFoto = foto_pixabay(post('foto_web'))) { $foto = $novaFoto; $credito = null; }                 // licença do Pixabay: sem crédito obrigatório
                else $falhaFoto = true;
            }
            elseif (!$antiga && post('foto_url') !== '') $foto = foto_externa(post('foto_url'));   // foto sugerida pela busca automática
        } catch (RuntimeException $x) { flash($x->getMessage(), 'danger'); go('produtos.php'); }
        $extrasNovas = [];   // fotos extras enviadas agora
        try { foreach (arquivos_enviados('fotos_extra') as $fa) $extrasNovas[] = arte_salvar($fa); }
        catch (RuntimeException $x) { foreach ($extrasNovas as $n0) arte_apagar($n0); if ($foto && $foto !== $antiga) arte_apagar($foto); flash($x->getMessage(), 'danger'); go('produtos.php'); }
        $fid = (int)post('fornecedor_id');
        if ($fid) { $q = $pdo->prepare('SELECT COUNT(*) FROM fornecedores WHERE id=?'); $q->execute([$fid]); if (!$q->fetchColumn()) $fid = 0; }
        $v = [post('nome'), max(0, (int)post('estoque')), max(0, (float)post('valor_custo')), max(0, (float)post('valor_venda')), mb_substr(post('descricao'), 0, 200), $foto, post('no_catalogo') === '0' ? 0 : 1, $fid ?: null, $cod, $credito, mb_substr(trim(post('detalhes')), 0, 1500) ?: null, mb_substr(trim(post('categoria')), 0, 40) ?: null];
        if ($id) $pdo->prepare('UPDATE produtos SET nome=?, estoque=?, valor_custo=?, valor_venda=?, descricao=?, foto=?, no_catalogo=?, fornecedor_id=?, codigo_barras=?, foto_credito=?, detalhes=?, categoria=? WHERE id=?')->execute([...$v, $id]);
        else { $pdo->prepare('INSERT INTO produtos (nome, estoque, valor_custo, valor_venda, descricao, foto, no_catalogo, fornecedor_id, codigo_barras, foto_credito, detalhes, categoria) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute($v); $id = (int)$pdo->lastInsertId(); }
        if ($antiga && $antiga !== $foto) arte_apagar($antiga);
        // fotos extras: remove as marcadas e acrescenta as novas (até o limite)
        $sobra = 0;
        try {
            $rem = (array)($_POST['foto_extra_remover'] ?? []);
            foreach (produto_fotos($pdo, $id) as $fx) if (!empty($rem[$fx['id']])) { $pdo->prepare('DELETE FROM produto_fotos WHERE id = ? AND produto_id = ?')->execute([$fx['id'], $id]); arte_apagar($fx['arquivo']); }
            $tem = count(produto_fotos($pdo, $id));
            foreach ($extrasNovas as $n0) { if ($tem >= PRODUTO_FOTOS_MAX) { arte_apagar($n0); $sobra++; continue; } produto_foto_adicionar($pdo, $id, $n0); $tem++; }
        } catch (Throwable) { foreach ($extrasNovas as $n0) arte_apagar($n0); $sobra = count($extrasNovas); }
        if ($sobra) flash('Produto salvo. ' . $sobra . ' foto(s) extra(s) não entraram: o limite é ' . PRODUTO_FOTOS_MAX . ' fotos extras por produto.', 'warning');
        if ($falhaFoto) flash('Produto salvo, mas não foi possível baixar a foto escolhida. Tente de novo ou envie a sua foto.', 'warning');
        elseif (!$sobra) flash('Produto salvo.');
    } elseif (post('acao') === 'excluir') {
        $q = $pdo->prepare('SELECT foto FROM produtos WHERE id=?'); $q->execute([$id]);
        arte_apagar($q->fetchColumn() ?: null);
        foreach (produto_fotos($pdo, $id) as $fx) arte_apagar($fx['arquivo']);
        $pdo->prepare('DELETE FROM produtos WHERE id=?')->execute([$id]);
        flash('Produto excluído. O histórico de vendas foi mantido.');
    }
    go('produtos.php');
}
$q = trim($_GET['q'] ?? '');
$s = $pdo->prepare('SELECT p.*, f.nome AS fornecedor FROM produtos p LEFT JOIN fornecedores f ON f.id = p.fornecedor_id WHERE (p.nome LIKE ? OR p.codigo_barras LIKE ?) ORDER BY p.nome');
$s->execute(["%$q%", "%$q%"]);
$lista = $s->fetchAll();
$extras = produto_fotos_todas($pdo);

try { $categorias = $pdo->query("SELECT DISTINCT categoria FROM produtos WHERE categoria IS NOT NULL AND categoria <> '' ORDER BY categoria")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable) { $categorias = []; }
$fornecedores = $pdo->query('SELECT id, nome FROM fornecedores ORDER BY nome')->fetchAll();

page_start('Produtos', 'produtos');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Produtos</h1>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mProd"><i class="bi bi-plus-lg" aria-hidden="true"></i> Novo produto</button>
</div>
<form class="mb-3"><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Buscar produto" aria-label="Buscar produto"></form>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Produto</th><th>Fornecedor</th><th>Estoque</th><th>Custo</th><th>Venda</th><th>Lucro</th><th>Margem</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($lista as $p): ?>
    <?php $ex = $extras[(int)$p['id']] ?? []; ?>
    <tr><td data-label="Produto"><div class="d-flex align-items-center gap-2">
        <?php if ($p['foto']): ?><img class="prod-mini" src="arte.php?produto=<?= (int)$p['id'] ?>&amp;mini=1&amp;v=<?= e(substr($p['foto'], 0, 8)) ?>" alt="" width="44" height="44" loading="lazy"><?php else: ?><span class="prod-mini" aria-hidden="true"><i class="bi bi-image"></i></span><?php endif; ?>
        <span><b><?= e($p['nome']) ?></b><?= $p['codigo_barras'] ? '<br><small class="text-secondary">' . e($p['codigo_barras']) . '</small>' : '' ?><?= $ex ? '<br><small class="text-secondary"><i class="bi bi-images" aria-hidden="true"></i> +' . count($ex) . ' foto' . (count($ex) > 1 ? 's' : '') . '</small>' : '' ?></span></div></td><td data-label="Fornecedor"><?= e($p['fornecedor'] ?? '—') ?></td>
      <td data-label="Estoque"><?= (int)$p['estoque'] ?><?= $p['estoque'] <= 5 ? ' <span class="badge text-bg-danger">Baixo</span>' : '' ?></td>
      <td data-label="Custo"><?= brl($p['valor_custo']) ?></td><td data-label="Venda"><?= brl($p['valor_venda']) ?></td>
      <?php $lucro = $p['valor_venda'] - $p['valor_custo']; ?>
      <td data-label="Lucro"><span class="fw-semibold <?= $lucro < 0 ? 'text-danger' : '' ?>"><?= $lucro < 0 ? '− ' : '' ?><?= brl(abs($lucro)) ?></span></td>
      <td data-label="Margem"><?= $p['valor_venda'] > 0 ? round(($p['valor_venda'] - $p['valor_custo']) / $p['valor_venda'] * 100) : 0 ?>%</td>
      <td class="text-nowrap text-end ac-cell">
        <button class="btn btn-icon" aria-label="Editar <?= e($p['nome']) ?>" data-bs-toggle="modal" data-bs-target="#mProd" data-json="<?= js($p + ['fotos_extra' => array_map(fn($x) => ['id' => $x['id'], 'v' => substr($x['arquivo'], 0, 8)], $ex)]) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button>
        <button class="btn btn-icon" aria-label="Excluir <?= e($p['nome']) ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $p['id']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
      </td></tr>
  <?php endforeach; if (!$lista) echo '<tr><td colspan="8" class="text-secondary p-3">Nenhum produto encontrado.</td></tr>'; ?>
  </tbody></table></div>

<?php modal_head('mProd', 'Novo produto', 'Editar produto', 'salvar', 'modal-lg'); ?>
  <div class="mb-3"><div class="form-label" id="galT">Galeria de fotos <span class="text-secondary fw-normal">(clique ou arraste as imagens para cada espaço · JPG, PNG ou WEBP até 5 MB)</span></div>
    <div class="gal" id="gal" aria-labelledby="galT">
      <div class="gal-principal" id="galP">
        <img id="galPImg" alt="Foto principal do produto" hidden>
        <div class="gal-vazio" aria-hidden="true"><svg viewBox="0 0 24 24" width="30" height="30" aria-hidden="true"><path d="M12 15V4m0 0L7.5 8.5M12 4l4.5 4.5M5 14v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" fill="none"/></svg><b>FOTO PRINCIPAL</b><span>Arraste aqui ou clique para selecionar</span></div>
        <input id="pFoto" name="foto" type="file" accept="image/jpeg,image/png,image/webp" aria-label="Foto principal: arraste aqui ou clique para selecionar" data-zona="nao">
        <span class="gal-tag" id="galPTag" hidden>Principal</span>
        <button type="button" class="gal-x" id="galPX" hidden aria-label="Tirar a foto principal"><svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M3.5 3.5l9 9m0-9l-9 9" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" fill="none"/></svg></button>
      </div>
      <div class="gal-extras" id="galExtras" role="list" aria-label="Mais fotos (até <?= PRODUTO_FOTOS_MAX ?>)"></div>
    </div>
    <input type="checkbox" class="d-none" name="foto_remover" value="1" id="galPRem" tabindex="-1" aria-hidden="true">
    <div id="galRemovidas" hidden></div>
    <input id="pFotosExtra" name="fotos_extra[]" type="file" accept="image/jpeg,image/png,image/webp" multiple hidden data-zona="nao">
    <input id="galAdd" type="file" accept="image/jpeg,image/png,image/webp" multiple hidden data-zona="nao" tabindex="-1">
    <div class="form-text" id="galMsg" role="status">A principal aparece na lista e na loja; as outras (até <?= PRODUTO_FOTOS_MAX ?>) aparecem no detalhe do produto (outro ângulo, em uso, outra cor).</div>
    <div id="fotoAtual" hidden></div>
    <div class="form-text" id="fotoAtualCred"></div>
    <div class="mt-2">
      <button type="button" class="btn btn-outline-primary btn-sm" id="btnFotos"><i class="bi bi-images" aria-hidden="true"></i> Buscar foto principal na internet pelo nome</button>
      <div class="form-text" id="fotosMsg" role="status"></div>
      <div class="row g-2 mt-1" id="fotosGrid"></div>
      <input type="hidden" name="foto_web" id="fotoOv"><input type="hidden" name="foto_credito" id="fotoCred">
    </div></div>
  <div class="mb-3"><label class="form-label" for="pCod">Código de barras <span class="text-secondary fw-normal">(opcional)</span></label>
    <div class="input-group">
      <input class="form-control" id="pCod" name="codigo_barras" inputmode="numeric" autocomplete="off" maxlength="30" aria-describedby="codInfo">
      <button type="button" class="btn btn-outline-primary" id="btnScan" aria-label="Escanear código com a câmera"><i class="bi bi-upc-scan" aria-hidden="true"></i></button>
      <button type="button" class="btn btn-outline-secondary" id="btnBuscar">Buscar dados</button>
    </div>
    <div class="form-text" id="codInfo" role="status"></div>
    <div id="scanBox" class="mt-2" hidden><div id="scanView"></div>
      <button type="button" class="btn btn-outline-secondary btn-sm mt-2" id="scanTroca" hidden><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Trocar câmera</button><div class="alert alert-warning mt-2 mb-0" id="scanMsg" role="alert" hidden></div></div>
    <input type="hidden" name="foto_url" id="fotoUrl"></div>
  <div class="mb-3"><label class="form-label" for="pNome">Nome do produto</label><input class="form-control" id="pNome" name="nome" required></div>
  <div class="mb-3"><label class="form-label" for="pEst">Estoque (unidades)</label><input class="form-control" id="pEst" name="estoque" type="number" min="0" step="1" value="0" required></div>
  <div class="row g-3">
    <div class="col-6"><label class="form-label" for="pCusto">Valor de custo (R$)</label><input class="form-control" id="pCusto" name="valor_custo" type="number" min="0" step="0.01" required></div>
    <div class="col-6"><label class="form-label" for="pVenda">Valor de venda (R$)</label><input class="form-control" id="pVenda" name="valor_venda" type="number" min="0" step="0.01" required></div>
  </div>
  <div class="my-3"><label class="form-label" for="pDescr">Descrição curta <span class="text-secondary fw-normal">(aparece no catálogo)</span></label><input class="form-control" id="pDescr" name="descricao" maxlength="200"></div>
  <div class="mb-3"><label class="form-label" for="pDet">Detalhes na loja <span class="text-secondary fw-normal">(opcional · aparece quando o cliente clica no produto)</span></label><textarea class="form-control" id="pDet" name="detalhes" rows="4" maxlength="1500" placeholder="Ex.: Caneca de porcelana 325 ml, vai ao micro-ondas. Personalização com nome, foto ou frase. Prazo: 3 a 5 dias úteis."></textarea></div>
  <div class="mb-3"><label class="form-label" for="pForn">Fornecedor <span class="text-secondary fw-normal">(opcional)</span></label>
    <select class="form-select" id="pForn" name="fornecedor_id"><option value="">Sem fornecedor</option><?php foreach ($fornecedores as $fo): ?><option value="<?= $fo['id'] ?>"><?= e($fo['nome']) ?></option><?php endforeach; ?></select></div>
  <div class="mb-3"><label class="form-label" for="pCateg">Categoria na loja <span class="text-secondary fw-normal">(opcional · cria os filtros da vitrine, ex.: Canecas, Copos e garrafas)</span></label><input class="form-control" id="pCateg" name="categoria" list="listaCateg" maxlength="40" autocomplete="off"><datalist id="listaCateg"><?php foreach ($categorias as $cg): ?><option value="<?= e($cg) ?>"><?php endforeach; ?></datalist></div>
  <div><label class="form-label" for="pCat">Na loja online (catálogo)</label><select class="form-select" id="pCat" name="no_catalogo"><option value="1">Publicado</option><option value="0">Oculto</option></select></div>
<?php modal_foot(); delete_modal('Excluir produto?'); ?>
<script>
document.getElementById('mProd').addEventListener('show.bs.modal', ev => {
  const j = ev.relatedTarget && ev.relatedTarget.dataset.json, d = j ? JSON.parse(j) : {};
  document.getElementById('fotoAtual').hidden = !d.foto;
  document.getElementById('fotoAtualCred').textContent = d.foto_credito ? 'Crédito da foto: ' + d.foto_credito : '';
  RainhaGaleria.abrir(d);
});
// Galeria: foto principal grande + até <?= PRODUTO_FOTOS_MAX ?> extras. Mostra as fotos atuais ao editar; clique ou arraste em cada espaço.
const RainhaGaleria = (() => {
  const MAX = <?= PRODUTO_FOTOS_MAX ?>;
  const gP = document.getElementById('galP'), pImg = document.getElementById('galPImg'), pInp = document.getElementById('pFoto'), pX = document.getElementById('galPX'),
        pTag = document.getElementById('galPTag'), pRem = document.getElementById('galPRem'), ex = document.getElementById('galExtras'), add = document.getElementById('galAdd'),
        envio = document.getElementById('pFotosExtra'), remBox = document.getElementById('galRemovidas'), msg = document.getElementById('galMsg'), msg0 = msg.textContent;
  let atual = '', web = '', existentes = [], novas = [], urlP = '', urls = [];
  const dt = () => { try { return new DataTransfer(); } catch (e) { return null; } };
  function principal() {
    if (urlP && !(pInp.files && pInp.files[0])) { URL.revokeObjectURL(urlP); urlP = ''; }
    let src = '';
    if (pInp.files && pInp.files[0]) { if (!urlP) urlP = URL.createObjectURL(pInp.files[0]); src = urlP; }
    else if (web) src = web;
    else if (atual && !pRem.checked) src = atual;
    pImg.hidden = !src; if (src) pImg.src = src; else pImg.removeAttribute('src');
    gP.classList.toggle('tem', !!src); pX.hidden = !src; pTag.hidden = !src;
  }
  function sincronizar() {   // as fotos novas vão num só campo do formulário
    const t = dt(); if (!t) return;
    novas.forEach(f => t.items.add(f)); envio.files = t.files;
  }
  function slot(cls) { const d = document.createElement('div'); d.className = 'gal-slot ' + cls; d.setAttribute('role', 'listitem'); return d; }
  function botaoX(rot, fn) { const b = document.createElement('button'); b.type = 'button'; b.className = 'gal-x'; b.setAttribute('aria-label', rot); b.innerHTML = '<svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M3.5 3.5l9 9m0-9l-9 9" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" fill="none"/></svg>'; b.onclick = fn; return b; }
  function extras() {
    urls.forEach(u => URL.revokeObjectURL(u)); urls = [];
    ex.replaceChildren();
    const ativas = existentes.filter(x => !x.rem);
    ativas.forEach((x, i) => {
      const d = slot('tem'); const im = document.createElement('img'); im.src = 'arte.php?pfoto=' + x.id + '&mini=1&v=' + x.v; im.alt = 'Foto extra ' + (i + 1);
      d.append(im, botaoX('Tirar a foto extra ' + (i + 1), () => { x.rem = true; desenhar(); })); ex.append(d);
    });
    novas.forEach((f, i) => {
      const d = slot('tem nova'); const im = document.createElement('img'); const u = URL.createObjectURL(f); urls.push(u); im.src = u; im.alt = 'Foto nova: ' + f.name;
      const tag = document.createElement('span'); tag.className = 'gal-tag'; tag.textContent = 'Nova';
      d.append(im, tag, botaoX('Tirar a foto nova ' + f.name, () => { novas.splice(i, 1); desenhar(); })); ex.append(d);
    });
    const livres = MAX - ativas.length - novas.length;
    for (let k = 0; k < livres; k++) {
      const b = document.createElement('button'); b.type = 'button'; b.className = 'gal-slot vazio'; b.setAttribute('role', 'listitem');
      b.innerHTML = '<span>+ Mais fotos</span>';
      b.setAttribute('aria-label', 'Adicionar mais fotos (' + livres + ' espaço' + (livres > 1 ? 's' : '') + ' livre' + (livres > 1 ? 's' : '') + ')');
      b.onclick = () => add.click();
      arrastar(b, fs => receber(fs));
      ex.append(b);
    }
    remBox.replaceChildren(...existentes.filter(x => x.rem).map(x => { const c = document.createElement('input'); c.type = 'hidden'; c.name = 'foto_extra_remover[' + x.id + ']'; c.value = '1'; return c; }));
  }
  function desenhar() { principal(); extras(); sincronizar(); }
  function receber(lista) {
    const fs = [...lista].filter(f => /^image\/(jpeg|png|webp)$/.test(f.type));
    const livres = MAX - existentes.filter(x => !x.rem).length - novas.length;
    novas.push(...fs.slice(0, Math.max(0, livres)));
    msg.textContent = fs.length > livres ? 'Só cabem mais ' + Math.max(0, livres) + ' foto(s): o limite é ' + MAX + ' fotos extras. As outras ficaram de fora.' : (fs.length < lista.length ? 'Alguns arquivos não são JPG, PNG ou WEBP e ficaram de fora.' : msg0);
    desenhar();
  }
  function arrastar(el, fn) {
    ['dragenter', 'dragover'].forEach(n => el.addEventListener(n, e => { e.preventDefault(); el.classList.add('over'); }));
    ['dragleave', 'drop'].forEach(n => el.addEventListener(n, e => { e.preventDefault(); el.classList.remove('over'); }));
    el.addEventListener('drop', e => { if (e.dataTransfer.files.length) fn(e.dataTransfer.files); });
  }
  add.addEventListener('change', () => { receber(add.files); add.value = ''; });
  pInp.addEventListener('change', () => { if (pInp.files && pInp.files[0]) { pRem.checked = false; document.dispatchEvent(new Event('galeria:arquivo')); web = ''; } principal(); });
  ['dragenter', 'dragover'].forEach(n => pInp.addEventListener(n, () => gP.classList.add('over')));
  ['dragleave', 'drop'].forEach(n => pInp.addEventListener(n, () => gP.classList.remove('over')));
  pX.onclick = () => {
    if (pInp.files && pInp.files[0]) pInp.value = '';
    else if (web) { web = ''; document.getElementById('fotoUrl').value = ''; document.dispatchEvent(new Event('galeria:arquivo')); }
    else if (atual) pRem.checked = true;
    principal();
  };
  document.addEventListener('galeria:web', e => { web = e.detail || ''; if (web) { pInp.value = ''; pRem.checked = false; } principal(); });
  return {
    abrir(d) {
      web = ''; pRem.checked = false; pInp.value = ''; novas = []; msg.textContent = msg0;
      atual = d.foto ? 'arte.php?produto=' + d.id + '&v=' + String(d.foto).slice(0, 8) : '';
      existentes = (d.fotos_extra || []).map(x => ({id: x.id, v: x.v, rem: false}));
      desenhar();
    }
  };
})();
</script>
<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script src="assets/scanner.js"></script>
<script>
(() => {
  const modal = document.getElementById('mProd'), cod = document.getElementById('pCod'), info = document.getElementById('codInfo'),
        box = document.getElementById('scanBox'), scanMsg = document.getElementById('scanMsg'), fotoUrl = document.getElementById('fotoUrl');
  const money = v => Number(v).toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
  let leitor = null;
  const parar = async () => { if (leitor) { await leitor.parar(); leitor = null; } box.hidden = true; };
  async function buscar() {
    const c = cod.value.trim();
    if (!c) { info.textContent = 'Digite ou escaneie um código.'; return; }
    info.textContent = 'Buscando…';
    try {
      const j = await (await fetch('api_produto.php?externo=1&codigo=' + encodeURIComponent(c))).json();
      if (j.local && String(j.local.id) !== modal.querySelector('[name="id"]').value) {
        info.textContent = 'Já cadastrado: ' + j.local.nome + ' (estoque ' + j.local.estoque + '). ';
        const a = document.createElement('a'); a.href = 'produtos.php?q=' + encodeURIComponent(c); a.textContent = 'Abrir';
        info.append(a); return;
      }
      if (j.externo) {
        const nome = modal.querySelector('[name="nome"]'), desc = modal.querySelector('[name="descricao"]');
        if (!nome.value) nome.value = j.externo.nome;
        if (!desc.value) desc.value = j.externo.descricao;
        if (j.externo.foto_url && document.getElementById('fotoAtual').hidden) { fotoUrl.value = j.externo.foto_url; if (!document.getElementById('pFoto').value && !document.getElementById('fotoOv').value) document.dispatchEvent(new CustomEvent('galeria:web', {detail: j.externo.foto_url})); }
        info.textContent = 'Dados preenchidos pela base ' + (j.externo.fonte || 'aberta') + '. Confira antes de salvar.' +
          (j.externo.preco_medio ? ' Preço médio de mercado: ' + money(j.externo.preco_medio) + ' (só referência).' : '') + ' Informe estoque, custo e preço de venda.';
        return;
      }
      info.textContent = j.msg || 'Nenhum dado encontrado. Preencha manualmente.';
    } catch (e) { info.textContent = 'Não foi possível buscar agora.'; }
  }
  document.getElementById('btnBuscar').onclick = buscar;
  cod.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); buscar(); } });   // leitor USB/Bluetooth termina com Enter
  document.getElementById('btnScan').onclick = async () => {
    if (!box.hidden) { await parar(); return; }
    box.hidden = false; scanMsg.hidden = true;
    leitor = new RainhaScanner.Leitor('scanView', async txt => { cod.value = txt; await parar(); buscar(); });
    try { await leitor.iniciar(); document.getElementById('scanTroca').hidden = leitor.cams.length < 2; } catch (e) { scanMsg.textContent = RainhaScanner.msgErro(e); scanMsg.hidden = false; leitor = null; }
  };
  document.getElementById('scanTroca').onclick = async () => { if (leitor) await leitor.trocar(); };
  // Sugestões de fotos da internet (Pixabay), a partir do nome digitado
  const fotosGrid = document.getElementById('fotosGrid'), fotosMsg = document.getElementById('fotosMsg'), btnFotos = document.getElementById('btnFotos'),
        fotoOv = document.getElementById('fotoOv'), fotoCred = document.getElementById('fotoCred');
  const limparFoto = () => { fotoOv.value = ''; fotoCred.value = ''; fotosGrid.querySelectorAll('button').forEach(b => { b.setAttribute('aria-pressed', 'false'); b.classList.remove('border-primary', 'border-3'); }); };
  document.addEventListener('galeria:arquivo', () => { if (fotoOv.value) { limparFoto(); fotosMsg.textContent = ''; } });
  btnFotos.onclick = async () => {
    const nome = modal.querySelector('[name="nome"]').value.trim();
    if (nome.length < 3) { fotosMsg.textContent = 'Digite o nome do produto primeiro.'; return; }
    btnFotos.disabled = true; fotosMsg.textContent = 'Buscando fotos…'; fotosGrid.replaceChildren(); limparFoto();
    try {
      const j = await (await fetch('api_fotos.php?q=' + encodeURIComponent(nome))).json();
      (j.itens || []).forEach(it => {
        const col = document.createElement('div'); col.className = 'col-4 col-sm-3';
        const b = document.createElement('button'); b.type = 'button'; b.className = 'p-0 border rounded-3 overflow-hidden bg-white w-100';
        b.setAttribute('aria-pressed', 'false'); b.setAttribute('aria-label', 'Escolher foto: ' + it.titulo);
        const img = document.createElement('img'); img.src = it.thumb; img.alt = it.titulo; img.loading = 'lazy'; img.style.cssText = 'width:100%;aspect-ratio:1/1;object-fit:cover;display:block';
        b.append(img);
        b.onclick = () => {
          const ja = b.getAttribute('aria-pressed') === 'true';
          limparFoto();
          if (ja) { fotosMsg.textContent = 'Nenhuma foto escolhida.'; document.dispatchEvent(new CustomEvent('galeria:web', {detail: ''})); return; }
          b.setAttribute('aria-pressed', 'true'); b.classList.add('border-primary', 'border-3');
          fotoOv.value = it.url; fotoCred.value = '';
          document.dispatchEvent(new CustomEvent('galeria:web', {detail: it.thumb}));   // aparece na foto principal (e substitui um arquivo já escolhido)
          fotosMsg.textContent = 'Foto escolhida. Pela licença do Pixabay, o uso comercial é liberado e não precisa de crédito. ';
          if (it.origem) { const a = document.createElement('a'); a.href = it.origem; a.target = '_blank'; a.rel = 'noopener'; a.textContent = 'Ver origem'; fotosMsg.append(a); }
        };
        col.append(b); fotosGrid.append(col);
      });
      const achou = j.itens && j.itens.length;
      fotosMsg.textContent = achou ? 'Toque na foto que quiser usar. São fotos de banco de imagens, parecidas com o produto, não a foto oficial. Resultados do ' : (j.msg || 'Nada encontrado.');
      const link = (href, txt) => { const a = document.createElement('a'); a.href = href; a.textContent = txt; return a; };
      if (achou) { const a = link('https://pixabay.com', 'Pixabay'); a.target = '_blank'; a.rel = 'noopener'; fotosMsg.append(a, '.'); }
      else if (j.configurar) fotosMsg.append(' ', link('configuracoes.php', 'Configurar agora'));
    } catch (e) { fotosMsg.textContent = 'Não foi possível buscar fotos agora.'; }
    btnFotos.disabled = false;
  };
  document.getElementById('pFoto').addEventListener('change', limparFoto);   // arquivo próprio tem prioridade
  modal.addEventListener('show.bs.modal', () => { fotosGrid.replaceChildren(); fotosMsg.textContent = ''; });
  modal.addEventListener('show.bs.modal', () => { info.textContent = ''; fotoUrl.value = ''; box.hidden = true; });
  modal.addEventListener('hidden.bs.modal', parar);
  // Vindo do Scanner (produtos.php?novo=CODIGO): abre o cadastro já com o código e busca os dados
  window.addEventListener('load', () => {
    const novo = new URLSearchParams(location.search).get('novo');
    if (!novo) return;
    modal.addEventListener('shown.bs.modal', () => { cod.value = novo; buscar(); }, {once: true});
    bootstrap.Modal.getOrCreateInstance(modal).show();
  });
})();
</script>
<?php page_end();
