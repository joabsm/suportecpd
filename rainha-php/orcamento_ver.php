<?php
require __DIR__ . '/includes/init.php';

$id = (int)($_GET['id'] ?? 0);
$s = $pdo->prepare('SELECT o.*, c.telefone FROM orcamentos o LEFT JOIN clientes c ON c.id = o.cliente_id WHERE o.id=?');
$s->execute([$id]);
if (!($o = $s->fetch())) { http_response_code(404); exit('Orçamento não encontrado.'); }
$s = $pdo->prepare('SELECT * FROM orcamento_itens WHERE orcamento_id=? ORDER BY id');
$s->execute([$id]);
$it = $s->fetchAll();
$sub = array_sum(array_map(fn($i) => $i['quantidade'] * $i['valor_unit'], $it));
$total = max(0, $sub - $o['desconto']);

$msg = 'Olá, ' . explode(' ', $o['cliente_nome'])[0] . "! Segue seu orçamento nº $id da Rainha dos Personalizados:\n";
foreach ($it as $i) $msg .= '• ' . $i['quantidade'] . '× ' . $i['descricao'] . ' – ' . brl($i['quantidade'] * $i['valor_unit']) . "\n";
if ($o['desconto'] > 0) $msg .= 'Desconto: ' . brl($o['desconto']) . "\n";
$msg .= 'Total: ' . brl($total) . ($o['validade'] ? "\nVálido até " . dt($o['validade']) . '.' : '');
$tel = preg_replace('/\D/', '', (string)$o['telefone']);
if (strlen($tel) > 11 && str_starts_with($tel, '55')) $tel = substr($tel, 2);
$waImg = 'https://wa.me/' . ($tel ? '55' . $tel : '') . '?text=' . rawurlencode('Olá, ' . explode(' ', $o['cliente_nome'])[0] . "! Segue o orçamento nº $id da Rainha dos Personalizados (imagem em anexo).");
$wa = 'https://wa.me/' . ($tel ? '55' . $tel : '') . '?text=' . rawurlencode($msg);
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Orçamento #<?= $id ?> · Rainha dos Personalizados</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Great+Vibes&family=Nunito+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<link href="assets/style.css" rel="stylesheet">
<style>body{background:#fff}.doc{max-width:800px;margin:0 auto;padding:16px}@media print{.noprint{display:none!important}.doc{padding:0}}</style>
</head>
<body>
<div class="doc">
  <div class="noprint d-flex flex-wrap gap-2 mb-3">
    <a class="btn btn-outline-secondary" href="orcamentos.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar</a>
    <button class="btn btn-primary" onclick="print()"><i class="bi bi-printer" aria-hidden="true"></i> Imprimir / salvar PDF</button>
    <a class="btn btn-outline-success" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> WhatsApp (texto)</a>
    <button class="btn btn-success" id="btnImg"><i class="bi bi-image" aria-hidden="true"></i> WhatsApp (imagem)</button>
    <button class="btn btn-outline-secondary" id="btnBaixar"><i class="bi bi-download" aria-hidden="true"></i> Baixar imagem</button>
  </div>
  <div class="noprint alert alert-info" id="dica" role="status" hidden></div>
  <div id="folha" class="bg-white p-3">
  <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4">
    <div class="brand"><i class="bi bi-gem" aria-hidden="true"></i><div><b>Rainha</b><small>DOS PERSONALIZADOS</small></div></div>
    <div class="text-sm-end"><h1 class="fs-4 mb-0">Orçamento nº <?= $id ?></h1><div class="text-secondary">Emitido em <?= dt(substr($o['criado_em'], 0, 10)) ?><?= $o['validade'] ? ' · Válido até ' . dt($o['validade']) : '' ?></div></div>
  </div>
  <p class="mb-4"><b>Cliente:</b> <?= e($o['cliente_nome']) ?></p>
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Descrição</th><th class="text-end">Qtd</th><th class="text-end">Valor unit.</th><th class="text-end">Subtotal</th></tr></thead>
    <tbody>
    <?php foreach ($it as $i): ?>
      <tr><td><?= e($i['descricao']) ?></td><td class="text-end"><?= (int)$i['quantidade'] ?></td><td class="text-end"><?= brl($i['valor_unit']) ?></td><td class="text-end"><?= brl($i['quantidade'] * $i['valor_unit']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <?php if ($o['desconto'] > 0): ?>
        <tr><td colspan="3" class="text-end">Subtotal</td><td class="text-end"><?= brl($sub) ?></td></tr>
        <tr><td colspan="3" class="text-end">Desconto</td><td class="text-end">− <?= brl($o['desconto']) ?></td></tr>
      <?php endif; ?>
      <tr><td colspan="3" class="text-end fs-5"><b>Total</b></td><td class="text-end fs-5"><b><?= brl($total) ?></b></td></tr>
    </tfoot>
  </table></div>
  <?php if (trim((string)$o['observacoes']) !== ''): ?><p><b>Observações:</b><br><span style="white-space:pre-wrap"><?= e($o['observacoes']) ?></span></p><?php endif; ?>
  <p class="text-secondary small mt-4 mb-0">Sonhe, personalize, eternize!</p>
  </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
<script>
const NOME = 'orcamento-<?= $id ?>.png', WA_IMG = <?= json_encode($waImg) ?>, TEXTO = <?= json_encode('Orçamento nº ' . $id . ' – Rainha dos Personalizados') ?>;
const dica = document.getElementById('dica');
async function gerarBlob() {
  await document.fonts.ready;
  const canvas = await html2canvas(document.getElementById('folha'), {
    scale: 2, backgroundColor: '#ffffff', windowWidth: 760,
    onclone: d => { d.getElementById('folha').style.width = '720px'; }
  });
  return new Promise(ok => canvas.toBlob(ok, 'image/png'));
}
function baixar(blob) {
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob); a.download = NOME; document.body.appendChild(a); a.click(); a.remove();
}
async function comAviso(btn, fn) {
  const txt = btn.innerHTML; btn.disabled = true; btn.textContent = 'Gerando imagem…';
  try { await fn(); } catch (e) { dica.hidden = false; dica.textContent = 'Não foi possível gerar a imagem. Use "Imprimir / salvar PDF".'; }
  btn.disabled = false; btn.innerHTML = txt;
}
document.getElementById('btnBaixar').onclick = ev => comAviso(ev.currentTarget, async () => { baixar(await gerarBlob()); });
document.getElementById('btnImg').onclick = ev => comAviso(ev.currentTarget, async () => {
  const blob = await gerarBlob(), file = new File([blob], NOME, {type: 'image/png'});
  // Celular com HTTPS: abre a lista de apps e a pessoa escolhe o WhatsApp
  if (navigator.canShare && navigator.canShare({files: [file]})) {
    try { await navigator.share({files: [file], text: TEXTO}); return; }
    catch (e) { if (e.name === 'AbortError') return; }
  }
  // Sem compartilhamento: baixa a imagem e oferece abrir a conversa para anexar
  baixar(blob);
  dica.hidden = false;
  dica.innerHTML = 'Imagem baixada (<b>' + NOME + '</b>). Abra a conversa e anexe a imagem: ' +
    '<a class="alert-link" href="' + WA_IMG + '" target="_blank" rel="noopener">abrir WhatsApp</a>.';
});
</script>
</body>
</html>
