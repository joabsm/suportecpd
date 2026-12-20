<?php
// Contas de clientes da loja (login OPCIONAL: quem não quer conta continua comprando sem login) e links assinados do comprovante.
// Segurança: senha só como hash (password_hash); "manter conectado" guarda no banco só o hash do token; entrada com limite de tentativas.
require_once __DIR__ . '/whats.php';
require_once __DIR__ . '/loja.php';

const CONTA_COOKIE = 'rainha_conta';
const CONTA_DIAS = 60;
const CONTA_SENHA_MIN = 6;

/** A loja aceita contas de clientes? (Minha loja → Loja → Contas). Ligado por padrão. */
function contas_ligadas(PDO $pdo): bool { return config_get($pdo, 'loja_contas', '1') === '1'; }

/** Só os dígitos do telefone, sem o 55 do Brasil: serve para entrar e para não repetir o telefone. */
function conta_tel_chave(string $tel): string {
    $d = so_digitos($tel);
    if (strlen($d) > 11 && str_starts_with($d, '55')) $d = substr($d, 2);
    return $d;
}
function conta_cookie(string $valor, int $expira): void {
    if (PHP_SAPI === 'cli') return;
    setcookie(CONTA_COOKIE, $valor, ['expires' => $expira, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
}
function conta_publica(array $c): array {   // o que a página pode saber da conta (nunca a senha)
    return ['id' => (int)$c['id'], 'nome' => (string)$c['nome'], 'telefone' => (string)$c['telefone'], 'email' => (string)$c['email'], 'endereco' => (string)($c['endereco'] ?? '')];
}

/** Conta que está logada neste navegador (ou null). Entra sozinha se o aparelho foi marcado em "manter conectado". */
function conta_atual(PDO $pdo): ?array {
    static $cache = false, $chave = null;
    $sess = (int)($_SESSION['conta_id'] ?? 0);
    if ($cache !== false && $chave === $sess) return $cache;
    $chave = $sess; $cache = null;
    try {
        if (!$sess) {
            $c = (string)($_COOKIE[CONTA_COOKIE] ?? '');
            if (preg_match('/^([0-9a-f]{16})\.([0-9a-f]{64})$/', $c, $m)) {
                $q = $pdo->prepare('SELECT conta_id, token_hash, expira FROM loja_conta_lembrar WHERE seletor = ?'); $q->execute([$m[1]]);
                $r = $q->fetch();
                if ($r && strtotime((string)$r['expira']) > time() && hash_equals((string)$r['token_hash'], hash('sha256', $m[2]))) {
                    if (PHP_SAPI !== 'cli') session_regenerate_id(true);
                    $_SESSION['conta_id'] = $sess = (int)$r['conta_id']; $chave = $sess;
                } else { if ($r) $pdo->prepare('DELETE FROM loja_conta_lembrar WHERE seletor = ?')->execute([$m[1]]); conta_cookie('', time() - 3600); }
            }
        }
        if ($sess) {
            $q = $pdo->prepare('SELECT id, nome, telefone, email, endereco FROM loja_contas WHERE id = ?'); $q->execute([$sess]);
            $cache = $q->fetch() ?: null;
            if (!$cache) { unset($_SESSION['conta_id']); $chave = 0; }
        }
    } catch (Throwable) { $cache = null; }   // banco ainda sem as tabelas de contas
    return $cache;
}
function conta_entrar(PDO $pdo, int $id, bool $lembrar): void {
    if (PHP_SAPI !== 'cli') session_regenerate_id(true);
    $_SESSION['conta_id'] = $id;
    $pdo->prepare('UPDATE loja_contas SET falhas = 0, bloqueada_ate = NULL, ultimo_acesso = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $id]);
    if ($lembrar) {
        $pdo->prepare('DELETE FROM loja_conta_lembrar WHERE expira < ?')->execute([date('Y-m-d H:i:s')]);
        $sel = bin2hex(random_bytes(8)); $val = bin2hex(random_bytes(32)); $exp = time() + CONTA_DIAS * 86400;
        $pdo->prepare('INSERT INTO loja_conta_lembrar (conta_id, seletor, token_hash, expira) VALUES (?,?,?,?)')->execute([$id, $sel, hash('sha256', $val), date('Y-m-d H:i:s', $exp)]);
        conta_cookie($sel . '.' . $val, $exp);
    }
}
function conta_sair(PDO $pdo): void {
    try {
        if (preg_match('/^([0-9a-f]{16})\./', (string)($_COOKIE[CONTA_COOKIE] ?? ''), $m)) $pdo->prepare('DELETE FROM loja_conta_lembrar WHERE seletor = ?')->execute([$m[1]]);
    } catch (Throwable) {}
    conta_cookie('', time() - 3600); unset($_COOKIE[CONTA_COOKIE], $_SESSION['conta_id']);
    if (PHP_SAPI !== 'cli') session_regenerate_id(true);
}

/** Confere os dados de uma conta. Devolve a mensagem de erro ou '' se está tudo certo. $senha === null = não mexe na senha. */
function conta_validar(string $nome, string $tel, string $email, string $endereco, ?string $senha): string {
    $d = conta_tel_chave($tel);
    if (count(preg_split('/\s+/u', $nome, -1, PREG_SPLIT_NO_EMPTY)) < 2 || mb_strlen($nome) < 5 || mb_strlen($nome) > 120) return 'Informe seu nome completo (nome e sobrenome).';
    if (strlen($d) < 10 || strlen($d) > 11) return 'Informe o telefone com DDD, por exemplo (98) 91234-5678.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) return 'Informe um e-mail válido.';
    if (mb_strlen($endereco) > 400) return 'O endereço ficou muito grande (máximo 400 letras).';
    if ($senha !== null && (strlen($senha) < CONTA_SENHA_MIN || strlen($senha) > 72)) return 'A senha precisa ter de ' . CONTA_SENHA_MIN . ' a 72 caracteres.';
    return '';
}
/** Cria a conta. Devolve ['ok' => bool, 'msg' => string, 'id' => int]. Os dados já devem ter passado por conta_validar. */
function conta_criar(PDO $pdo, string $nome, string $tel, string $email, string $endereco, string $senha): array {
    $chave = conta_tel_chave($tel); $email = mb_strtolower($email);
    try {
        $q = $pdo->prepare('SELECT email, tel_chave FROM loja_contas WHERE email = ? OR tel_chave = ? LIMIT 1'); $q->execute([$email, $chave]);
        if ($r = $q->fetch()) return ['ok' => false, 'msg' => 'Já existe uma conta com ' . ($r['email'] === $email ? 'este e-mail' : 'este telefone') . '. Use “Entrar” (se esqueceu a senha, fale com a loja).', 'id' => 0];
        $pdo->prepare('INSERT INTO loja_contas (nome, telefone, tel_chave, email, endereco, senha) VALUES (?,?,?,?,?,?)')
            ->execute([$nome, mb_substr($tel, 0, 30), $chave, $email, $endereco !== '' ? $endereco : null, password_hash($senha, PASSWORD_DEFAULT)]);
        $id = (int)$pdo->lastInsertId();
        try { $pdo->prepare('UPDATE loja_contas SET aceite_privacidade = NOW() WHERE id = ?')->execute([$id]); } catch (Throwable) {}   // quem chama já conferiu o aceite
        return ['ok' => true, 'msg' => '', 'id' => $id];
    } catch (Throwable) { return ['ok' => false, 'msg' => 'Não foi possível criar a conta agora. Tente de novo em instantes.', 'id' => 0]; }
}
/** Entrar com e-mail ou telefone + senha. Devolve ['ok' => bool, 'msg' => string, 'id' => int]. */
function conta_login(PDO $pdo, string $ident, string $senha): array {
    $falha = ['ok' => false, 'msg' => 'E-mail/telefone ou senha incorretos.', 'id' => 0];
    if (loja_limite_estourou($pdo, 'contalogin', 10, 15)) return ['ok' => false, 'msg' => 'Muitas tentativas seguidas. Aguarde 15 minutos e tente de novo, ou fale com a loja.', 'id' => 0];
    try {
        $ident = trim($ident);
        if (str_contains($ident, '@')) { $q = $pdo->prepare('SELECT id, senha, falhas, bloqueada_ate FROM loja_contas WHERE email = ?'); $q->execute([mb_strtolower($ident)]); }
        else { $q = $pdo->prepare('SELECT id, senha, falhas, bloqueada_ate FROM loja_contas WHERE tel_chave = ?'); $q->execute([conta_tel_chave($ident)]); }
        $c = $q->fetch();
        if ($c && $c['bloqueada_ate'] && strtotime((string)$c['bloqueada_ate']) > time()) return ['ok' => false, 'msg' => 'Esta conta ficou bloqueada por alguns minutos após muitas tentativas. Tente mais tarde ou fale com a loja.', 'id' => 0];
        // sempre faz a conferência do hash (mesmo sem conta) para não revelar, pelo tempo de resposta, se a conta existe
        $ok = password_verify($senha, $c ? (string)$c['senha'] : '$2y$10$GicUmXnfXkNrIlnG2PizEe.cc8iLeQLqeFMpiHyHT2llpn/tfy6ji');
        if (!$c || !$ok) {
            loja_limite_marcar($pdo, 'contalogin');
            if ($c) {
                $n = (int)$c['falhas'] + 1;
                $pdo->prepare('UPDATE loja_contas SET falhas = ?, bloqueada_ate = ? WHERE id = ?')->execute([$n, $n >= 8 ? date('Y-m-d H:i:s', time() + 900) : null, $c['id']]);
            }
            return $falha;
        }
        return ['ok' => true, 'msg' => '', 'id' => (int)$c['id']];
    } catch (Throwable) { return ['ok' => false, 'msg' => 'Entrar com conta está indisponível no momento.', 'id' => 0]; }
}

/** Pedidos da conta (mais novos primeiro). */
function conta_pedidos(PDO $pdo, int $conta, int $max = 30): array {
    $q = $pdo->prepare('SELECT p.id, p.status, p.valor, p.criado_em, COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago
        FROM pedidos p WHERE p.conta_id = ? AND p.excluido_em IS NULL ORDER BY p.id DESC LIMIT ' . (int)$max);
    $q->execute([$conta]);
    return $q->fetchAll();
}

/* ---------- Comprovante de pagamento: link assinado (só quem recebe o link abre) ---------- */
function seg_chave(PDO $pdo): string {
    static $k = null;
    if ($k !== null) return $k;
    $k = config_get($pdo, 'seg_chave');
    if (strlen($k) < 32) { $k = bin2hex(random_bytes(32)); config_set($pdo, 'seg_chave', $k); }
    return $k;
}
function comprovante_token(PDO $pdo, int $pagamento): string { return substr(hash_hmac('sha256', 'comprovante|' . $pagamento, seg_chave($pdo)), 0, 24); }
function comprovante_url(PDO $pdo, int $pagamento): string { return loja_url('comprovante.php?p=' . $pagamento . '&k=' . comprovante_token($pdo, $pagamento)); }
/** Link de pagamento do pedido (página pública assinada: quem recebe o link vê o pedido e paga por Pix). */
function pagar_token(PDO $pdo, int $pedido): string { return substr(hash_hmac('sha256', 'pagar|' . $pedido, seg_chave($pdo)), 0, 24); }
function pagar_url(PDO $pdo, int $pedido): string { return loja_url('pagar.php?p=' . $pedido . '&k=' . pagar_token($pdo, $pedido)); }
