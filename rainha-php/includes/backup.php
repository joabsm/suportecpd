<?php
// Gera um arquivo .sql completo (estrutura + dados), sem depender do mysqldump
function gerar_dump(PDO $pdo): string {
    $out = "-- Backup Rainha dos Personalizados · " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if ($t === 'login_falhas') continue;
        $out .= "DROP TABLE IF EXISTS `$t`;\n" . $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1] . ";\n\n";
        foreach ($pdo->query("SELECT * FROM `$t`", PDO::FETCH_NUM) as $r) {
            $out .= "INSERT INTO `$t` VALUES (" . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r)) . ");\n";
        }
        $out .= "\n";
    }
    return $out . "SET FOREIGN_KEY_CHECKS=1;\n";
}
// Salva em backups/ e mantém só os 14 mais recentes
function salvar_backup(PDO $pdo): string {
    $dir = __DIR__ . '/../backups';
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $arq = $dir . '/rainha-backup-' . date('Ymd-His') . '.sql';
    file_put_contents($arq, gerar_dump($pdo));
    $todos = glob($dir . '/rainha-backup-*.sql');
    sort($todos);
    foreach (array_slice($todos, 0, max(0, count($todos) - 14)) as $velho) unlink($velho);
    return basename($arq);
}
