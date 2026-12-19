// Área de envio de arquivo (borda tracejada): clique ou arraste. Vale para todo <input type="file"> visível.
// Opções no próprio campo: data-zona="nao" (não transforma), data-zona-titulo, data-zona-dica, data-zona-lista="nao" (não mostra os arquivos escolhidos).
(function () {
  'use strict';
  function dicaTipos(accept) {
    accept = (accept || '').toLowerCase();
    if (!accept) return '';
    if (accept.indexOf('image/') >= 0) return 'JPG, PNG ou WEBP';
    return accept.split(',').map(function (t) { return t.trim(); }).filter(Boolean).join(', ');
  }
  function tamanho(b) { return b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }

  function zona(inp) {
    if (!inp || inp.dataset.zonaOk || inp.dataset.zona === 'nao' || inp.hidden) return;
    inp.dataset.zonaOk = '1';
    var z = document.createElement('div');
    z.className = 'up-zona' + (inp.multiple ? ' multi' : '');
    inp.parentNode.insertBefore(z, inp);
    var corpo = document.createElement('div'); corpo.className = 'up-corpo'; corpo.setAttribute('aria-hidden', 'true');
    var ic = document.createElement('span'); ic.className = 'up-ico';
    ic.innerHTML = '<svg viewBox="0 0 24 24" width="28" height="28"><path d="M12 15V4m0 0L7.5 8.5M12 4l4.5 4.5M5 14v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" fill="none"/></svg>';
    var t = document.createElement('b'); t.className = 'up-tit';
    t.textContent = inp.dataset.zonaTitulo || (inp.multiple ? 'Arraste os arquivos aqui' : 'Arraste o arquivo aqui');
    var d = document.createElement('span'); d.className = 'up-dica';
    var tipos = inp.dataset.zonaDica || dicaTipos(inp.accept);
    d.textContent = 'ou clique para selecionar' + (tipos ? ' · ' + tipos : '');
    corpo.append(ic, t, d);
    var lista = document.createElement('div'); lista.className = 'up-lista';
    z.append(corpo, inp, lista);
    inp.classList.remove('form-control', 'mb-2');

    var urls = [];
    function mostrar() {
      urls.forEach(function (u) { URL.revokeObjectURL(u); }); urls = [];
      lista.replaceChildren();
      var fs = Array.prototype.slice.call(inp.files || []);
      z.classList.toggle('tem', fs.length > 0);
      if (!fs.length || inp.dataset.zonaLista === 'nao') { lista.hidden = true; return; }
      lista.hidden = false;
      fs.slice(0, 12).forEach(function (f) {
        var it = document.createElement('div'); it.className = 'up-item';
        if (/^image\//.test(f.type)) { var im = document.createElement('img'); var u = URL.createObjectURL(f); urls.push(u); im.src = u; im.alt = ''; it.append(im); }
        else { var i2 = document.createElement('i'); i2.className = 'bi bi-file-earmark-zip'; i2.setAttribute('aria-hidden', 'true'); it.append(i2); }
        var n = document.createElement('span'); n.textContent = f.name + ' · ' + tamanho(f.size); it.append(n);
        lista.append(it);
      });
      if (fs.length > 12) { var mais = document.createElement('div'); mais.className = 'up-item'; mais.textContent = '+ ' + (fs.length - 12) + ' arquivo(s)'; lista.append(mais); }
      t.textContent = fs.length === 1 ? 'Arquivo escolhido' : fs.length + ' arquivos escolhidos';
      d.textContent = 'Clique ou arraste para trocar';
    }
    function voltarTexto() {
      t.textContent = inp.dataset.zonaTitulo || (inp.multiple ? 'Arraste os arquivos aqui' : 'Arraste o arquivo aqui');
      d.textContent = 'ou clique para selecionar' + (tipos ? ' · ' + tipos : '');
    }
    inp.addEventListener('change', function () { if (!inp.files || !inp.files.length) voltarTexto(); mostrar(); });
    ['dragenter', 'dragover'].forEach(function (ev) { inp.addEventListener(ev, function () { z.classList.add('over'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { inp.addEventListener(ev, function () { z.classList.remove('over'); }); });
    if (inp.form) inp.form.addEventListener('reset', function () { setTimeout(function () { voltarTexto(); mostrar(); }, 0); });
    inp.zonaAtualizar = function () { if (!inp.files || !inp.files.length) voltarTexto(); mostrar(); };
  }
  window.RainhaZona = zona;
  function iniciar() { document.querySelectorAll('input[type=file]').forEach(zona); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar); else iniciar();
})();
