// Animações da interface (painel e loja). Cada uma melhora um gesto que já existe; sem este arquivo tudo continua funcionando.
//  1 Botão elástico (interruptores)       2 Segurar para confirmar (excluir)   3 Botão ímã (botões principais)
//  4 Aba deslizante (chips e abas)        5 Carregar e revelar (fotos)         6 Botão vira progresso (envio com arquivos)
//  7 Menu que nasce do botão (só CSS)     8 Busca que abre (cabeçalho)         9 Balão com peso (controles deslizantes)
// 10 Coração líquido (favoritos e avaliações: RainhaCoracao)
(function () {
  'use strict';
  var calmo = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var fino = window.matchMedia && matchMedia('(hover: hover) and (pointer: fine)').matches;
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var raf = window.requestAnimationFrame ? window.requestAnimationFrame.bind(window) : function (f) { return setTimeout(function () { f(Date.now()); }, 16); };
  var caf = window.cancelAnimationFrame ? window.cancelAnimationFrame.bind(window) : clearTimeout;
  var ja = function (el, k) { if (el.dataset[k]) return true; el.dataset[k] = '1'; return false; };

  /* ---------- 1. Botão elástico: o interruptor "Loja aberta" mostra a bolinha esticando antes de enviar ---------- */
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('button.interruptor');
    if (!b || !b.form || b.dataset.virando || calmo) return;
    e.preventDefault(); b.dataset.virando = '1';
    b.setAttribute('aria-checked', b.getAttribute('aria-checked') === 'true' ? 'false' : 'true');
    setTimeout(function () { if (b.form.requestSubmit) b.form.requestSubmit(b); else b.form.submit(); }, 430);
  });

  /* ---------- 2. Segurar para confirmar ---------- */
  var segN = 0;
  function segurar(btn) {
    if (ja(btn, 'segOk')) return;
    var txt = btn.dataset.segurar || 'Segure para confirmar', feito = btn.dataset.segurarFeito || 'Confirmado', DUR = 1100;
    btn.classList.add('segurar');
    btn.innerHTML = '<span class="seg-fill" aria-hidden="true"></span><span class="seg-txt"></span>';
    var sTxt = btn.querySelector('.seg-txt'); sTxt.textContent = txt;
    var dica = document.createElement('span'); dica.className = 'visually-hidden'; dica.id = 'segDica' + (++segN);
    dica.textContent = 'Mantenha pressionado (ou segure Enter) até a barra encher para confirmar.';
    btn.after(dica); btn.setAttribute('aria-describedby', dica.id);
    var t0 = 0, id = 0, p = 0, liberado = false;
    function por(v) { p = v; btn.style.setProperty('--seg', v.toFixed(3)); }
    function passo(ts) { if (!t0) t0 = ts; var v = Math.min(1, (ts - t0) / DUR); por(v); if (v < 1) id = raf(passo); else concluir(); }
    function iniciar(e) {
      if (liberado || btn.disabled) return;
      if (e.type === 'keydown') { if (e.key !== 'Enter' && e.key !== ' ') return; e.preventDefault(); if (e.repeat) return; }
      else if (e.button > 0) return;
      caf(id); t0 = 0; btn.classList.add('segurando'); id = raf(passo);
    }
    function soltar(e) {
      if (liberado || !btn.classList.contains('segurando')) return;
      if (e.type === 'keyup' && e.key !== 'Enter' && e.key !== ' ') return;
      caf(id); btn.classList.remove('segurando');
      var de = p, t1 = 0;
      id = raf(function volta(ts) { if (!t1) t1 = ts; var v = Math.max(0, de - (ts - t1) / 280); por(v); if (v > 0) id = raf(volta); });
      if (de < 0.95) { btn.classList.remove('dica'); void btn.offsetWidth; btn.classList.add('dica'); }
    }
    function concluir() {
      liberado = true; btn.classList.remove('segurando'); btn.classList.add('feito'); sTxt.textContent = feito;
      setTimeout(function () {
        var f = btn.form;
        if (f && (btn.type === 'submit' || !btn.getAttribute('type'))) { if (f.requestSubmit) f.requestSubmit(btn); else f.submit(); }
        else btn.click();
      }, 320);
    }
    btn.addEventListener('pointerdown', iniciar);
    ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (n) { btn.addEventListener(n, soltar); });
    btn.addEventListener('keydown', iniciar); btn.addEventListener('keyup', soltar);
    btn.addEventListener('click', function (e) { if (!liberado) { e.preventDefault(); e.stopImmediatePropagation(); } });
    btn.addEventListener('contextmenu', function (e) { e.preventDefault(); });
    btn.segurarTexto = function (t, f) { txt = t || txt; if (f) feito = f; if (!liberado) sTxt.textContent = txt; };
    btn.segurarReset = function () { liberado = false; caf(id); por(0); btn.classList.remove('feito', 'segurando', 'dica'); sTxt.textContent = txt; };
    var m = btn.closest('.modal'); if (m) m.addEventListener('hidden.bs.modal', btn.segurarReset);
    window.addEventListener('pageshow', function (e) { if (e.persisted) btn.segurarReset(); });
  }

  /* ---------- 3. Botão ímã ---------- */
  var imas = [];
  function ima(el) {
    if (!fino || calmo || ja(el, 'imaOk')) return;
    el.classList.add('ima'); imas.push(el);
  }
  if (fino && !calmo) {
    var imaId = 0, imaEv = null;
    document.addEventListener('pointermove', function (e) {
      imaEv = e; if (imaId) return;
      imaId = raf(function () {
        imaId = 0;
        imas.forEach(function (el) {
          if (!el.isConnected || !el.offsetParent) return;
          var r = el.getBoundingClientRect(), cx = r.left + r.width / 2, cy = r.top + r.height / 2, dx = imaEv.clientX - cx, dy = imaEv.clientY - cy, M = 36;
          if (Math.abs(dx) < r.width / 2 + M && Math.abs(dy) < r.height / 2 + M) { el.style.translate = (dx * 0.22).toFixed(1) + 'px ' + (dy * 0.32).toFixed(1) + 'px'; el.classList.add('ima-on'); }
          else if (el.classList.contains('ima-on')) { el.style.translate = ''; el.classList.remove('ima-on'); }
        });
      });
    }, {passive: true});
  }

  /* ---------- 4. Aba deslizante ---------- */
  var ABAS = [['.chips', '.chip.ativo,.chip[aria-pressed="true"]'], ['.lj-chips', '.lj-chip.ativo'], ['.lj-chips-pedidos', '.lj-chip-pedido.ativo'],
              ['.mk-seg', 'button.on'], ['.nav-tabs', '.nav-link.active'], ['.nav-pills', '.nav-link.active'], ['.btn-group', '.btn.active']];
  function aba(box, sel) {
    if (ja(box, 'deslOk')) return;
    var pill = document.createElement(box.tagName === 'UL' || box.tagName === 'OL' ? 'li' : 'span');
    pill.className = 'desliza-pill'; pill.setAttribute('aria-hidden', 'true'); if (pill.tagName === 'LI') pill.setAttribute('role', 'presentation');
    box.classList.add('desliza'); box.append(pill);
    function pos() {
      var a = box.querySelectorAll(sel);
      // (só mexe na classe quando muda: classList.add/remove sempre avisam o observador, mesmo sem mudar nada)
      if (a.length !== 1 || !a[0].offsetWidth) { pill.style.opacity = '0'; if (box.classList.contains('desliza-pronto')) box.classList.remove('desliza-pronto'); return; }
      var el = a[0], rb = box.getBoundingClientRect(), re = el.getBoundingClientRect();
      var x = re.left - rb.left + box.scrollLeft - box.clientLeft, y = re.top - rb.top + box.scrollTop - box.clientTop;
      var novo = pill.style.opacity !== '1';
      if (novo || calmo) pill.classList.add('sem-anim');
      pill.style.width = re.width + 'px'; pill.style.height = re.height + 'px';
      pill.style.transform = 'translate(' + x.toFixed(1) + 'px,' + y.toFixed(1) + 'px)'; pill.style.opacity = '1';
      if (!box.classList.contains('desliza-pronto')) box.classList.add('desliza-pronto');
      if (novo || calmo) { void pill.offsetWidth; pill.classList.remove('sem-anim'); }
    }
    pos();
    if (window.MutationObserver) new MutationObserver(function (ms) { if (ms.some(function (m) { return m.target !== pill; })) pos(); })
      .observe(box, {subtree: true, attributes: true, attributeFilter: ['class', 'aria-pressed', 'aria-selected']});
    if (window.ResizeObserver) new ResizeObserver(function () { pos(); }).observe(box);
    window.addEventListener('resize', pos);
    // chips que são links: a pílula desliza primeiro e a página troca logo depois
    box.addEventListener('click', function (e) {
      var a = e.target.closest('a[href]');
      if (!a || !box.contains(a) || calmo || e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || a.target === '_blank') return;
      var atual = box.querySelector(sel); if (atual === a) return;
      var cls = (a.classList.contains('nav-link') || a.classList.contains('btn')) ? 'active' : 'ativo';
      e.preventDefault();
      if (atual) atual.classList.remove(cls); a.classList.add(cls);
      setTimeout(function () { location.href = a.href; }, 240);
    });
  }

  /* ---------- 5. Carregar e revelar ---------- */
  function revelar(img) {
    if (ja(img, 'rev') || img.closest('[data-sem-revelar]') || /\.svg(\?|$)/i.test(img.getAttribute('src') || '')) return;
    if (img.complete && img.naturalWidth) return;
    img.classList.add('revela');
    img.addEventListener('load', function () { img.classList.remove('revela'); if (!calmo) { img.classList.add('revelado'); setTimeout(function () { img.classList.remove('revelado'); }, 700); } }, {once: true});
    img.addEventListener('error', function () { img.classList.remove('revela'); }, {once: true});
  }
  /** Bloco "carregando" com linhas que brilham (enquanto um conteúdo chega). */
  window.RainhaEsqueleto = function (linhas, foto) {
    var h = '<div class="esqueleto" role="status" aria-label="Carregando">' + (foto ? '<div class="esq-foto"></div>' : '');
    for (var i = 0; i < (linhas || 3); i++) h += '<div class="esq-linha" style="width:' + [92, 74, 84, 58, 66][i % 5] + '%"></div>';
    return h + '</div>';
  };

  /* ---------- 6. Botão vira progresso (formulários com arquivo: mostra o envio de verdade) ---------- */
  function progresso(btn) {
    var nada = {valor: function () {}, pronto: function () {}, erro: function () {}};
    if (!btn || btn.tagName !== 'BUTTON') return nada;
    var w = btn.offsetWidth, orig = btn.innerHTML, ultimo = -1;
    btn.style.minWidth = w + 'px'; btn.disabled = true; btn.classList.add('vira-prog');
    btn.innerHTML = '<span class="vp-barra" aria-hidden="true"><span class="vp-enche"></span></span><span class="vp-num">Enviando…</span>';
    var enche = btn.querySelector('.vp-enche'), num = btn.querySelector('.vp-num');
    var aviso = document.createElement('span'); aviso.className = 'visually-hidden'; aviso.setAttribute('role', 'status'); btn.after(aviso);
    raf(function () { btn.classList.add('vp-on'); });
    return {
      valor: function (v) {
        var pct = Math.round(Math.min(1, v) * 100); enche.style.width = pct + '%'; num.textContent = pct >= 100 ? 'Processando…' : pct + '%';
        var passo = Math.floor(pct / 25); if (passo !== ultimo) { ultimo = passo; aviso.textContent = 'Enviando: ' + pct + '%'; }
      },
      pronto: function () { enche.style.width = '100%'; btn.classList.add('vp-ok'); btn.innerHTML = '<span class="vp-ok-txt">Pronto <span aria-hidden="true">✓</span></span>'; aviso.textContent = 'Envio concluído.'; },
      erro: function (msg) {
        btn.classList.remove('vira-prog', 'vp-on', 'vp-ok'); btn.innerHTML = orig; btn.disabled = false; btn.style.minWidth = '';
        aviso.textContent = msg; var a = document.createElement('div'); a.className = 'alert alert-danger mt-2 mb-0 small'; a.setAttribute('role', 'alert'); a.textContent = msg;
        var f = btn.form; var lugar = (f && f.querySelector('.modal-body')) || f; if (lugar) { var velho = lugar.querySelector('.vp-erro'); if (velho) velho.remove(); a.classList.add('vp-erro'); lugar.append(a); }
      }
    };
  }
  function trocarPagina(html, url) {   // página que respondeu sem redirecionar (ex.: aviso de erro): mostra a resposta no lugar desta
    var ult = setTimeout(function () {}, 0); for (var i = 0; i <= ult; i++) { clearTimeout(i); clearInterval(i); }
    document.open(); document.write(html); document.close();
    try { if (url) history.replaceState(null, '', url); } catch (e) {}
  }
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented || !(f instanceof HTMLFormElement) || (f.method || '').toLowerCase() !== 'post' || f.hasAttribute('data-sem-progresso')) return;
    var temArq = $$('input[type=file]', f).some(function (i) { return i.name && !i.disabled && i.files && i.files.length; });
    if (!temArq || !window.FormData || !window.XMLHttpRequest) return;
    e.preventDefault();
    var sub = e.submitter && f.contains(e.submitter) ? e.submitter : f.querySelector('button[type=submit],button:not([type])');
    var fd; try { fd = e.submitter ? new FormData(f, e.submitter) : new FormData(f); } catch (x) { fd = new FormData(f); if (e.submitter && e.submitter.name) fd.append(e.submitter.name, e.submitter.value); }
    var bar = progresso(sub), x = new XMLHttpRequest();
    x.open('POST', f.action || location.href); x.setRequestHeader('X-Rainha-Envio', '1');
    x.upload.onprogress = function (ev) { if (ev.lengthComputable) bar.valor(ev.loaded / ev.total); };
    x.onload = function () {
      var ct = x.getResponseHeader('Content-Type') || '';
      if (ct.indexOf('application/json') >= 0) {
        var j = {}; try { j = JSON.parse(x.responseText); } catch (er) {}
        if (j.ir) { bar.pronto(); setTimeout(function () { location.href = j.ir; }, calmo ? 0 : 520); return; }
      }
      if (x.status >= 200 && x.status < 600 && x.responseText) { bar.pronto(); setTimeout(function () { trocarPagina(x.responseText, x.responseURL); }, calmo ? 0 : 380); return; }
      bar.erro('Não foi possível enviar. Tente de novo.');
    };
    x.onerror = function () { bar.erro('Não foi possível enviar: confira a internet e tente de novo.'); };
    x.send(fd);
  });

  /* ---------- 8. Busca que abre: o campo cresce ao tocar e o texto de exemplo aparece letra por letra ---------- */
  function busca(box) {
    if (ja(box, 'buscaOk')) return;
    var inp = box.querySelector('input'); if (!inp) return;
    box.classList.add('busca-abre');
    var ph = inp.getAttribute('placeholder') || '', tId = 0;
    inp.addEventListener('focus', function () {
      box.classList.add('aberta');
      if (calmo || inp.value || !ph) return;
      var i = 0; clearInterval(tId); inp.setAttribute('placeholder', '');
      tId = setInterval(function () { i++; inp.setAttribute('placeholder', ph.slice(0, i)); if (i >= ph.length) clearInterval(tId); }, 22);
    });
    inp.addEventListener('blur', function () { clearInterval(tId); inp.setAttribute('placeholder', ph); if (!inp.value) box.classList.remove('aberta'); });
  }

  /* ---------- 9. Balão com peso (controles deslizantes) ---------- */
  function balao(r) {
    if (ja(r, 'balOk')) return;
    var w = document.createElement('span'); w.className = 'balao-wrap'; r.parentNode.insertBefore(w, r); w.append(r);
    var b = document.createElement('span'); b.className = 'balao'; b.setAttribute('aria-hidden', 'true'); b.innerHTML = '<span class="balao-txt"></span>'; w.append(b);
    var txt = b.firstChild, ang = 0, vel = 0, ultX = null, id = 0, ativo = false;
    var saida = r.closest('.mk-rg') ? r.closest('.mk-rg').querySelector('output') : null;
    function valor() {
      if (saida && saida.textContent.trim()) return saida.textContent.trim();
      var v = parseFloat(r.value) * parseFloat(r.dataset.balaoMult || '1');
      return (Math.abs(v - Math.round(v)) < 1e-6 ? Math.round(v) : v.toFixed(1)) + (r.dataset.balaoSufixo || '');
    }
    function xPol() { var min = parseFloat(r.min || '0'), max = parseFloat(r.max || '100'), pct = (parseFloat(r.value) - min) / ((max - min) || 1), tw = 16; return pct * (r.offsetWidth - tw) + tw / 2; }
    function loop() {
      var x = xPol(); if (ultX !== null) vel = vel * 0.55 + (x - ultX) * 0.45; ultX = x;
      var alvo = Math.max(-30, Math.min(30, -vel * 2.4)); ang += (alvo - ang) * 0.22; vel *= 0.82;
      b.style.left = x.toFixed(1) + 'px'; b.style.setProperty('--ang', ang.toFixed(2) + 'deg'); txt.textContent = valor();
      if (ativo || Math.abs(ang) > 0.25 || Math.abs(vel) > 0.05) id = raf(loop); else id = 0;
    }
    function ir() { if (!id) id = raf(loop); }
    r.addEventListener('input', ir);
    r.addEventListener('pointerdown', function () { ativo = true; w.classList.add('bal-on'); ir(); });
    document.addEventListener('pointerup', function () { if (ativo) { ativo = false; w.classList.remove('bal-on'); ir(); } });
    r.addEventListener('focus', function () { w.classList.add('bal-foco'); ir(); }); r.addEventListener('blur', function () { w.classList.remove('bal-foco'); });
    if (calmo) { ang = 0; }
    ir();
  }

  /* ---------- 10. Coração líquido ---------- */
  var corN = 0, CAMINHO = 'M16 28.6C6.4 21.4 1.6 16 1.6 9.9 1.6 5.3 5.1 1.8 9.5 1.8c2.8 0 5.1 1.5 6.5 3.7 1.4-2.2 3.7-3.7 6.5-3.7 4.4 0 7.9 3.5 7.9 8.1 0 6.1-4.8 11.5-14.4 18.7z';
  /** SVG de coração que enche de líquido. nivel: 0 a 1. Usado nos favoritos da loja e nas avaliações. */
  window.RainhaCoracao = function (nivel, extraClasse) {
    var id = 'corClip' + (++corN) + Math.random().toString(36).slice(2, 6);
    return '<svg class="coracao ' + (extraClasse || '') + '" viewBox="0 0 32 30" aria-hidden="true" focusable="false" style="--nivel:' + (nivel || 0) + '">' +
      '<defs><clipPath id="' + id + '"><path d="' + CAMINHO + '"/></clipPath></defs>' +
      '<g clip-path="url(#' + id + ')"><rect class="cor-fundo" width="32" height="30"/><g class="cor-liq"><path class="cor-onda" d="M-32 2q4-3 8 0t8 0 8 0 8 0 8 0 8 0 8 0 8 0 8 0V40h-72z"/></g></g>' +
      '<path class="cor-borda" d="' + CAMINHO + '"/></svg>';
  };
  /** Liga/desliga um coração com a animação de encher (ou esvaziar). */
  window.RainhaCoracaoEncher = function (svg, cheio) {
    if (!svg) return;
    svg.classList.remove('enchendo', 'esvaziando'); void svg.getBoundingClientRect();
    svg.style.setProperty('--nivel', cheio ? 1 : 0);
    if (!calmo) svg.classList.add(cheio ? 'enchendo' : 'esvaziando');
  };

  /* ---------- Ligar em tudo (e no que aparecer depois) ---------- */
  var IMA = '.adm-topo .btn-primary,.adm-cab .btn-primary,.adm-main h1~.btn-primary,.adm-main h1~div>.btn-primary,[data-ima],#dtEscolher,#itAdd,#cartAvancar,#cartEnviar,.lj-hero .btn-primary';
  var IMG = '.lj-foto img,.lj-det-foto img,.lj-galeria-mini img,.lj-mini img,img.prod-mini,.gal img,.det-artes img,.prova-mini img,.av-foto img,.lj-aval-foto img,.cardx img,.lj-cartao img,main img[loading=lazy]';
  function ligar(raiz) {
    raiz = raiz || document;
    $$('[data-segurar]', raiz).forEach(segurar);
    $$(IMA, raiz).forEach(ima);
    ABAS.forEach(function (a) { $$(a[0], raiz).forEach(function (box) { aba(box, a[1]); }); });
    $$(IMG, raiz).forEach(revelar);
    $$('.adm-busca,.lj-busca', raiz).forEach(busca);
    $$('input[type=range]:not([data-sem-balao])', raiz).forEach(balao);
  }
  window.RainhaAnima = ligar;
  function iniciar() {
    ligar(document);
    if (window.MutationObserver) {
      var fila = [], agendado = 0;
      new MutationObserver(function (ms) {
        ms.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType === 1) fila.push(n); }); });
        if (!agendado && fila.length) agendado = raf(function () {
          agendado = 0; var nos = fila.splice(0);
          nos.forEach(function (n) {
            if (!n.isConnected) return;
            if (n.tagName === 'IMG') { if (n.matches(IMG)) revelar(n); return; }
            ligar(n.parentNode || n);
          });
        });
      }).observe(document.body, {childList: true, subtree: true});
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar); else iniciar();
})();
