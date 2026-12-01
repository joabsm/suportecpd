<?php
// Backup automático. Agende no cron (todo dia às 2h):
//   0 2 * * * php /caminho/para/rainha-php/backup_cli.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/backup.php';
echo 'Backup salvo: ' . salvar_backup($pdo) . PHP_EOL;
