<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/backup.php';
require __DIR__ . '/includes/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('acao') === 'baixar') {
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="rainha-backup-' . date('Ymd-His') . '.sql"');
        echo gerar_dump($pdo);
        exit;
    }
    if (post('acao') === 'salvar') {
        try { flash('Cópia salva no servidor: ' . salvar_backup($pdo)); }
        catch (Throwable $x) { flash('Não foi possível salvar a cópia no servidor (verifique a permissão da pasta backups).', 'danger'); }
    }
    go('backup.php');
}
$arqs = array_reverse(glob(__DIR__ . '/backups/rainha-backup-*.sql') ?: []);
page_start('Backup', 'configuracoes');
?>
<h1 class="mb-2">Configurações</h1>
<?php config_abas('backup'); ?>
<h2 class="h4 mb-3">Backup</h2>
<div class="row g-3">
  <div class="col-lg-6"><div class="cardx h-100">
    <h2 class="fs-6 fw-bold">Fazer backup agora</h2>
    <p class="text-secondary">Baixe uma cópia completa dos dados (clientes, produtos, vendas, pedidos e usuários). Guarde o arquivo em local seguro: ele contém dados dos clientes.</p>
    <div class="d-flex gap-2 flex-wrap">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="baixar"><button class="btn btn-primary"><i class="bi bi-download" aria-hidden="true"></i> Baixar backup</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="salvar"><button class="btn btn-outline-primary"><i class="bi bi-hdd" aria-hidden="true"></i> Salvar no servidor</button></form>
    </div>
    <hr>
    <h2 class="fs-6 fw-bold">Backup automático</h2>
    <p class="mb-1 text-secondary">Agende no servidor (cron) para todo dia às 2h. Ficam as 14 cópias mais recentes:</p>
    <code>0 2 * * * php <?= e(__DIR__) ?>/backup_cli.php</code>
  </div></div>
  <div class="col-lg-6"><div class="cardx h-100">
    <h2 class="fs-6 fw-bold">Cópias salvas no servidor</h2>
    <?php foreach (array_slice($arqs, 0, 14) as $f): ?>
      <div class="li"><span><?= e(basename($f)) ?></span><span class="badge text-bg-light"><?= round(filesize($f) / 1024) ?> KB</span></div>
    <?php endforeach; if (!$arqs) echo '<p class="text-secondary mb-0">Nenhuma cópia salva ainda.</p>'; ?>
    <p class="text-secondary mt-3 mb-0 small">Para restaurar: <code>mysql -u usuario -p rainha_personalizados &lt; arquivo.sql</code></p>
  </div></div>
</div>
<?php page_end();
