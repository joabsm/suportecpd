<?php
// AVALIAÇÕES DAS CLIENTES: a Rainha confere, publica, oculta, responde ou exclui.
// Só aparece na loja o que a cliente autorizou (Pendente → Publicada). "Só para a loja" (sem autorização) nunca é publicada.
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/avaliacoes.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)post('id'); $a = post('acao'); $volta = 'avaliacoes.php' . (preg_match('/^[a-z]+$/', post('f')) ? '?f=' . post('f') : '');
    try {
        if ($a === 'auto') {
            config_set($pdo, 'aval_auto', post('auto') === '1' ? '1' : '0');
            flash(post('auto') === '1' ? 'As avaliações autorizadas pela cliente passam a aparecer na loja na hora.' : 'As avaliações novas esperam a sua aprovação antes de aparecer na loja.');
            go($volta);
        }
        $q = $pdo->prepare('SELECT * FROM avaliacoes WHERE id = ?'); $q->execute([$id]); $av = $q->fetch();
        if (!$av) { flash('Avaliação não encontrada.', 'danger'); go($volta); }
        if ($a === 'publicar') {
            if ($av['status'] === 'Privada') flash('A cliente não autorizou mostrar esta avaliação na loja. Ela fica só para você.', 'danger');
            else { $pdo->prepare("UPDATE avaliacoes SET status = 'Publicada' WHERE id = ?")->execute([$id]); flash('Avaliação publicada na loja.'); }
        } elseif ($a === 'ocultar') {
            if ($av['status'] !== 'Privada') $pdo->prepare("UPDATE avaliacoes SET status = 'Oculta' WHERE id = ?")->execute([$id]);
            flash('Avaliação tirada da loja.');
        } elseif ($a === 'responder') {
            $r = mb_substr(trim((string)($_POST['resposta'] ?? '')), 0, AVAL_RESPOSTA_MAX);
            $pdo->prepare('UPDATE avaliacoes SET resposta = ?, resposta_em = ? WHERE id = ?')->execute([$r !== '' ? $r : null, $r !== '' ? date('Y-m-d H:i:s') : null, $id]);
            flash($r !== '' ? 'Resposta salva. Ela aparece junto da avaliação.' : 'Resposta apagada.');
        } elseif ($a === 'excluir') {
            $pdo->prepare('DELETE FROM avaliacoes WHERE id = ?')->execute([$id]);
            if ($av['foto'] && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', (string)$av['foto'])) @unlink(ARTE_DIR . '/' . $av['foto']);
            flash('Avaliação excluída.');
        }
    } catch (Throwable) { flash('Não foi possível salvar agora. Tente de novo.', 'danger'); }
    go($volta);
}

$filtros = ['aprovar' => ['Pendente', 'Para aprovar'], 'publicadas' => ['Publicada', 'Publicadas'], 'ocultas' => ['Oculta', 'Ocultas'], 'privadas' => ['Privada', 'Só para a loja'], 'todas' => [null, 'Todas']];
$cont = ['Pendente' => 0, 'Publicada' => 0, 'Oculta' => 0, 'Privada' => 0]; $media = 0.0; $total = 0;
try {
    foreach ($pdo->query('SELECT status, COUNT(*) n FROM avaliacoes GROUP BY status') as $x) $cont[$x['status']] = (int)$x['n'];
    $mm = $pdo->query('SELECT AVG(nota) m, COUNT(*) n FROM avaliacoes')->fetch(); $media = round((float)$mm['m'], 1); $total = (int)$mm['n'];
} catch (Throwable) {}
$f = $_GET['f'] ?? ($cont['Pendente'] ? 'aprovar' : 'todas'); if (!isset($filtros[$f])) $f = 'todas';
$lista = [];
try {
    $st = $filtros[$f][0];
    $q = $pdo->prepare('SELECT * FROM avaliacoes' . ($st ? ' WHERE status = ?' : '') . ' ORDER BY criado_em DESC, id DESC LIMIT 200');
    $q->execute($st ? [$st] : []); $lista = $q->fetchAll();
} catch (Throwable) {}
$auto = aval_auto($pdo);
$selo = ['Pendente' => 'selo-pend', 'Publicada' => 'selo-ok', 'Oculta' => 'selo-neutro', 'Privada' => 'selo-site'];

page_start('Avaliações', 'avaliacoes');
?>
<div class="adm-cab"><div><h1>Avaliações</h1><p>O que as clientes acharam das compras. Só vai para a loja o que a cliente autorizou e você aprovou.</p></div>
  <form method="post" class="form-check form-switch m-0 d-flex align-items-center gap-2"><?= csrf_field() ?><input type="hidden" name="acao" value="auto"><input type="hidden" name="f" value="<?= e($f) ?>">
    <input class="form-check-input" type="checkbox" role="switch" id="avAuto" name="auto" value="1"<?= $auto ? ' checked' : '' ?> onchange="this.form.submit()">
    <label class="form-check-label small fw-bold" for="avAuto">Publicar sem esperar aprovação</label></form></div>

<div class="totais-linha">
  <div class="total-chip">Média geral<b><?= $total ? coracoes_html($media, 'pequenos') . ' ' . e(str_replace('.', ',', (string)$media)) : '—' ?></b></div>
  <div class="total-chip">Avaliações<b><?= $total ?></b></div>
  <div class="total-chip">Na loja<b><?= $cont['Publicada'] ?></b></div>
  <div class="total-chip">Para aprovar<b<?= $cont['Pendente'] ? ' class="text-danger"' : '' ?>><?= $cont['Pendente'] ?></b></div>
