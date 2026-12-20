// Área do cliente: vitrine → personalizar → meu pedido → dados → envio. O pedido em andamento fica salvo neste aparelho (itens e dados no localStorage; artes no IndexedDB).
(() => {
  'use strict';
  const D = JSON.parse(document.getElementById('dados').textContent);
  const $ = id => document.getElementById(id);
  const brl = v => v.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
  const prods = new Map(D.produtos.map(p => [p.id, p]));
  const mItem = new bootstrap.Modal($('mItem')), mCart = new bootstrap.Modal($('mCarrinho')), mDet = new bootstrap.Modal($('mDet'));
  let depoisDet = 0;           // produto a personalizar quando o modal de detalhes terminar de fechar
  let cart = [];               // {uid, pid, nome, preco, qtd, obs, file, previa, foto, arteFaltando}
  let restaurado = false;      // só grava o pedido salvo depois de ler o que já estava salvo
  let atual = null;            // produto aberto no modal (ou {id:0} = sob medida)
  let arteAtual = null;        // File escolhido no modal
  let enviado = false, enviando = false;

  const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const erro = (el, msg) => { el.textContent = msg; el.hidden = !msg; if (msg) el.scrollIntoView({block: 'nearest'}); };
  const aviso = (txt, ms) => { $('toastTxt').textContent = txt; bootstrap.Toast.getOrCreateInstance($('toastAdd'), {delay: ms || 2600}).show(); };
  const norm = t => String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();

  /* ---------- Pedido salvo neste aparelho: não se perde ao atualizar a página ---------- */
  const CHAVE = 'rainha_carrinho_v1', VALE_DIAS = 30;
  const novoUid = () => Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
  const idb = {   // as artes (arquivos) ficam no IndexedDB; se o navegador não permitir, o pedido é salvo sem elas
    abrir() { return new Promise((ok, no) => { try { const r = indexedDB.open('rainha_loja', 1); r.onupgradeneeded = () => r.result.createObjectStore('artes'); r.onsuccess = () => ok(r.result); r.onerror = () => no(r.error); } catch (e) { no(e); } }); },
    async op(modo, fn) { const db = await this.abrir(); return new Promise((ok, no) => { const tx = db.transaction('artes', modo); const rq = fn(tx.objectStore('artes')); tx.oncomplete = () => { db.close(); ok(rq && rq.result); }; tx.onerror = tx.onabort = () => { db.close(); no(tx.error); }; }); },
    guardar(k, blob) { return this.op('readwrite', s => s.put(blob, k)); },
    ler(k) { return this.op('readonly', s => s.get(k)); },
    apagar(k) { return this.op('readwrite', s => s.delete(k)); },
    limpar() { return this.op('readwrite', s => s.clear()); },
  };
  const qtdTotal = () => cart.reduce((s, i) => s + i.qtd, 0);
  const CAMPOS = ['fNome', 'fTel', 'fEnd', 'fData', 'fObs', 'fEmail', 'fCupom'];
  let salvarT = null;
  function salvar() {
    if (!restaurado) return;
    try {
      localStorage.setItem('rainha_cart_n', String(qtdTotal()));
      if (!cart.length) { localStorage.removeItem(CHAVE); return; }
      const form = {}; CAMPOS.forEach(id => { form[id] = $(id).value; }); form.entrega = entregaAtual(); form.pgto = pgtoAtual();
      localStorage.setItem(CHAVE, JSON.stringify({t: Date.now(), itens: cart.map(i => ({uid: i.uid, pid: i.pid, nome: i.nome, qtd: i.qtd, obs: i.obs, temArte: !!(i.file || i.arteFaltando)})), form}));
    } catch (e) { /* armazenamento cheio ou bloqueado: o pedido continua funcionando, só não fica salvo */ }
  }
  const salvarLogo = () => { clearTimeout(salvarT); salvarT = setTimeout(salvar, 350); };
  function limparSalvo() { try { localStorage.removeItem(CHAVE); localStorage.setItem('rainha_cart_n', '0'); } catch (e) {} idb.limpar().catch(() => {}); }
  async function restaurar() {
    let est = null; try { est = JSON.parse(localStorage.getItem(CHAVE) || 'null'); } catch (e) {}
    if (!est || !Array.isArray(est.itens) || !est.itens.length) return null;
    if (Date.now() - (est.t || 0) > VALE_DIAS * 864e5) { limparSalvo(); return null; }
    let tirados = 0, semArte = 0;
    for (const s of est.itens.slice(0, D.maxItens)) {
      const pid = +s.pid || 0, p = pid ? prods.get(pid) : null;
      if (pid && !p) { tirados++; continue; }                                    // produto não está mais na loja
      if (!pid && String(s.nome || '').trim().length < 3) continue;
      const it = {uid: String(s.uid || novoUid()), pid, nome: pid ? p.nome : String(s.nome).slice(0, 120), preco: pid ? p.preco : 0, qtd: Math.max(1, Math.min(999, +s.qtd || 1)), obs: String(s.obs || '').slice(0, 500), file: null, previa: null, foto: pid ? p.foto : null, arteFaltando: false};
      if (s.temArte) {
        try { const f = await idb.ler(it.uid); if (f) { it.file = (f instanceof File) ? f : new File([f], 'arte.jpg', {type: f.type || 'image/jpeg'}); it.previa = URL.createObjectURL(it.file); } else { it.arteFaltando = true; semArte++; } }
        catch (e) { it.arteFaltando = true; semArte++; }
      }
      cart.push(it);
    }
    const f = est.form || {};
    CAMPOS.forEach(id => { if (typeof f[id] === 'string' && f[id] !== '' && $(id)) $(id).value = f[id]; });
    ['entrega', 'pgto'].forEach(n => { if (f[n]) { const r = document.querySelector(`input[name="${n}"][value="${CSS.escape(f[n])}"]`); if (r && !(r.closest('.lj-op') || {}).hidden) r.checked = true; } });
    return {n: cart.length, tirados, semArte};
  }

  /* ---------- Imagem: reduz fotos grandes antes de enviar ---------- */
  async function preparar(file) {
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) throw new Error('Envie uma imagem JPG, PNG ou WEBP.');
    const LIM = 1.5 * 1024 * 1024;
    let bmp;
    try { bmp = await createImageBitmap(file); } catch (e) { if (file.size > 5 * 1024 * 1024) throw new Error('A imagem passa de 5 MB.'); return file; }
    const maior = Math.max(bmp.width, bmp.height);
    if (file.size <= LIM && maior <= 2400) { bmp.close && bmp.close(); return file; }
    const k = Math.min(1, 2400 / maior);
    const c = document.createElement('canvas'); c.width = Math.round(bmp.width * k); c.height = Math.round(bmp.height * k);
    const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(bmp, 0, 0, c.width, c.height);
    bmp.close && bmp.close();
    const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', .88));
    if (!blob) return file;
    if (blob.size > 5 * 1024 * 1024) throw new Error('A imagem passa de 5 MB mesmo reduzida. Escolha outra.');
    return new File([blob], (file.name.replace(/\.[^.]+$/, '') || 'arte') + '.jpg', {type: 'image/jpeg'});
  }

  /* ---------- Modal do item ---------- */
  const CORES = [['Rosa', '#e86a9f'], ['Vermelho', '#d62839'], ['Dourado', '#c9a227'], ['Azul', '#2b5aa6'], ['Verde', '#2f9e6b'], ['Lilás', '#8e6bd1'], ['Preto', '#222222'], ['Branco', '#ffffff']];
  let corAtual = '';
  $('itCores').innerHTML = CORES.map(([n, h]) => `<button type="button" class="lj-cor" data-cor="${n}" aria-pressed="false"><i style="background:${h}"></i>${n}</button>`).join('');
  $('itCores').addEventListener('click', ev => {
    const b = ev.target.closest('[data-cor]'); if (!b) return;
    corAtual = corAtual === b.dataset.cor ? '' : b.dataset.cor;   // tocar de novo desmarca
    $('itCores').querySelectorAll('[data-cor]').forEach(x => x.setAttribute('aria-pressed', String(x.dataset.cor === corAtual)));
  });
  function totalItem() { const q = Math.max(1, Math.min(999, parseInt($('itQtd').value, 10) || 1)); $('itUnit').textContent = atual && atual.preco > 0 ? brl(atual.preco) + ' cada' : 'valor a combinar'; $('itTotal').textContent = atual && atual.preco > 0 ? brl(atual.preco * q) : ''; }
  function montarObs() {
    const p = [], f = $('itFrase').value.trim(), t = $('itTema').value.trim(), x = $('itObs').value.trim();
    if (f) p.push('Frase: ' + f); if (t) p.push('Tema: ' + t); if (corAtual) p.push('Cor principal: ' + corAtual); if (x) p.push(x);
    return p.join(' · ').slice(0, 500);
  }
  function abrirItem(id) {
    atual = id ? prods.get(id) : {id: 0, nome: 'Algo sob medida', desc: 'Conte a sua ideia e nós preparamos um orçamento.', preco: 0, foto: null};
    if (!atual) return;
    $('itTitulo').textContent = id ? 'Personalizar produto' : 'Pedido sob medida';
    $('itNome').textContent = id ? atual.nome : 'Pedido sob medida';
    $('itDesc').textContent = atual.desc || '';
    $('itPreco').innerHTML = atual.de ? `<s class="text-secondary fw-normal small">${brl(atual.de)}</s> ${brl(atual.preco)}` : (atual.preco > 0 ? brl(atual.preco) : 'Valor a combinar');
    $('itFoto').innerHTML = atual.foto ? `<img src="${esc(atual.foto)}" alt="">` : `<i class="bi bi-${id ? 'gift' : 'stars'}" aria-hidden="true"></i>`;
    $('itLivreBox').hidden = !!id; $('itLivre').value = '';
    $('itQtd').value = 1; $('itObs').value = ''; $('itFrase').value = ''; $('itTema').value = ''; corAtual = ''; $('itCores').querySelectorAll('[data-cor]').forEach(x => x.setAttribute('aria-pressed', 'false'));
    $('itArte').value = ''; arteAtual = null; $('itPrevia').hidden = true; if ($('itArte').zonaAtualizar) $('itArte').zonaAtualizar();
    erro($('itErro'), ''); totalItem();
    mItem.show();
  }
  /* ---------- Detalhes do produto ---------- */
  function abrirDetalhe(id) {
    const p = prods.get(id); if (!p) return;
    $('dtNome').textContent = p.nome;
    $('dtPreco').innerHTML = p.de ? `<s class="text-secondary fw-normal fs-6">${brl(p.de)}</s> ${brl(p.preco)}` : (p.preco > 0 ? brl(p.preco) : 'Sob consulta');
    const pr = $('dtPromo'); pr.hidden = !p.de;
    if (p.de) pr.innerHTML = `<span class="badge text-bg-danger">Promoção -${Math.round(100 - p.preco / p.de * 100)}%</span>` + (p.ate ? ` <span class="text-secondary">válida até ${p.ate.split('-').reverse().join('/')}</span>` : '');
    $('dtDesc').textContent = p.desc || ''; $('dtDesc').hidden = !p.desc;
    $('dtDetalhes').textContent = p.detalhes || ''; $('dtDetalhes').hidden = !p.detalhes;
    $('dtFoto').innerHTML = p.fotoG ? `<img src="${esc(p.fotoG)}" alt="${esc(p.nome)}" decoding="async">` : '<i class="bi bi-gift" aria-hidden="true"></i>';
    // galeria: foto principal + fotos extras (toque na miniatura para trocar)
    let gal = $('dtGaleria');
    if (!gal) { gal = document.createElement('div'); gal.id = 'dtGaleria'; gal.className = 'lj-galeria-mini'; gal.setAttribute('role', 'group'); gal.setAttribute('aria-label', 'Fotos do produto'); $('dtFoto').after(gal); }
    const fotos = (p.fotoG ? [{g: p.fotoG, m: p.foto}] : []).concat(p.fotos || []);
    gal.innerHTML = ''; gal.hidden = fotos.length < 2;
    fotos.forEach((f, i) => {
      const b = document.createElement('button'); b.type = 'button'; b.setAttribute('aria-label', 'Ver foto ' + (i + 1) + ' de ' + fotos.length); b.setAttribute('aria-current', i === 0 ? 'true' : 'false');
      b.innerHTML = `<img src="${esc(f.m)}" alt="" loading="lazy">`;
      b.onclick = () => { $('dtFoto').innerHTML = `<img src="${esc(f.g)}" alt="${esc(p.nome)} – foto ${i + 1}" decoding="async">`; gal.querySelectorAll('button').forEach(x => x.setAttribute('aria-current', x === b ? 'true' : 'false')); };
      gal.append(b);
    });
    if (!p.fotoG && fotos.length) $('dtFoto').innerHTML = `<img src="${esc(fotos[0].g)}" alt="${esc(p.nome)}" decoding="async">`;
    $('dtCredito').textContent = p.credito ? 'Foto: ' + p.credito : ''; $('dtCredito').hidden = !p.credito;
    $('dtEscolher').dataset.id = id;
    $('dtFav').dataset.id = id; pintarFav($('dtFav'), favs.has(id), false);
    // avaliações publicadas do produto (só de quem comprou)
    const av = p.aval, boxAv = $('dtAval'); boxAv.hidden = !av || !av.n;
    if (av && av.n) {
      $('dtAvalT').innerHTML = 'Avaliações <span class="lj-aval-media ms-1">' + coracoesHtml(av.media) + ' ' + String(av.media).replace('.', ',') + ' · ' + av.n + (av.n === 1 ? ' avaliação' : ' avaliações') + '</span>';
      $('dtAvalLista').innerHTML = av.itens.map(a => `<article class="lj-aval"><div class="lj-aval-cab"><span><b>${esc(a.nome)}</b> ${coracoesHtml(a.nota)}</span><span class="lj-aval-verif"><i class="bi bi-patch-check-fill" aria-hidden="true"></i> Compra verificada</span></div>`
        + (a.texto ? `<p>“${esc(a.texto)}”</p>` : '')
        + (a.foto ? `<a class="lj-aval-foto" href="${esc(a.fotoG)}" target="_blank" rel="noopener" aria-label="Ver a foto de ${esc(a.nome)} maior"><img src="${esc(a.foto)}" alt="Foto enviada por ${esc(a.nome)}" loading="lazy"></a>` : '')
        + (a.resposta ? `<div class="lj-aval-resposta"><b>Resposta da loja:</b> ${esc(a.resposta)}</div>` : '')
        + `<small class="text-secondary d-block mt-1">${esc(a.quando.split('-').reverse().join('/'))}</small></article>`).join('');
    }
    mDet.show();
  }
  $('dtEscolher').onclick = () => { depoisDet = +$('dtEscolher').dataset.id; mDet.hide(); };
  $('mDet').addEventListener('hidden.bs.modal', () => { if (depoisDet) { const id = depoisDet; depoisDet = 0; abrirItem(id); } });
  document.addEventListener('click', ev => {
    const fv = ev.target.closest('[data-fav]'); if (fv) { alternarFav(+fv.dataset.fav, true); return; }
    const d = ev.target.closest('[data-detalhe]'); if (d) {
      abrirDetalhe(+d.dataset.detalhe);
      if (d.hasAttribute('data-ir-aval')) $('mDet').addEventListener('shown.bs.modal', () => { const a = $('dtAval'); if (!a.hidden) a.scrollIntoView({behavior: 'smooth', block: 'start'}); }, {once: true});
      return;
    }
    const b = ev.target.closest('[data-produto]'); if (b) abrirItem(+b.dataset.produto);
  });
  const qtdAjusta = d => { $('itQtd').value = Math.max(1, Math.min(999, (parseInt($('itQtd').value, 10) || 1) + d)); totalItem(); };
  $('itQtd').addEventListener('input', totalItem);
  $('qtdMenos').onclick = () => qtdAjusta(-1); $('qtdMais').onclick = () => qtdAjusta(1);

  $('itArte').addEventListener('change', async ev => {
    const f = ev.target.files[0]; arteAtual = null; $('itPrevia').hidden = true; erro($('itErro'), '');
    if (!f) return;
    try {
      arteAtual = await preparar(f);
      $('itPreviaImg').src = URL.createObjectURL(arteAtual); $('itPrevia').hidden = false;
    } catch (e) { ev.target.value = ''; if (ev.target.zonaAtualizar) ev.target.zonaAtualizar(); erro($('itErro'), e.message); }
  });
  $('itArteRemover').onclick = () => { $('itArte').value = ''; arteAtual = null; $('itPrevia').hidden = true; if ($('itArte').zonaAtualizar) $('itArte').zonaAtualizar(); };

  $('itAdd').onclick = () => {
    erro($('itErro'), '');
    const livre = $('itLivre').value.trim();
    if (!atual.id && livre.length < 3) { erro($('itErro'), 'Diga qual produto você quer.'); $('itLivre').focus(); return; }
    if (cart.length >= D.maxItens) { erro($('itErro'), `O pedido pode ter até ${D.maxItens} itens. Finalize este e faça outro.`); return; }
    const qtd = Math.max(1, Math.min(999, parseInt($('itQtd').value, 10) || 1));
    const it = {uid: novoUid(), pid: atual.id || 0, nome: atual.id ? atual.nome : livre, preco: atual.preco || 0, qtd, obs: montarObs(), file: arteAtual, previa: arteAtual ? URL.createObjectURL(arteAtual) : null, foto: atual.foto || null, arteFaltando: false};
    cart.push(it); if (arteAtual) idb.guardar(it.uid, arteAtual).catch(() => { it.salvarArteFalhou = true; });
    mItem.hide(); renderCart(); aviso('Adicionado ao seu pedido!');
  };

  /* ---------- Carrinho ---------- */
  function total() { return cart.reduce((s, i) => s + i.qtd * i.preco, 0); }
  function renderCart() {
    const nq = qtdTotal(); document.querySelectorAll('.lj-cartcount').forEach(b => { b.textContent = nq; b.classList.toggle('zero', nq < 1); });
    const lista = $('cartLista'); lista.innerHTML = '';
    cart.forEach((it, idx) => {
      const li = document.createElement('li');
      const img = it.previa || it.foto;
      li.innerHTML = `<div class="lj-mini">${img ? `<img src="${esc(img)}" alt="">` : '<i class="bi bi-gift" aria-hidden="true"></i>'}</div>
        <div class="flex-grow-1 min-w-0"><div class="lj-item-nome">${esc(it.pid ? it.nome : 'Sob medida: ' + it.nome)}</div>
        <div class="small" style="color:#9a7b12;font-weight:800">${it.preco > 0 ? brl(it.preco) + ' cada · ' + brl(it.preco * it.qtd) : 'Valor a combinar'}</div>
        ${it.obs ? `<div class="lj-item-obs">${esc(it.obs)}</div>` : ''}
        ${it.file ? '<div class="small text-success"><i class="bi bi-image" aria-hidden="true"></i> Sua arte será enviada</div>' : ''}${it.arteFaltando ? '<div class="small text-danger"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> A arte não ficou salva neste aparelho. Remova este item e adicione de novo para enviar a arte.</div>' : ''}
        <div class="lj-qtd"><button type="button" class="btn btn-outline-secondary" data-q="-1" aria-label="Diminuir quantidade de ${esc(it.nome)}"><i class="bi bi-dash" aria-hidden="true"></i></button><output aria-live="polite">${it.qtd}</output><button type="button" class="btn btn-outline-secondary" data-q="1" aria-label="Aumentar quantidade de ${esc(it.nome)}"><i class="bi bi-plus" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm text-danger text-decoration-none ms-2" data-rm aria-label="Remover ${esc(it.nome)} do pedido"><i class="bi bi-trash" aria-hidden="true"></i> Remover</button></div></div>`;
      li.querySelectorAll('[data-q]').forEach(b => b.onclick = () => { it.qtd = Math.max(1, Math.min(999, it.qtd + +b.dataset.q)); renderCart(); });
      li.querySelector('[data-rm]').onclick = () => { cart.splice(idx, 1); idb.apagar(it.uid).catch(() => {}); renderCart(); };
      lista.appendChild(li);
    });
    $('cartVazio').hidden = cart.length > 0; $('cartTotalBox').hidden = $('cartAviso').hidden = cart.length === 0;
    $('cartTotal').textContent = brl(total());
    $('cartAvancar').disabled = cart.length === 0;
    salvar();
  }
  /* ---------- Entrega, cupom e resumo (os valores vêm do servidor) ---------- */
  const E = D.entrega;
  let cotando = 0;
  const entregaAtual = () => (document.querySelector('input[name="entrega"]:checked') || {}).value || '';
  function montarEntrega() {
    const so = E.retirada !== E.delivery;   // só uma forma disponível: não precisa escolher
    $('opRetirada').hidden = !E.retirada; $('opDelivery').hidden = !E.delivery;
    $('opDelivInfo').textContent = E.frete > 0 ? 'Frete ' + brl(E.frete) + (E.gratis > 0 ? ' · grátis em pedidos a partir de ' + brl(E.gratis) : '') : 'Frete grátis';
    const marcar = E.retirada ? 'Retirada' : 'Delivery';
    if (!entregaAtual() || (entregaAtual() === 'Retirada' && !E.retirada) || (entregaAtual() === 'Delivery' && !E.delivery)) document.querySelector(`input[name="entrega"][value="${marcar}"]`).checked = true;
    $('entOpcoes').classList.toggle('lj-uma', so);
    aplicarEntrega();
  }
  function aplicarEntrega() {
    const d = entregaAtual() === 'Delivery';
    $('grpEnd').hidden = !d;
    $('entInfo').textContent = d ? (E.infoDelivery || '') : (E.infoRetirada ? 'Retirada: ' + E.infoRetirada : '');
    document.querySelectorAll('.lj-op').forEach(l => l.classList.toggle('on', l.querySelector('input').checked));
  }
  async function cotar() {
    const n = ++cotando;
    const fd = new FormData(); fd.set('csrf', D.csrf); fd.set('acao', 'cotar'); fd.set('entrega', entregaAtual());
    fd.set('cupom', $('fCupom').value.trim());
    fd.set('itens', JSON.stringify(cart.map(i => ({id: i.pid, nome: i.nome, qtd: i.qtd, obs: i.obs}))));
    try {
      const r = await fetch('loja.php', {method: 'POST', body: fd, headers: {'Accept': 'application/json'}});
      const j = await r.json(); if (n !== cotando) return;
      if (j.msg && !j.ok) { erro($('cartErro'), j.msg); return; }
      erro($('cartErro'), '');
      $('rsSub').textContent = brl(j.subtotal);
      $('rsDescL').hidden = !(j.desconto > 0); $('rsDesc').textContent = '-' + brl(j.desconto);
      const dl = j.entrega === 'Delivery'; $('rsFreteL').hidden = !dl; $('rsFrete').textContent = j.frete > 0 ? brl(j.frete) : 'Grátis';
      $('rsTotal').textContent = brl(j.total);
      const aberto = cart.some(i => !i.preco); $('rsAviso').textContent = aberto ? 'Itens “a combinar” ficam fora do total: o valor deles é confirmado por nós.' : '';
      const c = $('cupomMsg'); const tem = $('fCupom').value.trim() !== '';
      c.textContent = tem ? j.cupom_msg : ''; c.className = 'form-text ' + (j.cupom_ok ? 'text-success' : 'text-danger');
      ultimoTotal = j.total; montarPagamento();
    } catch (e) { /* sem conexão agora: os valores finais são conferidos ao enviar */ }
  }
  document.querySelectorAll('input[name="entrega"]').forEach(r => r.addEventListener('change', () => { aplicarEntrega(); cotar(); }));
  $('btnCupom').onclick = () => { $('fCupom').value = $('fCupom').value.trim().toUpperCase(); cotar(); };
  $('fCupom').addEventListener('keydown', ev => { if (ev.key === 'Enter') { ev.preventDefault(); $('btnCupom').click(); } });
  $('fCupom').addEventListener('change', () => { $('fCupom').value = $('fCupom').value.trim().toUpperCase(); cotar(); });
  montarEntrega();

  /* ---------- Conta do cliente (opcional) ---------- */
  let conta = D.conta || null;
  const mConta = D.contas ? new bootstrap.Modal($('mConta')) : null;
  let reabrirCarrinho = false;
  const criarConta = () => !!(D.contas && !conta && $('fCriar') && $('fCriar').checked);
  function atualizarConta() {
    if (!D.contas) return;
    if (conta) {   // o "Entrar" vira "Olá, Maria" e passa a abrir a página da conta
      const pri = conta.nome.split(' ')[0];
      document.querySelectorAll('[data-abrir-conta]').forEach(a => { a.removeAttribute('data-abrir-conta'); a.href = 'minha_conta.php'; });
      document.querySelectorAll('.lj-conta-rotulo').forEach(r => { r.textContent = 'Olá, ' + pri; });
      const b = $('btnConta'); if (b) b.setAttribute('aria-label', 'Minha conta (' + pri + ')');
    }
    $('contaBox').hidden = false; $('contaOff').hidden = !!conta; $('contaOn').hidden = !conta; if (conta) $('contaNome').textContent = conta.nome;
    $('grpCriar').hidden = !!conta;
    montarPagamento();
  }
  function preencher() {   // só preenche o que está vazio (não apaga o que a pessoa já digitou)
    if (!conta) return;
    [['fNome', conta.nome], ['fTel', conta.telefone], ['fEmail', conta.email], ['fEnd', conta.endereco]].forEach(([id, v]) => { if (v && !$(id).value.trim()) $(id).value = v; });
  }
  function abrirConta(doCarrinho) {
    erro($('contaErro'), '');
    if (doCarrinho) { reabrirCarrinho = true; $('mCarrinho').addEventListener('hidden.bs.modal', () => mConta.show(), {once: true}); mCart.hide(); }
    else mConta.show();
  }
  async function enviarConta(form, btn, acao) {
    erro($('contaErro'), '');
    const fd = new FormData(form); fd.set('csrf', D.csrf); fd.set('ajax', '1'); fd.set('acao', acao);
    const txt = btn.textContent; btn.disabled = true; btn.textContent = 'Aguarde…';
    try {
      const r = await fetch('minha_conta.php', {method: 'POST', body: fd, headers: {'Accept': 'application/json'}});
      let j; try { j = await r.json(); } catch (e) { throw new Error(r.status === 419 ? 'A página ficou aberta por muito tempo. Recarregue a página.' : 'Não foi possível agora. Confira sua conexão e tente de novo.'); }
      if (!j.ok) throw new Error(j.msg);
      conta = j.conta; form.reset(); atualizarConta(); preencher(); mConta.hide(); aviso(j.msg);
    } catch (e) { erro($('contaErro'), e.message); }
    finally { btn.disabled = false; btn.textContent = txt; }
  }
  if (D.contas) {
    document.addEventListener('click', ev => { const a = ev.target.closest('[data-abrir-conta]'); if (a) { ev.preventDefault(); abrirConta(false); } });
    $('contaEntrar').onclick = () => abrirConta(true);
    $('mConta').addEventListener('hidden.bs.modal', () => { if (reabrirCarrinho) { reabrirCarrinho = false; mCart.show(); } });
    $('fLogin').addEventListener('submit', ev => { ev.preventDefault(); enviarConta($('fLogin'), $('lgBtn'), 'entrar'); });
    $('fNova').addEventListener('submit', ev => { ev.preventDefault(); enviarConta($('fNova'), $('ncBtn'), 'criar'); });
    $('fCriar').addEventListener('change', () => { $('grpSenha').hidden = !$('fCriar').checked; if ($('fAceite')) $('fAceite').required = $('fCriar').checked; if ($('fCriar').checked) setTimeout(() => $('fSenha').focus(), 50); montarPagamento(); });
  }

  /* ---------- Pagamento por Pix (só aparece se a loja ligou o Pix e se todos os itens têm preço) ---------- */
  const PX = D.pix || {ativo: false, minimo: 1};
  const CT = D.cartao || {ativo: false, minimo: 1, acrescimo: 0};
  let ultimoTotal = 0;
  const pgtoAtual = () => (document.querySelector('input[name="pgto"]:checked') || {}).value || '';
  const todosComPreco = () => cart.length > 0 && cart.every(i => i.preco > 0);
  const pixPossivel = () => PX.ativo && todosComPreco() && ultimoTotal >= PX.minimo;
  const cartaoPossivel = () => CT.ativo && todosComPreco() && ultimoTotal >= CT.minimo;
  function montarPagamento() {
    const okPix = pixPossivel(), okCart = cartaoPossivel(), ok = okPix || okCart;
    $('grpPgto').hidden = !ok;
    $('opPix').hidden = !okPix; $('opCartao').hidden = !okCart;
    $('opDepois').hidden = ok && PX.obrigatorio;
    if (ok) {
      const atual = document.querySelector('input[name="pgto"]:checked');
      if (!atual || atual.closest('.lj-op').hidden) document.querySelector('input[name="pgto"][value="' + (okPix ? 'Pix' : 'Cartao') + '"]').checked = true;
    } else document.querySelectorAll('input[name="pgto"]').forEach(r => { r.checked = false; });
    const acr = okCart && CT.acrescimo > 0 ? Math.round(ultimoTotal * CT.acrescimo) / 100 : 0;
    $('opCartaoAcr').hidden = !acr;
    if (acr) $('opCartaoAcr').textContent = 'No cartão: ' + brl(ultimoTotal + acr) + ' (acréscimo de ' + String(CT.acrescimo).replace('.', ',') + '%)';
    document.querySelectorAll('#grpPgto .lj-op').forEach(l => l.classList.toggle('on', l.querySelector('input').checked));
    const pix = okPix && pgtoAtual() === 'Pix';
    $('grpEmail').hidden = !(pix || criarConta());
    $('grpEmail').querySelector('.form-text').textContent = pix ? 'O Mercado Pago exige o e-mail para gerar o Pix.' : 'Usado para entrar na sua conta.';
    $('cartEnviar').querySelector('span').textContent = pix ? 'Finalizar e gerar o Pix' : (okCart && pgtoAtual() === 'Cartao' ? 'Finalizar e pagar com cartão' : 'Finalizar pedido');
  }
  document.querySelectorAll('input[name="pgto"]').forEach(r => r.addEventListener('change', montarPagamento));
  let vigia = null;
  const pararVigia = () => { if (vigia) { clearTimeout(vigia); vigia = null; } };
  let irCartao = null;
  function resetPix() {
    pararVigia(); if (irCartao) { clearTimeout(irCartao); irCartao = null; }
    ['okPix', 'okPixErro', 'okPixPago', 'okCartao'].forEach(id => { $(id).hidden = true; });
    $('okPixImg').hidden = true; $('okPixCopia').parentElement.hidden = false; $('okPixInfo').hidden = false; $('okPixLabel').hidden = false;
  }
  function pixConfirmado() {   // some o QR Code e mostra a confirmação
    $('okPixImg').hidden = true; $('okPixCopia').parentElement.hidden = true; $('okPixInfo').hidden = true; $('okPixLabel').hidden = true; $('okPixPago').hidden = false;
  }
  function mostrarPix(j, tel) {
    resetPix();
    if (j.cartao_erro) { $('okPixErro').textContent = j.cartao_erro + ' O seu pedido já foi recebido: toque em “Acompanhar meu pedido” para pagar com cartão depois.'; $('okPixErro').hidden = false; return; }
    if (j.cartao) {   // vai para a página do Mercado Pago (e volta para o link do pedido com a confirmação)
      $('okCartao').hidden = false; $('okCartaoIr').href = j.cartao;
      irCartao = setTimeout(() => { location.href = j.cartao; }, 2500);
      return;
    }
    if (j.pix_erro) { $('okPixErro').textContent = j.pix_erro + ' O seu pedido já foi recebido: toque em “Acompanhar meu pedido” para gerar o Pix de novo.'; $('okPixErro').hidden = false; return; }
    if (!j.pix) return;
    const px = j.pix;
    $('okPix').hidden = false; $('okPixCopia').value = px.copia;
    if (px.img) { $('okPixImg').src = px.img; $('okPixImg').hidden = false; }
    $('okPixInfo').textContent = 'Abra o app do seu banco, escolha Pix e pague com o QR Code ou com o código copiado.' + (px.expiraTxt ? ' Vale até ' + px.expiraTxt + '.' : '');
    $('okPixCopiar').onclick = async () => {
      try { await navigator.clipboard.writeText(px.copia); } catch (e) { $('okPixCopia').select(); try { document.execCommand('copy'); } catch (e2) {} }
      const b = $('okPixCopiar'); b.innerHTML = '<i class="bi bi-check-lg" aria-hidden="true"></i> Copiado'; setTimeout(() => { b.innerHTML = '<i class="bi bi-clipboard" aria-hidden="true"></i> Copiar'; }, 2000);
    };
    vigiar(j.numero, tel, Date.now());
  }
  async function vigiar(numero, tel, inicio) {   // pergunta ao servidor (que pergunta ao Mercado Pago) se o Pix já foi pago
    if ($('paneOk').hidden || Date.now() - inicio > 40 * 60 * 1000) return;
    try {
      const fd = new FormData(); fd.set('csrf', D.csrf); fd.set('numero', numero); fd.set('telefone', tel);
      const r = await fetch('acompanhar.php', {method: 'POST', body: fd, headers: {'Accept': 'text/html'}});
      if (r.ok) {
        const s = new DOMParser().parseFromString(await r.text(), 'text/html').querySelector('#resultado [data-pix]'); const st = s ? s.dataset.pix : '';
        if (st === 'Pago') { pixConfirmado(); return; }
        if (st && st !== 'Aguardando') { $('okPixInfo').textContent = 'Este Pix não está mais valendo. Toque em “Acompanhar meu pedido” para gerar um novo.'; return; }
      }
    } catch (e) { /* sem conexão agora: tenta de novo */ }
    vigia = setTimeout(() => vigiar(numero, tel, inicio), 8000);
  }

  const passo = p => {   // 'itens' | 'dados' | 'ok'
    $('paneItens').hidden = p !== 'itens'; $('paneDados').hidden = p !== 'dados'; $('paneOk').hidden = p !== 'ok';
    $('cartMais').hidden = $('cartAvancar').hidden = p !== 'itens';
    $('cartVoltar').hidden = $('cartEnviar').hidden = p !== 'dados';
    $('cartRodape').hidden = p === 'ok';
    $('cartTitulo').textContent = p === 'itens' ? 'Meu pedido' : p === 'dados' ? 'Seus dados' : 'Pedido enviado';
    erro($('cartErro'), '');
  };
  const abrirCarrinho = () => { passo('itens'); renderCart(); mCart.show(); };
  document.querySelectorAll('[data-abrir-carrinho]').forEach(b => { b.onclick = abrirCarrinho; });
  $('cartMais').onclick = () => mCart.hide();
  $('cartAvancar').onclick = () => { passo('dados'); montarEntrega(); atualizarConta(); preencher(); cotar(); setTimeout(() => $('fNome').focus(), 300); };
  $('cartVoltar').onclick = () => passo('itens');
  $('okNovo').onclick = () => { mCart.hide(); };

  /* ---------- Envio ---------- */
  $('cartEnviar').onclick = async () => {
    if (enviando) return;
    erro($('cartErro'), '');
    const nome = $('fNome').value.trim().replace(/\s+/g, ' '), tel = $('fTel').value.trim(), end = $('fEnd').value.trim();
    const dig = tel.replace(/\D/g, '');
    if (nome.split(' ').length < 2 || nome.length < 5) { erro($('cartErro'), 'Informe seu nome completo (nome e sobrenome).'); $('fNome').focus(); return; }
    if (dig.length < 10 || dig.length > 13) { erro($('cartErro'), 'Informe o telefone com DDD, por exemplo (98) 91234-5678.'); $('fTel').focus(); return; }
    if (entregaAtual() === 'Delivery' && end.length < 10) { erro($('cartErro'), 'Informe o endereço completo para a entrega (rua, número, bairro e cidade).'); $('fEnd').focus(); return; }
    if (!$('grpPgto').hidden && pgtoAtual() === 'Pix' && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test($('fEmail').value.trim())) { erro($('cartErro'), 'Informe um e-mail válido. O Mercado Pago exige o e-mail para gerar o Pix.'); $('fEmail').focus(); return; }
    const criar = criarConta();
    if (criar && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test($('fEmail').value.trim())) { erro($('cartErro'), 'Para criar a conta, informe um e-mail válido.'); $('fEmail').focus(); return; }
    if (criar && $('fSenha').value.length < 6) { erro($('cartErro'), 'A senha da conta precisa ter pelo menos 6 caracteres.'); $('fSenha').focus(); return; }
    const fd = new FormData($('paneDados'));
    if (!criar) { fd.delete('senha'); fd.delete('criar_conta'); } else fd.set('lembrar', '1');
    fd.set('csrf', D.csrf);
    fd.set('itens', JSON.stringify(cart.map(i => ({id: i.pid, nome: i.nome, qtd: i.qtd, obs: i.obs}))));
    cart.forEach((i, n) => { if (i.file) fd.append('arte_' + n, i.file, i.file.name); });
    const btn = $('cartEnviar'), txt = btn.querySelector('span').textContent;
    enviando = true; btn.disabled = true; btn.querySelector('span').textContent = 'Enviando…';
    try {
      const r = await fetch('loja.php', {method: 'POST', body: fd, headers: {'Accept': 'application/json'}});
      let j; try { j = await r.json(); } catch (e) { throw new Error(r.status === 419 ? 'A página ficou aberta por muito tempo. Recarregue a página e refaça o pedido.' : 'Não foi possível enviar agora. Confira sua conexão e tente de novo.'); }
      if (!j.ok) throw new Error(j.msg || 'Não foi possível enviar o pedido.');
      enviado = true;
      $('okNumero').textContent = '#' + j.numero;
      $('okTotal').textContent = j.total > 0 ? 'Total: ' + brl(j.total) : '';
      $('okAcompanhar').href = 'acompanhar.php?n=' + j.numero;
      const z = $('okZap'); z.hidden = !j.whats; if (j.whats) z.href = j.whats;
      try { const lista = JSON.parse(localStorage.getItem('rainha_pedidos') || '[]').filter(x => x.n !== j.numero); lista.unshift({n: j.numero, t: tel}); localStorage.setItem('rainha_pedidos', JSON.stringify(lista.slice(0, 5))); } catch (e) {}
      $('okConta').hidden = !j.conta;
      if (j.conta) { conta = j.conta; atualizarConta(); }
      cart = []; enviado = true; limparSalvo(); renderCart(); passo('ok'); mostrarPix(j, tel);
    } catch (e) { erro($('cartErro'), e.message); }
    finally { enviando = false; btn.disabled = false; btn.querySelector('span').textContent = txt; }
  };
  $('mCarrinho').addEventListener('hidden.bs.modal', () => { if (!$('paneOk').hidden) { pararVigia(); passo('itens'); $('paneDados').reset(); resetPix(); $('okConta').hidden = true; if ($('grpSenha')) $('grpSenha').hidden = true; atualizarConta(); montarPagamento(); enviado = false; } });

  /* ---------- Busca e categorias da vitrine ---------- */
  const cards = [...document.querySelectorAll('#vitrine .lj-card')];
  let catAtual = 'todos', termo = '';
  /* ---------- Favoritos (coração líquido; ficam guardados neste aparelho) ---------- */
  const FAV = 'rainha_favs';
  let favs = new Set(); try { favs = new Set(JSON.parse(localStorage.getItem(FAV) || '[]').map(Number).filter(id => prods.has(id))); } catch (e) {}
  function pintarFav(btn, on, anim) {
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    const svg = btn.querySelector('svg'), p = prods.get(+(btn.dataset.fav || btn.dataset.id)), nome = p ? p.nome : 'produto';
    if (svg) { if (anim && window.RainhaCoracaoEncher) RainhaCoracaoEncher(svg, on); else svg.style.setProperty('--nivel', on ? 1 : 0); }
    btn.setAttribute('aria-label', (on ? 'Tirar dos favoritos: ' : 'Favoritar ') + nome);
    const t = btn.querySelector('span'); if (t) t.textContent = on ? 'Nos favoritos' : 'Favoritar';
  }
  function atualizarFavs() {
    const n = favs.size; if ($('chipFav')) { $('chipFav').hidden = n === 0; $('favN').textContent = n ? '(' + n + ')' : ''; }
    if (!n && catAtual === 'favoritos') { catAtual = 'todos'; $('chips').querySelectorAll('.lj-chip').forEach(x => x.classList.toggle('ativo', x.dataset.cat === 'todos')); }
  }
  function alternarFav(id, anim) {
    if (favs.has(id)) favs.delete(id); else favs.add(id);
    try { localStorage.setItem(FAV, JSON.stringify([...favs])); } catch (e) {}
    document.querySelectorAll('[data-fav="' + id + '"]').forEach(b => pintarFav(b, favs.has(id), anim));
    if (+$('dtFav').dataset.id === id) pintarFav($('dtFav'), favs.has(id), anim);
    atualizarFavs(); filtrar();
  }
  function coracoesHtml(n) {
    if (!window.RainhaCoracao) return '<span class="visually-hidden">' + n + ' de 5</span>';
    return '<span class="coracoes pequenos" role="img" aria-label="' + String(n).replace('.', ',') + ' de 5 corações">' + [0, 1, 2, 3, 4].map(i => RainhaCoracao(Math.max(0, Math.min(1, n - i)))).join('') + '</span>';
  }
  $('dtFav').addEventListener('click', () => alternarFav(+$('dtFav').dataset.id, true));
  function filtrar() {
    const t = norm(termo); let reais = 0, visiveis = 0;
    cards.forEach(c => {
      const livre = c.hasAttribute('data-livre');
      const fid = c.querySelector('[data-fav]'), okCat = catAtual === 'todos' || (catAtual === 'favoritos' ? !!fid && favs.has(+fid.dataset.fav) : c.dataset.cat === catAtual);
      const mostra = okCat && (!t || norm(c.dataset.nome).includes(t));
      c.hidden = !mostra; if (mostra) { visiveis++; if (!livre) reais++; }
    });
    $('semResultado').hidden = visiveis > 0;
    $('contagem').textContent = reais === 1 ? '1 produto' : reais + ' produtos';
  }
  if ($('chips')) $('chips').addEventListener('click', ev => {
    const b = ev.target.closest('[data-cat]'); if (!b) return;
    catAtual = b.dataset.cat; $('chips').querySelectorAll('.lj-chip').forEach(x => x.classList.toggle('ativo', x === b)); filtrar();
  });
  document.querySelectorAll('[data-fav]').forEach(b => pintarFav(b, favs.has(+b.dataset.fav), false)); atualizarFavs();
  $('busca').addEventListener('input', () => { termo = $('busca').value; filtrar(); });
  $('busca').addEventListener('keydown', ev => { if (ev.key === 'Enter') { ev.preventDefault(); const v = document.getElementById('vitrine'); if (v) v.scrollIntoView({behavior: 'smooth', block: 'start'}); } });
  document.querySelectorAll('[data-busca-foco]').forEach(b => { b.onclick = () => { window.scrollTo({top: 0, behavior: 'smooth'}); $('busca').focus(); }; });
  filtrar();

  CAMPOS.forEach(id => { $(id).addEventListener('input', salvarLogo); $(id).addEventListener('change', salvarLogo); });
  document.querySelectorAll('input[name="entrega"],input[name="pgto"]').forEach(r => r.addEventListener('change', salvarLogo));
  window.addEventListener('pagehide', salvar);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') salvar(); });

  atualizarConta();
  renderCart();
  restaurar().catch(() => null).then(r => {
    restaurado = true; renderCart(); aplicarEntrega();
    if (r && r.n > 0) {
      let m = 'Recuperamos o seu pedido: ' + r.n + (r.n === 1 ? ' item' : ' itens') + '.';
      if (r.tirados) m += ' ' + r.tirados + (r.tirados === 1 ? ' produto saiu da loja e foi removido.' : ' produtos saíram da loja e foram removidos.');
      if (r.semArte) m += ' Reenvie a arte indicada no pedido.';
      aviso(m, 5200);
    }
    const q = new URLSearchParams(location.search);
    if (q.get('carrinho') === '1') { abrirCarrinho(); history.replaceState(null, '', 'loja.php'); }
    else if (q.get('buscar') === '1') { $('busca').focus(); }
  });
})();
