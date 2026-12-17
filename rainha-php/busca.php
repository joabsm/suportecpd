<?php
// Busca rápida da barra do topo (pedido, cliente, produto). Só para quem está logado; responde em JSON.
require __DIR__ . '/includes/init.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 2) { echo '[]'; exit; }
$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
$num = ctype_digit(ltrim($q, '#')) ? (int)ltrim($q, '#') : 0;
$res = [];
try {
    $s = $pdo->prepare("SELECT id, cliente_nome, status, valor FROM pedidos WHERE excluido_em IS NULL AND (id = ? OR cliente_nome LIKE ? OR descricao LIKE ?) ORDER BY (id = ?) DESC, id DESC LIMIT 5");
    $s->execute([$num, $like, $like, $num]);
    foreach ($s as $r) $res[] = ['tipo' => 'pedido', 'ico' => 'clipboard-check', 'rotulo' => 'Pedido nº ' . $r['id'] . ' · ' . $r['cliente_nome'], 'detalhe' => $r['status'] . ' · ' . brl($r['valor']), 'href' => $r['status'] === 'Cancelado' ? 'cancelados.php#ped-' . $r['id'] : 'pedidos.php#ped-' . $r['id']];
    $s = $pdo->prepare('SELECT nome, telefone FROM clientes WHERE nome LIKE ? OR telefone LIKE ? ORDER BY nome LIMIT 4');
    $s->execute([$like, $like]);
    foreach ($s as $r) $res[] = ['tipo' => 'cliente', 'ico' => 'person', 'rotulo' => $r['nome'], 'detalhe' => (string)$r['telefone'], 'href' => 'clientes.php?q=' . rawurlencode($r['nome'])];
    $s = $pdo->prepare('SELECT nome, valor_venda, estoque FROM produtos WHERE nome LIKE ? ORDER BY nome LIMIT 4');
    $s->execute([$like]);
    foreach ($s as $r) $res[] = ['tipo' => 'produto', 'ico' => 'box-seam', 'rotulo' => $r['nome'], 'detalhe' => brl($r['valor_venda']) . ' · estoque ' . (int)$r['estoque'], 'href' => 'produtos.php?q=' . rawurlencode($r['nome'])];
} catch (Throwable) {}
echo json_encode($res, JSON_UNESCAPED_UNICODE);
