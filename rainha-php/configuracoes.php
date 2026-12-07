<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/whats.php';
require_once __DIR__ . '/includes/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $chave = trim(post('pixabay_key'));
    if ($chave !== '' && !preg_match('/^[A-Za-z0-9_\-]{10,80}$/', $chave)) flash('A chave parece inválida. Copie só o código, sem espaços.', 'danger');
    else {
        config_set($pdo, 'pixabay_key', $chave);
        flash($chave === '' ? 'Chave removida. A busca de fotos na internet foi desligada.' : 'Chave salva. Já pode buscar fotos no cadastro de produtos.');
    }
    go('configuracoes.php');
}
$tem = config_get($pdo, 'pixabay_key') !== '';

page_start('Configurações', 'configuracoes');
?>
<h1 class="mb-2">Configurações</h1>
<?php config_abas('configuracoes'); ?>
<form method="post" class="cardx" style="max-width:560px">
  <?= csrf_field() ?>
  <h2 class="fs-6 fw-bold"><i class="bi bi-images" aria-hidden="true"></i> Busca de fotos na internet <?= $tem ? '<span class="badge text-bg-success">Ativa</span>' : '<span class="badge text-bg-secondary">Desligada</span>' ?></h2>
  <p class="text-secondary small">No cadastro de produtos, o botão "Buscar fotos na internet" usa o Pixabay, um banco de fotos gratuito. Para ativar, você precisa de uma chave gratuita:</p>
  <ol class="small">
    <li>Crie uma conta gratuita em <a href="https://pixabay.com" target="_blank" rel="noopener">pixabay.com</a>.</li>
    <li>Abra <a href="https://pixabay.com/api/docs/" target="_blank" rel="noopener">pixabay.com/api/docs</a> e, logado, copie a chave que aparece na página.</li>
    <li>Cole abaixo e salve.</li>
  </ol>
  <label class="form-label" for="chave">Chave do Pixabay</label>
  <input class="form-control mb-3" id="chave" name="pixabay_key" type="password" autocomplete="off" placeholder="<?= $tem ? 'Chave salva (digite outra para trocar, ou deixe vazio para remover)' : 'Cole a chave aqui' ?>">
  <button class="btn btn-primary">Salvar</button>
</form>
<?php page_end();
