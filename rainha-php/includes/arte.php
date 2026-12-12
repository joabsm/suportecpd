<?php
// Arte/foto do pedido: validação, gravação e remoção de imagens
const ARTE_DIR = __DIR__ . '/../uploads';
const ARTE_STATUS = ['Sem arte', 'Enviada', 'Aprovada'];

function arte_apagar(?string $f): void {
    if ($f && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f)) { @unlink(ARTE_DIR . '/' . $f); @unlink(ARTE_DIR . '/mini/' . substr($f, 0, 32) . '.jpg'); @unlink(ARTE_DIR . '/mini640/' . substr($f, 0, 32) . '.jpg'); @unlink(ARTE_DIR . '/mini1200/' . substr($f, 0, 32) . '.jpg'); }
}
/** Versão reduzida (até $lado px no maior lado) de uma imagem guardada: 240 = listas do painel, 640 = vitrine da loja, 1200 = detalhe do produto.
 *  Devolve o caminho do JPG, ou null quando vale o original (imagem já pequena ou sem suporte a imagens no PHP). Respeita a rotação das fotos de celular. */
function arte_mini(string $f, int $lado = 240): ?string {
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f) || !function_exists('imagecreatetruecolor')) return null;
    $orig = ARTE_DIR . '/' . $f; $dir = ARTE_DIR . '/' . ($lado === 240 ? 'mini' : 'mini' . $lado); $dest = $dir . '/' . substr($f, 0, 32) . '.jpg';
    if (is_file($dest)) return $dest;
    $info = @getimagesize($orig);
    if (!$info || $info[0] * $info[1] > 36000000) return null;
    $ext = pathinfo($f, PATHINFO_EXTENSION);
    $abre = ['jpg' => 'imagecreatefromjpeg', 'png' => 'imagecreatefrompng', 'webp' => 'imagecreatefromwebp'][$ext];
    if (!function_exists($abre)) return null;
    $giro = 0;   // fotos de celular vêm "deitadas" com um aviso de rotação (EXIF); o navegador obedece, o GD não
    if ($ext === 'jpg' && function_exists('exif_read_data')) { $ex = @exif_read_data($orig); $giro = [3 => 180, 6 => -90, 8 => 90][(int)($ex['Orientation'] ?? 1)] ?? 0; }
    if (!$giro && max($info[0], $info[1]) <= $lado) return null;   // já é pequena: usa o original, sem perder qualidade
    $im = @$abre($orig);
    if (!$im) return null;
    if ($giro && ($r = @imagerotate($im, $giro, 0))) { imagedestroy($im); $im = $r; }
    $ow = imagesx($im); $oh = imagesy($im);
    $k = min(1, $lado / max($ow, $oh));
    $w = max(1, (int)round($ow * $k)); $h = max(1, (int)round($oh * $k));
    $mini = imagecreatetruecolor($w, $h);
    imagefill($mini, 0, 0, imagecolorallocate($mini, 255, 255, 255));   // fundo branco onde a imagem é transparente
    imagecopyresampled($mini, $im, 0, 0, 0, 0, $w, $h, $ow, $oh);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $ok = @imagejpeg($mini, $dest, $lado <= 240 ? 82 : 88);
    imagedestroy($im); imagedestroy($mini);
    return $ok ? $dest : null;
}
// Devolve o nome do arquivo salvo ou lança RuntimeException com a mensagem para a usuária
function arte_salvar(array $file): string {
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > 5 * 1024 * 1024)
        throw new RuntimeException('A imagem passa de 5 MB.');
    if ($file['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Não foi possível enviar a imagem.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || !@getimagesize($file['tmp_name'])) throw new RuntimeException('Envie uma imagem JPG, PNG ou WEBP.');
    if (!is_dir(ARTE_DIR)) mkdir(ARTE_DIR, 0750, true);
    if (!is_file(ARTE_DIR . '/.htaccess')) file_put_contents(ARTE_DIR . '/.htaccess', "Require all denied\n");
    $nome = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], ARTE_DIR . '/' . $nome)) throw new RuntimeException('Não foi possível salvar a imagem.');
    return $nome;
}

// Salva uma imagem que veio como bytes (ex.: baixada da internet). Devolve o nome do arquivo ou null.
function arte_salvar_bytes(string $bytes): ?string {
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || !@getimagesizefromstring($bytes)) return null;
    if (!is_dir(ARTE_DIR)) mkdir(ARTE_DIR, 0750, true);
    if (!is_file(ARTE_DIR . '/.htaccess')) file_put_contents(ARTE_DIR . '/.htaccess', "Require all denied\n");
    $nome = bin2hex(random_bytes(16)) . '.' . $ext;
    return file_put_contents(ARTE_DIR . '/' . $nome, $bytes) === false ? null : $nome;
}
