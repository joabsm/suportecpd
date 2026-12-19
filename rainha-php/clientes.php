<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require __DIR__ . '/includes/arte.php';

// Link do Google Maps a partir do texto do endereço
function maps_url(string $endereco): string { return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($endereco); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)post('id');
    if (post('acao') === 'salvar') {
        if (post('nome') === '') { flash('Informe o nome do cliente.', 'danger'); go('clientes.php'); }
        $antiga = null;
        if ($id) { $q = $pdo->prepare('SELECT foto FROM clientes WHERE id=?'); $q->execute([$id]); $antiga = $q->fetchColumn() ?: null; }
        $foto = $antiga; $nova = null;
        try {
            if (!empty($_FILES['foto']['name'])) { $nova = arte_salvar($_FILES['foto']); $foto = $nova; }
            elseif ($antiga && post('foto_remover') === '1') $foto = null;
        } catch (RuntimeException $x) { flash($x->getMessage(), 'danger'); go('clientes.php'); }
        $v = [post('nome'), post('telefone'), post('endereco'), post('data_nascimento') ?: null, $foto];
        try {
            if ($id) $pdo->prepare('UPDATE clientes SET nome=?, telefone=?, endereco=?, data_nascimento=?, foto=? WHERE id=?')->execute([...$v, $id]);
            else $pdo->prepare('INSERT INTO clientes (nome, telefone, endereco, data_nascimento, foto) VALUES (?,?,?,?,?)')->execute($v);
        } catch (Throwable $x) { if ($nova) arte_apagar($nova); flash('Não foi possível salvar o cliente.', 'danger'); go('clientes.php'); }
        if ($antiga && $antiga !== $foto) arte_apagar($antiga);
        flash('Cliente salvo.');
    } elseif (post('acao') === 'excluir') {
        $q = $pdo->prepare('SELECT foto FROM clientes WHERE id=?'); $q->execute([$id]);
        arte_apagar($q->fetchColumn() ?: null);
        $pdo->prepare('DELETE FROM clientes WHERE id=?')->execute([$id]);
        flash('Cliente excluído.');
    }
    go('clientes.php');
}
$q = trim($_GET['q'] ?? '');
$s = $pdo->prepare('SELECT * FROM clientes WHERE nome LIKE ? OR telefone LIKE ? ORDER BY nome');
$s->execute(["%$q%", "%$q%"]);
$lista = $s->fetchAll();

page_start('Clientes', 'clientes');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Clientes</h1>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mCli"><i class="bi bi-plus-lg" aria-hidden="true"></i> Novo cliente</button>
</div>
<form class="mb-3"><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Buscar por nome ou telefone" aria-label="Buscar cliente"></form>
<div class="tablex"><table class="table table-hover align-middle mb-0 stack">
  <thead><tr><th>Nome</th><th>Telefone</th><th>Aniversário</th><th>Endereço</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
  <tbody>
  <?php foreach ($lista as $c):
      $ends = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$c['endereco'])))); ?>
    <tr><td data-label="Nome"><span class="d-flex align-items-center gap-2"><?= cli_avatar($c, 40) ?><b><?= e($c['nome']) ?></b></span></td><td data-label="Telefone"><?= e($c['telefone']) ?></td><td data-label="Aniversário"><?= dt($c['data_nascimento']) ?></td><td data-label="Endereço">
        <?php foreach ($ends as $end): $url = maps_url($end);
            $texto = 'Endereço de ' . $c['nome'] . ":\n" . $end . "\nMapa: " . $url . ($c['telefone'] ? "\nTel.: " . $c['telefone'] : ''); ?>
          <div class="mb-1"><?= e($end) ?>
            <div class="d-flex flex-wrap gap-1 mt-1">
              <a class="btn btn-sm btn-outline-primary" href="<?= e($url) ?>" target="_blank" rel="noopener" aria-label="Abrir <?= e($end) ?> no Maps"><i class="bi bi-geo-alt" aria-hidden="true"></i> Abrir no Maps</a>
              <button type="button" class="btn btn-sm btn-outline-success" data-share="<?= js(['titulo' => 'Endereço de ' . $c['nome'], 'texto' => $texto]) ?>" aria-label="Compartilhar localização de <?= e($c['nome']) ?>"><i class="bi bi-share" aria-hidden="true"></i> Compartilhar</button>
            </div></div>
        <?php endforeach; ?></td>
      <td class="text-nowrap text-end ac-cell">
        <button class="btn btn-icon" aria-label="Editar <?= e($c['nome']) ?>" data-bs-toggle="modal" data-bs-target="#mCli" data-json="<?= js($c) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button>
        <button class="btn btn-icon" aria-label="Excluir <?= e($c['nome']) ?>" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $c['id']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
      </td></tr>
  <?php endforeach; if (!$lista) echo '<tr><td colspan="5" class="text-secondary p-3">Nenhum cliente encontrado.</td></tr>'; ?>
  </tbody></table></div>

