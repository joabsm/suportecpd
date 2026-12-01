<?php
declare(strict_types=1);
/*
 * EMPACOTADOR — roda só no SEU computador (não vai para o cliente).
 *
 *   php empacotar.php gerar-chaves     (uma única vez: cria o par de chaves para assinar os pacotes)
 *   php empacotar.php 1.0.1            (confere o código e gera dist/rainha-v1.0.1.zip)
 *
 * O zip gerado é o que você anexa na "Release" do GitHub (ou manda para o cliente enviar manualmente).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const NAO_ENTRAM = ['config.php', 'uploads', 'backups', 'dist', '.git', '.github', 'node_modules', 'empacotar.php', 'chave_privada.txt',
    '.gitignore', 'readme.md', 'atualizacoes.md', 'arquivos.json', 'arquivos.sig', 'migracao_v2.sql', 'migracao_v3.sql', 'reparar_banco.php', 'htaccess.txt', 'gitignore.txt'];
const REMOVER_NO_CLIENTE = ['reparar_banco.php', 'migracao_v2.sql', 'migracao_v3.sql'];   // sobras de versões antigas
const NOMES_IGNORADOS = ['.ds_store', 'thumbs.db'];

function sai(string $msg, int $cod = 1): void { fwrite(STDERR, "\n✖ $msg\n"); exit($cod); }
$raiz = __DIR__;
$arg = $argv[1] ?? '';

if ($arg === '' || $arg === '-h' || $arg === '--help') {
    echo "Uso:\n  php empacotar.php gerar-chaves\n  php empacotar.php X.Y.Z   (ex.: 1.0.1)\n";
    exit(0);
}
if (!class_exists('ZipArchive')) sai('Ative a extensão zip no php.ini (extension=zip).');

/* ---------- chaves ---------- */
if ($arg === 'gerar-chaves') {
    if (!function_exists('sodium_crypto_sign_keypair')) sai('Ative a extensão sodium no php.ini (extension=sodium).');
    $priv = "$raiz/chave_privada.txt";
    if (is_file($priv) && !in_array('--forcar', $argv, true)) sai("Já existe $priv. Se trocar a chave, os sistemas já instalados deixam de aceitar seus pacotes. Use --forcar só se tiver certeza.");
    $kp = sodium_crypto_sign_keypair();
    file_put_contents($priv, base64_encode(sodium_crypto_sign_secretkey($kp)) . "\n");
    if (!is_dir("$raiz/includes")) mkdir("$raiz/includes", 0755, true);
    file_put_contents("$raiz/includes/chave_publica.txt", base64_encode(sodium_crypto_sign_publickey($kp)) . "\n");
    echo "✔ Chaves criadas.\n  - chave_privada.txt  → GUARDE EM LUGAR SEGURO (pen drive/gerenciador de senhas) e NUNCA suba no GitHub.\n  - includes/chave_publica.txt → vai dentro do sistema do cliente (é ela que confere a assinatura).\n";
    echo "  Importante: o sistema do cliente só passa a exigir assinatura depois de receber este arquivo (na primeira instalação do atualizador).\n";
    exit(0);
}

/* ---------- pacote ---------- */
if (!preg_match('/^\d+\.\d+\.\d+$/', $arg)) sai('Informe a versão no formato X.Y.Z (ex.: php empacotar.php 1.0.1).');
$versao = $arg;
$anterior = is_file("$raiz/VERSION") ? trim((string)file_get_contents("$raiz/VERSION")) : '0.0.0';
if (version_compare($versao, $anterior, '<')) sai("A versão $versao é menor que a atual ($anterior).");

