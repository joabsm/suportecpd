<?php
// Foto de produto PÚBLICA (só de produtos publicados, com a loja ligada). Não serve arte de pedidos nem fotos de clientes.
//   loja_foto.php?p=PRODUTO[&f=FOTO_EXTRA][&g=1|2]   ·   loja_foto.php?a=AVALIAÇÃO[&g=2] (só publicada)   (sem g: 240 px · g=1: vitrine, 640 px · g=2: detalhe, 1200 px)
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';
session_write_close();
try {
    if (!loja_ativa($pdo)) { http_response_code(404); exit; }
    if (isset($_GET['a'])) {   // foto de avaliação publicada (a cliente autorizou e a loja aprovou)
        $s = $pdo->prepare("SELECT foto FROM avaliacoes WHERE id=? AND status='Publicada'");
        $s->execute([(int)$_GET['a']]);
    } elseif (isset($_GET['f'])) {   // foto extra do produto
        $s = $pdo->prepare('SELECT f.arquivo FROM produto_fotos f JOIN produtos p ON p.id = f.produto_id WHERE f.id=? AND p.id=? AND p.no_catalogo=1');
        $s->execute([(int)$_GET['f'], (int)($_GET['p'] ?? 0)]);
    } else {
        $s = $pdo->prepare('SELECT foto FROM produtos WHERE id=? AND no_catalogo=1');
        $s->execute([(int)($_GET['p'] ?? 0)]);
    }
    $f = (string)$s->fetchColumn();
} catch (Throwable) { http_response_code(404); exit; }
$path = preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f) ? ARTE_DIR . '/' . $f : '';
if (!$path || !is_file($path)) { http_response_code(404); exit; }
$mini = arte_mini($f, ['1' => 640, '2' => 1200][$_GET['g'] ?? ''] ?? 240);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: ' . (isset($_GET['a']) ? 'public, max-age=3600' : 'public, max-age=604800'));
if ($mini) { header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($mini)); readfile($mini); exit; }
$ext = pathinfo($f, PATHINFO_EXTENSION);
header('Content-Type: ' . ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext]);
header('Content-Length: ' . filesize($path));
readfile($path);
