<?php
// Backup e restauração do sistema da Rainha.
//  - Só os dados: arquivo .sql (estrutura + dados), gerado sem depender do mysqldump.
//  - Completo: .zip com banco.sql + as fotos e artes (pasta uploads), em partes que cabem no limite de envio da hospedagem.
//  - Restaurar: aceita o .sql ou as partes .zip. Antes de trocar os dados, salva uma cópia de segurança no servidor.
require_once __DIR__ . '/arte.php';

const BKP_DIR = __DIR__ . '/../backups';
const BKP_CABECALHO = '-- Backup Rainha dos Personalizados';
const BKP_IMG = '/^[a-f0-9]{32}\.(jpg|png|webp)$/';
const BKP_IMG_MAX = 25 * 1024 * 1024;   // maior foto aceita na restauração

function bkp_pasta(): string {
    if (!is_dir(BKP_DIR)) mkdir(BKP_DIR, 0750, true);
    if (!is_file(BKP_DIR . '/.htaccess')) @file_put_contents(BKP_DIR . '/.htaccess', "Require all denied\n");
    return BKP_DIR;
}
function bkp_versao(): string { return is_file(__DIR__ . '/../VERSION') ? trim((string)file_get_contents(__DIR__ . '/../VERSION')) : ''; }
function bkp_tamanho(int $b): string { return $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : max(1, (int)round($b / 1024)) . ' KB'; }
/** Limite de envio deste servidor em bytes (o menor entre upload_max_filesize e post_max_size). */
function bkp_limite_envio(): int {
    $b = function (string $v): int { $v = trim($v); $n = (float)$v; $u = strtolower(substr($v, -1)); return (int)($u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n))); };
    $a = $b((string)ini_get('upload_max_filesize')); $p = $b((string)ini_get('post_max_size'));
    return min($a > 0 ? $a : PHP_INT_MAX, $p > 0 ? $p : PHP_INT_MAX);
}

// Gera um arquivo .sql completo (estrutura + dados), sem depender do mysqldump
function gerar_dump(PDO $pdo, $saida = null): string {
    $buf = '';
    $w = function (string $s) use (&$buf, $saida) { if ($saida) fwrite($saida, $s); else $buf .= $s; };
    $w(BKP_CABECALHO . ' · ' . date('Y-m-d H:i:s') . ' · versão ' . bkp_versao() . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if ($t === 'login_falhas') continue;
        $w("DROP TABLE IF EXISTS `$t`;\n" . $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1] . ";\n\n");
        foreach ($pdo->query("SELECT * FROM `$t`", PDO::FETCH_NUM) as $r)
            $w("INSERT INTO `$t` VALUES (" . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r)) . ");\n");
        $w("\n");
    }
    $w("SET FOREIGN_KEY_CHECKS=1;\n");
    return $buf;
}
// Salva em backups/ e mantém só os 14 mais recentes
function salvar_backup(PDO $pdo, string $sufixo = ''): string {
    $dir = bkp_pasta();
    $arq = $dir . '/rainha-backup-' . date('Ymd-His') . ($sufixo !== '' ? '-' . $sufixo : '') . '.sql';
    $f = fopen($arq, 'wb');
    if (!$f) throw new RuntimeException('Sem permissão para gravar na pasta backups.');
    try { gerar_dump($pdo, $f); } finally { fclose($f); }
    $todos = glob($dir . '/rainha-backup-*.sql');
    sort($todos);
    foreach (array_slice($todos, 0, max(0, count($todos) - 14)) as $velho) @unlink($velho);
    return basename($arq);
}

/** Fotos e artes guardadas (só os originais; as miniaturas são refeitas sozinhas). [nome => bytes] */
function bkp_imagens(): array {
    $r = [];
    foreach (glob(ARTE_DIR . '/*.{jpg,png,webp}', GLOB_BRACE) ?: [] as $f) if (preg_match(BKP_IMG, basename($f))) $r[basename($f)] = (int)filesize($f);
    ksort($r);
    return $r;
}
/**
 * Divide o backup completo em partes de até $limite bytes. A parte 1 leva os dados (banco.sql) e as primeiras fotos.
 * $limite = 0: um arquivo só. Devolve [['banco' => bool, 'fotos' => [nomes], 'bytes' => int], ...].
 */
