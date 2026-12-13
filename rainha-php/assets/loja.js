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
    $('itPreco').innerHTML = atual.de ? `<s class="text-secondary fw-normal small">${brl(atual.de)}</s> ${brl(atual.preco)}` : (atual.preco > 0 ? brl(atual.preco) : 'Valor a combinar');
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
    $('dtPreco').innerHTML = p.de ? `<s class="text-secondary fw-normal fs-6">${brl(p.de)}</s> ${brl(p.preco)}` : (p.preco > 0 ? brl(p.preco) : 'Sob consulta');
    const pr = $('dtPromo'); pr.hidden = !p.de;
    if (p.de) pr.innerHTML = `<span class="badge text-bg-danger">Promoção -${Math.round(100 - p.preco / p.de * 100)}%</span>` + (p.ate ? ` <span class="text-secondary">válida até ${p.ate.split('-').reverse().join('/')}</span>` : '');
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
    const b = $('btnConta');
    if (b && conta && b.tagName !== 'A') {   // o botão "Entrar" vira "Olá, Maria"
      const a = document.createElement('a'), pri = conta.nome.split(' ')[0];
      a.id = 'btnConta'; a.className = 'btn btn-sm btn-outline-primary'; a.href = 'minha_conta.php'; a.setAttribute('aria-label', 'Minha conta (' + pri + ')');
      a.innerHTML = '<i class="bi bi-person-check" aria-hidden="true"></i> <span>Olá, ' + esc(pri) + '</span>'; b.replaceWith(a);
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
    if ($('btnConta') && $('btnConta').tagName === 'BUTTON') $('btnConta').onclick = () => abrirConta(false);
    $('contaEntrar').onclick = () => abrirConta(true);
    $('mConta').addEventListener('hidden.bs.modal', () => { if (reabrirCarrinho) { reabrirCarrinho = false; mCart.show(); } });
    $('fLogin').addEventListener('submit', ev => { ev.preventDefault(); enviarConta($('fLogin'), $('lgBtn'), 'entrar'); });
    $('fNova').addEventListener('submit', ev => { ev.preventDefault(); enviarConta($('fNova'), $('ncBtn'), 'criar'); });
    $('fCriar').addEventListener('change', () => { $('grpSenha').hidden = !$('fCriar').checked; if ($('fCriar').checked) setTimeout(() => $('fSenha').focus(), 50); montarPagamento(); });
  }

  /* ---------- Pagamento por Pix (só aparece se a loja ligou o Pix e se todos os itens têm preço) ---------- */
  const PX = D.pix || {ativo: false, minimo: 1};
  let ultimoTotal = 0;
  const pgtoAtual = () => (document.querySelector('input[name="pgto"]:checked') || {}).value || '';
  const pixPossivel = () => PX.ativo && cart.length > 0 && cart.every(i => i.preco > 0) && ultimoTotal >= PX.minimo;
  function montarPagamento() {
    const ok = pixPossivel();
    $('grpPgto').hidden = !ok;
    $('opDepois').hidden = ok && PX.obrigatorio;
    if (ok) { if (!pgtoAtual() || (PX.obrigatorio && pgtoAtual() === 'Depois')) document.querySelector('input[name="pgto"][value="Pix"]').checked = true; }
    else document.querySelectorAll('input[name="pgto"]').forEach(r => { r.checked = false; });
    document.querySelectorAll('#grpPgto .lj-op').forEach(l => l.classList.toggle('on', l.querySelector('input').checked));
    const pix = ok && pgtoAtual() === 'Pix';
    $('grpEmail').hidden = !(pix || criarConta());
    $('grpEmail').querySelector('.form-text').textContent = pix ? 'O Mercado Pago exige o e-mail para gerar o Pix.' : 'Usado para entrar na sua conta.';
    $('cartEnviar').querySelector('span').textContent = pix ? 'Finalizar e gerar o Pix' : 'Finalizar pedido';
  }
  document.querySelectorAll('input[name="pgto"]').forEach(r => r.addEventListener('change', montarPagamento));
  let vigia = null;
  const pararVigia = () => { if (vigia) { clearTimeout(vigia); vigia = null; } };
  function resetPix() {
    pararVigia();
    ['okPix', 'okPixErro', 'okPixPago'].forEach(id => { $(id).hidden = true; });
    $('okPixImg').hidden = true; $('okPixCopia').parentElement.hidden = false; $('okPixInfo').hidden = false; $('okPixLabel').hidden = false;
  }
  function pixConfirmado() {   // some o QR Code e mostra a confirmação
    $('okPixImg').hidden = true; $('okPixCopia').parentElement.hidden = true; $('okPixInfo').hidden = true; $('okPixLabel').hidden = true; $('okPixPago').hidden = false;
  }
  function mostrarPix(j, tel) {
    resetPix();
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
  $('btnCarrinho').onclick = () => { passo('itens'); renderCart(); mCart.show(); };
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
      cart = []; enviado = true; renderCart(); passo('ok'); mostrarPix(j, tel);
    } catch (e) { erro($('cartErro'), e.message); }
    finally { enviando = false; btn.disabled = false; btn.querySelector('span').textContent = txt; }
  };
  $('mCarrinho').addEventListener('hidden.bs.modal', () => { if (!$('paneOk').hidden) { pararVigia(); passo('itens'); $('paneDados').reset(); resetPix(); $('okConta').hidden = true; if ($('grpSenha')) $('grpSenha').hidden = true; atualizarConta(); montarPagamento(); enviado = false; } });

  atualizarConta();
  window.addEventListener('beforeunload', e => { if (cart.length && !enviado) { e.preventDefault(); e.returnValue = ''; } });
  renderCart();
})();
