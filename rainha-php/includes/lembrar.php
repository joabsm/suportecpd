<?php
// "Manter conectado": cookie com token aleatório (a senha NUNCA é guardada). No banco fica só o hash do token.
const LEMBRAR_COOKIE = 'rainha_lembrar';
const LEMBRAR_DIAS = 30;

function lembrar_cookie(string $valor, int $expira): void {
    if (PHP_SAPI === 'cli') return;
    setcookie(LEMBRAR_COOKIE, $valor, ['expires' => $expira, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
}
/** Cria o token deste aparelho (apaga o anterior deste navegador, se houver). */
function lembrar_criar(PDO $pdo, int $uid): void {
    lembrar_esquecer($pdo);
    $pdo->prepare('DELETE FROM login_lembrar WHERE expira < ?')->execute([date('Y-m-d H:i:s')]);
    $sel = bin2hex(random_bytes(8));
    $val = bin2hex(random_bytes(32));
    $exp = time() + LEMBRAR_DIAS * 86400;
    $pdo->prepare('INSERT INTO login_lembrar (seletor, usuario_id, token_hash, expira) VALUES (?,?,?,?)')
        ->execute([$sel, $uid, hash('sha256', $val), date('Y-m-d H:i:s', $exp)]);
    lembrar_cookie($sel . '.' . $val, $exp);
    $_COOKIE[LEMBRAR_COOKIE] = $sel . '.' . $val;
}
/** Entra automaticamente se o aparelho tem um token válido. */
function lembrar_restaurar(PDO $pdo): bool {
    $c = (string)($_COOKIE[LEMBRAR_COOKIE] ?? '');
    if (!preg_match('/^([0-9a-f]{16})\.([0-9a-f]{64})$/', $c, $m)) return false;
    try {
        $q = $pdo->prepare('SELECT l.usuario_id, l.token_hash, l.expira, u.nome FROM login_lembrar l JOIN usuarios u ON u.id = l.usuario_id WHERE l.seletor = ?');
        $q->execute([$m[1]]);
        $r = $q->fetch();
        if (!$r) { lembrar_cookie('', time() - 3600); return false; }
        if (strtotime((string)$r['expira']) < time() || !hash_equals((string)$r['token_hash'], hash('sha256', $m[2]))) {
            $pdo->prepare('DELETE FROM login_lembrar WHERE seletor = ?')->execute([$m[1]]);   // vencido ou adulterado
            lembrar_cookie('', time() - 3600);
            return false;
        }
        if (PHP_SAPI !== 'cli') session_regenerate_id(true);
        $_SESSION['user'] = ['id' => (int)$r['usuario_id'], 'nome' => $r['nome']];
        $_SESSION['t'] = time();
        return true;
    } catch (Throwable) {
        return false;   // tabela ainda não criada (antes de atualizar o banco)
    }
}
/** Esquece este aparelho (ou todos os aparelhos do usuário, na troca de senha). */
function lembrar_esquecer(PDO $pdo, ?int $uid = null): void {
    try {
        if ($uid !== null) $pdo->prepare('DELETE FROM login_lembrar WHERE usuario_id = ?')->execute([$uid]);
        elseif (preg_match('/^([0-9a-f]{16})\./', (string)($_COOKIE[LEMBRAR_COOKIE] ?? ''), $m)) $pdo->prepare('DELETE FROM login_lembrar WHERE seletor = ?')->execute([$m[1]]);
        else return;
        if ($uid === null) { lembrar_cookie('', time() - 3600); unset($_COOKIE[LEMBRAR_COOKIE]); }
    } catch (Throwable) {}
}
