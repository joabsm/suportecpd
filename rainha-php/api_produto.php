<?php
// Consulta por código de barras (usada pelo Scanner e pelo cadastro de produtos). Responde JSON.
//   api_produto.php?codigo=789...            → procura nos produtos cadastrados
//   api_produto.php?codigo=789...&externo=1  → se não existir, tenta as bases abertas (Open Food Facts e irmãs)
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/codigo.php';
session_write_close();
header('Content-Type: application/json; charset=utf-8');

$cod = trim((string)($_GET['codigo'] ?? ''));
if ($cod === '' || mb_strlen($cod) > 60) { echo json_encode(['ok' => false, 'msg' => 'Código vazio.']); exit; }
$v = codigo_variantes($cod);
$s = $pdo->prepare('SELECT p.id, p.nome, p.estoque, p.valor_custo, p.valor_venda, p.codigo_barras, (p.foto IS NOT NULL) AS foto, f.nome AS fornecedor
    FROM produtos p LEFT JOIN fornecedores f ON f.id = p.fornecedor_id
    WHERE p.codigo_barras IN (' . implode(',', array_fill(0, count($v), '?')) . ') LIMIT 1');
$s->execute($v);
$local = $s->fetch() ?: null;
if ($local) {
    $local = ['id' => (int)$local['id'], 'nome' => $local['nome'], 'estoque' => (int)$local['estoque'], 'valor_custo' => (float)$local['valor_custo'],
              'valor_venda' => (float)$local['valor_venda'], 'codigo_barras' => $local['codigo_barras'], 'foto' => (bool)$local['foto'], 'fornecedor' => $local['fornecedor']];
}
$externo = null; $msg = null;
if (!$local && isset($_GET['externo'])) { $r = buscar_externo($cod); $externo = $r['dados']; $msg = $r['msg']; }
echo json_encode(['ok' => true, 'codigo' => $cod, 'local' => $local, 'externo' => $externo, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
