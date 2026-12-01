// Preenche os modais (novo/editar/excluir) a partir do botão que os abriu
document.querySelectorAll('.modal').forEach(m => m.addEventListener('show.bs.modal', ev => {
  const b = ev.relatedTarget, f = m.querySelector('form');
  if (!b || !f || !b.dataset.json) { if (b && f) f.reset(); return; }
  f.reset();
  const d = JSON.parse(b.dataset.json);
  f.querySelectorAll('[name]').forEach(i => { if (i.type !== 'file' && i.name in d) i.value = d[i.name] ?? ''; });   // campo de arquivo não aceita valor
  const t = m.querySelector('.modal-title');
  if (t && m.dataset.newTitle) t.textContent = d.id ? m.dataset.editTitle : m.dataset.newTitle;
}));
