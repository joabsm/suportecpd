<?php
// Usado pela tela Pedidos (Rainha, com login): confere no Mercado Pago os Pix e os pagamentos com cartão que estão aguardando
// e avisa se algum foi pago. Também confere, no máximo a cada 3 minutos, os pagamentos com cartão de clientes que não voltaram para a loja.
const SEM_ATIVIDADE = true;   // consulta automática: não renova o tempo de sessão
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/cartao.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit('{"ok":false}'); }
$mudou = 0; $ainda = 0; $pagos = 0; $cartoes = 0;
try {
    if (mp_cfg($pdo)['token']) {
        $forcar = post('forcar') === '1';
        $lista = $pdo->query("SELECT * FROM pedido_pix WHERE status = 'Aguardando' ORDER BY id DESC LIMIT 8")->fetchAll();
        foreach ($lista as $px) { $r = mp_conferir_pix($pdo, $px, $forcar); if ($r['mudou']) { $mudou++; if ($r['estado'] === 'Pago') $pagos++; } elseif ($r['estado'] === 'Aguardando') $ainda++; }
        try {
            $peds = $pdo->query("SELECT DISTINCT pedido_id FROM pedido_cartao WHERE status IN ('Aguardando','Em análise') ORDER BY pedido_id DESC LIMIT 8")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($peds as $pid) { $r = mp_conferir_cartao($pdo, (int)$pid, $forcar); if ($r['mudou']) { $mudou++; if ($r['estado'] === 'Pago') $cartoes++; } elseif (in_array($r['estado'], ['Aguardando', 'Em análise'], true)) $ainda++; }
            if (cartao_cfg($pdo)['ativo']) { $s = cartao_sincronizar($pdo, 30); $cartoes += $s['novos']; $mudou += $s['novos'] + $s['estornos']; }
        } catch (Throwable) {}
    }
    $avisos = [];
    if ($pagos > 0) $avisos[] = $pagos === 1 ? 'Pix confirmado: um pagamento acabou de cair.' : $pagos . ' Pix confirmados: os pagamentos acabaram de cair.';
    if ($cartoes > 0) $avisos[] = $cartoes === 1 ? 'Cartão confirmado: um pagamento foi aprovado no Mercado Pago.' : $cartoes . ' pagamentos com cartão aprovados no Mercado Pago.';
    if ($avisos) flash(implode(' ', $avisos));
    echo json_encode(['ok' => true, 'mudou' => $mudou, 'aguardando' => $ainda]);
} catch (Throwable) { echo json_encode(['ok' => false, 'mudou' => 0, 'aguardando' => 0]); }
