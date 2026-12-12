<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/whats.php';
require __DIR__ . '/includes/layout.php';

require __DIR__ . '/includes/loja.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('acao') === 'publicar') {
        $pdo->prepare('UPDATE produtos SET no_catalogo=? WHERE id=?')->execute([post('publicado') === '1' ? 1 : 0, (int)post('id')]);
        flash(post('publicado') === '1' ? 'Produto publicado na loja.' : 'Produto retirado da loja.');
    } elseif (post('acao') === 'todos') {
        $pdo->exec('UPDATE produtos SET no_catalogo=' . (post('publicado') === '1' ? 1 : 0));
        flash(post('publicado') === '1' ? 'Todos os produtos foram publicados.' : 'Todos os produtos foram retirados da loja.');
    } elseif (post('acao') === 'loja') {
        $zap = so_digitos(post('whatsapp'));
        if ($zap !== '' && (strlen($zap) < 10 || strlen($zap) > 13)) { flash('O WhatsApp parece incompleto. Use DDD + número, por exemplo (98) 91234-5678.', 'danger'); go('catalogo.php'); }
        if ($zap !== '' && strlen($zap) <= 11) $zap = '55' . $zap;
        config_set($pdo, 'loja_ativa', post('ativa') === '1' ? '1' : '0');
        config_set($pdo, 'loja_whatsapp', $zap);
        flash(post('ativa') === '1' ? 'Loja ligada: o link já funciona para os clientes.' : 'Loja desligada: os clientes não conseguem mais fazer pedidos.');
    }
    go('catalogo.php');
}
$todos = $pdo->query('SELECT id, nome, descricao, valor_venda, foto, foto_credito, no_catalogo FROM produtos ORDER BY no_catalogo DESC, nome')->fetchAll();
$lista = array_values(array_filter($todos, fn($p) => (int)$p['no_catalogo'] === 1));
$loja = config_wa($pdo)['loja'];
$lojaAtiva = loja_ativa($pdo);
$zap = loja_whatsapp($pdo);
$link = loja_url();
$texto = "Catálogo $loja:\n" . implode("\n", array_map(fn($p) => '• ' . $p['nome'] . ' – ' . brl($p['valor_venda']), $lista));
$novos = 0;
try { $novos = (int)$pdo->query("SELECT COUNT(*) FROM pedidos WHERE origem='Site' AND status='Novo'")->fetchColumn(); } catch (Throwable) {}

page_start('Catálogo', 'catalogo');
?>
<h1 class="mb-3">Catálogo e loja online</h1>

<section class="cardx mb-3" aria-labelledby="hLoja">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
    <h2 class="fs-5 fw-bold mb-0" id="hLoja"><i class="bi bi-shop" aria-hidden="true"></i> Área do cliente (loja online)
      <?= $lojaAtiva ? '<span class="badge text-bg-success ms-1">Ligada</span>' : '<span class="badge text-bg-secondary ms-1">Desligada</span>' ?></h2>
    <?php if ($novos): ?><a class="btn btn-sm btn-warning" href="pedidos.php"><i class="bi bi-bell" aria-hidden="true"></i> <?= $novos ?> pedido(s) novo(s) do site</a><?php endif; ?>
  </div>
  <p class="text-secondary small mb-3">Os produtos marcados como <b>Publicado</b> abaixo aparecem para o cliente, sem precisar de login. Ele escolhe, descreve a personalização ou envia a própria arte, informa nome, telefone e endereço, e o pedido chega aqui em <a href="pedidos.php">Pedidos</a>, com o selo “Site”. O cliente recebe um número para acompanhar o andamento.</p>
  <form method="post" class="row g-3 align-items-end">
    <?= csrf_field() ?><input type="hidden" name="acao" value="loja">
    <div class="col-12 col-md-4">
      <div class="form-check form-switch fs-6"><input class="form-check-input" type="checkbox" role="switch" id="lojaAtiva" name="ativa" value="1"<?= $lojaAtiva ? ' checked' : '' ?>><label class="form-check-label" for="lojaAtiva">Loja ligada para os clientes</label></div>
    </div>
    <div class="col-12 col-md-5"><label class="form-label mb-1" for="lojaZap">WhatsApp da loja (aparece para o cliente)</label>
      <input class="form-control" id="lojaZap" name="whatsapp" inputmode="tel" autocomplete="off" placeholder="(98) 91234-5678" value="<?= e($zap !== '' ? preg_replace('/^55/', '', $zap) : '') ?>"></div>
    <div class="col-12 col-md-3"><button class="btn btn-primary w-100">Salvar</button></div>
  </form>
  <hr>
  <label class="form-label mb-1" for="lojaLink">Link da loja para enviar aos clientes</label>
  <input class="form-control mb-2" id="lojaLink" value="<?= e($link) ?>" readonly onfocus="this.select()">
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-outline-primary" type="button" id="btnCopiar"><i class="bi bi-clipboard" aria-hidden="true"></i> Copiar</button>
    <a class="btn btn-outline-primary" href="loja.php" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Abrir</a>
    <a class="btn btn-outline-success" href="<?= e(wa_link(null, "Conheça a $loja e faça seu pedido personalizado: $link")) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Divulgar</a>
  </div>
  <div class="form-text" id="copiado" role="status"><?= $lojaAtiva ? '' : 'Enquanto estiver desligada, quem abrir o link verá um aviso de loja fechada.' ?></div>