$arquivos = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($it as $f) {
    if (!$f->isFile()) continue;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($raiz) + 1));
    $partes = explode('/', $rel);
    if (in_array(strtolower($partes[0]), NAO_ENTRAM, true)) continue;
    if (in_array(strtolower(end($partes)), NOMES_IGNORADOS, true) || preg_match('/\.(zip|novo|restaurando|log)$/i', $rel)) continue;
    $arquivos[] = $rel;
}
sort($arquivos);
if (!in_array('index.php', $arquivos, true) || !in_array('atualizar.php', $arquivos, true)) sai('Rode o empacotar.php dentro da pasta do sistema (onde ficam index.php e atualizar.php).');

echo "Conferindo a sintaxe de " . count($arquivos) . " arquivos…\n";
$erros = 0;
foreach ($arquivos as $rel) {
    if (!str_ends_with($rel, '.php')) continue;
    try { token_get_all((string)file_get_contents("$raiz/$rel"), TOKEN_PARSE); }
    catch (ParseError $e) { $erros++; fwrite(STDERR, "  ✖ $rel, linha " . $e->getLine() . ': ' . $e->getMessage() . "\n"); }
}
if ($erros) sai("$erros arquivo(s) com erro de sintaxe. Corrija antes de publicar.");

file_put_contents("$raiz/VERSION", $versao . "\n");
$hashes = [];
foreach ($arquivos as $rel) $hashes[$rel] = hash_file('sha256', "$raiz/$rel");
if (!isset($hashes['VERSION'])) $hashes['VERSION'] = hash_file('sha256', "$raiz/VERSION");
ksort($hashes);
$manifesto = json_encode(['versao' => $versao, 'gerado_em' => date('c'), 'arquivos' => $hashes, 'remover' => REMOVER_NO_CLIENTE], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

$assinatura = null;
if (is_file("$raiz/chave_privada.txt")) {
    if (!function_exists('sodium_crypto_sign_detached')) sai('Ative a extensão sodium no php.ini para assinar o pacote.');
    $sk = base64_decode(trim((string)file_get_contents("$raiz/chave_privada.txt")), true);
    if ($sk === false || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) sai('chave_privada.txt está inválida.');
    $assinatura = base64_encode(sodium_crypto_sign_detached($manifesto, $sk)) . "\n";
} else {
    fwrite(STDERR, "⚠ Sem chave_privada.txt: o pacote sai SEM assinatura (rode 'php empacotar.php gerar-chaves').\n");
}

if (!is_dir("$raiz/dist")) mkdir("$raiz/dist", 0755, true);
$destino = "$raiz/dist/rainha-v$versao.zip";
if (is_file($destino)) unlink($destino);
$zip = new ZipArchive();
if ($zip->open($destino, ZipArchive::CREATE) !== true) sai('Não consegui criar o zip.');
foreach (array_keys($hashes) as $rel) $zip->addFile("$raiz/$rel", $rel);
$zip->addFromString('ARQUIVOS.json', $manifesto);
if ($assinatura !== null) $zip->addFromString('ARQUIVOS.sig', $assinatura);
if (!$zip->close()) sai('Falha ao gravar o zip.');

// conferência final: abre o zip gerado e recalcula tudo
$z = new ZipArchive();
$z->open($destino);
foreach ($hashes as $rel => $h) if (hash('sha256', (string)$z->getFromName($rel)) !== $h) sai("Conferência final falhou em $rel.");
$z->close();

echo "\n✔ Pacote gerado: dist/rainha-v$versao.zip (" . number_format(filesize($destino) / 1024, 0, ',', '.') . " KB, " . count($hashes) . " arquivos, " . ($assinatura ? 'assinado' : 'SEM assinatura') . ")\n";
echo "  SHA-256: " . hash_file('sha256', $destino) . "\n\nPróximos passos:\n";
echo "  1. git add . && git commit -m \"v$versao\" && git push\n";
echo "  2. No GitHub: Releases → Draft a new release → tag v$versao → anexe dist/rainha-v$versao.zip → escreva as novidades → Publish.\n";
echo "  3. No sistema do cliente: Atualizações → Verificar atualização.\n";