function bkp_partes(int $limite, int $bytesSql): array {
    $partes = [['banco' => true, 'fotos' => [], 'bytes' => $bytesSql]];
    foreach (bkp_imagens() as $nome => $tam) {
        $i = count($partes) - 1;
        if ($limite > 0 && $partes[$i]['bytes'] + $tam > $limite && ($partes[$i]['fotos'] || $partes[$i]['banco'])) { $partes[] = ['banco' => false, 'fotos' => [], 'bytes' => 0]; $i++; }
        $partes[$i]['fotos'][] = $nome; $partes[$i]['bytes'] += $tam;
    }
    return $partes;
}
/** Cria o .zip de uma parte do backup completo. */
function bkp_gerar_zip(PDO $pdo, string $destino, array $parte, int $num, int $total): void {
    if (!class_exists('ZipArchive')) throw new RuntimeException('A extensão zip do PHP não está ativada (php.ini: extension=zip).');
    $z = new ZipArchive();
    if ($z->open($destino, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Não consegui criar o arquivo do backup.');
    $tmpSql = null;
    try {
        if ($parte['banco']) {
            $tmpSql = tempnam(bkp_pasta(), 'sql');
            $f = fopen($tmpSql, 'wb'); gerar_dump($pdo, $f); fclose($f);
            $z->addFile($tmpSql, 'banco.sql');
        }
        foreach ($parte['fotos'] as $n) if (preg_match(BKP_IMG, $n) && is_file(ARTE_DIR . '/' . $n)) { $z->addFile(ARTE_DIR . '/' . $n, 'uploads/' . $n); $z->setCompressionName('uploads/' . $n, ZipArchive::CM_STORE); }
        $z->addFromString('info.json', json_encode(['sistema' => 'Rainha dos Personalizados', 'versao' => bkp_versao(), 'criado' => date('c'), 'parte' => $num, 'partes' => $total, 'banco' => (bool)$parte['banco'], 'fotos' => count($parte['fotos'])], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        if (!$z->close()) throw new RuntimeException('Não consegui terminar o arquivo do backup.');
    } finally { if ($tmpSql) @unlink($tmpSql); }
}

/** Confere se o arquivo é um backup do sistema (pela primeira linha). */
function bkp_sql_valido(string $arq): bool {
    $f = @fopen($arq, 'rb'); if (!$f) return false;
    $l = (string)fgets($f, 300); fclose($f);
    return str_starts_with(ltrim($l, "\xEF\xBB\xBF"), BKP_CABECALHO);
}
/**
 * Troca todos os dados pelos do arquivo .sql do backup. Lê linha a linha (não carrega o arquivo inteiro).
 * Depois roda as atualizações do banco, para um backup de versão antiga funcionar na versão atual. Devolve o nº de comandos.
 */
function bkp_restaurar_sql(PDO $pdo, string $arq): int {
    if (!bkp_sql_valido($arq)) throw new RuntimeException('Este arquivo .sql não é um backup do sistema da Rainha.');
    @set_time_limit(600);
    $f = fopen($arq, 'rb'); $cmd = ''; $n = 0; $temMig = false;
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        while (($l = fgets($f)) !== false) {
            if ($cmd === '' && (trim($l) === '' || str_starts_with(ltrim($l), '--'))) continue;
            $cmd .= $l;
            if (str_ends_with(rtrim($l), ';')) {
                $c = trim($cmd); $cmd = '';
                if (!preg_match('/^(SET |DROP TABLE IF EXISTS `|CREATE TABLE `|INSERT INTO `)/', $c)) continue;   // só o que o próprio backup gera
                if (str_starts_with($c, 'CREATE TABLE `migracoes_aplicadas`')) $temMig = true;
                $pdo->exec($c); $n++;
            }
        }
    } finally { fclose($f); try { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (Throwable) {} }
    if ($n < 3) throw new RuntimeException('O arquivo de backup está vazio ou incompleto.');
    require_once __DIR__ . '/migracoes.php';
    // backup de versão antiga, sem o registro das atualizações: confere todas de novo (cada uma só cria o que falta)
    if (!$temMig) try { $pdo->exec('DELETE FROM migracoes_aplicadas'); } catch (Throwable) {}
    rodar_migracoes($pdo);
    return $n;
}
/**
 * Restaura uma parte .zip do backup completo: os dados (se a parte tiver banco.sql e $comDados) e as fotos e artes.
 * As fotos só são acrescentadas (nunca apaga nenhuma). Devolve ['dados' => bool, 'copiadas' => int, 'ja' => int, 'info' => array].
 */
function bkp_restaurar_zip(PDO $pdo, string $arq, bool $comDados): array {
    if (!class_exists('ZipArchive')) throw new RuntimeException('A extensão zip do PHP não está ativada (php.ini: extension=zip).');
    $z = new ZipArchive();
    if ($z->open($arq) !== true) throw new RuntimeException('Não consegui abrir o arquivo .zip (ele pode estar incompleto).');
    $r = ['dados' => false, 'copiadas' => 0, 'ja' => 0, 'info' => []];
    $tmp = null;
    try {
        $info = json_decode((string)$z->getFromName('info.json'), true);
        if (!is_array($info) || ($info['sistema'] ?? '') !== 'Rainha dos Personalizados') throw new RuntimeException('Este .zip não é um backup do sistema da Rainha.');
        $r['info'] = $info;
        for ($i = 0; $i < $z->numFiles; $i++) {   // confere tudo antes de mexer em qualquer coisa
            $st = $z->statIndex($i); $nome = (string)$st['name'];
            if ($nome === 'info.json' || $nome === 'banco.sql' || $nome === 'uploads/') continue;
            if (!preg_match('#^uploads/[a-f0-9]{32}\.(jpg|png|webp)$#', $nome) || $st['size'] > BKP_IMG_MAX) throw new RuntimeException('O .zip tem um arquivo inesperado (' . mb_substr($nome, 0, 60) . '). Nada foi alterado.');
        }
        if ($comDados && $z->locateName('banco.sql') !== false) {
            $tmp = tempnam(bkp_pasta(), 'rst');
            $in = $z->getStream('banco.sql'); $out = fopen($tmp, 'wb');
            if (!$in || !$out) throw new RuntimeException('Não consegui ler os dados do backup.');
            stream_copy_to_stream($in, $out); fclose($in); fclose($out);
            if (!bkp_sql_valido($tmp)) throw new RuntimeException('Os dados dentro do .zip não são de um backup da Rainha.');
            salvar_backup($pdo, 'antes-de-restaurar');
            bkp_restaurar_sql($pdo, $tmp);
            $r['dados'] = true;
        }
        if (!is_dir(ARTE_DIR)) mkdir(ARTE_DIR, 0750, true);
        if (!is_file(ARTE_DIR . '/.htaccess')) file_put_contents(ARTE_DIR . '/.htaccess', "Require all denied\n");
        $fi = new finfo(FILEINFO_MIME_TYPE);
        for ($i = 0; $i < $z->numFiles; $i++) {
            $st = $z->statIndex($i); $nome = (string)$st['name'];
            if (!preg_match('#^uploads/([a-f0-9]{32}\.(jpg|png|webp))$#', $nome, $m)) continue;
            $dest = ARTE_DIR . '/' . $m[1];
            if (is_file($dest) && filesize($dest) === (int)$st['size']) { $r['ja']++; continue; }
            $bytes = $z->getFromIndex($i);
            $mime = $bytes === false ? '' : $fi->buffer($bytes);
            if ($bytes === false || (['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? '') !== $m[2] || !@getimagesizefromstring($bytes)) continue;   // não é imagem de verdade: ignora
            $t = $dest . '.tmp';
            if (file_put_contents($t, $bytes) === false || !rename($t, $dest)) { @unlink($t); throw new RuntimeException('Sem permissão para gravar as fotos na pasta uploads.'); }
            $r['copiadas']++;
        }
    } finally { $z->close(); if ($tmp) @unlink($tmp); }
    return $r;
}