<?php modal_head('mCli', 'Novo cliente', 'Editar cliente'); ?>
  <div class="mb-3"><label class="form-label" for="cNome">Nome</label><input class="form-control" id="cNome" name="nome" required></div>
  <div class="mb-3"><label class="form-label" for="cFoto">Foto de perfil <span class="text-secondary fw-normal">(opcional · JPG, PNG ou WEBP até 5 MB)</span></label>
    <input class="form-control" id="cFoto" name="foto" type="file" accept="image/jpeg,image/png,image/webp" data-zona-titulo="Arraste a foto aqui">
    <div class="form-text" id="cFotoAtual" hidden>Este cliente já tem foto. Enviar outra substitui a atual.
      <label class="d-flex align-items-center gap-2 mt-1"><input class="form-check-input mt-0" type="checkbox" name="foto_remover" value="1"> Remover a foto atual</label></div></div>
  <div class="mb-3"><label class="form-label" for="cTel">Telefone / WhatsApp</label><input class="form-control" id="cTel" name="telefone" type="tel"></div>
  <div class="mb-3"><label class="form-label" for="cNasc">Data de nascimento</label><input class="form-control" id="cNasc" name="data_nascimento" type="date"></div>
  <fieldset class="border rounded-3 p-2 mb-3">
    <legend class="fs-6 fw-bold float-none w-auto px-1 mb-0">Buscar endereço pelo CEP</legend>
    <div class="row g-2">
      <div class="col-6 col-sm-4"><label class="form-label small mb-0" for="cCep">CEP</label><input class="form-control" id="cCep" inputmode="numeric" autocomplete="off" maxlength="9" placeholder="00000-000"></div>
      <div class="col-6 col-sm-3"><label class="form-label small mb-0" for="cNum">Número</label><input class="form-control" id="cNum" autocomplete="off" maxlength="10"></div>
      <div class="col-12 col-sm-5"><label class="form-label small mb-0" for="cCompl">Complemento</label><input class="form-control" id="cCompl" autocomplete="off" maxlength="60" placeholder="Apto, bloco, referência…"></div>
    </div>
    <div class="form-text" id="cepInfo" role="status">Digite o CEP: o endereço aparece sozinho.</div>
    <button type="button" class="btn btn-outline-primary btn-sm mt-1" id="cepAdd" disabled><i class="bi bi-plus-lg" aria-hidden="true"></i> Adicionar ao endereço</button>
  </fieldset>
  <div><label class="form-label" for="cEnd">Endereço(s) <span class="text-secondary fw-normal">(um por linha)</span></label><textarea class="form-control" id="cEnd" name="endereco" rows="3"></textarea></div>
<?php modal_foot(); delete_modal('Excluir cliente?'); ?>
<script>
// Compartilhar localização: abre a lista de apps do celular (precisa de conexão segura); senão, abre o WhatsApp para escolher o contato
document.addEventListener('click', async ev => {
  const b = ev.target.closest('[data-share]'); if (!b) return;
  const d = JSON.parse(b.dataset.share);
  if (navigator.share) {
    try { await navigator.share({title: d.titulo, text: d.texto}); return; }
    catch (e) { if (e.name === 'AbortError') return; }
  }
  window.open('https://wa.me/?text=' + encodeURIComponent(d.texto), '_blank', 'noopener');
});
</script>
<script>
// CEP: ao completar os 8 dígitos, consulta o ViaCEP (gratuito) e mostra o endereço; "Adicionar" coloca no campo Endereço(s)
(() => {
  const $ = id => document.getElementById(id);
  const cep = $('cCep'), num = $('cNum'), comp = $('cCompl'), info = $('cepInfo'), add = $('cepAdd'), fim = $('cEnd'), modal = $('mCli');
  const PADRAO = 'Digite o CEP: o endereço aparece sozinho.';
  let achado = null;
  async function buscar(digitos) {
    info.textContent = 'Buscando…';
    try {
      const r = await fetch('https://viacep.com.br/ws/' + digitos + '/json/');
      if (r.status === 400) { info.textContent = 'CEP inválido. Confira os números.'; return; }
      const j = await r.json();
      if (j.erro) { info.textContent = 'CEP não encontrado. Confira os números ou escreva o endereço à mão.'; return; }
      achado = j;
      info.textContent = [j.logradouro, j.bairro, j.localidade + ' - ' + j.uf].filter(Boolean).join(', ') + '. Informe o número e toque em "Adicionar ao endereço".';
      add.disabled = false; num.focus();
    } catch (e) { info.textContent = 'Não foi possível consultar o CEP agora (sem internet?). Escreva o endereço à mão.'; }
  }
  cep.addEventListener('input', () => {
    const d = cep.value.replace(/\D/g, '').slice(0, 8);
    cep.value = d.length > 5 ? d.slice(0, 5) + '-' + d.slice(5) : d;
    achado = null; add.disabled = true;
    if (d.length === 8) buscar(d); else info.textContent = PADRAO;
  });
  function adicionar() {
    if (!achado) return;
    const j = achado, n = num.value.trim(), c = comp.value.trim();
    const rua = [j.logradouro, n].filter(Boolean).join(', ') + (c ? ' - ' + c : '');
    const linha = [rua, j.bairro, j.localidade + ' - ' + j.uf, 'CEP ' + (j.cep || cep.value)].filter(Boolean).join(', ');
    fim.value = fim.value.trim() ? fim.value.trim() + '\n' + linha : linha;
    cep.value = num.value = comp.value = ''; achado = null; add.disabled = true;
    info.textContent = 'Endereço adicionado. Cada endereço fica em uma linha: apague a linha antiga se quiser trocar.';
  }
  add.onclick = adicionar;
  [num, comp].forEach(i => i.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); adicionar(); } }));   // Enter não salva o cliente sem querer
  modal.addEventListener('show.bs.modal', ev => {
    achado = null; add.disabled = true; info.textContent = PADRAO;
    const b = ev.relatedTarget, d = b && b.dataset.json ? JSON.parse(b.dataset.json) : {};
    $('cFotoAtual').hidden = !d.foto;
  });
})();
</script>
<?php page_end();
