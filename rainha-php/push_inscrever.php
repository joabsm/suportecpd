<?php
// Inscrição de avisos push (sem login): o cliente prova que é dono do pedido com número + telefone, igual ao "Acompanhar pedido".
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';
require __DIR__ . '/includes/webpush.php';
session_write_close();   // a sessão e o token CSRF já foram conferidos no init
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
$resp = function (bool $ok, string $msg, int $http = 200) { http_response_code($http); echo json_encode(['ok' => $ok, 'msg' => $msg], JSON_UNESCAPED_UNICODE); exit; };
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $resp(false, 'Método inválido.', 405);
try {
    if (!wp_suporte()) $resp(false, 'Este servidor não suporta avisos push.', 501);
    if (loja_limite_estourou($pdo, 'push', 30, 60)) $resp(false, 'Muitas tentativas. Tente mais tarde.', 429);
    $n = (int)post('numero'); $tel = post('telefone');
    $s = $pdo->prepare('SELECT p.id, p.telefone_contato, c.telefone AS tel_cliente FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.id = ?');
    $s->execute([$n]); $o = $s->fetch();
    if (!$o || !(tel_confere($tel, (string)$o['telefone_contato']) || tel_confere($tel, (string)$o['tel_cliente']))) { loja_limite_marcar($pdo, 'push'); $resp(false, 'Pedido não encontrado.', 403); }
    $sub = json_decode(post('sub'), true);
    $ep = (string)($sub['endpoint'] ?? ''); $p256 = (string)($sub['keys']['p256dh'] ?? ''); $auth = (string)($sub['keys']['auth'] ?? '');
    if (post('acao') === 'sair') {
        $pdo->prepare('DELETE FROM push_inscricoes WHERE pedido_id = ? AND endpoint_hash = ?')->execute([$n, hash('sha256', $ep)]);
        $resp(true, 'Avisos desligados.');
    }
    if (!wp_endpoint_ok($ep) || strlen(wp_b64d($p256)) !== 65 || strlen(wp_b64d($auth)) !== 16) $resp(false, 'Inscrição inválida.', 400);
    $h = hash('sha256', $ep);
    $pdo->prepare('DELETE FROM push_inscricoes WHERE pedido_id = ? AND endpoint_hash = ?')->execute([$n, $h]);
    $pdo->prepare('INSERT INTO push_inscricoes (pedido_id, endpoint_hash, endpoint, p256dh, auth) VALUES (?,?,?,?,?)')->execute([$n, $h, $ep, $p256, $auth]);
    // no máximo 5 aparelhos por pedido (apaga os mais antigos)
    $ids = $pdo->prepare('SELECT id FROM push_inscricoes WHERE pedido_id = ? ORDER BY id DESC'); $ids->execute([$n]);
    foreach (array_slice($ids->fetchAll(PDO::FETCH_COLUMN), 5) as $velho) $pdo->prepare('DELETE FROM push_inscricoes WHERE id = ?')->execute([$velho]);
    $resp(true, 'Avisos ativados neste aparelho.');
} catch (Throwable $x) { $resp(false, 'Não foi possível ativar os avisos agora.', 500); }
