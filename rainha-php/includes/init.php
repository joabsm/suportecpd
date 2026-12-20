<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_start();
}
date_default_timezone_set('America/Fortaleza');
$cfg = require __DIR__ . '/../config.php';
try {
    $pdo = new PDO("mysql:host={$cfg['host']};dbname={$cfg['db']};charset=utf8mb4", $cfg['user'], $cfg['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // O MySQL passa a usar o mesmo fuso do sistema: datas gravadas pelo banco (criado em) e pelo PHP (pago em) ficam iguais.
    try { $pdo->exec("SET time_zone = '" . date('P') . "'"); } catch (Throwable) {}
} catch (PDOException $x) {
    http_response_code(500);
    exit('Não foi possível conectar ao banco de dados. Verifique o config.php.');
}
// Banco em dia com a versão dos arquivos: se alguém trocou os arquivos à mão (FTP) e não rodou o atualizador, atualiza sozinho (1× por versão)
if (PHP_SAPI !== 'cli' && !defined('SEM_MIGRAR')) {
    try {
        $vArq = is_file(__DIR__ . '/../VERSION') ? trim((string)file_get_contents(__DIR__ . '/../VERSION')) : '';
        if ($vArq !== '' && (string)$pdo->query("SELECT valor FROM configuracoes WHERE chave = 'schema_versao'")->fetchColumn() !== $vArq) {
            require_once __DIR__ . '/migracoes.php';
            schema_garantir($pdo, $vArq);
        }
    } catch (Throwable) { /* banco ainda sem a tabela de configurações: o atualizador/instalador cuida */ }
}
const FORMAS = ['Pix', 'Dinheiro', 'Cartão', 'Transferência'];
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function brl($v): string { return 'R$ ' . number_format((float)$v, 2, ',', '.'); }
function dt(?string $d): string { return $d ? date('d/m/Y', strtotime($d)) : '—'; }
function post(string $k): string { return trim((string)($_POST[$k] ?? '')); }
function flash(string $msg, string $type = 'success'): void { $_SESSION['flash'] = [$msg, $type]; }
function go(string $url): void {
    if (($_SERVER['HTTP_X_RAINHA_ENVIO'] ?? '') === '1') {   // envio com barra de progresso (assets/anima.js): a página decide para onde ir
        header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ir' => $url], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit;
    }
    header("Location: $url"); exit;
}
function js(array $row): string { return e(json_encode($row, JSON_UNESCAPED_UNICODE)); }
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf() . '">'; }
function dias_aniv(string $nasc): int {
    $hoje = new DateTime('today');
    $b = new DateTime($hoje->format('Y') . '-' . (new DateTime($nasc))->format('m-d'));
    if ($b < $hoje) $b->modify('+1 year');
    return (int)$hoje->diff($b)->days;
}

// Envio maior que o limite do servidor: o PHP descarta tudo (inclusive a proteção do formulário). Explica em vez de dizer "sessão expirada".
if (PHP_SAPI !== 'cli' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    http_response_code(413);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Arquivo grande demais</title><body style="font-family:system-ui,sans-serif;max-width:560px;margin:40px auto;padding:0 16px;color:#3d3340"><h1 style="color:#1d2b4f;font-size:1.4rem">Arquivo grande demais para este servidor</h1><p>O envio passou do limite desta hospedagem (' . htmlspecialchars((string)ini_get('post_max_size')) . '). Se for um backup, gere as partes com tamanho menor e envie <b>uma parte de cada vez</b>.</p><p><a href="javascript:history.back()" style="color:#c2336a;font-weight:700">Voltar</a></p></body></html>');
}
// Proteção contra envio forjado de formulários (SEM_CSRF: só para o aviso automático do Mercado Pago, que não tem sessão e é conferido de outra forma)
if (PHP_SAPI !== 'cli' && !defined('SEM_CSRF') && $_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) {
    http_response_code(419);
    exit('Sessão expirada. Volte à página anterior, recarregue e tente de novo.');
}
// Login obrigatório (as páginas públicas definem PUBLICA antes de carregar este arquivo)
require_once __DIR__ . '/lembrar.php';
if (PHP_SAPI !== 'cli' && empty($_SESSION['user'])) lembrar_restaurar($pdo);   // aparelho com "manter conectado"
if (!defined('PUBLICA')) {
    if (empty($_SESSION['user'])) go('login.php');
    if (time() - ($_SESSION['t'] ?? 0) > 7200) { unset($_SESSION['user']); if (!lembrar_restaurar($pdo)) go('login.php'); } // 2h sem uso (a menos que o aparelho esteja lembrado)
    if (!defined('SEM_ATIVIDADE')) $_SESSION['t'] = time();   // consultas automáticas (som de pedido novo, Pix) não contam como uso
}
