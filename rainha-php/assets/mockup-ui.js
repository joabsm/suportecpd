/* Interface do estúdio de Mockup 3D (mockup.php). O motor 3D fica em mockup-studio.js (window.RainhaStudio). */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var MK = window.MK || { csrf: '', pedidos: [] };

  var ICONES = { caneca: 'cup-hot', termico: 'cup-straw', longdrink: 'cup', squeeze: 'droplet', garrafa: 'thermometer-half', camiseta: 'handbag', azulejo: 'grid-3x3-gap', quadro: 'image' };
  var ACAB = { brilhante: 'Brilhante', fosco: 'Fosco', metalico: 'Metálico', jateado: 'Jateado', tecido: 'Tecido' };
  var PROP = { '1:1': 'Quadrado 1:1', '4:5': 'Retrato 4:5', '3:2': 'Paisagem 3:2', '16:9': 'Vídeo 16:9', '9:16': 'Stories 9:16' };
  var CORES = ['#ffffff', '#f5efe6', '#111111', '#c2336a', '#e53935', '#f4a6c0', '#fb8c00', '#fdd835', '#43a047', '#00897b', '#1e88e5', '#283593', '#8e24aa', '#8d6e63', '#9e9e9e'];
  var UNID = { 'arte.escala': '%', 'arte.rot': '°', 'texto.rot': '°' };

  var api = null, st = null;
  var arte = { blob: null, ext: 'png' };       // arquivo da arte que está no produto (já reduzido)
  var atual = { id: 0, nome: '', pedido: 0 };   // mockup aberto da galeria (id 0 = novo)
  var fotoUrl = null, galCarregada = false, excluirId = 0, planPendente = false;

  /* ---------------------------------------------------------------- utilidades */
  function aviso(txt, tipo) {
    var t = $('#mkToast');
    $('#mkToastTxt').textContent = txt;
    t.className = 'toast align-items-center border-0 text-bg-' + (tipo || 'success');
    window.bootstrap.Toast.getOrCreateInstance(t, { delay: 4200 }).show();
  }
  function erroGrave(txt) { var b = $('#mkErro'); b.textContent = txt; b.hidden = false; }
  function getp(o, p) { return p.split('.').reduce(function (a, k) { return a == null ? a : a[k]; }, o); }
  function patchDe(p, v) { var ks = p.split('.'), o = {}, c = o; ks.forEach(function (k, i) { c[k] = i === ks.length - 1 ? v : {}; c = c[k]; }); return o; }
  function mudar(p, v) { if (api) api.atualizar(patchDe(p, v)); }
  function carimbo() { var d = new Date(), z = function (n) { return String(n).padStart(2, '0'); }; return d.getFullYear() + z(d.getMonth() + 1) + z(d.getDate()) + '-' + z(d.getHours()) + z(d.getMinutes()); }
  function baixarBlob(blob, nome) {
    var a = document.createElement('a'), u = URL.createObjectURL(blob);
    a.href = u; a.download = nome; document.body.appendChild(a); a.click(); a.remove();
    setTimeout(function () { URL.revokeObjectURL(u); }, 4000);
  }
  function chamar(acao, dados) {
    var opt = { credentials: 'same-origin' }, url = 'api_mockup.php?acao=' + encodeURIComponent(acao);
    if (dados instanceof FormData) { dados.append('csrf', MK.csrf); dados.append('acao', acao); opt.method = 'POST'; opt.body = dados; url = 'api_mockup.php'; }
    else if (dados) url += '&' + new URLSearchParams(dados).toString();
    return fetch(url, opt).then(function (r) {
      return r.text().then(function (t) {
        var j; try { j = JSON.parse(t); } catch (e) { throw new Error(r.status === 403 || r.status === 419 ? 'A sessão expirou. Atualize a página.' : 'O servidor não respondeu direito. Atualize a página e tente de novo.'); }
        if (!j.ok) throw new Error(j.msg || 'Não foi possível concluir.');
        return j;
      });
    });
  }
  function carregarImagem(fonte) {
    return new Promise(function (ok, no) {
      var im = new Image(), u = typeof fonte === 'string' ? fonte : URL.createObjectURL(fonte);
      im.onload = function () { ok({ img: im, url: u }); };
      im.onerror = function () { no(new Error('Não consegui abrir essa imagem.')); };
      im.src = u;
    });
  }
  function paraBlob(cv, tipo, q) { return new Promise(function (ok) { cv.toBlob(ok, tipo, q); }); }

  /* reduz a arte para no máx. 2400 px e menos de 4,5 MB (limite do servidor: 5 MB) */
  function prepararArte(arq) {
    var LIM = 4.5 * 1024 * 1024;
    return carregarImagem(arq).then(function (r) {
      var im = r.img, w = im.naturalWidth, h = im.naturalHeight, m = Math.max(w, h);
      var tipoOrig = arq.type;
      if (m <= 2400 && arq.size <= LIM && /^image\/(png|jpeg|webp)$/.test(tipoOrig)) {
        return { canvas: null, img: im, blob: arq, ext: tipoOrig === 'image/jpeg' ? 'jpg' : tipoOrig.split('/')[1], url: r.url };
      }
      var k = Math.min(1, 2400 / m);
      var cv = document.createElement('canvas'); cv.width = Math.round(w * k); cv.height = Math.round(h * k);
      cv.getContext('2d').drawImage(im, 0, 0, cv.width, cv.height);
      return paraBlob(cv, 'image/png').then(function (b) {
        if (b && b.size <= LIM) return { canvas: cv, blob: b, ext: 'png' };
        return paraBlob(cv, 'image/webp', 0.92).then(function (b2) {
          if (b2 && b2.type === 'image/webp' && b2.size <= LIM) return { canvas: cv, blob: b2, ext: 'webp' };
          return paraBlob(cv, 'image/jpeg', 0.9).then(function (b3) { return { canvas: cv, blob: b3, ext: 'jpg' }; });
        });
      });
    });
  }
  function aplicarArte(arq) {
    return prepararArte(arq).then(function (p) {
      arte = { blob: p.blob, ext: p.ext };
      api.arte(p.canvas || p.img);
      mostrarArte();
      return p;
    });
  }
  function mostrarArte() {
    var tem = api.temArte() && !!arte.blob;
    $('#mkArteCtl').hidden = !tem; $('#mkPlanBox').hidden = !tem;
    if (tem) { planejar(); }
  }
  function planejar() {
    if (planPendente) return; planPendente = true;
    requestAnimationFrame(function () {
      planPendente = false;
      var box = $('#mkPlanBox');
      if (box.hidden || $('.mk-aba[data-aba="arte"]').hidden) return;
      try { api.planificacao($('#mkPlan')); } catch (e) { /* sem planificação */ }
    });
  }

  /* ---------------------------------------------------------------- sincroniza os controles com o estado */
  function sync(s) {
    if (!api) return;
    st = s;
    $$('[data-k]').forEach(function (el) {
      var v = getp(s, el.dataset.k);
      if (el.type === 'checkbox') el.checked = !!v;
      else if (document.activeElement !== el && v != null) el.value = (el.type === 'color' && !v) ? '#ffffff' : v;
      var o = el.type === 'range' ? el.parentNode.querySelector('output') : null;
      if (o) o.textContent = Math.round(Number(v)) + (UNID[el.dataset.k] || '');
    });
    $$('[data-seg]').forEach(function (g) {
      var v = getp(s, g.dataset.seg);
      $$('button', g).forEach(function (b) { b.classList.toggle('on', b.dataset.v === String(v)); });
    });
    $$('#mkProds button').forEach(function (b) { var on = b.dataset.p === s.produto; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); });
    $$('.mk-sw').forEach(function (g) {
      var v = (s[g.dataset.cores] || '').toLowerCase();
      $$('button', g).forEach(function (b) { b.classList.toggle('on', b.dataset.c === v); });
      var ci = $('input[type=color]', g); if (ci && document.activeElement !== ci) ci.value = v;
    });
    var def = api.produtos[s.produto];
    $('#mkLbSec').textContent = 'Cor: ' + def.sec.toLowerCase();
    var ac = $('#mkAcab');
    if (ac.dataset.p !== s.produto) {
      ac.dataset.p = s.produto; ac.innerHTML = '';
      def.acab.forEach(function (a) { var b = document.createElement('button'); b.type = 'button'; b.dataset.v = a; b.textContent = ACAB[a] || a; ac.appendChild(b); });
      $('#mkAcabBox').hidden = def.acab.length < 2;
    }
    $$('button', ac).forEach(function (b) { b.classList.toggle('on', b.dataset.v === s.aca); });
    $('#mkAreaBox').hidden = !def.volta;
    $('#mkTxCtl').classList.toggle('mk-off', !s.texto.ativo);
    var f = s.cena.fundo;
    $('#mkFundoCores').hidden = !(f === 'gradiente' || f === 'solido');
    $('#mkC2Box').hidden = f !== 'gradiente';
    $('#mkFundoFoto').hidden = f !== 'imagem';
    planejar();
  }

  /* ---------------------------------------------------------------- montagem dos controles */
  function montarCores() {
    $$('.mk-sw').forEach(function (g) {
      var chave = g.dataset.cores;
      CORES.forEach(function (c) {
        var b = document.createElement('button'); b.type = 'button'; b.dataset.c = c; b.style.background = c; b.setAttribute('aria-label', 'Cor ' + c);
        b.addEventListener('click', function () { mudar(chave, c); });
        g.appendChild(b);
      });
      var l = document.createElement('label'); l.className = 'mk-custom'; l.title = 'Outra cor';
      l.innerHTML = '<i class="bi bi-eyedropper" aria-hidden="true"></i><input type="color" aria-label="Escolher outra cor">';
      $('input', l).addEventListener('input', function (e) { mudar(chave, e.target.value); });
      g.appendChild(l);
    });
  }
  function montarSegs() {
    var luz = $('#mkLuz'); Object.keys(api.luzes).forEach(function (k) { var b = document.createElement('button'); b.type = 'button'; b.dataset.v = k; b.textContent = api.luzes[k]; luz.appendChild(b); });
    var pr = $('#mkProp'); api.proporcoes.forEach(function (k) { var b = document.createElement('button'); b.type = 'button'; b.dataset.v = k; b.textContent = PROP[k] || k; pr.appendChild(b); });
    $$('[data-seg]').forEach(function (g) {
      g.addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; mudar(g.dataset.seg, b.dataset.v); });
    });
    $('#mkAcab').addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) mudar('aca', b.dataset.v); });
    $('#mkLado').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; $$('#mkLado button').forEach(function (x) { x.classList.toggle('on', x === b); }); });
  }
  function ligarCampos() {
    $$('[data-k]').forEach(function (el) {
      var ev = (el.type === 'range' || el.type === 'color' || el.tagName === 'TEXTAREA') ? 'input' : 'change';
      el.addEventListener(ev, function () {
        var v = el.type === 'checkbox' ? el.checked : el.type === 'range' ? Number(el.value) : el.value;
        mudar(el.dataset.k, v);
      });
    });
    $('#mkTxSemCt').addEventListener('click', function () { mudar('texto.contorno', ''); aviso('Contorno removido.', 'secondary'); });
    $('#mkCentrar').addEventListener('click', function () { api.atualizar({ arte: { x: 0, y: 0, rot: 0 } }); });
  }
  function abaAtiva(nome) {
    $$('#mkTabs .nav-link').forEach(function (b) { b.classList.toggle('active', b.dataset.aba === nome); });
    $$('.mk-aba').forEach(function (a) { a.hidden = a.dataset.aba !== nome; });
    if (nome === 'arte') planejar();
  }
  function montarProdutos() {
    var box = $('#mkProds');
    Object.keys(api.produtos).forEach(function (id) {
      var b = document.createElement('button'); b.type = 'button'; b.dataset.p = id; b.setAttribute('aria-pressed', 'false');
      b.innerHTML = '<span class="mk-th"><i class="bi bi-' + (ICONES[id] || 'box') + '" aria-hidden="true"></i></span><span class="mk-pn">' + api.produtos[id].nome + '</span>';
      b.addEventListener('click', function () { api.produto(id); sync(api.estado()); });
      box.appendChild(b);
    });
  }
  /* miniaturas reais de cada produto, desenhadas pelo próprio motor */
  async function miniaturas() {
    var ini = api.estado(), stage = $('#mkStage');
    stage.style.visibility = 'hidden';
    try {
      var ids = Object.keys(api.produtos);
      for (var i = 0; i < ids.length; i++) {
        api.produto(ids[i]);
        var b = await api.exportarPNG({ lado: 220, transparente: true });
        if (!b) continue;
        var u = URL.createObjectURL(b), th = $('#mkProds button[data-p="' + ids[i] + '"] .mk-th');
        if (th) th.innerHTML = '<img alt="" src="' + u + '">';
      }
    } catch (e) { /* mantém os ícones */ }
    api.carregar(ini);
    stage.style.visibility = '';
    sync(api.estado());
  }

  /* ---------------------------------------------------------------- arquivos (arte e foto de fundo) */
  function ligarArquivos() {
    var drop = $('#mkDrop'), inp = $('#mkArqArte');
    drop.addEventListener('click', function () { inp.click(); });
    drop.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); inp.click(); } });
    ['dragenter', 'dragover'].forEach(function (n) { drop.addEventListener(n, function (e) { e.preventDefault(); drop.classList.add('over'); }); });
    ['dragleave', 'drop'].forEach(function (n) { drop.addEventListener(n, function (e) { e.preventDefault(); drop.classList.remove('over'); }); });
    drop.addEventListener('drop', function (e) { var f = e.dataTransfer.files[0]; if (f) usarArquivo(f); });
    inp.addEventListener('change', function () { if (inp.files[0]) usarArquivo(inp.files[0]); inp.value = ''; });
    $('#mkTirarArte').addEventListener('click', function () { api.arte(null); arte = { blob: null, ext: 'png' }; mostrarArte(); aviso('Arte removida do produto.', 'secondary'); });

    var sel = $('#mkPedArte'), sel2 = $('#mkPedido');
    MK.pedidos.forEach(function (p) {
      var o = document.createElement('option'); o.value = p.id; o.textContent = p.rotulo + (p.arte ? '' : ' (sem arte)'); if (!p.arte) o.dataset.sem = '1'; sel.appendChild(o);
      var o2 = document.createElement('option'); o2.value = p.id; o2.textContent = p.rotulo; sel2.appendChild(o2);
    });
    $('#mkUsarPed').addEventListener('click', function () {
      var id = Number(sel.value); if (!id) return aviso('Escolha o pedido primeiro.', 'warning');
      artePedido(id, true);
    });

    var foto = $('#mkArqFoto'), dropF = $('#mkEscFoto');
    var usarFoto = function (f) { carregarImagem(f).then(function (r) { if (fotoUrl) URL.revokeObjectURL(fotoUrl); fotoUrl = r.url; api.fundoImagem(r.img, r.url); }).catch(function (e) { aviso(e.message, 'danger'); }); };
    dropF.addEventListener('click', function () { foto.click(); });
    dropF.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); foto.click(); } });
    ['dragenter', 'dragover'].forEach(function (n) { dropF.addEventListener(n, function (e) { e.preventDefault(); dropF.classList.add('over'); }); });
    ['dragleave', 'drop'].forEach(function (n) { dropF.addEventListener(n, function (e) { e.preventDefault(); dropF.classList.remove('over'); }); });
    dropF.addEventListener('drop', function (e) { var f = e.dataTransfer.files[0]; if (f) usarFoto(f); });
    foto.addEventListener('change', function () { var f = foto.files[0]; if (f) usarFoto(f); foto.value = ''; });
  }
  function usarArquivo(f) {
    if (!/^image\/(png|jpeg|webp)$/.test(f.type)) return aviso('Use uma imagem PNG, JPG ou WEBP.', 'warning');
    aplicarArte(f).then(function () { abaAtiva('arte'); aviso('Arte aplicada. Ajuste o tamanho e a posição.'); }).catch(function (e) { aviso(e.message, 'danger'); });
  }
  function artePedido(id, avisar) {
    return fetch('arte.php?id=' + id, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error('Esse pedido não tem imagem de arte.');
      return r.blob();
    }).then(function (b) { return aplicarArte(b); }).then(function () {
      $('#mkPedido').value = String(id); atual.pedido = id;
      if (avisar) { abaAtiva('arte'); aviso('Arte do pedido aplicada.'); }
    }).catch(function (e) { aviso(e.message, 'warning'); });
  }

  /* ---------------------------------------------------------------- exportar */
  function ladoEscolhido() { var b = $('#mkLado .on'); return b ? Number(b.dataset.v) : 2048; }
  function nomeArq(ext) { return 'mockup-' + (st ? st.produto : 'produto') + '-' + carimbo() + '.' + ext; }
  function ocupado(btn, sim) { btn.disabled = sim; btn.dataset.txt = btn.dataset.txt || btn.innerHTML; btn.innerHTML = sim ? '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Gerando…' : btn.dataset.txt; }
  function ligarExportar() {
    $('#mkBaixar').addEventListener('click', async function (e) {
      var b = e.currentTarget; ocupado(b, true);
      try { var blob = await api.exportarPNG({ lado: ladoEscolhido(), transparente: $('#mkTransp').checked }); baixarBlob(blob, nomeArq('png')); aviso('Imagem gerada.'); }
      catch (x) { aviso('Não consegui gerar a imagem: ' + x.message, 'danger'); }
      ocupado(b, false);
    });
    $('#mkCompartilhar').addEventListener('click', async function (e) {
      var b = e.currentTarget; ocupado(b, true);
      try {
        var blob = await api.exportarPNG({ lado: Math.min(ladoEscolhido(), 2048), transparente: $('#mkTransp').checked });
        var arq = new File([blob], nomeArq('png'), { type: 'image/png' });
        if (navigator.canShare && navigator.canShare({ files: [arq] })) await navigator.share({ files: [arq], title: 'Mockup' });
        else { baixarBlob(blob, arq.name); aviso('Este aparelho não compartilha direto. A imagem foi baixada, é só enviar pelo WhatsApp.', 'info'); }
      } catch (x) { if (x && x.name !== 'AbortError') aviso('Não consegui compartilhar: ' + x.message, 'danger'); }
      ocupado(b, false);
    });
    $('#mkVideo').addEventListener('click', async function (e) {
      var b = e.currentTarget, pg = $('#mkProg'), bar = $('.progress-bar', pg);
      ocupado(b, true); pg.hidden = false; bar.style.width = '0';
      try {
        var r = await api.gravarGiro(6, function (k) { bar.style.width = Math.round(k * 100) + '%'; });
        baixarBlob(r.blob, nomeArq(r.ext)); aviso('Vídeo gerado (' + r.ext.toUpperCase() + ').');
      } catch (x) { aviso(x.message || 'Não consegui gravar o vídeo.', 'danger'); }
      pg.hidden = true; ocupado(b, false);
    });
  }

  /* ---------------------------------------------------------------- galeria */
  function secao(nome) {
    var est = nome === 'estudio';
    $('#mkEstudio').hidden = !est; $('#mkGaleria').hidden = est;
    $('#mkVerEstudio').classList.toggle('active', est); $('#mkVerGaleria').classList.toggle('active', !est);
    if (est && api) requestAnimationFrame(function () { window.dispatchEvent(new Event('resize')); });
    if (!est) listar();
  }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; }
  function listar() {
    return chamar('listar').then(function (j) {
      galCarregada = true;
      var g = $('#mkGal'); g.innerHTML = '';
      $('#mkGalVazia').hidden = j.itens.length > 0;
      var q = $('#mkQtd'); q.hidden = !j.itens.length; q.textContent = j.itens.length;
      j.itens.forEach(function (m) {
        var c = document.createElement('article'); c.className = 'cardx mk-card';
        c.innerHTML = '<a class="mk-img" href="arte.php?mockup=' + m.id + '" target="_blank" rel="noopener"><img loading="lazy" alt="Mockup ' + esc(m.nome) + '" src="arte.php?mockup=' + m.id + '"></a>'
          + '<div class="mk-info"><b>' + esc(m.nome) + '</b><div class="small text-muted">' + esc(m.produto_nome) + ' · ' + esc(m.data) + '</div>'
          + (m.pedido_id ? '<div class="small"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Pedido #' + m.pedido_id + (m.cliente_nome ? ' · ' + esc(m.cliente_nome) : '') + '</div>' : '') + '</div>'
          + '<div class="mk-acoes"><button type="button" class="btn btn-sm btn-primary" data-ab="' + m.id + '"><i class="bi bi-pencil" aria-hidden="true"></i> Abrir</button>'
          + '<a class="btn btn-sm btn-outline-primary" href="arte.php?mockup=' + m.id + '&baixar=1"><i class="bi bi-download" aria-hidden="true"></i><span class="visually-hidden">Baixar</span></a>'
          + '<button type="button" class="btn btn-sm btn-outline-danger" data-ex="' + m.id + '" data-nome="' + esc(m.nome) + '"><i class="bi bi-trash" aria-hidden="true"></i><span class="visually-hidden">Excluir</span></button></div>';
        g.appendChild(c);
      });
    }).catch(function (e) { $('#mkGalVazia').hidden = true; aviso(e.message, 'danger'); });
  }
  function abrirDaGaleria(id) {
    return chamar('abrir', { id: id }).then(async function (j) {
      var proj = j.projeto || {};
      if (proj.cena && proj.cena.fundo === 'imagem') proj.cena.fundo = 'gradiente';   // a foto de fundo não é guardada
      proj.produto = j.produto;
      api.arte(null); arte = { blob: null, ext: 'png' };
      api.carregar(proj);
      atual = { id: j.id, nome: j.nome, pedido: j.pedido_id || 0 };
      if (j.tem_arte) {
        try {
          var r = await fetch('arte.php?mockup=' + j.id + '&arte=1', { credentials: 'same-origin' });
          if (r.ok) await aplicarArte(await r.blob());
        } catch (e) { aviso('Abri o mockup, mas a arte original não carregou.', 'warning'); }
      }
      mostrarArte(); sync(api.estado());
      secao('estudio'); abaAtiva('produto');
      aviso('Mockup "' + j.nome + '" aberto. Salvar de novo substitui este.', 'info');
    }).catch(function (e) { aviso(e.message, 'danger'); });
  }
  function ligarGaleria() {
    $('#mkVerEstudio').addEventListener('click', function () { secao('estudio'); });
    $('#mkVerGaleria').addEventListener('click', function () { secao('galeria'); });
    $('#mkGal').addEventListener('click', function (e) {
      var a = e.target.closest('[data-ab]'), x = e.target.closest('[data-ex]');
      if (a) abrirDaGaleria(Number(a.dataset.ab));
      if (x) { excluirId = Number(x.dataset.ex); $('#mkExcNome').textContent = x.dataset.nome; window.bootstrap.Modal.getOrCreateInstance($('#mkModalExcluir')).show(); }
    });
    $('#mkConfirmaExcluir').addEventListener('click', function () {
      var fd = new FormData(); fd.append('id', excluirId);
      chamar('excluir', fd).then(function () {
        window.bootstrap.Modal.getOrCreateInstance($('#mkModalExcluir')).hide();
        if (atual.id === excluirId) atual.id = 0;
        aviso('Mockup excluído.', 'secondary'); return listar();
      }).catch(function (e) { aviso(e.message, 'danger'); });
    });
  }

  /* ---------------------------------------------------------------- salvar */
  function ligarSalvar() {
    var modal = function () { return window.bootstrap.Modal.getOrCreateInstance($('#mkModalSalvar')); };
    (MK.produtos || []).forEach(function (p) { var o = document.createElement('option'); o.value = p.id; o.textContent = p.nome; $('#mkProdFoto').append(o); });
    $('#mkPedido').addEventListener('change', function () { $('#mkPedEnvBox').hidden = !this.value; });
    $('#mkProdFoto').addEventListener('change', function () { $('#mkProdModoBox').hidden = !this.value; });
    $('#mkSalvar').addEventListener('click', function () {
      $('#mkNome').value = atual.nome || (api.produtos[st.produto].nome + ' — ' + new Date().toLocaleDateString('pt-BR'));
      $('#mkPedido').value = atual.pedido ? String(atual.pedido) : '';
      $('#mkPedEnvBox').hidden = !$('#mkPedido').value; $('#mkPedEnviar').checked = true;
      $('#mkProdFoto').value = ''; $('#mkProdModoBox').hidden = true;
      $('#mkNovoBox').hidden = !atual.id; $('#mkNovo').checked = false;
      $('#mkSalvarErro').hidden = true;
      modal().show();
    });
    $('#mkConfirmaSalvar').addEventListener('click', async function (e) {
      var b = e.currentTarget, er = $('#mkSalvarErro'); er.hidden = true; ocupado(b, true);
      try {
        var img = await api.exportarPNG({ lado: 1400, transparente: false });
        if (img.size > 4.6 * 1024 * 1024) img = await api.exportarPNG({ lado: 1000, transparente: false });
        var fd = new FormData();
        fd.append('id', atual.id || 0);
        if ($('#mkNovo').checked) fd.append('novo', '1');
        fd.append('nome', $('#mkNome').value.trim() || 'Mockup');
        fd.append('produto', st.produto);
        fd.append('pedido_id', $('#mkPedido').value || '');
        fd.append('pedido_status', $('#mkPedEnviar').checked ? 'Enviada' : 'Rascunho');
        fd.append('produto_id', $('#mkProdFoto').value || '');
        fd.append('produto_modo', (document.querySelector('input[name="mkProdModo"]:checked') || {}).value || 'extra');
        var proj = api.estado(); if (proj.cena.fundo === 'imagem') proj.cena.fundo = 'gradiente';
        fd.append('projeto', JSON.stringify(proj));
        fd.append('imagem', img, 'mockup.png');
        if (arte.blob) fd.append('arte', arte.blob, 'arte.' + arte.ext); else fd.append('limpar_arte', '1');
        var j = await chamar('salvar', fd);
        var novo = $('#mkNovo').checked || !atual.id;
        atual = { id: j.id, nome: $('#mkNome').value.trim() || 'Mockup', pedido: Number($('#mkPedido').value) || 0 };
        modal().hide(); aviso(j.msg || 'Salvo na galeria.', 'success');
        galCarregada = false; listar();
        if (novo) history.replaceState(null, '', 'mockup.php?abrir=' + j.id);
      } catch (x) { er.textContent = x.message; er.hidden = false; }
      ocupado(b, false);
    });
  }

  /* ---------------------------------------------------------------- barra de vistas / ferramentas */
  function ligarBarra() {
    $('#mkViews').addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) { api.vista(b.dataset.vista); $$('#mkViews button').forEach(function (x) { x.classList.toggle('on', x === b); }); } });
    $('#mkGiro').addEventListener('click', function (e) {
      var b = e.currentTarget, on = b.getAttribute('aria-pressed') !== 'true'; b.setAttribute('aria-pressed', on); api.giro(on);
    });
    $('#mkEditar').addEventListener('click', function (e) {
      var b = e.currentTarget, on = b.getAttribute('aria-pressed') !== 'true';
      if (on && !api.temArte()) { aviso('Envie uma arte primeiro (aba Arte).', 'warning'); abaAtiva('arte'); return; }
      b.setAttribute('aria-pressed', on); api.modoArte(on);
      if (on) { $('#mkGiro').setAttribute('aria-pressed', 'false'); api.giro(false); }
      $('#mkDica').textContent = on ? 'Arraste a arte para mover · role ou belisque para mudar o tamanho. Toque em "Mover arte" para voltar a girar o produto.' : 'Arraste para girar · role ou belisque para aproximar.';
    });
    $$('#mkTabs .nav-link').forEach(function (b) { b.addEventListener('click', function () { abaAtiva(b.dataset.aba); }); });
  }

  /* ---------------------------------------------------------------- início */
  function iniciar() {
    if (!window.RainhaStudio) return erroGrave('Não consegui carregar o estúdio 3D (arquivo assets/mockup-studio.js). Atualize a página.');
    var testeGL = document.createElement('canvas');
    if (!(testeGL.getContext('webgl2') || testeGL.getContext('webgl'))) {
      $('#mkLoad').hidden = true;
      return erroGrave('Este aparelho ou navegador não liberou o 3D (WebGL). Tente no Chrome atualizado ou ative a aceleração de hardware.');
    }
    var tb = $('.topbar'), ajTop = function () { document.documentElement.style.setProperty('--mk-top', (tb && tb.offsetParent !== null ? tb.offsetHeight : 0) + 'px'); };
    ajTop(); window.addEventListener('resize', ajTop);
    ligarBarra(); ligarGaleria();
    window.RainhaStudio.create($('#mkStage'), { aoMudar: sync, aoPintar: planejar }).then(async function (a) {
      api = a; window.mkApi = a;
      montarProdutos(); montarCores(); montarSegs(); ligarCampos(); ligarArquivos(); ligarExportar(); ligarSalvar();
      sync(api.estado());
      $('#mkLoad').hidden = true;
      await miniaturas();
      if (MK.abrir) await abrirDaGaleria(MK.abrir);
      else if (MK.pedidoInicial) {
        $('#mkPedArte').value = String(MK.pedidoInicial); $('#mkPedido').value = String(MK.pedidoInicial); atual.pedido = MK.pedidoInicial;
        var p = MK.pedidos.filter(function (x) { return x.id === MK.pedidoInicial; })[0];
        if (p && p.arte) { await artePedido(MK.pedidoInicial, true); }
        else aviso('Esse pedido ainda não tem arte. Envie uma na aba Arte.', 'info');
      }
      listar();
    }).catch(function (e) {
      $('#mkLoad').hidden = true;
      erroGrave('O estúdio 3D não abriu: ' + (e && e.message ? e.message : e));
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar); else iniciar();
})();
