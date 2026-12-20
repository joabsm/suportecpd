// Preenche os modais (novo/editar/excluir) a partir do botão que os abriu
document.querySelectorAll('.modal').forEach(m => m.addEventListener('show.bs.modal', ev => {
  const b = ev.relatedTarget, f = m.querySelector('form');
  // reset() não limpa campo escondido (ex.: o id): sem limpar, "Novo" logo depois de "Editar" alteraria o registro anterior
  const limpar = () => { f.reset(); f.querySelectorAll('input[type=hidden]').forEach(i => { if (!['csrf', 'acao'].includes(i.name) && !i.hasAttribute('data-fixo')) i.value = ''; }); };
  if (!b || !f || !b.dataset.json) { if (b && f) limpar(); return; }
  limpar();
  const d = JSON.parse(b.dataset.json);
  f.querySelectorAll('[name]').forEach(i => { if (i.type !== 'file' && i.name in d) i.value = d[i.name] ?? ''; });   // campo de arquivo não aceita valor
  const t = m.querySelector('.modal-title');
  if (t && m.dataset.newTitle) t.textContent = d.id ? m.dataset.editTitle : m.dataset.newTitle;
}));

// Busca rápida da barra do topo: pedido (pelo número ou nome), cliente e produto
(() => {
  const inp = document.getElementById('buscaGlobal'), box = document.getElementById('buscaRes');
  if (!inp || !box) return;
  let t = null, seq = 0, itens = [], sel = -1;
  const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const fechar = () => { box.hidden = true; inp.setAttribute('aria-expanded', 'false'); sel = -1; };
  const marcar = i => { sel = i; box.querySelectorAll('a').forEach((a, k) => a.classList.toggle('on', k === i)); };
  async function buscar() {
    const q = inp.value.trim(), n = ++seq;
    if (q.length < 2) { fechar(); return; }
    try {
      const r = await fetch('busca.php?q=' + encodeURIComponent(q), {credentials: 'same-origin'});
      itens = r.ok ? await r.json() : [];
    } catch (e) { itens = []; }
    if (n !== seq) return;
    box.innerHTML = itens.length ? itens.map(x => `<a role="option" href="${esc(x.href)}"><i class="bi bi-${esc(x.ico)}" aria-hidden="true"></i><span>${esc(x.rotulo)}</span><small>${esc(x.detalhe)}</small></a>`).join('')
      : `<p class="m-0 p-2 text-secondary small">Nada encontrado para “${esc(q)}”.</p>`;
    box.hidden = false; inp.setAttribute('aria-expanded', 'true'); sel = -1;
  }
  inp.addEventListener('input', () => { clearTimeout(t); t = setTimeout(buscar, 220); });
  inp.addEventListener('keydown', ev => {
    const as = box.querySelectorAll('a');
    if (ev.key === 'ArrowDown' && as.length) { ev.preventDefault(); marcar(Math.min(as.length - 1, sel + 1)); }
    else if (ev.key === 'ArrowUp' && as.length) { ev.preventDefault(); marcar(Math.max(0, sel - 1)); }
    else if (ev.key === 'Enter') { ev.preventDefault(); const a = as[sel >= 0 ? sel : 0]; if (a) location.href = a.href; }
    else if (ev.key === 'Escape') fechar();
  });
  document.addEventListener('click', ev => { if (!ev.target.closest('.adm-busca')) fechar(); });
})();