</section>

<section class="mb-4" aria-labelledby="hPub">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h2 class="fs-5 fw-bold mb-0" id="hPub">Produtos <span class="text-secondary fw-normal fs-6">(<?= count($lista) ?> publicados de <?= count($todos) ?>)</span></h2>
    <div class="d-flex flex-wrap gap-2">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="todos"><button class="btn btn-sm btn-outline-secondary" name="publicado" value="1">Publicar todos</button>
        <button class="btn btn-sm btn-outline-secondary" name="publicado" value="0" onclick="return confirm('Retirar TODOS os produtos da loja?')">Retirar todos</button></form>
      <a class="btn btn-sm btn-outline-primary" href="produtos.php"><i class="bi bi-pencil" aria-hidden="true"></i> Editar produtos e fotos</a>
    </div>
  </div>
  <?php if (!$todos): ?><p class="text-secondary">Nenhum produto cadastrado ainda. Cadastre em <a href="produtos.php">Produtos</a>.</p><?php endif; ?>
  <div class="row g-2">
    <?php foreach ($todos as $p): $pub = (int)$p['no_catalogo'] === 1; ?>
      <div class="col-12 col-md-6 col-xl-4"><div class="cardx p-2 d-flex gap-2 align-items-center h-100<?= $pub ? '' : ' opacity-75' ?>">
        <div class="flex-shrink-0 rounded-3 overflow-hidden d-grid" style="width:72px;height:72px;background:var(--bg2);place-items:center;color:var(--pri)">
          <?php if ($p['foto']): ?><img src="arte.php?produto=<?= (int)$p['id'] ?>&mini=1&v=<?= e(substr($p['foto'], 0, 8)) ?>" alt="" loading="lazy" width="72" height="72" style="width:72px;height:72px;object-fit:cover"><?php else: ?><i class="bi bi-image fs-3 opacity-50" aria-hidden="true"></i><?php endif; ?>
        </div>
        <div class="min-w-0 flex-grow-1">
          <div class="fw-bold text-truncate"><?= e($p['nome']) ?></div>
          <div class="small" style="color:var(--gold)"><?= brl($p['valor_venda']) ?><?php if (!$p['foto']): ?> <span class="badge text-bg-light border text-secondary">sem foto</span><?php endif; ?></div>
          <form method="post" class="form-check form-switch mt-1 mb-0"><?= csrf_field() ?><input type="hidden" name="acao" value="publicar"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="publicado" value="<?= $pub ? 0 : 1 ?>">
            <input class="form-check-input" type="checkbox" role="switch" id="pub<?= (int)$p['id'] ?>"<?= $pub ? ' checked' : '' ?> onchange="this.form.submit()">
            <label class="form-check-label small" for="pub<?= (int)$p['id'] ?>"><?= $pub ? 'Publicado' : 'Oculto' ?><span class="visually-hidden"> — <?= e($p['nome']) ?></span></label></form>
        </div>
      </div></div>
    <?php endforeach; ?>
  </div>
</section>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
  <h2 class="fs-5 fw-bold mb-0">Imagem do catálogo <span class="text-secondary fw-normal fs-6">(para WhatsApp ou impressão)</span></h2>
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-primary" id="btnBaixar"><i class="bi bi-image" aria-hidden="true"></i> Baixar imagem</button>
    <button class="btn btn-outline-primary" onclick="print()"><i class="bi bi-printer" aria-hidden="true"></i> Imprimir / PDF</button>
    <a class="btn btn-outline-success" href="<?= e(wa_link(null, $texto)) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Lista em texto</a>
  </div>
</div>
<div class="alert alert-info" id="dica" role="status" hidden></div>
<script>
document.getElementById('btnCopiar').onclick = async () => {
  const campo = document.getElementById('lojaLink'), aviso = document.getElementById('copiado');
  try { await navigator.clipboard.writeText(campo.value); aviso.textContent = 'Link copiado!'; }
  catch (e) { campo.select(); document.execCommand('copy'); aviso.textContent = 'Link copiado!'; }
};
</script>
<?php if (!$lista): ?>
  <p class="text-secondary">Nenhum produto publicado. Ligue o botão “Publicado” em um ou mais produtos acima.</p>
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
