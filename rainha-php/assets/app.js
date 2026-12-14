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
