<?php
// Arte/foto do pedido: validação, gravação e remoção de imagens
const ARTE_DIR = __DIR__ . '/../uploads';
const ARTE_STATUS = ['Sem arte', 'Enviada', 'Aprovada'];

function arte_apagar(?string $f): void {
    if ($f && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f)) @unlink(ARTE_DIR . '/' . $f);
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
