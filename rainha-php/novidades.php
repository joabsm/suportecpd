<?php
// Consultado pelo painel a cada poucos segundos (Rainha, com login): há pedido novo do site ou pagamento online confirmado
// depois dos últimos que a tela já conhece? Responde só o que é novo; o painel toca o som e mostra o aviso.
//   novidades.php?p=ÚLTIMO_PEDIDO_DO_SITE&g=ÚLTIMO_PAGAMENTO_ONLINE&e=ÚLTIMO_ACONTECIMENTO (cancelamento ou arte aprovada pela cliente)
const SEM_ATIVIDADE = true;   // consulta automática: não renova o tempo de sessão
require __DIR__ . '/includes/init.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$p = max(0, (int)($_GET['p'] ?? 0)); $g = max(0, (int)($_GET['g'] ?? 0)); $e = max(0, (int)($_GET['e'] ?? 0));
$r = ['pedidos' => [], 'pagos' => [], 'eventos' => [], 'p' => $p, 'g' => $g, 'e' => $e, 'avisos' => 0];
try {
    $q = $pdo->prepare("SELECT id, cliente_nome, valor FROM pedidos WHERE origem = 'Site' AND id > ? ORDER BY id LIMIT 10"); $q->execute([$p]);
    foreach ($q->fetchAll() as $x) { $r['pedidos'][] = ['id' => (int)$x['id'], 'cliente' => $x['cliente_nome'], 'valor' => (float)$x['valor'], 'href' => 'pedidos.php#ped-' . (int)$x['id']]; $r['p'] = max($r['p'], (int)$x['id']); }
    try {
        $q = $pdo->prepare('SELECT g.id, g.pedido_id, g.valor, g.forma, p.cliente_nome FROM pedido_pagamentos g JOIN pedidos p ON p.id = g.pedido_id
            WHERE g.id > ? AND g.estornado = 0 AND (g.mp_pagamento IS NOT NULL OR g.mp_order IS NOT NULL) ORDER BY g.id LIMIT 10');
        $q->execute([$g]);
        foreach ($q->fetchAll() as $x) { $r['pagos'][] = ['id' => (int)$x['id'], 'pedido' => (int)$x['pedido_id'], 'cliente' => $x['cliente_nome'], 'valor' => (float)$x['valor'], 'forma' => $x['forma'], 'href' => 'pedidos.php#ped-' . (int)$x['pedido_id']]; $r['g'] = max($r['g'], (int)$x['id']); }
    } catch (Throwable) {}   // banco ainda sem as colunas do Mercado Pago
    try {
        $q = $pdo->prepare('SELECT id, tipo, pedido_id, titulo, texto FROM painel_eventos WHERE id > ? ORDER BY id LIMIT 10'); $q->execute([$e]);
        foreach ($q->fetchAll() as $x) { $r['eventos'][] = ['id' => (int)$x['id'], 'tipo' => $x['tipo'], 'titulo' => $x['titulo'], 'texto' => (string)$x['texto'], 'href' => $x['tipo'] === 'cancelado' ? 'cancelados.php#ped-' . (int)$x['pedido_id'] : ($x['tipo'] === 'avaliacao' ? 'avaliacoes.php?f=todas' : 'pedidos.php#ped-' . (int)$x['pedido_id'])]; $r['e'] = max($r['e'], (int)$x['id']); }
    } catch (Throwable) {}   // banco ainda sem a tabela
    $r['avisos'] = (int)$pdo->query("SELECT COUNT(*) FROM pedidos WHERE origem = 'Site' AND status = 'Novo'")->fetchColumn();
} catch (Throwable) {}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
