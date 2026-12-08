<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $q = $pdo->prepare('SELECT senha_hash FROM usuarios WHERE id=?');
    $q->execute([$_SESSION['user']['id']]);
    $hash = (string)$q->fetchColumn();
    $nova = (string)($_POST['nova'] ?? '');
    if (!password_verify((string)($_POST['atual'] ?? ''), $hash)) flash('A senha atual está incorreta.', 'danger');
    elseif (strlen($nova) < 8) flash('A nova senha precisa ter pelo menos 8 caracteres.', 'danger');
    elseif ($nova !== (string)($_POST['conf'] ?? '')) flash('A confirmação não confere com a nova senha.', 'danger');
    else {
        $pdo->prepare('UPDATE usuarios SET senha_hash=? WHERE id=?')->execute([password_hash($nova, PASSWORD_DEFAULT), $_SESSION['user']['id']]);
        session_regenerate_id(true);
        $tinhaLembrar = !empty($_COOKIE[LEMBRAR_COOKIE]);
        lembrar_esquecer($pdo, (int)$_SESSION['user']['id']);   // senha nova: os aparelhos "conectados" precisam entrar de novo
        if ($tinhaLembrar) { try { lembrar_criar($pdo, (int)$_SESSION['user']['id']); } catch (Throwable) {} }   // este aparelho continua conectado
        flash('Senha alterada.');
    }
    go('conta.php');
}
page_start('Minha conta', 'configuracoes');
?>
<h1 class="mb-2">Configurações</h1>
<?php config_abas('conta'); ?>
<h2 class="h4 mb-3">Minha conta</h2>
<form method="post" class="cardx" style="max-width:420px">
  <?= csrf_field() ?>
  <p class="text-secondary">Logada como <b><?= e($_SESSION['user']['nome']) ?></b></p>
  <div class="mb-3"><label class="form-label" for="atual">Senha atual</label><input class="form-control" id="atual" name="atual" type="password" autocomplete="current-password" required></div>
  <div class="mb-3"><label class="form-label" for="nova">Nova senha (mínimo 8 caracteres)</label><input class="form-control" id="nova" name="nova" type="password" autocomplete="new-password" required></div>
  <div class="mb-3"><label class="form-label" for="conf">Repita a nova senha</label><input class="form-control" id="conf" name="conf" type="password" autocomplete="new-password" required></div>
  <button class="btn btn-primary">Alterar senha</button>
</form>
<div class="cardx mt-3" style="max-width:420px">
  <h2 class="fs-6 fw-bold"><i class="bi bi-phone" aria-hidden="true"></i> Instalar no celular</h2>
  <p class="mb-2" id="pwaStatus" role="status"></p>
  <button type="button" class="btn btn-primary" data-instalar hidden><i class="bi bi-download" aria-hidden="true"></i> Instalar aplicativo</button>
  <details class="mt-3"><summary class="fw-bold">Instruções para o suporte (endereço http)</summary>
    <p class="small mt-2 mb-1">Para o aplicativo e a câmera funcionarem sem HTTPS, no Chrome do Android:</p>
    <ol class="small mb-0">
      <li>Abra <code>chrome://flags/#unsafely-treat-insecure-origin-as-secure</code>.</li>
      <li>Digite o endereço do sistema (ex.: <code>http://192.168.4.149</code>) no campo e escolha <b>Ativado</b>.</li>
      <li>Toque em <b>Reiniciar</b> e abra o sistema de novo.</li>
    </ol>
  </details>
</div>
<?php page_end();
