<?php
// Usado pela tela Pedidos (Rainha, com login): confere no Mercado Pago os Pix que estão aguardando e avisa se algum foi pago.
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/mercadopago.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit('{"ok":false}'); }
$mudou = 0; $ainda = 0; $pagos = 0;
try {
    if (mp_cfg($pdo)['token']) {
        $lista = $pdo->query("SELECT * FROM pedido_pix WHERE status = 'Aguardando' ORDER BY id DESC LIMIT 8")->fetchAll();
        $forcar = post('forcar') === '1';
        foreach ($lista as $px) { $r = mp_conferir_pix($pdo, $px, $forcar); if ($r['mudou']) { $mudou++; if ($r['estado'] === 'Pago') $pagos++; } elseif ($r['estado'] === 'Aguardando') $ainda++; }
    }
    if ($pagos > 0) flash($pagos === 1 ? 'Pix confirmado: um pagamento acabou de cair.' : $pagos . ' Pix confirmados: os pagamentos acabaram de cair.');
    echo json_encode(['ok' => true, 'mudou' => $mudou, 'aguardando' => $ainda]);
} catch (Throwable) { echo json_encode(['ok' => false, 'mudou' => 0, 'aguardando' => 0]); }
