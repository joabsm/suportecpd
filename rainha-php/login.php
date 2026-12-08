<?php
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';

if (!empty($_SESSION['user'])) go('index.php');
$primeiro = (int)$pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn() === 0;
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $pdo->exec('DELETE FROM login_falhas WHERE criado_em < NOW() - INTERVAL 15 MINUTE');
    $n = $pdo->prepare('SELECT COUNT(*) FROM login_falhas WHERE ip=?');
    $n->execute([$ip]);
    if ((int)$n->fetchColumn() >= 5) {
        $erro = 'Muitas tentativas. Aguarde 15 minutos e tente de novo.';
    } elseif ($primeiro) {
        $s = (string)($_POST['senha'] ?? '');
        if (post('nome') === '' || post('usuario') === '' || strlen($s) < 8) $erro = 'Preencha nome, usuário e uma senha de pelo menos 8 caracteres.';
        elseif ($s !== (string)($_POST['senha2'] ?? '')) $erro = 'As senhas não conferem.';
        else {
            $pdo->prepare('INSERT INTO usuarios (nome, usuario, senha_hash) VALUES (?,?,?)')->execute([post('nome'), post('usuario'), password_hash($s, PASSWORD_DEFAULT)]);
            $u = ['id' => (int)$pdo->lastInsertId(), 'nome' => post('nome')];
        }
    } else {
        $q = $pdo->prepare('SELECT id, nome, senha_hash FROM usuarios WHERE usuario=?');
        $q->execute([post('usuario')]);
        $r = $q->fetch();
        if ($r && password_verify((string)($_POST['senha'] ?? ''), $r['senha_hash'])) {
            $u = ['id' => (int)$r['id'], 'nome' => $r['nome']];
        } else {
            $pdo->prepare('INSERT INTO login_falhas (ip) VALUES (?)')->execute([$ip]);
            $erro = 'Usuário ou senha incorretos.';
        }
    }
    if (isset($u)) {
        session_regenerate_id(true);
        $_SESSION['user'] = $u;
        $_SESSION['t'] = time();
        $pdo->prepare('DELETE FROM login_falhas WHERE ip=?')->execute([$ip]);
        try { if (post('lembrar') === '1') lembrar_criar($pdo, $u['id']); else lembrar_esquecer($pdo); } catch (Throwable) {}   // tabela só existe após atualizar o banco
        go('index.php');
    }
}
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Entrar · Rainha dos Personalizados</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Great+Vibes&family=Nunito+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<link href="assets/style.css" rel="stylesheet">
<meta name="theme-color" content="#fdeeea">
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" type="image/png" sizes="32x32" href="icons/favicon-32.png">
<link rel="apple-touch-icon" href="icons/apple-touch-icon.png">
</head>
<body class="d-grid min-vh-100 p-3" style="place-items:center">
<form method="post" class="cardx w-100" style="max-width:380px" autocomplete="on">
  <?= csrf_field() ?>
  <div class="brand justify-content-center mb-3"><i class="bi bi-gem" aria-hidden="true"></i><div><b>Rainha</b><small>DOS PERSONALIZADOS</small></div></div>
  <h1 class="fs-5 text-center mb-3"><?= $primeiro ? 'Primeiro acesso: crie sua conta' : 'Entrar' ?></h1>
  <?php if ($erro): ?><div class="alert alert-danger" role="alert"><?= e($erro) ?></div><?php endif; ?>
  <?php if ($primeiro): ?>
    <div class="mb-3"><label class="form-label" for="nome">Seu nome</label><input class="form-control" id="nome" name="nome" required></div>
  <?php endif; ?>
  <div class="mb-3"><label class="form-label" for="usuario">Usuário</label><input class="form-control" id="usuario" name="usuario" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required autofocus></div>
  <div class="mb-3"><label class="form-label" for="senha">Senha<?= $primeiro ? ' (mínimo 8 caracteres)' : '' ?></label><input class="form-control" id="senha" name="senha" type="password" autocomplete="<?= $primeiro ? 'new-password' : 'current-password' ?>" required></div>
  <?php if ($primeiro): ?>
    <div class="mb-3"><label class="form-label" for="senha2">Repita a senha</label><input class="form-control" id="senha2" name="senha2" type="password" autocomplete="new-password" required></div>
  <?php endif; ?>
  <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="lembrar" name="lembrar" value="1" checked><label class="form-check-label" for="lembrar">Manter conectado neste aparelho <span class="text-secondary">(30 dias)</span></label>
    <div class="form-text">Use só em aparelho seu. Para o navegador guardar usuário e senha, toque em “Salvar” quando ele perguntar.</div></div>
  <button class="btn btn-primary w-100"><?= $primeiro ? 'Criar conta e entrar' : 'Entrar' ?></button>
</form>
<script src="assets/pwa.js"></script>
</body>
</html>
