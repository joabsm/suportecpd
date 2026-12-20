<?php
// Entrega imagens (arte do pedido ou foto do produto) só para quem está logada
//   arte.php?id=PEDIDO   |   arte.php?prova=ID (arte para aprovação)   |   arte.php?produto=PRODUTO   |   arte.php?pfoto=ID (foto extra do produto)
//   arte.php?cliente=CLIENTE   |   arte.php?mockup=ID[&arte=1]   |   arte.php?aval=ID (foto de avaliação)
//   (+ &mini=1 para a miniatura leve usada nas listas, + &baixar=1 para baixar o arquivo)
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/arte.php';
session_write_close();
if (isset($_GET['prova'])) {
    $n = (int)$_GET['prova'];
    $s = $pdo->prepare('SELECT arquivo FROM pedido_provas WHERE id=?');
    $rotulo = "arte-$n";
} elseif (isset($_GET['pfoto'])) {
    $n = (int)$_GET['pfoto'];
    $s = $pdo->prepare('SELECT arquivo FROM produto_fotos WHERE id=?');
    $rotulo = "foto-produto-$n";
} elseif (isset($_GET['aval'])) {
    $n = (int)$_GET['aval'];
    $s = $pdo->prepare('SELECT foto FROM avaliacoes WHERE id=?');
    $rotulo = "avaliacao-$n";
} elseif (isset($_GET['pa'])) {
    $n = (int)$_GET['pa'];
    $s = $pdo->prepare('SELECT arquivo FROM pedido_artes WHERE id=?');
    $rotulo = "arte-cliente-$n";
} elseif (isset($_GET['mockup'])) {
    $n = (int)$_GET['mockup'];
    $col = isset($_GET['arte']) ? 'arte_arquivo' : 'arquivo';
    $s = $pdo->prepare("SELECT $col FROM mockups WHERE id=?");
    $rotulo = "mockup-$n" . (isset($_GET['arte']) ? '-arte' : '');
} elseif (isset($_GET['cliente'])) {
    $n = (int)$_GET['cliente'];
    $s = $pdo->prepare('SELECT foto FROM clientes WHERE id=?');
    $rotulo = "cliente-$n";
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
if (isset($_GET['mini']) && !isset($_GET['baixar']) && ($mini = arte_mini($f))) {
    header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($mini)); header('Cache-Control: private, max-age=604800'); header('X-Content-Type-Options: nosniff');
    readfile($mini); exit;
}
$ext = pathinfo($f, PATHINFO_EXTENSION);
header('Content-Type: ' . ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext]);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
if (isset($_GET['baixar'])) header('Content-Disposition: attachment; filename="' . $rotulo . '.' . $ext . '"');
readfile($path);
