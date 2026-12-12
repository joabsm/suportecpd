// Área do cliente: vitrine → personalizar → meu pedido → dados → envio. Tudo em memória (as artes são arquivos, não ficam salvas se a página fechar).
(() => {
  'use strict';
  const D = JSON.parse(document.getElementById('dados').textContent);
  const $ = id => document.getElementById(id);
  const brl = v => v.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
  const prods = new Map(D.produtos.map(p => [p.id, p]));
  const mItem = new bootstrap.Modal($('mItem')), mCart = new bootstrap.Modal($('mCarrinho')), mDet = new bootstrap.Modal($('mDet'));
  let depoisDet = 0;           // produto a personalizar quando o modal de detalhes terminar de fechar
  let cart = [];               // {pid, nome, preco, qtd, obs, file, previa, foto}
  let atual = null;            // produto aberto no modal (ou {id:0} = sob medida)
  let arteAtual = null;        // File escolhido no modal
  let enviado = false, enviando = false;

  const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const erro = (el, msg) => { el.textContent = msg; el.hidden = !msg; if (msg) el.scrollIntoView({block: 'nearest'}); };
  const aviso = txt => { $('toastTxt').textContent = txt; bootstrap.Toast.getOrCreateInstance($('toastAdd'), {delay: 2200}).show(); };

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
  function abrirItem(id) {
    atual = id ? prods.get(id) : {id: 0, nome: 'Algo sob medida', desc: 'Conte a sua ideia e nós preparamos um orçamento.', preco: 0, foto: null};
    if (!atual) return;
    $('itTitulo').textContent = id ? 'Personalizar produto' : 'Pedido sob medida';
    $('itNome').textContent = id ? atual.nome : 'Pedido sob medida';
    $('itDesc').textContent = atual.desc || '';
    $('itPreco').textContent = atual.preco > 0 ? brl(atual.preco) : 'Valor a combinar';
    $('itFoto').innerHTML = atual.foto ? `<img src="${esc(atual.foto)}" alt="">` : `<i class="bi bi-${id ? 'gift' : 'stars'}" aria-hidden="true"></i>`;
    $('itLivreBox').hidden = !!id; $('itLivre').value = '';
    $('itQtd').value = 1; $('itObs').value = ''; $('itArte').value = ''; arteAtual = null; $('itPrevia').hidden = true;
    erro($('itErro'), '');
    mItem.show();
  }
  /* ---------- Detalhes do produto ---------- */
  function abrirDetalhe(id) {
    const p = prods.get(id); if (!p) return;
    $('dtNome').textContent = p.nome;
    $('dtPreco').textContent = p.preco > 0 ? brl(p.preco) : 'Sob consulta';
    $('dtDesc').textContent = p.desc || ''; $('dtDesc').hidden = !p.desc;
    $('dtDetalhes').textContent = p.detalhes || ''; $('dtDetalhes').hidden = !p.detalhes;
    $('dtFoto').innerHTML = p.fotoG ? `<img src="${esc(p.fotoG)}" alt="${esc(p.nome)}" decoding="async">` : '<i class="bi bi-gift" aria-hidden="true"></i>';
    $('dtCredito').textContent = p.credito ? 'Foto: ' + p.credito : ''; $('dtCredito').hidden = !p.credito;
    $('dtEscolher').dataset.id = id;
    mDet.show();
  }
  $('dtEscolher').onclick = () => { depoisDet = +$('dtEscolher').dataset.id; mDet.hide(); };
  $('mDet').addEventListener('hidden.bs.modal', () => { if (depoisDet) { const id = depoisDet; depoisDet = 0; abrirItem(id); } });
  document.addEventListener('click', ev => {
    const d = ev.target.closest('[data-detalhe]'); if (d) { abrirDetalhe(+d.dataset.detalhe); return; }
    const b = ev.target.closest('[data-produto]'); if (b) abrirItem(+b.dataset.produto);
  });
  const qtdAjusta = d => { $('itQtd').value = Math.max(1, Math.min(999, (parseInt($('itQtd').value, 10) || 1) + d)); };
  $('qtdMenos').onclick = () => qtdAjusta(-1); $('qtdMais').onclick = () => qtdAjusta(1);

  $('itArte').addEventListener('change', async ev => {
    const f = ev.target.files[0]; arteAtual = null; $('itPrevia').hidden = true; erro($('itErro'), '');
    if (!f) return;
    try {
      arteAtual = await preparar(f);
      $('itPreviaImg').src = URL.createObjectURL(arteAtual); $('itPrevia').hidden = false;
    } catch (e) { ev.target.value = ''; erro($('itErro'), e.message); }
  });
  $('itArteRemover').onclick = () => { $('itArte').value = ''; arteAtual = null; $('itPrevia').hidden = true; };

  $('itAdd').onclick = () => {
    erro($('itErro'), '');
    const livre = $('itLivre').value.trim();
    if (!atual.id && livre.length < 3) { erro($('itErro'), 'Diga qual produto você quer.'); $('itLivre').focus(); return; }
    if (cart.length >= D.maxItens) { erro($('itErro'), `O pedido pode ter até ${D.maxItens} itens. Finalize este e faça outro.`); return; }
    const qtd = Math.max(1, Math.min(999, parseInt($('itQtd').value, 10) || 1));
    cart.push({pid: atual.id || 0, nome: atual.id ? atual.nome : livre, preco: atual.preco || 0, qtd, obs: $('itObs').value.trim(), file: arteAtual, previa: arteAtual ? URL.createObjectURL(arteAtual) : null, foto: atual.foto || null});
    mItem.hide(); renderCart(); aviso('Adicionado ao seu pedido!');
  };

  /* ---------- Carrinho ---------- */
  function total() { return cart.reduce((s, i) => s + i.qtd * i.preco, 0); }
  function renderCart() {
    $('cartCount').textContent = cart.reduce((s, i) => s + i.qtd, 0);
    const lista = $('cartLista'); lista.innerHTML = '';
    cart.forEach((it, idx) => {
      const li = document.createElement('li');
      const img = it.previa || it.foto;
      li.innerHTML = `<div class="lj-mini">${img ? `<img src="${esc(img)}" alt="">` : '<i class="bi bi-gift" aria-hidden="true"></i>'}</div>
        <div class="flex-grow-1 min-w-0"><div class="lj-item-nome">${esc(it.pid ? it.nome : 'Sob medida: ' + it.nome)}</div>
        <div class="small" style="color:var(--gold)">${it.preco > 0 ? brl(it.preco) + ' cada' : 'Valor a combinar'}</div>
        ${it.obs ? `<div class="lj-item-obs">${esc(it.obs)}</div>` : ''}
        ${it.file ? '<div class="small text-success"><i class="bi bi-image" aria-hidden="true"></i> Sua arte será enviada</div>' : ''}
        <div class="lj-qtd"><button type="button" class="btn btn-outline-secondary" data-q="-1" aria-label="Diminuir quantidade de ${esc(it.nome)}"><i class="bi bi-dash" aria-hidden="true"></i></button><output aria-live="polite">${it.qtd}</output><button type="button" class="btn btn-outline-secondary" data-q="1" aria-label="Aumentar quantidade de ${esc(it.nome)}"><i class="bi bi-plus" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm text-danger text-decoration-none ms-2" data-rm aria-label="Remover ${esc(it.nome)} do pedido"><i class="bi bi-trash" aria-hidden="true"></i> Remover</button></div></div>`;
      li.querySelectorAll('[data-q]').forEach(b => b.onclick = () => { it.qtd = Math.max(1, Math.min(999, it.qtd + +b.dataset.q)); renderCart(); });
      li.querySelector('[data-rm]').onclick = () => { cart.splice(idx, 1); renderCart(); };
      lista.appendChild(li);
    });
    $('cartVazio').hidden = cart.length > 0; $('cartTotalBox').hidden = $('cartAviso').hidden = cart.length === 0;
    $('cartTotal').textContent = brl(total());
    $('cartAvancar').disabled = cart.length === 0;
  }
  const passo = p => {   // 'itens' | 'dados' | 'ok'
    $('paneItens').hidden = p !== 'itens'; $('paneDados').hidden = p !== 'dados'; $('paneOk').hidden = p !== 'ok';
    $('cartMais').hidden = $('cartAvancar').hidden = p !== 'itens';
    $('cartVoltar').hidden = $('cartEnviar').hidden = p !== 'dados';
    $('cartRodape').hidden = p === 'ok';
    $('cartTitulo').textContent = p === 'itens' ? 'Meu pedido' : p === 'dados' ? 'Seus dados' : 'Pedido enviado';
    erro($('cartErro'), '');
  };
  $('btnCarrinho').onclick = () => { passo('itens'); renderCart(); mCart.show(); };
  $('cartMais').onclick = () => mCart.hide();
  $('cartAvancar').onclick = () => { passo('dados'); setTimeout(() => $('fNome').focus(), 300); };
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
    if (end.length < 10) { erro($('cartErro'), 'Informe o endereço completo (rua, número, bairro e cidade).'); $('fEnd').focus(); return; }
    const fd = new FormData($('paneDados'));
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
      $('okAcompanhar').href = 'acompanhar.php?n=' + j.numero;
      const z = $('okZap'); z.hidden = !j.whats; if (j.whats) z.href = j.whats;
      try { const lista = JSON.parse(localStorage.getItem('rainha_pedidos') || '[]').filter(x => x.n !== j.numero); lista.unshift({n: j.numero, t: tel}); localStorage.setItem('rainha_pedidos', JSON.stringify(lista.slice(0, 5))); } catch (e) {}
      cart = []; enviado = true; renderCart(); passo('ok');
    } catch (e) { erro($('cartErro'), e.message); }
    finally { enviando = false; btn.disabled = false; btn.querySelector('span').textContent = txt; }
  };
  $('mCarrinho').addEventListener('hidden.bs.modal', () => { if (!$('paneOk').hidden) { passo('itens'); $('paneDados').reset(); enviado = false; } });

  window.addEventListener('beforeunload', e => { if (cart.length && !enviado) { e.preventDefault(); e.returnValue = ''; } });
  renderCart();
})();
