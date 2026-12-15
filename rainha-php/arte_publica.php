<?php
// Arte enviada pela Rainha para aprovação, vista pelo cliente no "Acompanhar pedido" (sem login).
// O nome do arquivo é aleatório (128 bits) e só aparece depois que o cliente confirma número + telefone; além disso o pedido precisa
// estar com a arte "Enviada" ou "Aprovada" (rascunhos nunca aparecem).   arte_publica.php?f=ARQUIVO[&g=1]  (g=1: versão de 1200 px, bem mais leve)
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/arte.php';
session_write_close();
$f = (string)($_GET['f'] ?? '');
$path = preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f) ? ARTE_DIR . '/' . $f : '';
try {
    $s = $pdo->prepare("SELECT COUNT(*) FROM pedido_provas WHERE arquivo = ? AND status IN ('Enviada','Aprovada')"); $s->execute([$f]);
    $ok = $path !== '' && is_file($path) && (int)$s->fetchColumn() > 0;
} catch (Throwable) { $ok = false; }
if (!$ok) { http_response_code(404); exit; }
header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, max-age=86400');
$mini = isset($_GET['g']) ? arte_mini($f, 1200) : null;
if ($mini) { header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($mini)); readfile($mini); exit; }
header('Content-Type: ' . ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($f, PATHINFO_EXTENSION)]);
header('Content-Length: ' . filesize($path)); readfile($path);
