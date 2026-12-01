<?php
// Sugestões de fotos pelo nome do produto. Responde JSON.   api_fotos.php?q=copo stanley 500 ml rosa
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/codigo.php';
session_write_close();
header('Content-Type: application/json; charset=utf-8');

$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 3 || mb_strlen($q) > 120) { echo json_encode(['itens' => [], 'msg' => 'Digite o nome do produto primeiro.']); exit; }
echo json_encode(buscar_fotos($pdo, $q), JSON_UNESCAPED_UNICODE);