// Som e aviso de pedido novo do site / pagamento confirmado (v1.0.15+).
// O painel pergunta ao servidor a cada 25 s (a cada 60 s com a aba em segundo plano). As preferências ficam neste aparelho.
// Os sons são gerados pelo navegador (Web Audio), sem arquivo. O navegador só deixa tocar som depois do primeiro toque/clique na página.
(() => {
  const corpo = document.body, ini = (corpo.dataset.novidades || '').split(',');
  if (ini.length < 2) return;
  let ultP = +ini[0] || 0, ultG = +ini[1] || 0, ultE = +ini[2] || 0, ctx = null, liberado = false, naoLidos = 0, falhas = 0;
  const tituloOrig = document.title;
  const ler = (k, pad) => { try { const v = localStorage.getItem('rainha_' + k); return v === null ? pad : v; } catch (e) { return pad; } };
  const gravar = (k, v) => { try { localStorage.setItem('rainha_' + k, v); } catch (e) {} };
  const cfg = () => ({pedido: ler('som_pedido', '1') === '1', pago: ler('som_pago', '1') === '1', cancel: ler('som_cancel', '1') === '1', arte: ler('som_arte', '1') === '1', tipo: ler('som_tipo', 'sino'), vol: Math.min(1, Math.max(0.1, +ler('som_vol', '0.7') || 0.7))});
  const audio = () => { if (!ctx) { const A = window.AudioContext || window.webkitAudioContext; if (A) ctx = new A(); } return ctx; };
  const liberar = () => { const c = audio(); if (c && c.state === 'suspended') c.resume(); liberado = true; };
  ['pointerdown', 'keydown', 'touchstart'].forEach(ev => window.addEventListener(ev, liberar, {once: false, passive: true}));
  function nota(c, freq, ini, dur, vol, tipo = 'sine') {
    const o = c.createOscillator(), g = c.createGain();
    o.type = tipo; o.frequency.value = freq;
    g.gain.setValueAtTime(0.0001, c.currentTime + ini);
    g.gain.exponentialRampToValueAtTime(vol, c.currentTime + ini + 0.015);
    g.gain.exponentialRampToValueAtTime(0.0001, c.currentTime + ini + dur);
    o.connect(g).connect(c.destination); o.start(c.currentTime + ini); o.stop(c.currentTime + ini + dur + 0.05);
  }
  const SONS = {
    sino: (c, v) => { nota(c, 1318.5, 0, 0.9, 0.35 * v); nota(c, 2637, 0, 0.5, 0.08 * v); nota(c, 987.8, 0.32, 1.2, 0.35 * v); nota(c, 1975.5, 0.32, 0.6, 0.08 * v); },
    plim: (c, v) => { nota(c, 1567.98, 0, 0.35, 0.3 * v, 'triangle'); nota(c, 2093, 0.09, 0.6, 0.3 * v, 'triangle'); },
    fanfarra: (c, v) => { [523.25, 659.25, 783.99, 1046.5].forEach((f, i) => nota(c, f, i * 0.11, i === 3 ? 0.8 : 0.22, 0.22 * v, 'triangle')); },
    alerta: (c, v) => { nota(c, 880, 0, 0.32, 0.3 * v, 'square'); nota(c, 660, 0.26, 0.32, 0.3 * v, 'square'); nota(c, 440, 0.52, 0.6, 0.3 * v, 'square'); },   // cancelamento: três notas descendo
    aprovado: (c, v) => { [783.99, 987.77, 1174.66, 1567.98].forEach((f, i) => nota(c, f, i * 0.08, i === 3 ? 0.9 : 0.25, 0.26 * v)); },   // arte aprovada: arpejo subindo
    caixa: (c, v) => {   // pagamento: "plin-plin" de caixa registradora
      const n = c.createBufferSource(), b = c.createBuffer(1, c.sampleRate * 0.06, c.sampleRate), d = b.getChannelData(0);
      for (let i = 0; i < d.length; i++) d[i] = (Math.random() * 2 - 1) * (1 - i / d.length);
      const g = c.createGain(); g.gain.value = 0.15 * v; n.buffer = b; n.connect(g).connect(c.destination); n.start();
      nota(c, 2093, 0.07, 0.5, 0.28 * v); nota(c, 2637, 0.19, 0.9, 0.28 * v);
    },
  };
  function tocar(qual) {
    const c = audio(); if (!c) return false;
    if (c.state === 'suspended') c.resume();
    if (c.state !== 'running' && !liberado) return false;
    (SONS[qual] || SONS.sino)(c, cfg().vol); return true;
  }
  // avisos na tela (canto de baixo)
  let caixa = document.getElementById('admToasts');
  if (!caixa) { caixa = document.createElement('div'); caixa.id = 'admToasts'; caixa.className = 'adm-toasts'; caixa.setAttribute('aria-live', 'polite'); corpo.append(caixa); }
  const esc = s => String(s).replace(/[&<>"']/g, ch => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[ch]));
  const brl = v => v > 0 ? ' · ' + v.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'}) : '';
  function aviso(ico, cor, titulo, texto, href, botaoSom) {
    const t = document.createElement('div'); t.className = 'adm-toast ' + cor; t.setAttribute('role', 'status');
    t.innerHTML = `<i class="bi bi-${ico} ico" aria-hidden="true"></i><a href="${esc(href)}"><b>${esc(titulo)}</b><span>${esc(texto)}</span></a>`
      + (botaoSom ? '<button type="button" class="btn btn-primary btn-sm adm-toast-som"><i class="bi bi-volume-up" aria-hidden="true"></i> Ativar som</button>' : '')
      + '<button type="button" class="btn-close" aria-label="Fechar aviso"></button>';
    t.querySelector('.btn-close').onclick = () => t.remove();
    const bs = t.querySelector('.adm-toast-som'); if (bs) bs.onclick = () => { liberar(); tocar(cfg().tipo); bs.remove(); };
    const topo = document.querySelector('.adm-topo');   // logo abaixo da barra do topo (no celular ela tem duas linhas)
    if (topo) caixa.style.top = Math.max(8, Math.round(topo.getBoundingClientRect().bottom) + 8) + 'px';
    caixa.prepend(t); while (caixa.children.length > 4) caixa.lastElementChild.remove();
    setTimeout(() => t.remove(), 60000);
    // o mesmo aviso entra na lista do sino (fica lá depois que some da tela)
    const lista = document.querySelector('.adm-avisos'), cab = lista && lista.querySelector('.adm-avisos-cab');
    if (cab && href !== '#') {
      const vazio = lista.querySelector(':scope > p.text-secondary'); if (vazio) vazio.remove();
      const a = document.createElement('a'); a.className = 'aviso-item ' + (cor === 'pago' ? '' : cor); a.href = href;
      a.innerHTML = `<i class="bi bi-${ico} ico" aria-hidden="true"></i><span><b>${esc(titulo)}</b><span>${esc(texto)}</span></span><i class="bi bi-chevron-right seta" aria-hidden="true"></i>`;
      cab.after(a);
    }
  }
  // abrir o sino tira os avisos da tela (no celular eles ficariam por cima da lista)
  const btnSino = document.querySelector('.btn-sino');
  if (btnSino) btnSino.addEventListener('show.bs.dropdown', () => { caixa.innerHTML = ''; });
  function notificar(titulo, texto, href) {   // aviso do sistema (aparece mesmo com o navegador minimizado), se a Rainha permitiu
    try { if ('Notification' in window && Notification.permission === 'granted' && document.hidden) { const n = new Notification(titulo, {body: texto, icon: 'icons/icon-192.png', tag: 'rainha-' + titulo}); n.onclick = () => { window.focus(); location.href = href; }; } } catch (e) {}
  }
  function marcarTitulo(n) { naoLidos += n; document.title = '(' + naoLidos + ') ' + tituloOrig; }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) { naoLidos = 0; document.title = tituloOrig; } });
  function sino(n) {
    const b = document.querySelector('.btn-sino'); if (!b) return;
    let s = b.querySelector('.sino-n'); if (!s) { s = document.createElement('span'); s.className = 'sino-n'; b.append(s); }
    s.textContent = n > 0 ? String(Math.max(n, +s.textContent || 0)) : s.textContent; b.classList.add('tocando'); setTimeout(() => b.classList.remove('tocando'), 1600);
  }
  async function consultar() {
    try {
      const r = await fetch('novidades.php?p=' + ultP + '&g=' + ultG + '&e=' + ultE, {credentials: 'same-origin', headers: {Accept: 'application/json'}});
      if (!r.ok || !(r.headers.get('content-type') || '').includes('json')) { if (++falhas > 3) return; agendar(); return; }   // saiu do sistema: para
      const j = await r.json(); falhas = 0;
      const c = cfg();
      if (j.pedidos.length) {
        const som = c.pedido && tocar(c.tipo);
        j.pedidos.forEach(x => {
          aviso('shop', 'site', 'Pedido novo do site · nº ' + x.id, x.cliente + brl(x.valor), x.href, c.pedido && !som);
          notificar('Pedido novo nº ' + x.id, x.cliente + brl(x.valor), x.href);
        });
        marcarTitulo(j.pedidos.length); sino(j.avisos);
      }
      if (j.pagos.length) {
        const som = c.pago && tocar('caixa');
        j.pagos.forEach(x => {
          aviso('cash-coin', 'pago', 'Pagamento confirmado · pedido nº ' + x.pedido, x.cliente + ' · ' + x.forma + brl(x.valor), x.href, c.pago && !som);
          notificar('Pagamento confirmado · pedido nº ' + x.pedido, x.cliente + ' · ' + x.forma + brl(x.valor), x.href);
        });
        marcarTitulo(j.pagos.length);
      }
      if ((j.eventos || []).length) {   // feitos pela cliente: cancelou, pediu cancelamento, aprovou arte
        const bom = x => x.tipo === 'arte' || x.tipo === 'avaliacao';
        const canc = j.eventos.filter(x => !bom(x)), arte = j.eventos.filter(bom);
        let somC = false, somA = false;
        if (canc.length && c.cancel) somC = tocar('alerta');
        if (arte.length && c.arte) { if (somC) { setTimeout(() => tocar('aprovado'), 1300); somA = true; } else somA = tocar('aprovado'); }
        j.eventos.forEach(x => {
          const ehArte = bom(x), querSom = ehArte ? c.arte : c.cancel, tocou = ehArte ? somA : somC;
          aviso(x.tipo === 'avaliacao' ? 'heart-fill' : (ehArte ? 'patch-check' : (x.tipo === 'cancelado' ? 'x-octagon' : 'exclamation-octagon')), ehArte ? 'pago' : 'perigo', x.titulo, x.texto, x.href, querSom && !tocou);
          notificar(x.titulo, x.texto, x.href);
        });
        marcarTitulo(j.eventos.length); if (canc.length) sino(j.avisos);
      }
      ultP = j.p; ultG = j.g; ultE = j.e ?? ultE;
    } catch (e) {}
    agendar();
  }
  let tm = null;
  const agendar = () => { clearTimeout(tm); tm = setTimeout(consultar, document.hidden ? 60000 : 25000); };
  agendar();
  // configuração no sino
  const $ = id => document.getElementById(id);
  if ($('somPedido')) {
    const c = cfg();
    $('somPedido').checked = c.pedido; $('somPago').checked = c.pago; $('somTipo').value = c.tipo; $('somVol').value = c.vol;
    $('somPedido').onchange = e => gravar('som_pedido', e.target.checked ? '1' : '0');
    $('somPago').onchange = e => gravar('som_pago', e.target.checked ? '1' : '0');
    $('somCancel').checked = c.cancel; $('somArte').checked = c.arte;
    $('somCancel').onchange = e => { gravar('som_cancel', e.target.checked ? '1' : '0'); if (e.target.checked) { liberar(); tocar('alerta'); } };
    $('somArte').onchange = e => { gravar('som_arte', e.target.checked ? '1' : '0'); if (e.target.checked) { liberar(); tocar('aprovado'); } };
    $('somTipo').onchange = e => { gravar('som_tipo', e.target.value); liberar(); tocar(e.target.value); };
    $('somVol').onchange = e => { gravar('som_vol', e.target.value); liberar(); tocar(cfg().tipo); };
    $('somTestar').onclick = () => { liberar(); tocar(cfg().tipo); setTimeout(() => tocar('caixa'), 1500); setTimeout(() => tocar('alerta'), 3000); setTimeout(() => tocar('aprovado'), 4500); };
    if ('Notification' in window && Notification.permission === 'default') {
      $('somNotif').hidden = false;
      $('somNotif').onclick = () => Notification.requestPermission().then(p => { $('somNotif').hidden = true; if (p === 'granted') aviso('check-circle', 'pago', 'Pronto!', 'Os avisos também vão aparecer na tela do computador quando o navegador estiver minimizado.', '#', false); });
    }
  }
})();
