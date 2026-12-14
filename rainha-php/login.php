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
$versao = is_file(__DIR__ . '/VERSION') ? trim((string)file_get_contents(__DIR__ . '/VERSION')) : '';
$coroa = '<svg class="coroa" viewBox="0 0 64 64" aria-hidden="true"><path d="M8 44 L14 20 L26 34 L32 14 L38 34 L50 20 L56 44 Z" fill="#c9a227"/><rect x="8" y="46" width="48" height="7" rx="3" fill="#c9a227"/><circle cx="14" cy="17" r="4" fill="#c9a227"/><circle cx="32" cy="11" r="4.5" fill="#c9a227"/><circle cx="50" cy="17" r="4" fill="#c9a227"/><path d="M32 41c-3.2-3.4-8-1.2-8 2.2 0 3 4.4 5.4 8 7.8 3.6-2.4 8-4.8 8-7.8 0-3.4-4.8-5.6-8-2.2z" fill="#e75480" transform="translate(0,-6) scale(.92) translate(2.8,3)"/></svg>';
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light">
<title>Entrar · Rainha dos Personalizados</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Great+Vibes&family=Nunito+Sans:opsz,wght@6..12,400;6..12,600;6..12,700;6..12,800&family=Nunito:wght@700;800;900&display=swap" rel="stylesheet">
<link href="assets/style.css?v=<?= e($versao ?: '1') ?>" rel="stylesheet">
<meta name="theme-color" content="#fff8f3">
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" type="image/png" sizes="32x32" href="icons/favicon-32.png">
<link rel="apple-touch-icon" href="icons/apple-touch-icon.png">
</head>
<body class="adm-login">
<main class="login-shell">
  <section class="login-marca" aria-label="Rainha dos Personalizados">
    <span class="adm-logo"><?= $coroa ?><span><span class="adm-logo-nome">Rainha</span><span class="adm-logo-sub">DOS PERSONALIZADOS</span></span></span>
    <p class="frase">Sonhe, personalize, eternize!</p>
    <p>O sistema da loja em um só lugar: pedidos, produção, financeiro e a sua vitrine online.</p>
    <ul class="login-recursos">
      <li><span class="ico" aria-hidden="true"><i class="bi bi-clipboard-check"></i></span> Pedidos em colunas, do novo ao entregue</li>
      <li><span class="ico" aria-hidden="true"><i class="bi bi-cash-stack"></i></span> Fluxo de caixa e metas de vendas</li>
      <li><span class="ico" aria-hidden="true"><i class="bi bi-shop"></i></span> Minha loja, produtos e promoções</li>
    </ul>
    <?php if ($versao !== ''): ?><p class="versao">Sistema da Rainha · Versão <?= e($versao) ?></p><?php endif; ?>
  </section>
  <section class="login-form-area" aria-label="Entrar no sistema">
    <h1><?= $primeiro ? 'Primeiro acesso: <em>crie sua conta</em>' : 'Bem-vinda de volta, <em>Rainha!</em> 👑' ?></h1>
    <p class="login-sub"><?= $primeiro ? 'Crie o usuário e a senha de quem vai cuidar da loja.' : 'Entre com seu usuário e senha para cuidar da loja.' ?></p>
    <form method="post" autocomplete="on">
      <?= csrf_field() ?>
      <?php if ($erro): ?><div class="alert alert-danger" role="alert"><?= e($erro) ?></div><?php endif; ?>
      <?php if ($primeiro): ?>
        <div class="mb-3"><label class="form-label" for="nome">Seu nome</label><div class="login-input"><i class="bi bi-person-heart" aria-hidden="true"></i><input class="form-control" id="nome" name="nome" required></div></div>
      <?php endif; ?>
      <div class="mb-3"><label class="form-label" for="usuario">Usuário</label><div class="login-input"><i class="bi bi-person" aria-hidden="true"></i><input class="form-control" id="usuario" name="usuario" placeholder="Seu usuário" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required autofocus></div></div>
      <div class="mb-3"><label class="form-label" for="senha">Senha<?= $primeiro ? ' (mínimo 8 caracteres)' : '' ?></label><div class="login-input"><i class="bi bi-lock" aria-hidden="true"></i><input class="form-control" id="senha" name="senha" type="password" placeholder="Sua senha" autocomplete="<?= $primeiro ? 'new-password' : 'current-password' ?>" required><button class="ver-senha" type="button" id="verSenha" aria-pressed="false" aria-controls="senha">Mostrar</button></div></div>
      <?php if ($primeiro): ?>
        <div class="mb-3"><label class="form-label" for="senha2">Repita a senha</label><div class="login-input"><i class="bi bi-lock" aria-hidden="true"></i><input class="form-control" id="senha2" name="senha2" type="password" autocomplete="new-password" required></div></div>
      <?php endif; ?>
      <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="lembrar" name="lembrar" value="1" checked><label class="form-check-label fw-bold" for="lembrar">Manter conectado por 30 dias</label></div>
      <div class="form-text mb-4">Use só em aparelho seu. Para o navegador guardar usuário e senha, toque em “Salvar” quando ele perguntar.</div>
      <button class="btn btn-primary btn-entrar" id="btnEntrar"><?= $primeiro ? 'Criar conta e entrar' : 'Entrar' ?></button>
    </form>
    <p class="login-rodape">Rainha dos Personalizados<?= $versao !== '' ? ' · Versão ' . e($versao) : '' ?></p>
  </section>
</main>
<script>
(() => {
  const b = document.getElementById('verSenha'), c = document.getElementById('senha');
  b.addEventListener('click', () => { const m = c.type === 'password'; c.type = m ? 'text' : 'password'; b.textContent = m ? 'Ocultar' : 'Mostrar'; b.setAttribute('aria-pressed', String(m)); c.focus(); });
  document.querySelector('form').addEventListener('submit', () => { const e = document.getElementById('btnEntrar'); setTimeout(() => { e.disabled = true; e.textContent = 'Entrando…'; }, 0); });
})();
</script>
<script src="assets/pwa.js"></script>
</body>
</html>
