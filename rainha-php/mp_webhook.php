<?php
// Aviso automático do Mercado Pago ("webhook"): quando um Pix é pago, o Mercado Pago chama este endereço.
// Não confiamos no conteúdo do aviso: só pegamos o número da order e PERGUNTAMOS de novo ao Mercado Pago (com o nosso Access Token).
// Assim ninguém consegue "forjar" um pagamento. Hospedagens que bloqueiam chamadas externas (ex.: InfinityFree) não recebem este aviso;
// nelas o sistema confere sozinho quando o cliente abre o pedido e quando a Rainha abre Pedidos.
define('PUBLICA', 1);
define('SEM_CSRF', 1);   // o Mercado Pago não tem sessão: o aviso é conferido perguntando de volta à API
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/mercadopago.php';

header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit('{"ok":false}'); }
$j = json_decode((string)file_get_contents('php://input', false, null, 0, 20000), true);
$ordem = is_array($j) ? (string)($j['data']['id'] ?? $_GET['data_id'] ?? '') : (string)($_GET['data_id'] ?? '');
if (!preg_match('/^[A-Za-z0-9_-]{6,40}$/', $ordem)) { echo '{"ok":true}'; exit; }   // aviso de outro tipo: só confirma o recebimento
try {
    if (loja_limite_estourou($pdo, 'mpwebhook', 120, 10)) { http_response_code(429); exit('{"ok":false}'); }
    loja_limite_marcar($pdo, 'mpwebhook');
    $q = $pdo->prepare('SELECT * FROM pedido_pix WHERE mp_order = ?'); $q->execute([$ordem]);
    if ($px = $q->fetch()) mp_conferir_pix($pdo, $px, true);
    echo '{"ok":true}';
} catch (Throwable) { http_response_code(500); echo '{"ok":false}'; }
