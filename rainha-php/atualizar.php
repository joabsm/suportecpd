<?php
declare(strict_types=1);
/*
 * ATUALIZADOR do sistema — arquivo autônomo (não depende de includes/ para funcionar).
 * Busca a última "release" no GitHub, baixa o pacote, confere integridade/assinatura/sintaxe,
 * faz backup do banco e dos arquivos, aplica, roda as migrações e volta tudo sozinho se algo der errado.
 * Nunca toca em: config.php, uploads/, backups/.
 */

// >>> Troque pelo seu repositório (usuario/repositorio). Também dá para mudar depois, na própria tela.
const REPO_PADRAO = 'joabsm/suportecpd';

const PROTEGIDOS = ['config.php', 'uploads', 'backups', '.git', '.github', 'dist', 'chave_privada.txt'];
const MAX_ZIP = 60 * 1024 * 1024;        // pacote baixado
const MAX_DESCOMPACTADO = 200 * 1024 * 1024;
const MANTER_BACKUPS = 5;
if (!defined('RAIZ')) define('RAIZ', __DIR__);

/* ============================== utilidades ============================== */
function upd_versao(): string {
    $v = is_file(RAIZ . '/VERSION') ? trim((string)file_get_contents(RAIZ . '/VERSION')) : '';
    return preg_match('/^\d+\.\d+\.\d+$/', $v) ? $v : '0.0.0';
}
function upd_caminho_seguro(string $rel): bool {
    if ($rel === '' || str_contains($rel, "\0") || $rel[0] === '/' || preg_match('#^[A-Za-z]:#', $rel)) return false;
    foreach (explode('/', $rel) as $p) {
        if ($p === '' || $p === '.' || $p === '..' || str_contains($p, ':') || rtrim($p, ' .') !== $p) return false;
    }
    return true;
}
function upd_protegido(string $rel): bool {
    return in_array(strtolower(explode('/', $rel)[0]), PROTEGIDOS, true);
}
function upd_pasta(string $dir): void {
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException("Não consegui criar a pasta $dir (permissão?).");
}
function upd_pasta_backups(): string {
    $b = RAIZ . '/backups';
    upd_pasta($b);
    if (!is_file($b . '/.htaccess')) @file_put_contents($b . '/.htaccess', "Require all denied\n");
    $a = $b . '/atualizacao';
    upd_pasta($a);
    return $a;
}
function upd_apagar_pasta(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($dir);
}
function upd_tamanho(int $b): string {
    return $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : number_format(max(1, $b) / 1024, 0, ',', '.') . ' KB';
}
function upd_copiar_atomico(string $de, string $para): void {
    upd_pasta(dirname($para));
    $tmp = $para . '.novo';
    if (!@copy($de, $tmp)) throw new RuntimeException("Não consegui gravar $para (permissão da pasta?).");
    if (!@rename($tmp, $para)) { @unlink($tmp); throw new RuntimeException("Não consegui substituir $para (arquivo em uso?)."); }
}

/* ============================== rede (GitHub) ============================== */
function upd_cas(): array {
    $c = [ini_get('curl.cainfo'), ini_get('openssl.cafile'),
        dirname(PHP_BINARY) . '/extras/ssl/cacert.pem', dirname(PHP_BINARY) . '/../apache/bin/curl-ca-bundle.crt',
        'C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem'];
    return array_values(array_unique(array_filter($c, fn($x) => is_string($x) && $x !== '' && is_file($x))));
}
/** @return array{ok:bool,http:int,corpo:?string,erro:?string} */
function upd_http(string $url, string $accept = 'application/vnd.github+json', ?string $destino = null, int $timeout = 20): array {
    if (!function_exists('curl_init')) return ['ok' => false, 'http' => 0, 'corpo' => null, 'erro' => 'A extensão cURL do PHP não está ativada (php.ini: extension=curl).'];
    $erro = null; $http = 0;
    foreach ([null, ...upd_cas()] as $ca) {
        $fh = $destino !== null ? fopen($destino, 'wb') : null;
        $ch = curl_init($url);
        $op = [CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'RainhaPersonalizados-Atualizador', CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => $destino !== null ? 300 : $timeout,
            CURLOPT_HTTPHEADER => ['Accept: ' . $accept]];
        if ($fh) { $op[CURLOPT_FILE] = $fh; $op[CURLOPT_NOPROGRESS] = false; $op[CURLOPT_PROGRESSFUNCTION] = fn($c, $dt, $dn) => $dn > MAX_ZIP ? 1 : 0; }
        else $op[CURLOPT_RETURNTRANSFER] = true;
        if ($ca !== null) $op[CURLOPT_CAINFO] = $ca;
        curl_setopt_array($ch, $op);
        $corpo = curl_exec($ch);
        $errno = curl_errno($ch);
        $erro = $errno ? curl_error($ch) : null;
        $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);
        if ($fh) fclose($fh);
        if (!$errno) return ['ok' => true, 'http' => $http, 'corpo' => is_string($corpo) ? $corpo : null, 'erro' => null];
        if (!in_array($errno, [58, 60, 77], true)) break;       // só repete com outro certificado se o problema for de certificado
    }
    if ($erro !== null && stripos($erro, 'certificate') !== false)
        $erro .= ' — Falta o certificado raiz no PHP. Baixe https://curl.se/ca/cacert.pem, salve em C:\xampp\php\extras\ssl\cacert.pem, coloque curl.cainfo="C:\xampp\php\extras\ssl\cacert.pem" no php.ini e reinicie o Apache.';
    return ['ok' => false, 'http' => $http, 'corpo' => null, 'erro' => $erro];
}
function upd_repo_valido(string $r): bool {
    return (bool)preg_match('#^[A-Za-z0-9_-][A-Za-z0-9_.-]*/[A-Za-z0-9_-][A-Za-z0-9_.-]*$#', $r) && !str_starts_with($r, 'SEU-USUARIO/');
}
/** @return array{ok:bool,erro?:string,versao?:string,tag?:string,notas?:string,url?:string,tamanho?:int,data?:string} */
function upd_ultima_release(string $repo): array {
    if (!upd_repo_valido($repo)) return ['ok' => false, 'erro' => 'Informe o repositório do GitHub no formato usuario/repositorio.'];
    $r = upd_http("https://api.github.com/repos/$repo/releases/latest");
    if (!$r['ok']) return ['ok' => false, 'erro' => 'Não consegui falar com o GitHub: ' . $r['erro']];
    if ($r['http'] === 404) return ['ok' => false, 'erro' => 'Nenhuma release encontrada. Confira o nome do repositório (ele precisa ser público) e se já existe uma release publicada.'];
    if ($r['http'] === 403 || $r['http'] === 429) return ['ok' => false, 'erro' => 'O GitHub limitou as consultas deste computador. Tente de novo em cerca de 1 hora.'];
    if ($r['http'] !== 200) return ['ok' => false, 'erro' => 'O GitHub respondeu com erro ' . $r['http'] . '.'];
    return upd_interpretar_release(json_decode((string)$r['corpo'], true), $repo);
}
/** Lê o JSON da API do GitHub e escolhe o pacote rainha-….zip da release. */
function upd_interpretar_release($j, string $repo): array {
    if (!is_array($j) || empty($j['tag_name'])) return ['ok' => false, 'erro' => 'Resposta inesperada do GitHub.'];
    $versao = ltrim((string)$j['tag_name'], 'vV');
    if (!preg_match('/^\d+\.\d+\.\d+$/', $versao)) return ['ok' => false, 'erro' => 'A tag da release precisa ser no formato v1.2.3 (encontrei "' . $j['tag_name'] . '").'];
    $asset = null;
    foreach (($j['assets'] ?? []) as $a) {
        $url = (string)($a['browser_download_url'] ?? '');
        if (preg_match('/^rainha-.*\.zip$/', (string)($a['name'] ?? '')) && stripos($url, "https://github.com/$repo/releases/download/") === 0) { $asset = $a; break; }
    }
    if (!$asset) return ['ok' => false, 'erro' => 'A release ' . $j['tag_name'] . ' não tem o arquivo rainha-….zip anexado (gerado pelo empacotar.php).'];
    return ['ok' => true, 'versao' => $versao, 'tag' => (string)$j['tag_name'], 'notas' => trim((string)($j['body'] ?? '')),
        'url' => (string)$asset['browser_download_url'], 'tamanho' => (int)($asset['size'] ?? 0), 'data' => (string)($j['published_at'] ?? '')];
}

