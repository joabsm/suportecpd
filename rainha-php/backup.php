<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/backup.php';
require __DIR__ . '/includes/layout.php';

const BKP_TAMANHOS = [8 => 'Partes de até 8 MB (recomendado para o InfinityFree)', 40 => 'Partes de até 40 MB', 0 => 'Um arquivo só'];
$tam = isset($_REQUEST['t']) && isset(BKP_TAMANHOS[(int)$_REQUEST['t']]) ? (int)$_REQUEST['t'] : 8;
$temZip = class_exists('ZipArchive');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('acao');
    if ($a === 'baixar') {   // só os dados (.sql)
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="rainha-backup-' . date('Ymd-His') . '.sql"');
        gerar_dump($pdo, fopen('php://output', 'wb'));
        exit;
    }
    if ($a === 'completo') {   // dados + fotos e artes, em partes
        @set_time_limit(300);
        try {
            $partes = bkp_partes($tam * 1048576, strlen(gerar_dump($pdo)));
            $n = max(1, min(count($partes), (int)post('parte')));
            $tmp = tempnam(bkp_pasta(), 'zip');
            bkp_gerar_zip($pdo, $tmp, $partes[$n - 1], $n, count($partes));
            header('Content-Type: application/zip');
            header('Content-Length: ' . filesize($tmp));
            header('Content-Disposition: attachment; filename="rainha-completo-' . date('Ymd') . (count($partes) > 1 ? '-parte' . $n . '-de-' . count($partes) : '') . '.zip"');
            readfile($tmp); @unlink($tmp);
            exit;
        } catch (Throwable $x) { if (!empty($tmp)) @unlink($tmp); flash('Não foi possível gerar o backup: ' . $x->getMessage(), 'danger'); go('backup.php?t=' . $tam); }
    }
    if ($a === 'salvar') {
        try { flash('Cópia dos dados salva no servidor: ' . salvar_backup($pdo)); }
        catch (Throwable) { flash('Não foi possível salvar a cópia no servidor (verifique a permissão da pasta backups).', 'danger'); }
        go('backup.php');
    }
    if ($a === 'baixar_copia' || $a === 'restaurar_copia') {   // cópias .sql guardadas no servidor
        $nome = basename((string)post('arquivo'));
        $arq = BKP_DIR . '/' . $nome;
        if (!preg_match('/^rainha-backup-\d{8}-\d{6}(-antes-de-restaurar)?\.sql$/', $nome) || !is_file($arq)) { flash('Cópia não encontrada.', 'danger'); go('backup.php'); }
        if ($a === 'baixar_copia') {
            header('Content-Type: application/sql; charset=utf-8'); header('Content-Length: ' . filesize($arq));
            header('Content-Disposition: attachment; filename="' . $nome . '"'); readfile($arq); exit;
        }
        if (post('confirmo') !== '1') { flash('Marque a confirmação para restaurar.', 'danger'); go('backup.php'); }
        try {
            $seg = salvar_backup($pdo, 'antes-de-restaurar');
            $n = bkp_restaurar_sql($pdo, $arq);
            flash("Dados restaurados da cópia $nome ($n comandos). Antes, os dados de agora foram guardados em $seg.");
        } catch (Throwable $x) { flash('Não foi possível restaurar: ' . $x->getMessage(), 'danger'); }
        go('backup.php');
    }
    if ($a === 'restaurar') {   // arquivos enviados: .sql e/ou partes .zip
        @set_time_limit(600);
        $comDados = post('modo') !== 'fotos';
        if ($comDados && post('confirmo') !== '1') { flash('Marque a confirmação: restaurar os dados substitui os dados atuais.', 'danger'); go('backup.php'); }
        $fs = $_FILES['arquivos'] ?? null; $lista = [];
        if ($fs && is_array($fs['name'])) foreach ($fs['name'] as $i => $nm) $lista[] = ['nome' => (string)$nm, 'tmp' => (string)$fs['tmp_name'][$i], 'erro' => (int)$fs['error'][$i]];
        $lista = array_values(array_filter($lista, fn($x) => $x['erro'] !== UPLOAD_ERR_NO_FILE));
        if (!$lista) { flash('Escolha o arquivo do backup (.zip ou .sql).', 'danger'); go('backup.php'); }
        foreach ($lista as $x) if ($x['erro'] !== UPLOAD_ERR_OK) {
            flash(in_array($x['erro'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'O arquivo ' . $x['nome'] . ' é maior que o limite deste servidor (' . bkp_tamanho(bkp_limite_envio()) . '). Gere o backup em partes menores e envie uma de cada vez.' : 'O envio de ' . $x['nome'] . ' falhou. Tente de novo.', 'danger');
            go('backup.php');
        }
        // a parte com os dados vai primeiro (as fotos só são acrescentadas)
        usort($lista, fn($p, $q) => (int)str_ends_with(strtolower($q['nome']), '.sql') <=> (int)str_ends_with(strtolower($p['nome']), '.sql') ?: strnatcasecmp($p['nome'], $q['nome']));
        $msgs = []; $copiadas = 0; $ja = 0; $dados = false; $seg = '';
        try {
            foreach ($lista as $x) {
                $ext = strtolower(pathinfo($x['nome'], PATHINFO_EXTENSION));
                if ($ext === 'sql') {
                    if (!$comDados) { $msgs[] = $x['nome'] . ': ignorado (você escolheu restaurar só as fotos).'; continue; }
                    if (!bkp_sql_valido($x['tmp'])) throw new RuntimeException($x['nome'] . ' não é um backup do sistema da Rainha. Nada foi alterado.');
                    $seg = salvar_backup($pdo, 'antes-de-restaurar');
                    bkp_restaurar_sql($pdo, $x['tmp']); $dados = true;
                } elseif ($ext === 'zip') {
                    $r = bkp_restaurar_zip($pdo, $x['tmp'], $comDados && !$dados);
                    $dados = $dados || $r['dados']; $copiadas += $r['copiadas']; $ja += $r['ja'];
                    if (!empty($r['info']['partes']) && $r['info']['partes'] > 1) $msgs[] = 'Parte ' . (int)$r['info']['parte'] . ' de ' . (int)$r['info']['partes'] . ' recebida.';
                } else throw new RuntimeException($x['nome'] . ': envie o .zip ou o .sql gerado aqui em Backup.');
            }
            $txt = array_merge($dados ? ['Dados restaurados.'] : [], $copiadas || $ja ? ["$copiadas foto(s)/arte(s) copiadas" . ($ja ? ", $ja já existiam" : '') . '.'] : [], $msgs, $dados ? ['Uma cópia dos dados de antes foi guardada em Cópias salvas no servidor.'] : []);
            flash($txt ? implode(' ', $txt) : 'Nada para restaurar nesse arquivo.');
        } catch (Throwable $x) {
            flash('Não foi possível restaurar: ' . $x->getMessage() . ($dados ? ' (os dados já tinham sido restaurados.)' : ''), 'danger');
        }
        go('backup.php');
    }
    go('backup.php');
}

$sqlBytes = strlen(gerar_dump($pdo));
$imgs = bkp_imagens();
$partes = bkp_partes($tam * 1048576, $sqlBytes);
$arqs = array_reverse(glob(BKP_DIR . '/rainha-backup-*.sql') ?: []);
$limite = bkp_limite_envio();
page_start('Backup', 'configuracoes');
?>
<h1 class="mb-2">Configurações</h1>
<?php config_abas('backup'); ?>
<div class="adm-cab mb-3"><div><h2 class="h3 mb-0">Backup e restauração</h2><p>Guarde uma cópia de tudo (dados, fotos dos produtos e artes) e traga de volta aqui ou em outro servidor.</p></div></div>
<?php if (!$temZip): ?><div class="alert alert-warning">A extensão <b>zip</b> do PHP está desligada neste servidor: o backup completo e a restauração do .zip não funcionam. Ative no php.ini (<code>extension=zip</code>). O backup só dos dados (.sql) continua funcionando.</div><?php endif; ?>
<div class="row g-3">
  <div class="col-xl-7">
    <section class="cardx mb-3" aria-labelledby="hComp">
      <h3 class="fs-5" id="hComp"><i class="bi bi-box-seam" aria-hidden="true"></i> Backup completo: dados + fotos e artes</h3>
      <p class="text-secondary small">Use para mudar de servidor (por exemplo, do computador para o InfinityFree) ou para guardar tudo. Guarde em local seguro: tem dados das clientes.</p>
      <div class="totais-linha">
        <div class="total-chip">Dados<b><?= bkp_tamanho($sqlBytes) ?></b></div>
        <div class="total-chip">Fotos e artes<b><?= count($imgs) ?> · <?= bkp_tamanho(array_sum($imgs)) ?></b></div>
        <div class="total-chip">Partes<b><?= count($partes) ?></b></div>
      </div>
      <form class="mb-3" method="get"><label class="form-label" for="bkT">Tamanho de cada arquivo</label>
        <select class="form-select" id="bkT" name="t" onchange="this.form.submit()"><?php foreach (BKP_TAMANHOS as $k => $l): ?><option value="<?= $k ?>"<?= $k === $tam ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <div class="form-text">O InfinityFree só aceita arquivos de até 10 MB por envio. Por isso o backup sai em partes.</div></form>
      <?php foreach ($partes as $i => $pt): ?>
        <div class="li"><span><b><?= count($partes) > 1 ? 'Parte ' . ($i + 1) . ' de ' . count($partes) : 'Backup completo' ?></b><br><small class="text-secondary"><?= $pt['banco'] ? 'dados + ' : '' ?><?= count($pt['fotos']) ?> foto(s)/arte(s) · cerca de <?= bkp_tamanho($pt['bytes']) ?></small></span>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="completo"><input type="hidden" name="t" value="<?= $tam ?>"><input type="hidden" name="parte" value="<?= $i + 1 ?>"><button class="btn btn-primary btn-sm"<?= $temZip ? '' : ' disabled' ?>><i class="bi bi-download" aria-hidden="true"></i> Baixar</button></form></div>
      <?php endforeach; ?>
    </section>
    <section class="cardx mb-3" aria-labelledby="hRest">
      <h3 class="fs-5" id="hRest"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restaurar um backup</h3>
      <p class="text-secondary small">Envie as partes .zip do backup completo ou o arquivo .sql. Este servidor aceita até <b><?= bkp_tamanho($limite) ?></b> por envio<?= $limite < 20 * 1048576 ? ': envie <b>uma parte de cada vez</b>, começando pela parte 1' : '' ?>.</p>
      <form method="post" enctype="multipart/form-data" id="fRest"><?= csrf_field() ?><input type="hidden" name="acao" value="restaurar">
        <div class="mb-3"><label class="form-label" for="bkArq">Arquivo(s) do backup</label><input class="form-control" type="file" id="bkArq" name="arquivos[]" accept=".zip,.sql" multiple required data-zona-titulo="Arraste as partes do backup aqui"></div>
        <fieldset class="mb-3"><legend class="form-label fs-6">O que restaurar</legend>
          <label class="ped-op mb-2"><input type="radio" name="modo" value="tudo" checked><span><b>Dados e fotos</b><small>Troca todos os dados (clientes, pedidos, produtos, vendas, configurações e usuários) pelos do backup e copia as fotos e artes.</small></span></label>
          <label class="ped-op"><input type="radio" name="modo" value="fotos"><span><b>Só as fotos e artes</b><small>Não mexe nos dados. Só acrescenta as imagens que faltam.</small></span></label>
        </fieldset>
        <div class="alert alert-warning small" id="bkAviso"><label class="d-flex gap-2 align-items-start m-0"><input class="form-check-input mt-1" type="checkbox" name="confirmo" value="1" id="bkConf" required><span>Entendo que <b>os dados atuais serão substituídos</b> pelos do backup, inclusive o usuário e a senha de entrada. Antes, o sistema guarda uma cópia dos dados de agora em “Cópias salvas no servidor”.</span></label></div>
        <button class="btn btn-primary" id="bkBtn"<?= $temZip ? '' : ' title="Sem a extensão zip só o .sql pode ser restaurado"' ?>><i class="bi bi-upload" aria-hidden="true"></i> Restaurar</button>
      </form>
    </section>
  </div>
  <div class="col-xl-5">
    <section class="cardx mb-3" aria-labelledby="hSql">
      <h3 class="fs-5" id="hSql"><i class="bi bi-database" aria-hidden="true"></i> Só os dados (.sql)</h3>
      <p class="text-secondary small">Arquivo leve, sem as fotos. Bom para guardar todo dia.</p>
      <div class="d-flex gap-2 flex-wrap">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="baixar"><button class="btn btn-outline-primary"><i class="bi bi-download" aria-hidden="true"></i> Baixar dados</button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="salvar"><button class="btn btn-outline-primary"><i class="bi bi-hdd" aria-hidden="true"></i> Salvar no servidor</button></form>
      </div>
      <p class="small text-secondary mt-3 mb-1">Cópia automática todo dia às 2h (agende no servidor; ficam as 14 mais recentes):</p>
      <code class="small"><?= e('0 2 * * * php ' . __DIR__ . '/backup_cli.php') ?></code>
    </section>
    <section class="cardx mb-3" aria-labelledby="hCop">
      <h3 class="fs-5" id="hCop"><i class="bi bi-hdd-stack" aria-hidden="true"></i> Cópias salvas no servidor</h3>
      <?php foreach (array_slice($arqs, 0, 14) as $f): $nm = basename($f); $antes = str_contains($nm, 'antes-de-restaurar');
          $dt = preg_match('/(\d{8})-(\d{6})/', $nm, $mm) ? DateTime::createFromFormat('Ymd His', $mm[1] . ' ' . $mm[2]) : null; ?>
        <div class="li"><span><b><?= $dt ? $dt->format('d/m/Y H:i') : e($nm) ?></b><?= $antes ? ' <span class="selo selo-pend">antes de restaurar</span>' : '' ?><br><small class="text-secondary"><?= bkp_tamanho((int)filesize($f)) ?></small></span>
          <span class="d-flex gap-1">
            <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="baixar_copia"><input type="hidden" name="arquivo" value="<?= e($nm) ?>"><button class="btn btn-icon" aria-label="Baixar a cópia de <?= $dt ? $dt->format('d/m/Y H:i') : e($nm) ?>" title="Baixar"><i class="bi bi-download" aria-hidden="true"></i></button></form>
            <form method="post" onsubmit="return confirm('Restaurar os dados desta cópia? Os dados de agora serão substituídos (antes, uma cópia deles é guardada).')"><?= csrf_field() ?><input type="hidden" name="acao" value="restaurar_copia"><input type="hidden" name="confirmo" value="1"><input type="hidden" name="arquivo" value="<?= e($nm) ?>"><button class="btn btn-icon" aria-label="Restaurar os dados da cópia de <?= $dt ? $dt->format('d/m/Y H:i') : e($nm) ?>" title="Restaurar"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i></button></form>
          </span></div>
      <?php endforeach; if (!$arqs) echo '<p class="text-secondary mb-0">Nenhuma cópia salva ainda.</p>'; ?>
    </section>
    <section class="cardx" aria-labelledby="hMud">
      <h3 class="fs-5" id="hMud"><i class="bi bi-signpost-split" aria-hidden="true"></i> Mudando do computador para o InfinityFree</h3>
      <ol class="small mb-0 ps-3">
        <li class="mb-1">No sistema do <b>computador</b>, em Backup completo, deixe “Partes de até 8 MB” e baixe <b>todas as partes</b>.</li>
        <li class="mb-1">Instale o sistema no InfinityFree e entre (pode criar um usuário provisório).</li>
        <li class="mb-1">No sistema do <b>InfinityFree</b>, em Restaurar, envie a <b>parte 1</b> com “Dados e fotos”.</li>
        <li class="mb-1">Entre de novo com o usuário e a senha do computador (eles vêm no backup).</li>
        <li>Envie as outras partes, uma de cada vez. As fotos e artes aparecem nos produtos e pedidos.</li>
      </ol>
    </section>
  </div>
</div>
<script>
(() => {
  const f = document.getElementById('fRest'), aviso = document.getElementById('bkAviso'), conf = document.getElementById('bkConf');
  const sync = () => { const tudo = f.modo.value !== 'fotos'; aviso.hidden = !tudo; conf.required = tudo; };
  f.querySelectorAll('[name="modo"]').forEach(r => r.addEventListener('change', sync)); sync();
  const lim = <?= (int)min($limite, PHP_INT_MAX) ?>;
  f.addEventListener('submit', ev => {
    const tot = [...document.getElementById('bkArq').files].reduce((s, x) => s + x.size, 0);
    if (lim > 0 && tot > lim) { ev.preventDefault(); alert('Os arquivos somam ' + (tot / 1048576).toFixed(1) + ' MB, mais que o limite deste servidor (' + (lim / 1048576).toFixed(0) + ' MB). Envie uma parte de cada vez.'); return; }
    const b = document.getElementById('bkBtn'); setTimeout(() => { if (b.classList.contains('vira-prog')) return; b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Restaurando… não feche a página'; }, 0);
  });
})();
</script>
<?php page_end();
