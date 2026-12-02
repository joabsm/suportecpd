<?php
// Entrega imagens (arte do pedido ou foto do produto) só para quem está logada
//   arte.php?id=PEDIDO   |   arte.php?produto=PRODUTO   |   arte.php?mockup=ID[&arte=1]   (+ &baixar=1 para baixar o arquivo)
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/arte.php';
session_write_close();
if (isset($_GET['mockup'])) {
    $n = (int)$_GET['mockup'];
    $col = isset($_GET['arte']) ? 'arte_arquivo' : 'arquivo';
    $s = $pdo->prepare("SELECT $col FROM mockups WHERE id=?");
    $rotulo = "mockup-$n" . (isset($_GET['arte']) ? '-arte' : '');
} elseif (isset($_GET['produto'])) {
    $n = (int)$_GET['produto'];
    $s = $pdo->prepare('SELECT foto FROM produtos WHERE id=?');
    $rotulo = "produto-$n";
} else {
    $n = (int)($_GET['id'] ?? 0);
    $s = $pdo->prepare('SELECT arte_arquivo FROM pedidos WHERE id=?');
    $rotulo = "arte-pedido-$n";
}
$s->execute([$n]);
$f = (string)$s->fetchColumn();
$path = preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f) ? ARTE_DIR . '/' . $f : '';
if (!$path || !is_file($path)) { http_response_code(404); exit; }
$ext = pathinfo($f, PATHINFO_EXTENSION);
header('Content-Type: ' . ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext]);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
if (isset($_GET['baixar'])) header('Content-Disposition: attachment; filename="' . $rotulo . '.' . $ext . '"');
readfile($path);
