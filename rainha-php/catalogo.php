<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/whats.php';
require __DIR__ . '/includes/layout.php';

$lista = $pdo->query('SELECT id, nome, descricao, valor_venda, foto, foto_credito FROM produtos WHERE no_catalogo = 1 ORDER BY nome')->fetchAll();
$loja = config_wa($pdo)['loja'];
$texto = "Catálogo $loja:\n" . implode("\n", array_map(fn($p) => '• ' . $p['nome'] . ' – ' . brl($p['valor_venda']), $lista));

page_start('Catálogo', 'catalogo');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h1 class="mb-0">Catálogo</h1>
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-primary" id="btnBaixar"><i class="bi bi-image" aria-hidden="true"></i> Baixar imagem</button>
    <button class="btn btn-outline-primary" onclick="print()"><i class="bi bi-printer" aria-hidden="true"></i> Imprimir / PDF</button>
    <a class="btn btn-outline-success" href="<?= e(wa_link(null, $texto)) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Lista em texto</a>
  </div>
</div>
<div class="alert alert-info" id="dica" role="status" hidden></div>
<?php if (!$lista): ?>
  <p class="text-secondary">Nenhum produto no catálogo. Em <a href="produtos.php">Produtos</a>, adicione foto e deixe "No catálogo" como Mostrar.</p>
<?php else: ?>
<div id="folha" class="bg-white p-3 rounded-4">
  <div class="brand mb-3"><i class="bi bi-gem" aria-hidden="true"></i><div><b>Rainha</b><small>DOS PERSONALIZADOS</small></div></div>
  <div class="row g-3">
    <?php foreach ($lista as $p): ?>
      <div class="col-6 col-md-4"><div class="cardx h-100 p-2">
        <div class="ratio ratio-1x1 mb-2 rounded-3 overflow-hidden" style="background:var(--bg2)">
          <?php if ($p['foto']): ?><img src="arte.php?produto=<?= (int)$p['id'] ?>&v=<?= e(substr($p['foto'], 0, 8)) ?>" alt="<?= e($p['nome']) ?>" style="object-fit:cover" loading="lazy">
          <?php else: ?><div class="d-grid place-items-center text-secondary" style="place-items:center"><i class="bi bi-image fs-1" aria-hidden="true"></i></div><?php endif; ?>
        </div>
        <div class="fw-bold"><?= e($p['nome']) ?></div>
        <?php if ($p['descricao']): ?><div class="small text-secondary"><?= e($p['descricao']) ?></div><?php endif; ?>
        <div class="fw-bold mt-1" style="color:var(--gold)"><?= brl($p['valor_venda']) ?></div>
      </div></div>
    <?php endforeach; ?>
  </div>
  <?php $creditos = array_filter($lista, fn($p) => $p['foto'] && $p['foto_credito']); if ($creditos): ?>
    <div class="text-secondary mt-3" style="font-size:.7rem"><b>Créditos das fotos:</b>
      <?php foreach ($creditos as $p): ?><div><?= e($p['nome']) ?>: <?= e($p['foto_credito']) ?></div><?php endforeach; ?></div>
  <?php endif; ?>
  <p class="text-secondary small mt-3 mb-0">Sonhe, personalize, eternize!</p>
</div>
<script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
<script>
document.getElementById('btnBaixar').onclick = async ev => {
  const btn = ev.currentTarget, txt = btn.innerHTML, dica = document.getElementById('dica');
  btn.disabled = true; btn.textContent = 'Gerando imagem…';
  try {
    await document.fonts.ready;
    const canvas = await html2canvas(document.getElementById('folha'), {scale: 2, backgroundColor: '#ffffff', useCORS: true, windowWidth: 900,
      onclone: d => { d.getElementById('folha').style.width = '860px'; }});
    canvas.toBlob(blob => {
      const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'catalogo-rainha.png'; document.body.appendChild(a); a.click(); a.remove();
      dica.hidden = false; dica.textContent = 'Imagem baixada. No WhatsApp, anexe o arquivo "catalogo-rainha.png" na conversa.';
    }, 'image/png');
  } catch (e) { dica.hidden = false; dica.textContent = 'Não foi possível gerar a imagem. Use "Imprimir / PDF".'; }
  btn.disabled = false; btn.innerHTML = txt;
};
</script>
<?php endif; page_end();