/* ============================== backup ============================== */
function upd_dump(PDO $pdo, string $arq): void {
    $f = fopen($arq, 'wb');
    if (!$f) throw new RuntimeException('Não consegui criar o arquivo de backup do banco.');
    fwrite($f, "-- Backup antes da atualização · " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if ($t === 'login_falhas') continue;
        fwrite($f, "DROP TABLE IF EXISTS `$t`;\n" . $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1] . ";\n\n");
        foreach ($pdo->query("SELECT * FROM `$t`", PDO::FETCH_NUM) as $r) {
            fwrite($f, "INSERT INTO `$t` VALUES (" . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r)) . ");\n");
        }
        fwrite($f, "\n");
    }
    fwrite($f, "SET FOREIGN_KEY_CHECKS=1;\n-- fim\n");
    fclose($f);
}
/** Arquivos do sistema (sem as pastas/arquivos protegidos). @return string[] caminhos relativos */
function upd_arquivos_instalados(): array {
    $lista = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(RAIZ, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(RAIZ) + 1));
        if (upd_protegido($rel) || str_ends_with($rel, '.novo')) continue;
        $lista[] = $rel;
    }
    sort($lista);
    return $lista;
}
function upd_zip_arquivos(string $destino): int {
    $zip = new ZipArchive();
    if ($zip->open($destino, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Não consegui criar o backup dos arquivos.');
    $n = 0;
    foreach (upd_arquivos_instalados() as $rel) { $zip->addFile(RAIZ . '/' . $rel, $rel); $n++; }
    if (!$zip->close()) throw new RuntimeException('Falha ao gravar o backup dos arquivos.');
    return $n;
}
function upd_podar(string $dir): void {
    foreach (['arquivos-v*.zip', 'banco-v*.sql'] as $padrao) {
        $todos = glob("$dir/$padrao") ?: [];
        sort($todos);
        foreach (array_slice($todos, 0, max(0, count($todos) - MANTER_BACKUPS)) as $velho) @unlink($velho);
    }
}

/* ============================== pacote ============================== */
/** Extrai o zip para $dest validando cada caminho. Lança exceção se algo estiver errado. */
function upd_extrair(string $zipPath, string $dest): void {
    if (!class_exists('ZipArchive')) throw new RuntimeException('A extensão zip do PHP não está ativada (php.ini: extension=zip).');
    $zip = new ZipArchive();
    $r = $zip->open($zipPath);
    if ($r !== true) throw new RuntimeException("O arquivo não é um zip válido (código $r).");
    $n = $zip->numFiles;
    if ($n < 1 || $n > 5000) throw new RuntimeException('Pacote com quantidade de arquivos inválida.');
    $nomes = [];
    for ($i = 0; $i < $n; $i++) $nomes[$i] = str_replace('\\', '/', (string)$zip->getNameIndex($i));
    $prefixo = '';
    if (!in_array('ARQUIVOS.json', $nomes, true)) {
        $c = array_values(array_filter($nomes, fn($x) => (bool)preg_match('#^[^/]+/ARQUIVOS\.json$#', $x)));
        if (count($c) !== 1) throw new RuntimeException('Este zip não é um pacote de atualização (falta o ARQUIVOS.json). Use o zip gerado pelo empacotar.php, não o "Download ZIP" do GitHub.');
        $prefixo = dirname($c[0]) . '/';
    }
    upd_pasta($dest);
    $total = 0;
    foreach ($nomes as $i => $nome) {
        if (str_ends_with($nome, '/')) continue;
        if ($prefixo !== '' && !str_starts_with($nome, $prefixo)) throw new RuntimeException('O pacote tem arquivos fora da pasta principal.');
        $rel = substr($nome, strlen($prefixo));
        if (!upd_caminho_seguro($rel)) throw new RuntimeException("Caminho inseguro dentro do pacote: $rel");
        $st = $zip->statIndex($i);
        $total += (int)($st['size'] ?? 0);
        if ($total > MAX_DESCOMPACTADO) throw new RuntimeException('Pacote grande demais depois de descompactado.');
        if ($zip->getExternalAttributesIndex($i, $os, $attr) && $os === ZipArchive::OPSYS_UNIX && ((($attr >> 16) & 0170000) === 0120000))
            throw new RuntimeException("O pacote contém um atalho (symlink) não permitido: $rel");
        $in = $zip->getStream((string)$zip->getNameIndex($i));
        if (!$in) throw new RuntimeException("Não consegui ler $rel dentro do zip.");
        upd_pasta(dirname("$dest/$rel"));
        $out = fopen("$dest/$rel", 'wb');
        stream_copy_to_stream($in, $out, 50 * 1024 * 1024);
        fclose($out); fclose($in);
    }
    $zip->close();
}
/** @return array{versao:string,arquivos:array<string,string>,remover:string[]} */
function upd_manifesto(string $dir): array {
    $txt = @file_get_contents("$dir/ARQUIVOS.json");
    $m = is_string($txt) ? json_decode($txt, true) : null;
    if (!is_array($m) || !isset($m['versao'], $m['arquivos']) || !is_array($m['arquivos']) || !$m['arquivos']) throw new RuntimeException('ARQUIVOS.json inválido.');
    if (!preg_match('/^\d+\.\d+\.\d+$/', (string)$m['versao'])) throw new RuntimeException('Versão inválida no pacote.');
    foreach ($m['arquivos'] as $rel => $h) {
        $rel = (string)$rel;
        if (!upd_caminho_seguro($rel)) throw new RuntimeException("Caminho inseguro na lista do pacote: $rel");
        if (upd_protegido($rel)) throw new RuntimeException("O pacote tenta alterar um arquivo protegido ($rel). Atualização recusada.");
        if (!is_string($h) || !preg_match('/^[a-f0-9]{64}$/', $h)) throw new RuntimeException("Hash inválido para $rel.");
    }
    if (!isset($m['arquivos']['VERSION'])) throw new RuntimeException('O pacote não traz o arquivo VERSION.');
    $rem = [];
    foreach (($m['remover'] ?? []) as $r) if (is_string($r) && upd_caminho_seguro($r) && !upd_protegido($r)) $rem[] = $r;
    return ['versao' => (string)$m['versao'], 'arquivos' => $m['arquivos'], 'remover' => $rem];
}
/** @return array{assinado:bool,msg:string} lança exceção se a assinatura for exigida e falhar */
function upd_assinatura(string $dir): array {
    $chave = is_file(RAIZ . '/includes/chave_publica.txt') ? trim((string)file_get_contents(RAIZ . '/includes/chave_publica.txt')) : '';
    if ($chave === '') return ['assinado' => false, 'msg' => 'Este sistema não exige assinatura (sem chave pública instalada).'];
    if (!function_exists('sodium_crypto_sign_verify_detached')) throw new RuntimeException('A assinatura é exigida, mas a extensão sodium do PHP não está ativada (php.ini: extension=sodium).');
    $sig = is_file("$dir/ARQUIVOS.sig") ? base64_decode(trim((string)file_get_contents("$dir/ARQUIVOS.sig")), true) : false;
    $pk = base64_decode($chave, true);
    if ($sig === false || $pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES)
        throw new RuntimeException('O pacote não tem uma assinatura válida. Atualização recusada.');
    if (!sodium_crypto_sign_verify_detached($sig, (string)file_get_contents("$dir/ARQUIVOS.json"), $pk))
        throw new RuntimeException('A assinatura do pacote NÃO confere. Atualização recusada.');
    return ['assinado' => true, 'msg' => 'Assinatura do pacote conferida.'];
}
function upd_conferir_arquivos(string $dir, array $m): void {
    foreach ($m['arquivos'] as $rel => $h) {
        $p = "$dir/$rel";
        if (!is_file($p)) throw new RuntimeException("Falta no pacote: $rel");
        if (!hash_equals((string)$h, hash_file('sha256', $p))) throw new RuntimeException("Arquivo corrompido ou alterado no pacote: $rel");
    }
}
/** @return string[] erros de sintaxe */
function upd_sintaxe(string $dir, array $m): array {
    $erros = [];
    foreach (array_keys($m['arquivos']) as $rel) {
        if (!str_ends_with((string)$rel, '.php')) continue;
        try { token_get_all((string)file_get_contents("$dir/$rel"), TOKEN_PARSE); }
        catch (ParseError $e) { $erros[] = "$rel (linha " . $e->getLine() . '): ' . $e->getMessage(); }
    }
    return $erros;
}
/** Aplica os arquivos. @return string[] arquivos que mudaram */
function upd_aplicar_arquivos(string $dir, array $m): array {
    $mudou = [];
    $ordem = array_keys($m['arquivos']);
    usort($ordem, fn($a, $b) => (($a === 'atualizar.php') <=> ($b === 'atualizar.php')) ?: strcmp((string)$a, (string)$b));   // o próprio atualizador vai por último
    foreach ($ordem as $rel) {
        $dest = RAIZ . '/' . $rel;
        if (is_file($dest) && hash_equals((string)$m['arquivos'][$rel], hash_file('sha256', $dest))) continue;
        upd_copiar_atomico("$dir/$rel", $dest);
        $mudou[] = (string)$rel;
    }
    foreach (['ARQUIVOS.json', 'ARQUIVOS.sig'] as $meta) if (is_file("$dir/$meta")) upd_copiar_atomico("$dir/$meta", RAIZ . '/' . $meta);
    return $mudou;
}
/** Volta os arquivos do zip de backup e remove o que a versão nova tinha criado. */
function upd_restaurar(string $zipBackup, array $listaAtual): int {
    $zip = new ZipArchive();
    if ($zip->open($zipBackup) !== true) throw new RuntimeException('Não consegui abrir o backup dos arquivos.');
    $nomes = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $rel = str_replace('\\', '/', (string)$zip->getNameIndex($i));
        if (str_ends_with($rel, '/')) continue;
        if (!upd_caminho_seguro($rel) || upd_protegido($rel)) continue;
        $tmp = RAIZ . '/' . $rel . '.restaurando';
        upd_pasta(dirname($tmp));
        $in = $zip->getStream((string)$zip->getNameIndex($i));
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($out); fclose($in);
        if (!@rename($tmp, RAIZ . '/' . $rel)) { @unlink($tmp); throw new RuntimeException("Não consegui restaurar $rel."); }
        $nomes[$rel] = true;
    }
    $zip->close();
    foreach ($listaAtual as $rel) {
        if (!isset($nomes[$rel]) && upd_caminho_seguro($rel) && !upd_protegido($rel) && is_file(RAIZ . '/' . $rel)) @unlink(RAIZ . '/' . $rel);
    }
    if (function_exists('opcache_reset')) @opcache_reset();
    return count($nomes);
}

/**
 * Instala um pacote (.zip). $opt: 'dump' (callable(string $arq)), 'migrar' (callable():array), 'forcar' (bool: permite mesma versão/anterior).
 * @param array<int,array{0:string,1:string}> $L relatório (tipo ok|aviso|erro, mensagem)
 */
function upd_instalar(string $zipPath, array &$L, array $opt = []): bool {
    $ts = date('Ymd-His');
    $base = upd_pasta_backups();
    $stage = "$base/novo-$ts";
    $atual = upd_versao();
    $backupZip = null; $restaurarLista = [];
    try {
        $livre = @disk_free_space(RAIZ);
        if ($livre !== false && $livre < 150 * 1024 * 1024) throw new RuntimeException('Pouco espaço em disco (menos de 150 MB livres).');
        upd_extrair($zipPath, $stage);
        $L[] = ['ok', 'Pacote aberto e descompactado com segurança.'];
        $m = upd_manifesto($stage);
        if (trim((string)file_get_contents("$stage/VERSION")) !== $m['versao']) throw new RuntimeException('O arquivo VERSION não confere com a versão do pacote.');
        $nova = $m['versao'];
        if (version_compare($nova, $atual, '<=') && empty($opt['forcar'])) {
            throw new RuntimeException(version_compare($nova, $atual, '=') ? "O sistema já está na versão $atual." : "O pacote (v$nova) é mais antigo que a versão instalada (v$atual).");
        }
        $ass = upd_assinatura($stage);
        $L[] = [$ass['assinado'] ? 'ok' : 'aviso', $ass['msg']];
        upd_conferir_arquivos($stage, $m);
        $L[] = ['ok', count($m['arquivos']) . ' arquivos conferidos (integridade SHA-256).'];
        if (function_exists('token_get_all')) {
            $se = upd_sintaxe($stage, $m);
            if ($se) throw new RuntimeException('Erro de sintaxe no pacote, nada foi alterado: ' . implode(' | ', $se));
            $L[] = ['ok', 'Sintaxe de todos os arquivos PHP conferida.'];
        } else $L[] = ['aviso', 'Extensão tokenizer desativada: a conferência de sintaxe foi pulada.'];

        // --- backups (se falhar, para aqui sem mexer em nada) ---
        if (!empty($opt['dump'])) {
            $sql = "$base/banco-v$atual-$ts.sql";
            ($opt['dump'])($sql);
            if (!is_file($sql) || filesize($sql) < 50) throw new RuntimeException('O backup do banco saiu vazio. Atualização cancelada.');
            $L[] = ['ok', 'Backup do banco salvo (' . basename($sql) . ').'];
        } else $L[] = ['aviso', 'Sem conexão com o banco: backup do banco não foi feito.'];
        $backupZip = "$base/arquivos-v$atual-$ts.zip";
        $qtd = upd_zip_arquivos($backupZip);
        $L[] = ['ok', "Backup dos arquivos salvo ($qtd arquivos, " . upd_tamanho((int)filesize($backupZip)) . ').'];

        // --- aplicar ---
        @ignore_user_abort(true);
        $antigoMan = is_file(RAIZ . '/ARQUIVOS.json') ? (json_decode((string)file_get_contents(RAIZ . '/ARQUIVOS.json'), true)['arquivos'] ?? []) : [];
        $restaurarLista = array_merge(array_keys($m['arquivos']), ['ARQUIVOS.json', 'ARQUIVOS.sig']);
        $mudou = upd_aplicar_arquivos($stage, $m);
        $L[] = ['ok', count($mudou) . ' arquivo(s) atualizado(s).'];
        $apagados = 0;
        $obsoletos = array_unique(array_merge(array_diff(array_map('strval', array_keys((array)$antigoMan)), array_map('strval', array_keys($m['arquivos']))), $m['remover']));
        foreach ($obsoletos as $rel) {
            if (upd_caminho_seguro($rel) && !upd_protegido($rel) && is_file(RAIZ . '/' . $rel)) { @unlink(RAIZ . '/' . $rel); $apagados++; }
        }
        if ($apagados) $L[] = ['ok', "$apagados arquivo(s) obsoleto(s) removido(s)."];
        if (function_exists('opcache_invalidate')) foreach ($mudou as $rel) if (str_ends_with($rel, '.php')) @opcache_invalidate(RAIZ . '/' . $rel, true);

        // --- banco ---
        if (!empty($opt['migrar'])) {
            $rel = ($opt['migrar'])();
            $L[] = ['ok', $rel ? 'Banco atualizado: ' . implode('; ', $rel) . '.' : 'Banco conferido: nada a alterar.'];
        }
        $L[] = ['ok', "Pronto! Sistema atualizado: v$atual → v$nova."];
        upd_podar($base);
        return true;
    } catch (Throwable $x) {
        $L[] = ['erro', $x->getMessage()];
        if ($backupZip !== null && is_file($backupZip) && $restaurarLista) {
            try { $n = upd_restaurar($backupZip, $restaurarLista); $L[] = ['aviso', "Os arquivos foram devolvidos para a versão anterior ($n arquivos). O sistema continua na v$atual."]; }
            catch (Throwable $y) { $L[] = ['erro', 'Também falhou ao voltar os arquivos: ' . $y->getMessage() . ' — o backup está em backups/atualizacao/.']; }
        } else $L[] = ['aviso', 'Nada foi alterado no sistema.'];
        return false;
    } finally {
        upd_apagar_pasta($stage);
    }
}

if (defined('ATUALIZAR_TESTE')) return;

/* ============================== página ============================== */
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
ini_set('session.use_strict_mode', '1');
session_start();
if (empty($_SESSION['user']) || time() - ($_SESSION['t'] ?? 0) > 7200) { header('Location: login.php'); exit; }
$_SESSION['t'] = time();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
date_default_timezone_set('America/Fortaleza');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$pdo = null; $erroBanco = null;
try {
    $cfg = require RAIZ . '/config.php';
    $pdo = new PDO("mysql:host={$cfg['host']};dbname={$cfg['db']};charset=utf8mb4", $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $x) { $erroBanco = $x->getMessage(); }

function upd_cfg_get(?PDO $pdo, string $k): ?string {
    if (!$pdo) return null;
    try { $s = $pdo->prepare('SELECT valor FROM configuracoes WHERE chave = ?'); $s->execute([$k]); $v = $s->fetchColumn(); return $v === false ? null : (string)$v; }
    catch (Throwable) { return null; }
}
function upd_cfg_set(PDO $pdo, string $k, string $v): void {
    $pdo->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute([$k, $v]);
}
$repo = upd_cfg_get($pdo, 'update_repo') ?: REPO_PADRAO;

function upd_opcoes(?PDO $pdo): array {
    $o = [];
    if ($pdo) {
        $o['dump'] = fn(string $arq) => upd_dump($pdo, $arq);
        if (is_file(RAIZ . '/includes/migracoes.php')) {
            $o['migrar'] = function () use ($pdo): array { require_once RAIZ . '/includes/migracoes.php'; return rodar_migracoes($pdo); };
        }
    }
    return $o;
}
function upd_terminar(string $titulo, bool $ok, array $linhas): void {
    $_SESSION['upd_log'] = ['titulo' => $titulo, 'ok' => $ok, 'linhas' => $linhas];
    header('Location: atualizar.php'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) { http_response_code(419); exit('Sessão expirada. Volte, recarregue a página e tente de novo.'); }
    $acao = (string)($_POST['acao'] ?? '');
    @set_time_limit(300);

    if ($acao === 'repo') {
        $novo = trim((string)($_POST['repo'] ?? ''));
        $novo = preg_replace('#^https?://github\.com/#i', '', $novo);
        $novo = preg_replace('#(\.git)?/?$#', '', (string)$novo);
        if (!$pdo) upd_terminar('Repositório', false, [['erro', 'Sem conexão com o banco, não dá para salvar.']]);
        if (!upd_repo_valido($novo)) upd_terminar('Repositório', false, [['erro', 'Use o formato usuario/repositorio (ex.: joabsm/suportecpd).']]);
        upd_cfg_set($pdo, 'update_repo', $novo);
        unset($_SESSION['upd_release']);
        upd_terminar('Repositório', true, [['ok', "Repositório salvo: $novo"]]);
    }
    if ($acao === 'verificar') {
        $_SESSION['upd_release'] = upd_ultima_release($repo) + ['checado_em' => time()];
        header('Location: atualizar.php'); exit;
    }
    if ($acao === 'aplicar_online') {
        $L = [];
        $rel = upd_ultima_release($repo);                                   // sempre consulta de novo: nunca confia no que veio do navegador
        if (!$rel['ok']) upd_terminar('Atualização', false, [['erro', $rel['erro']]]);
        if (version_compare($rel['versao'], upd_versao(), '<=')) upd_terminar('Atualização', true, [['ok', 'O sistema já está na versão mais recente (v' . upd_versao() . ').']]);
        try {
            $arq = upd_pasta_backups() . '/download-' . date('Ymd-His') . '.zip';
            $d = upd_http($rel['url'], '*/*', $arq);
            if (!$d['ok'] || $d['http'] !== 200 || !is_file($arq) || filesize($arq) < 100) { @unlink($arq); throw new RuntimeException('Falha ao baixar o pacote: ' . ($d['erro'] ?? 'HTTP ' . $d['http'])); }
            $L[] = ['ok', 'Pacote v' . $rel['versao'] . ' baixado (' . upd_tamanho((int)filesize($arq)) . ').'];
            $ok = upd_instalar($arq, $L, upd_opcoes($pdo));
            @unlink($arq);
        } catch (Throwable $x) { $L[] = ['erro', $x->getMessage()]; $ok = false; }
        unset($_SESSION['upd_release']);
        upd_terminar('Atualização para v' . $rel['versao'], $ok, $L);
    }
    if ($acao === 'aplicar_upload') {
        $f = $_FILES['pacote'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) upd_terminar('Envio manual', false, [['erro', 'Não recebi o arquivo (limite de upload do PHP? upload_max_filesize no php.ini).']]);
        if (strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'zip') upd_terminar('Envio manual', false, [['erro', 'Envie um arquivo .zip.']]);
        $L = [];
        try {
            $arq = upd_pasta_backups() . '/upload-' . date('Ymd-His') . '.zip';
            if (!move_uploaded_file($f['tmp_name'], $arq)) throw new RuntimeException('Não consegui guardar o arquivo enviado.');
            $ok = upd_instalar($arq, $L, upd_opcoes($pdo) + ['forcar' => !empty($_POST['forcar'])]);
            @unlink($arq);
        } catch (Throwable $x) { $L[] = ['erro', $x->getMessage()]; $ok = false; }
        upd_terminar('Envio manual do pacote', $ok, $L);
    }
    if ($acao === 'voltar') {
        $nome = basename((string)($_POST['arquivo'] ?? ''));
        $arq = RAIZ . '/backups/atualizacao/' . $nome;
        if (!preg_match('/^arquivos-v\d+\.\d+\.\d+-\d{8}-\d{6}\.zip$/', $nome) || !is_file($arq)) upd_terminar('Voltar versão', false, [['erro', 'Backup não encontrado.']]);
        try {
            $atualLista = is_file(RAIZ . '/ARQUIVOS.json') ? array_keys((array)(json_decode((string)file_get_contents(RAIZ . '/ARQUIVOS.json'), true)['arquivos'] ?? [])) : [];
            $n = upd_restaurar($arq, array_map('strval', $atualLista));
            upd_terminar('Voltar versão', true, [['ok', "Arquivos restaurados ($n). O sistema agora está na v" . upd_versao() . '.'], ['aviso', 'O banco de dados não foi alterado (seus dados novos continuam).']]);
        } catch (Throwable $x) { upd_terminar('Voltar versão', false, [['erro', $x->getMessage()]]); }
    }
    if ($acao === 'baixar_sql') {
        $nome = basename((string)($_POST['arquivo'] ?? ''));
        $arq = RAIZ . '/backups/atualizacao/' . $nome;
        if (!preg_match('/^banco-v\d+\.\d+\.\d+-\d{8}-\d{6}\.sql$/', $nome) || !is_file($arq)) { http_response_code(404); exit('Arquivo não encontrado.'); }
        header('Content-Type: application/sql'); header('Content-Disposition: attachment; filename="' . $nome . '"'); header('Content-Length: ' . filesize($arq));
        readfile($arq); exit;
    }
    header('Location: atualizar.php'); exit;
}

/* ---- dados da tela ---- */
$versao = upd_versao();
$log = $_SESSION['upd_log'] ?? null; unset($_SESSION['upd_log']);
$rel = $_SESSION['upd_release'] ?? null;
$chave = is_file(RAIZ . '/includes/chave_publica.txt') && trim((string)file_get_contents(RAIZ . '/includes/chave_publica.txt')) !== '';
$req = [
    ['Extensão zip', class_exists('ZipArchive'), 'php.ini: extension=zip'],
    ['Extensão cURL (falar com o GitHub)', function_exists('curl_init'), 'php.ini: extension=curl'],
    ['Conferência de sintaxe (tokenizer)', function_exists('token_get_all'), 'php.ini: extension=tokenizer'],
    ['Banco de dados conectado', $pdo !== null, $erroBanco ?? ''],
    ['Pasta do sistema com permissão de escrita', is_writable(RAIZ) && is_writable(RAIZ . '/includes'), 'dê permissão de escrita à pasta do sistema'],
    ['Repositório configurado', upd_repo_valido($repo), 'informe o repositório abaixo'],
];
if ($chave) $req[] = ['Verificação de assinatura (sodium)', function_exists('sodium_crypto_sign_verify_detached'), 'php.ini: extension=sodium'];
$backups = [];
foreach (glob(RAIZ . '/backups/atualizacao/arquivos-v*.zip') ?: [] as $f) if (preg_match('/arquivos-v([\d.]+)-(\d{8})-(\d{6})\.zip$/', $f, $mm)) $backups[] = ['nome' => basename($f), 'versao' => $mm[1], 'data' => DateTime::createFromFormat('Ymd-His', $mm[2] . '-' . $mm[3]), 'tam' => filesize($f)];
usort($backups, fn($a, $b) => strcmp($b['nome'], $a['nome']));
$sqls = [];
foreach (glob(RAIZ . '/backups/atualizacao/banco-v*.sql') ?: [] as $f) if (preg_match('/banco-v([\d.]+)-(\d{8})-(\d{6})\.sql$/', $f, $mm)) $sqls[] = ['nome' => basename($f), 'versao' => $mm[1], 'data' => DateTime::createFromFormat('Ymd-His', $mm[2] . '-' . $mm[3]), 'tam' => filesize($f)];
usort($sqls, fn($a, $b) => strcmp($b['nome'], $a['nome']));
$csrf = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#fff8f3">
<link rel="icon" type="image/png" sizes="32x32" href="icons/favicon-32.png">
<title>Atualizações · Rainha dos Personalizados</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:opsz,wght@6..12,400;6..12,600;6..12,700;6..12,800&family=Nunito:wght@700;800;900&display=swap" rel="stylesheet">
<style>
:root{--bg:#fff8f3;--pri:#c2336a;--ink:#3d3340;--mut:#7a6d78;--marinho:#1d2b4f}
h1,h2,h3{font-family:'Nunito',sans-serif;color:var(--marinho);font-weight:900}
body{background:var(--bg);color:var(--ink);font-family:'Nunito Sans',system-ui,sans-serif;padding-bottom:env(safe-area-inset-bottom)}
.wrap{max-width:860px;margin:0 auto;padding:16px}
.cardx{background:#fff;border:1px solid #f7e8de;border-radius:18px;padding:20px;margin-bottom:16px;box-shadow:0 4px 18px rgba(120,50,80,.09)}
.cardx h2{font-size:1.1rem;font-weight:900;margin:0 0 4px}
.btn-primary{--bs-btn-bg:var(--pri);--bs-btn-border-color:var(--pri);--bs-btn-hover-bg:#a52658;--bs-btn-hover-border-color:#a52658;--bs-btn-active-bg:#a52658;min-height:44px;border-radius:10px;font-weight:800;box-shadow:0 4px 14px rgba(194,51,106,.28)}
.btn{border-radius:10px;font-weight:800}.form-control{border:1.5px solid #f0ddd3;border-radius:12px}
.btn-outline-secondary,.btn-outline-danger{min-height:44px}
.form-control{min-height:44px}
.ver{font-size:1.6rem;font-weight:700;color:var(--pri)}
.muted{color:var(--mut)}
.log li{margin:.25rem 0;list-style:none}
.log{padding-left:0;margin:0}
.t-ok{color:#1f7a4d}.t-aviso{color:#8a6508}.t-erro{color:#b42318;font-weight:700}
.notas{white-space:pre-wrap;background:#fff7f9;border-radius:10px;padding:10px 12px;font-size:.92rem}
.req li{list-style:none;margin:.2rem 0}
@media(max-width:575px){.wrap{padding:12px}.ver{font-size:1.4rem}}
.cfg-abas{display:flex;gap:8px;overflow-x:auto;margin:0 0 16px;padding-bottom:4px;scrollbar-width:thin}
.cfg-abas a{flex:none;display:flex;align-items:center;gap:6px;min-height:44px;padding:8px 14px;border:1.5px solid #e8b7cb;border-radius:99px;background:#fff;color:var(--pri);font-weight:800;font-size:.9rem;text-decoration:none}
.cfg-abas a.on{background:var(--pri);border-color:var(--pri);color:#fff}
/* Área de envio de arquivo: borda tracejada, clique ou arraste */
.up-zona{position:relative;border:2px dashed #9aa3b5;border-radius:14px;background:#f8f9fb;padding:18px 14px;text-align:center;transition:background .15s,border-color .15s;min-height:104px;display:flex;flex-direction:column;justify-content:center}
.up-zona>input[type=file]{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer;z-index:1;font-size:0}
.up-zona:hover,.up-zona.over{background:#fdf0f4;border-color:var(--pri,#c2185b)}
.up-zona:focus-within{outline:3px solid rgba(194,24,91,.35);outline-offset:2px;border-color:var(--pri,#c2185b)}
.up-corpo{display:flex;flex-direction:column;align-items:center;gap:2px;pointer-events:none}
.up-ico{font-size:1.5rem;color:var(--pri,#c2185b);line-height:1;margin-bottom:4px}
.up-tit{font-weight:800;color:#1f2a44;font-size:.95rem}
.up-dica{font-size:.8rem;color:#6b7280}
.up-zona.tem{border-style:solid;border-color:#d9c3cc;background:#fff}
.up-lista{display:flex;flex-direction:column;gap:6px;margin-top:10px;text-align:left;position:relative;z-index:0}
.up-item{display:flex;align-items:center;gap:8px;font-size:.82rem;font-weight:600;color:#1f2a44;min-width:0}
.up-item img{width:38px;height:38px;border-radius:8px;object-fit:cover;flex:0 0 38px;border:1px solid #eee}
.up-item i{font-size:1.2rem;color:var(--pri,#c2185b)}
.up-item span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
</style>
</head>
<body>
<div class="wrap">
  <div class="d-flex align-items-center gap-2 mb-3">
    <a href="index.php" class="btn btn-outline-secondary" aria-label="Voltar ao sistema"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>
    <h1 class="fs-4 fw-bold m-0">Configurações</h1>
  </div>
  <nav class="cfg-abas" aria-label="Seções de Configurações">
    <?php foreach (['configuracoes' => ['sliders', 'Geral'], 'mensagens' => ['chat-dots', 'Mensagens'], 'backup' => ['cloud-arrow-down', 'Backup'], 'atualizar' => ['arrow-repeat', 'Atualizações'], 'conta' => ['person-gear', 'Minha conta']] as $f => [$ico, $txt]): ?>
      <a href="<?= $f ?>.php"<?= $f === 'atualizar' ? ' class="on" aria-current="page"' : '' ?>><i class="bi bi-<?= $ico ?>" aria-hidden="true"></i><span><?= $txt ?></span></a>
    <?php endforeach; ?>
  </nav>
  <h2 class="fs-4 fw-bold mb-3" style="font-size:1.4rem">Atualizações do sistema</h2>

<?php if ($log): ?>
  <div class="cardx" style="border-color:<?= $log['ok'] ? '#b7e1c8' : '#f3b5ae' ?>" role="status">
    <h2><i class="bi bi-<?= $log['ok'] ? 'check-circle-fill t-ok' : 'x-octagon-fill t-erro' ?>" aria-hidden="true"></i> <?= h($log['titulo']) ?>: <?= $log['ok'] ? 'concluído' : 'não foi concluído' ?></h2>
    <ul class="log mt-2">
    <?php foreach ($log['linhas'] as [$tp, $msg]): ?>
      <li class="t-<?= h($tp) ?>"><?= $tp === 'ok' ? '✔' : ($tp === 'aviso' ? '⚠' : '✖') ?> <?= h($msg) ?></li>
    <?php endforeach; ?>
    </ul>
    <?php if ($log['ok']): ?><a href="index.php" class="btn btn-primary mt-3">Abrir o sistema</a><?php endif; ?>
  </div>
<?php endif; ?>

  <div class="cardx">
    <div class="muted small">Versão instalada</div>
    <div class="ver">v<?= h($versao) ?></div>
  </div>

  <div class="cardx">
    <h2><i class="bi bi-cloud-arrow-down" aria-hidden="true"></i> Buscar atualização</h2>
    <p class="muted small mb-3">Consulta a última versão publicada no GitHub. Antes de aplicar, o sistema faz backup do banco e dos arquivos.</p>
    <form method="post" data-espera="Consultando o GitHub…"><?= $csrf ?><input type="hidden" name="acao" value="verificar">
      <div class="d-grid d-sm-flex"><button class="btn btn-primary"><i class="bi bi-search" aria-hidden="true"></i> Verificar atualização</button></div>
    </form>
<?php if ($rel): ?>
    <hr>
    <?php if (!$rel['ok']): ?>
      <div class="t-erro">✖ <?= h($rel['erro']) ?></div>
    <?php elseif (version_compare($rel['versao'], $versao, '>')): ?>
      <div class="fw-bold mb-1"><i class="bi bi-stars" aria-hidden="true"></i> Nova versão disponível: v<?= h($rel['versao']) ?></div>
      <div class="muted small mb-2">Publicada em <?= $rel['data'] ? h(date('d/m/Y', strtotime($rel['data']))) : '—' ?> · <?= $rel['tamanho'] ? h(upd_tamanho($rel['tamanho'])) : '' ?></div>
      <?php if ($rel['notas'] !== ''): ?><div class="notas mb-3"><?= h($rel['notas']) ?></div><?php endif; ?>
      <form method="post" data-espera="Atualizando… não feche esta página." data-confirma="Atualizar para a v<?= h($rel['versao']) ?> agora?"><?= $csrf ?><input type="hidden" name="acao" value="aplicar_online">
        <div class="d-grid d-sm-flex"><button class="btn btn-primary"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Atualizar para v<?= h($rel['versao']) ?></button></div>
      </form>
    <?php else: ?>
      <div class="t-ok">✔ Você já está na versão mais recente (v<?= h($versao) ?>).</div>
    <?php endif; ?>
    <div class="muted small mt-2">Verificado às <?= h(date('H:i', (int)$rel['checado_em'])) ?>.</div>
<?php endif; ?>
  </div>

  <div class="cardx">
    <h2><i class="bi bi-github" aria-hidden="true"></i> Repositório no GitHub</h2>
    <form method="post" class="mt-2"><?= $csrf ?><input type="hidden" name="acao" value="repo">
      <label for="repo" class="form-label small muted">usuario/repositorio</label>
      <div class="d-grid d-sm-flex gap-2">
        <input id="repo" name="repo" class="form-control" value="<?= h(upd_repo_valido($repo) ? $repo : '') ?>" placeholder="ex.: joabsm/suportecpd" autocomplete="off" spellcheck="false">
        <button class="btn btn-outline-secondary">Salvar</button>
      </div>
    </form>
  </div>

  <div class="cardx">
    <h2><i class="bi bi-file-earmark-zip" aria-hidden="true"></i> Enviar pacote manualmente</h2>
    <p class="muted small mb-3">Use se o computador estiver sem internet: envie o arquivo <b>rainha-vX.Y.Z.zip</b> que você recebeu. Passa pelas mesmas conferências e backups.</p>
    <form method="post" enctype="multipart/form-data" data-espera="Atualizando… não feche esta página." data-confirma="Aplicar este pacote agora?"><?= $csrf ?><input type="hidden" name="acao" value="aplicar_upload">
      <div class="mb-2"><input type="file" name="pacote" accept=".zip" class="form-control" required aria-label="Pacote da atualização (.zip)" data-zona-titulo="Arraste o pacote rainha-vX.Y.Z.zip aqui"></div>
      <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="forcar" value="1" id="forcar"><label class="form-check-label small" for="forcar">Permitir reinstalar a mesma versão ou uma mais antiga</label></div>
      <div class="d-grid d-sm-flex"><button class="btn btn-outline-secondary"><i class="bi bi-upload" aria-hidden="true"></i> Enviar e atualizar</button></div>
    </form>
  </div>

  <div class="cardx">
    <h2><i class="bi bi-clock-history" aria-hidden="true"></i> Voltar para uma versão anterior</h2>
    <p class="muted small">Guardamos os 5 últimos backups feitos antes de cada atualização. Voltar restaura os <b>arquivos</b>; seus dados (clientes, pedidos…) continuam como estão.</p>
<?php if (!$backups): ?>
    <div class="muted small">Ainda não há backups de atualização.</div>
<?php else: foreach ($backups as $b): ?>
    <form method="post" class="d-flex flex-wrap align-items-center gap-2 py-2 border-top" data-confirma="Voltar os arquivos para a v<?= h($b['versao']) ?>?"><?= $csrf ?><input type="hidden" name="acao" value="voltar"><input type="hidden" name="arquivo" value="<?= h($b['nome']) ?>">
      <div class="flex-grow-1"><b>v<?= h($b['versao']) ?></b> <span class="muted small">· <?= $b['data'] ? h($b['data']->format('d/m/Y H:i')) : '' ?> · <?= h(upd_tamanho((int)$b['tam'])) ?></span></div>
      <button class="btn btn-outline-danger btn-sm"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Voltar para esta</button>
    </form>
<?php endforeach; endif; ?>
<?php if ($sqls): ?>
    <details class="mt-3"><summary class="small fw-bold">Backups do banco (.sql)</summary>
      <p class="muted small mt-2 mb-1">Para restaurar o banco, importe o arquivo no phpMyAdmin (aba Importar).</p>
      <?php foreach ($sqls as $b): ?>
      <form method="post" class="d-flex flex-wrap align-items-center gap-2 py-1"><?= $csrf ?><input type="hidden" name="acao" value="baixar_sql"><input type="hidden" name="arquivo" value="<?= h($b['nome']) ?>">
        <div class="flex-grow-1 small">v<?= h($b['versao']) ?> · <?= $b['data'] ? h($b['data']->format('d/m/Y H:i')) : '' ?> · <?= h(upd_tamanho((int)$b['tam'])) ?></div>
        <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-download" aria-hidden="true"></i> Baixar</button>
      </form>
      <?php endforeach; ?>
    </details>
<?php endif; ?>
  </div>

  <div class="cardx">
    <h2><i class="bi bi-ui-checks" aria-hidden="true"></i> Requisitos deste computador</h2>
    <ul class="req mt-2 mb-0 ps-0">
    <?php foreach ($req as [$nome, $okr, $dica]): ?>
      <li class="<?= $okr ? 't-ok' : 't-erro' ?>"><?= $okr ? '✔' : '✖' ?> <?= h($nome) ?><?= !$okr && $dica ? ' <span class="muted small fw-normal">— ' . h($dica) . '</span>' : '' ?></li>
    <?php endforeach; ?>
      <li class="<?= $chave ? 't-ok' : 't-aviso' ?>"><?= $chave ? '✔ Pacotes precisam estar assinados por você' : '⚠ Assinatura de pacotes desligada (sem chave pública instalada)' ?></li>
    </ul>
  </div>
</div>
<script>
document.querySelectorAll('form[data-espera],form[data-confirma]').forEach(function (f) {
  f.addEventListener('submit', function (ev) {
    var c = f.getAttribute('data-confirma');
    if (c && !window.confirm(c)) { ev.preventDefault(); return; }
    var msg = f.getAttribute('data-espera');
    var b = f.querySelector('button');
    if (msg && b) { setTimeout(function () { b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ' + msg; }, 0); }
  });
});
</script>
<script src="assets/zona.js?v=<?= h((string)@file_get_contents(__DIR__ . '/VERSION')) ?>"></script>
</body>
</html>