</div>

<div class="chips mb-3" role="group" aria-label="Filtrar avaliações">
  <?php foreach ($filtros as $k => [$st, $rot]): $n = $st ? $cont[$st] : $total; ?>
    <a class="chip<?= $f === $k ? ' ativo' : '' ?>" href="avaliacoes.php?f=<?= $k ?>"<?= $f === $k ? ' aria-current="true"' : '' ?>><?= e($rot) ?> <span class="badge rounded-pill text-bg-light"><?= $n ?></span></a>
  <?php endforeach; ?>
</div>

<?php if (!$lista): ?>
  <div class="cardx text-center text-secondary py-5"><?= coracao_svg(0, 'av-vazio') ?>
    <p class="mt-2 mb-1"><?= $total ? 'Nenhuma avaliação aqui.' : 'Ainda não chegou nenhuma avaliação.' ?></p>
    <p class="small mb-0">Depois que o pedido fica como <b>Entregue</b>, a cliente pode avaliar pelo acompanhamento do pedido. Em Pedidos, o menu do WhatsApp tem <b>Pedir avaliação</b>.</p></div>
<?php else: ?>
<div class="av-lista">
  <?php foreach ($lista as $a): ?>
  <article class="cardx av-card" id="av-<?= (int)$a['id'] ?>">
    <div class="av-topo">
      <?php if ($a['foto']): ?><a class="av-foto" href="arte.php?aval=<?= (int)$a['id'] ?>" target="_blank" rel="noopener" aria-label="Ver a foto enviada por <?= e($a['cliente_nome']) ?>"><img src="arte.php?aval=<?= (int)$a['id'] ?>&amp;mini=1" alt="Foto enviada por <?= e($a['cliente_nome']) ?>" loading="lazy"></a><?php endif; ?>
      <div class="flex-grow-1 min-w-0">
        <div class="d-flex flex-wrap align-items-center gap-2"><?= coracoes_html((float)$a['nota']) ?><span class="selo <?= $selo[$a['status']] ?? 'selo-neutro' ?>"><?= e(AVAL_STATUS[$a['status']] ?? $a['status']) ?></span></div>
        <div class="av-quem"><b><?= e($a['cliente_nome']) ?></b> <span class="text-secondary">(na loja: <?= e($a['nome_publico']) ?>)</span> · <?= e(date('d/m/Y H:i', strtotime((string)$a['criado_em']))) ?></div>
        <div class="small text-secondary"><?= e($a['produto_nome']) ?> · <a href="pedido_detalhe.php?id=<?= (int)$a['pedido_id'] ?>">pedido nº <?= (int)$a['pedido_id'] ?></a></div>
      </div>
    </div>
    <?php if (trim((string)$a['texto']) !== ''): ?><p class="av-texto">“<?= e($a['texto']) ?>”</p><?php else: ?><p class="av-texto text-secondary small">Sem comentário.</p><?php endif; ?>
    <?php if ($a['resposta']): ?><div class="av-resposta"><b>Sua resposta:</b> <?= e($a['resposta']) ?></div><?php endif; ?>
    <div class="av-acoes">
      <?php if (in_array($a['status'], ['Pendente', 'Oculta'], true)): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="publicar"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="f" value="<?= e($f) ?>"><button class="btn btn-primary btn-sm"><i class="bi bi-check-lg" aria-hidden="true"></i> Publicar na loja</button></form>
      <?php endif; ?>
      <?php if (in_array($a['status'], ['Pendente', 'Publicada'], true)): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="ocultar"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="f" value="<?= e($f) ?>"><button class="btn btn-outline-secondary btn-sm"><i class="bi bi-eye-slash" aria-hidden="true"></i> <?= $a['status'] === 'Publicada' ? 'Tirar da loja' : 'Não publicar' ?></button></form>
      <?php endif; ?>
      <?php if ($a['status'] === 'Privada'): ?><span class="small text-secondary"><i class="bi bi-lock" aria-hidden="true"></i> A cliente não autorizou mostrar na loja.</span><?php endif; ?>
      <details class="av-resp">
        <summary class="btn btn-outline-primary btn-sm"><i class="bi bi-reply" aria-hidden="true"></i> <?= $a['resposta'] ? 'Editar resposta' : 'Responder' ?></summary>
        <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="acao" value="responder"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="f" value="<?= e($f) ?>">
          <label class="form-label small mb-1" for="rs<?= (int)$a['id'] ?>">Resposta (aparece junto da avaliação na loja e no acompanhamento)</label>
          <textarea class="form-control" id="rs<?= (int)$a['id'] ?>" name="resposta" rows="2" maxlength="<?= AVAL_RESPOSTA_MAX ?>"><?= e((string)$a['resposta']) ?></textarea>
          <button class="btn btn-primary btn-sm mt-2">Salvar resposta</button></form>
      </details>
      <form method="post" class="ms-auto"><?= csrf_field() ?><input type="hidden" name="acao" value="excluir"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="f" value="<?= e($f) ?>"><button class="btn btn-outline-danger btn-sm" data-segurar="Segure para excluir" data-segurar-feito="Excluída">Excluir</button></form>
    </div>
  </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php page_end();
