<?php
// ACOMPANHAR PEDIDO (sem login): o cliente informa o número do pedido + o telefone usado no pedido.
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';
require __DIR__ . '/includes/webpush.php';
require __DIR__ . '/includes/mercadopago.php';

$loja = 'Rainha dos Personalizados';
$numero = (int)($_POST['numero'] ?? $_GET['n'] ?? 0);
$tel = post('telefone');
$erro = ''; $okMsg = ''; $o = null; $itens = []; $px = null; $pixMsg = ''; $pixErro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $loja = config_wa($pdo)['loja'];
        if (loja_limite_estourou($pdo, 'acompanhar', 10, 15)) {
            $erro = 'Muitas tentativas seguidas. Aguarde 15 minutos e tente de novo, ou fale conosco pelo WhatsApp.';
        } elseif ($numero < 1 || strlen(so_digitos($tel)) < 8) {
            $erro = 'Informe o número do pedido e o telefone que você usou ao fazer o pedido.';
        } else {
            $s = $pdo->prepare("SELECT p.id, p.cliente_nome, p.status, p.valor, p.desconto, p.data_entrega, p.criado_em, p.telefone_contato, p.entrega_tipo, p.arte_arquivo, p.arte_status, p.arte_visao, p.pgto_forma, p.pgto_status, c.telefone AS tel_cliente,
                COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago
                FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.id = ?");
            $s->execute([$numero]);
            $r = $s->fetch();
            if ($r && (tel_confere($tel, (string)$r['telefone_contato']) || tel_confere($tel, (string)$r['tel_cliente']))) {
                if ($r['pgto_forma'] === 'Pix') {   // Pix: confere no Mercado Pago (no máximo a cada 10 s) ou gera um novo, e lê de novo o pedido
                    try {
                        if (post('acao') === 'novo_pix' && $r['pgto_status'] !== 'Pago') {
                            if (loja_limite_estourou($pdo, 'pix', 8, 60)) $pixErro = 'Você pediu muitos Pix em pouco tempo. Aguarde alguns minutos ou fale conosco pelo WhatsApp.';
                            else { loja_limite_marcar($pdo, 'pix'); $g = mp_novo_pix($pdo, $numero); if ($g['ok']) $pixMsg = 'Pronto! Este é o seu Pix.'; else $pixErro = (string)$g['erro']; }
                        } elseif ($r['pgto_status'] === 'Aguardando') mp_conferir_pedido($pdo, $numero);
                        $s->execute([$numero]); $r = $s->fetch();
                    } catch (Throwable) { /* o acompanhamento continua funcionando sem o Pix */ }
                }
                if (post('acao') === 'aprovar' && $r['arte_arquivo'] && $r['arte_status'] === 'Enviada') {   // a cliente aprova a arte
                    $pdo->prepare("UPDATE pedidos SET arte_status='Aprovada' WHERE id=? AND arte_status='Enviada'")->execute([$numero]);
                    $r['arte_status'] = 'Aprovada'; $okMsg = 'Arte aprovada! Obrigada. Já podemos seguir com a produção.';
                }
                $o = $r;
                if ($r['pgto_forma'] === 'Pix') { try { $px = pix_do_pedido($pdo, $numero); } catch (Throwable) { $px = null; } }
                $q = $pdo->prepare('SELECT descricao, quantidade, valor_unit FROM pedido_itens WHERE pedido_id=? ORDER BY id');
                $q->execute([$numero]);
                $itens = $q->fetchAll();
            } else {
                loja_limite_marcar($pdo, 'acompanhar');   // só tentativas erradas contam
                $erro = 'Não encontramos um pedido com esse número e telefone. Confira os dados e tente de novo.';
            }
        }
    } catch (Throwable) { $erro = 'O acompanhamento está indisponível no momento. Tente novamente mais tarde.'; }
} else {
    try { $loja = config_wa($pdo)['loja']; } catch (Throwable) {}
}
try { $zapLoja = loja_whatsapp($pdo); $cfgE = loja_entrega_cfg($pdo); } catch (Throwable) { $zapLoja = ''; $cfgE = ['info_retirada' => '']; }
try { $vapid = $o ? (wp_chaves($pdo)['pub'] ?? '') : ''; } catch (Throwable) { $vapid = ''; }

loja_pagina_inicio('Acompanhar pedido · ' . $loja, '<meta name="robots" content="noindex">');
loja_cabecalho('acompanhar');
?>
<main class="container lj-main" style="max-width:640px">
  <h1 class="fs-3 fw-bold mb-1">Acompanhar pedido</h1>
  <p class="text-secondary">Digite o número do seu pedido e o telefone que você informou ao fazer o pedido.</p>

  <form method="post" class="cardx mb-3" id="formAcomp" autocomplete="on">
    <?= csrf_field() ?>
    <div class="row g-3">
      <div class="col-12 col-sm-5"><label class="form-label" for="aNum">Número do pedido</label><input class="form-control form-control-lg" id="aNum" name="numero" type="number" inputmode="numeric" min="1" value="<?= $numero > 0 ? (int)$numero : '' ?>" required></div>
      <div class="col-12 col-sm-7"><label class="form-label" for="aTel">Telefone (com DDD)</label><input class="form-control form-control-lg" id="aTel" name="telefone" type="tel" inputmode="tel" autocomplete="tel" placeholder="(98) 91234-5678" value="<?= e($tel) ?>" required></div>
    </div>
    <button class="btn btn-primary btn-lg w-100 mt-3"><i class="bi bi-search" aria-hidden="true"></i> Ver meu pedido</button>
    <div id="meus" class="mt-3" hidden><div class="form-text mb-1">Pedidos feitos neste aparelho:</div><div class="d-flex flex-wrap gap-2" id="meusLista"></div></div>
  </form>

  <?php if ($erro): ?><div class="alert alert-danger" role="alert"><?= e($erro) ?></div><?php endif; ?>

  <div id="resultado">
  <?php if ($o):
      $passo = LOJA_STATUS_PASSO[$o['status']] ?? 0;
      $rotulos = LOJA_PASSOS;
      if ($o['status'] === 'Aguardando retirada') $rotulos[3] = 'Aguardando retirada';
      elseif ($o['status'] === 'Saiu para entrega') $rotulos[3] = 'Saiu para entrega';
      $saldo = round((float)$o['valor'] - (float)$o['pago'], 2);
  ?>
  <section class="cardx" aria-labelledby="hPed" data-status="<?= e($o['status']) ?>" data-rotulo="<?= e($o['status'] === 'Novo' ? 'Recebido' : $o['status']) ?>" data-texto="<?= e(LOJA_STATUS_TEXTO[$o['status']] ?? '') ?>" data-numero="<?= (int)$o['id'] ?>" data-arte="<?= e(($o['arte_arquivo'] && in_array($o['arte_status'], ['Enviada', 'Aprovada'], true)) ? $o['arte_status'] . substr((string)$o['arte_arquivo'], 0, 8) : '') ?>">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
      <div><h2 class="fs-5 fw-bold mb-0" id="hPed">Pedido nº <?= (int)$o['id'] ?></h2><div class="small text-secondary">Feito em <?= dt(substr((string)$o['criado_em'], 0, 10)) ?> · <?= e(explode(' ', trim($o['cliente_nome']))[0]) ?></div></div>
      <span class="badge text-bg-<?= $o['status'] === 'Entregue' ? 'success' : 'primary' ?> fs-6"><?= e($o['status'] === 'Novo' ? 'Recebido' : $o['status']) ?></span>
    </div>
    <p class="mb-3" role="status"><?= e(LOJA_STATUS_TEXTO[$o['status']] ?? '') ?></p>
    <ol class="lj-trilha mb-4" aria-label="Etapas do pedido">
      <?php foreach ($rotulos as $n => $r): $cl = $n < $passo ? 'ok' : ($n === $passo ? 'ok atual' : ''); ?>
        <li class="<?= $cl ?>"<?= $n === $passo ? ' aria-current="step"' : '' ?>><span class="pt-n" aria-hidden="true"><?= $n < $passo || ($n === $passo && $o['status'] === 'Entregue') ? '<i class="bi bi-check-lg"></i>' : $n + 1 ?></span><div><b><?= e($r) ?></b><?= $n < $passo ? '<span class="visually-hidden"> (concluído)</span>' : '' ?></div></li>
      <?php endforeach; ?>
    </ol>
    <h3 class="fs-6 fw-bold">Itens</h3>
    <ul class="list-unstyled mb-3">
      <?php foreach ($itens as $i): ?><li class="d-flex justify-content-between gap-2 py-1 border-bottom"><span><?= (int)$i['quantidade'] ?>× <?= e($i['descricao']) ?></span><span class="text-nowrap"><?= $i['valor_unit'] > 0 ? brl($i['quantidade'] * $i['valor_unit']) : 'a combinar' ?></span></li><?php endforeach; ?>
    </ul>
    <dl class="row mb-0 small">
      <?php if ($o['desconto'] > 0): ?><dt class="col-6 col-sm-4">Desconto</dt><dd class="col-6 col-sm-8 mb-1 text-success">-<?= brl($o['desconto']) ?></dd><?php endif; ?>
      <dt class="col-6 col-sm-4">Total</dt><dd class="col-6 col-sm-8 mb-1"><?= $o['valor'] > 0 ? '<b>' . brl($o['valor']) . '</b>' : 'a combinar' ?></dd>
      <?php if ($o['valor'] > 0 && $o['pago'] > 0): ?><dt class="col-6 col-sm-4">Já pago</dt><dd class="col-6 col-sm-8 mb-1"><?= brl($o['pago']) ?></dd>
        <dt class="col-6 col-sm-4">Falta pagar</dt><dd class="col-6 col-sm-8 mb-1"><?= $saldo > 0 ? '<b>' . brl($saldo) . '</b>' : 'nada, está tudo pago' ?></dd><?php endif; ?>
      <?php if ($o['entrega_tipo']): ?><dt class="col-6 col-sm-4">Entrega</dt><dd class="col-6 col-sm-8 mb-1"><?= $o['entrega_tipo'] === 'Delivery' ? 'Delivery (entregamos no seu endereço)' : 'Retirada na loja' ?><?= $o['entrega_tipo'] === 'Retirada' && !empty($cfgE['info_retirada']) ? '<br><span class="text-secondary">' . e($cfgE['info_retirada']) . '</span>' : '' ?></dd><?php endif; ?>
      <dt class="col-6 col-sm-4">Previsão</dt><dd class="col-6 col-sm-8 mb-0"><?= $o['data_entrega'] ? dt($o['data_entrega']) : 'a combinar' ?></dd>
    </dl>
    <?php if ($zapLoja !== ''): ?><a class="btn btn-success w-100 mt-3" href="<?= e(wa_link($zapLoja, 'Olá! Gostaria de falar sobre o meu pedido nº ' . (int)$o['id'] . '.')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Falar sobre este pedido</a><?php endif; ?>
  </section>
  <?php if ($o['pgto_forma'] === 'Pix'):
      $stPix = $px ? ($px['status'] === 'Aguardando' && pix_vencido($px) ? 'Expirado' : $px['status']) : ((string)$o['pgto_status'] ?: 'Erro');
      $corPix = $stPix === 'Pago' ? 'success' : ($stPix === 'Aguardando' ? 'warning' : 'secondary');
      $imgPix = $px ? pix_img_src($px) : '';
  ?>
  <section class="cardx mt-3" id="secPix" aria-labelledby="hPix" data-pix="<?= e($stPix) ?>">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
      <h3 class="fs-6 fw-bold mb-0" id="hPix"><i class="bi bi-qr-code" aria-hidden="true"></i> Pagamento por Pix</h3>
      <span class="badge text-bg-<?= $corPix ?>"><?= e(PIX_ROTULO[$stPix] ?? $stPix) ?></span>
    </div>
    <?php if ($pixMsg): ?><div class="alert alert-success py-2" role="status"><?= e($pixMsg) ?></div><?php endif; ?>
    <?php if ($pixErro): ?><div class="alert alert-danger py-2" role="alert"><?= e($pixErro) ?></div><?php endif; ?>
    <?php if ($stPix === 'Pago'): ?>
      <p class="mb-0"><i class="bi bi-check-circle-fill text-success" aria-hidden="true"></i> <b>Pagamento confirmado!</b> Recebemos o seu Pix<?= $px ? ' de ' . brl($px['valor']) : '' ?><?= $px && $px['pago_em'] ? ' em ' . date('d/m/Y', strtotime((string)$px['pago_em'])) . ' às ' . date('H:i', strtotime((string)$px['pago_em'])) : '' ?>. Obrigada!</p>
    <?php elseif ($stPix === 'Aguardando' && $px): ?>
      <p class="small text-secondary mb-2">Abra o app do seu banco, escolha <b>Pix</b> e pague de <b><?= brl($px['valor']) ?></b> com o QR Code ou com o código copiado. Vale até <b><?= date('d/m H:i', strtotime((string)$px['expira'])) ?></b>. Esta página confirma sozinha quando o pagamento cair.</p>
      <?php if ($imgPix): ?><div class="text-center"><img class="lj-pix-qr" src="<?= e($imgPix) ?>" alt="QR Code do Pix" width="240" height="240"></div><?php endif; ?>
      <label class="form-label small mt-2 mb-1" for="pixCopia">Pix copia e cola</label>
      <div class="input-group"><input class="form-control lj-pix-cod" id="pixCopia" value="<?= e($px['qr']) ?>" readonly><button type="button" class="btn btn-primary" data-copiar="pixCopia"><i class="bi bi-clipboard" aria-hidden="true"></i> Copiar</button></div>
      <?php if ($px['url']): ?><a class="small d-inline-block mt-2" href="<?= e($px['url']) ?>" target="_blank" rel="noopener">Abrir a página do Pix no Mercado Pago</a><?php endif; ?>
    <?php else: ?>
      <p class="small text-secondary mb-2"><?= $stPix === 'Expirado' ? 'O prazo deste Pix acabou. Se você ainda não pagou, gere um novo. Se já pagou, aguarde um instante: a confirmação pode demorar um pouco.' : ($stPix === 'Erro' ? 'Não foi possível gerar o Pix quando você fez o pedido. Toque abaixo para tentar de novo.' : 'Este Pix não está mais valendo. Gere um novo para pagar.') ?></p>
      <?php if (pedido_saldo($pdo, (int)$o['id']) >= PIX_MINIMO && mp_cfg($pdo)['pronto']): ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="novo_pix"><input type="hidden" name="numero" value="<?= (int)$o['id'] ?>"><input type="hidden" name="telefone" value="<?= e($tel) ?>">
        <button class="btn btn-primary"><i class="bi bi-qr-code" aria-hidden="true"></i> Gerar novo Pix</button></form>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <?php
    $temArte = $o['arte_arquivo'] && in_array($o['arte_status'], ['Enviada', 'Aprovada'], true);
    if ($temArte):
        $urlArte = 'arte_publica.php?f=' . rawurlencode($o['arte_arquivo']) . '&g=1';
        $em3d = isset(LOJA_VISOES[$o['arte_visao']]) && $o['arte_visao'] !== 'foto';
  ?>
  <section class="cardx mt-3" id="secArte" aria-labelledby="hArte">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
      <h3 class="fs-6 fw-bold mb-0" id="hArte"><i class="bi bi-palette" aria-hidden="true"></i> Arte do seu pedido</h3>
      <?= $o['arte_status'] === 'Aprovada' ? '<span class="badge text-bg-success"><i class="bi bi-check-lg" aria-hidden="true"></i> Arte aprovada</span>' : '<span class="badge text-bg-warning">Aguardando a sua aprovação</span>' ?>
    </div>
    <?php if ($okMsg): ?><div class="alert alert-success py-2" role="status"><?= e($okMsg) ?></div><?php endif; ?>
    <p class="small text-secondary mb-2"><?= $o['arte_status'] === 'Aprovada' ? 'Você aprovou esta arte. Se precisar de qualquer ajuste, fale com a gente.' : 'Veja com atenção: nome, cores e textos. Se estiver tudo certo, toque em “Aprovar arte”. Se quiser mudar algo, toque em “Pedir ajuste”.' ?></p>
    <button type="button" class="lj-arte-img" data-ampliar="<?= e($urlArte) ?>" aria-label="Ampliar a arte do pedido"><img src="<?= e($urlArte) ?>" alt="Arte do pedido nº <?= (int)$o['id'] ?>" loading="lazy"></button>
    <div class="d-flex flex-wrap gap-2 mt-3">
      <?php if ($em3d): ?><button type="button" class="btn btn-primary" data-ver3d data-src="<?= e($urlArte) ?>" data-modelo="<?= e($o['arte_visao']) ?>"><i class="bi bi-badge-3d" aria-hidden="true"></i> Ver em 3D</button><?php endif; ?>
      <?php if ($o['arte_status'] === 'Enviada'): ?>
        <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="acao" value="aprovar"><input type="hidden" name="numero" value="<?= (int)$o['id'] ?>"><input type="hidden" name="telefone" value="<?= e($tel) ?>">
          <button class="btn btn-success"><i class="bi bi-check-circle" aria-hidden="true"></i> Aprovar arte</button></form>
        <?php if ($zapLoja !== ''): ?><a class="btn btn-outline-secondary" href="<?= e(wa_link($zapLoja, 'Olá! Sobre a arte do meu pedido nº ' . (int)$o['id'] . ': gostaria de pedir um ajuste. ')) ?>" target="_blank" rel="noopener"><i class="bi bi-chat-dots" aria-hidden="true"></i> Pedir ajuste</a><?php endif; ?>
      <?php endif; ?>
    </div>
    <?php if ($em3d): ?><div class="form-text mt-2">A visão em 3D é uma simulação para você imaginar o resultado. Pode haver pequenas diferenças no produto final.</div><?php endif; ?>
  </section>
  <?php endif; ?>
  <?php endif; ?>
  </div>
  <?php if ($o && $o['status'] !== 'Entregue'): ?>
  <div class="cardx mt-3" id="avisosBox">
    <div class="alert alert-success py-2 mb-2" id="mudou" role="status" hidden></div>
    <div class="d-flex flex-wrap align-items-center gap-2">
      <i class="bi bi-bell fs-5" style="color:var(--pri)" aria-hidden="true"></i>
      <div class="flex-grow-1 small" id="notifInfo">Esta página se atualiza sozinha enquanto estiver aberta.</div>
      <button type="button" class="btn btn-outline-primary btn-sm" id="btnNotif" hidden><i class="bi bi-bell-fill" aria-hidden="true"></i> Avisar quando mudar</button>
    </div>
  </div>
  <?php endif; ?>
  <p class="text-center mt-4"><a href="loja.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar para a loja</a></p>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Copiar o Pix "copia e cola" (delegado: continua funcionando quando a área do pedido se atualiza sozinha)
document.addEventListener('click', async ev => {
  const b = ev.target.closest('[data-copiar]'); if (!b) return;
  const campo = document.getElementById(b.dataset.copiar); if (!campo) return;
  try { await navigator.clipboard.writeText(campo.value); } catch (e) { campo.select(); try { document.execCommand('copy'); } catch (e2) {} }
  const antes = b.innerHTML; b.innerHTML = '<i class="bi bi-check-lg" aria-hidden="true"></i> Copiado'; setTimeout(() => { b.innerHTML = antes; }, 2000);
});
</script>
<script>
// Pedidos feitos neste aparelho: toque para preencher (o telefone só fica guardado neste navegador)
(() => {
  try {
    const l = JSON.parse(localStorage.getItem('rainha_pedidos') || '[]'); if (!l.length) return;
    const box = document.getElementById('meusLista'); document.getElementById('meus').hidden = false;
    l.forEach(p => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-outline-primary btn-sm'; b.textContent = 'Pedido nº ' + p.n;
      b.onclick = () => { document.getElementById('aNum').value = p.n; document.getElementById('aTel').value = p.t; document.getElementById('formAcomp').submit(); }; box.appendChild(b); });
  } catch (e) {}
})();
</script>
<?php if ($o): ?>
<!-- Arte ampliada / em 3D (fica fora da área que se atualiza sozinha) -->
<div class="modal fade" id="mArte" tabindex="-1" aria-labelledby="mArteT" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable modal-fullscreen-sm-down"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="mArteT">Arte do pedido</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
    <div class="modal-body">
      <div id="arteImgBox" class="text-center"><img id="arteGrande" class="img-fluid" alt="Arte do pedido ampliada"></div>
      <div id="arte3dBox" hidden>
        <div id="cena3d" class="rounded-3 overflow-hidden" style="height:min(60vh,440px);background:#fdeeea;touch-action:none" role="img" aria-label="Simulação em 3D da arte no produto. Arraste para girar."></div>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
          <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="auto3d" checked><label class="form-check-label" for="auto3d">Girar sozinho</label></div>
          <div class="form-text mb-0" id="msg3d" role="status">Arraste para girar o produto.</div>
        </div>
      </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button></div>
  </div></div>
</div>
<script>
// Arte: ampliar a imagem ou ver em 3D (o 3D só é carregado quando a cliente toca em "Ver em 3D")
(() => {
  const $ = id => document.getElementById(id), modal = $('mArte'), M = new bootstrap.Modal(modal);
  let mock = null, abrindo = false;
  const carregarScript = src => new Promise((ok, no) => { if (window.RainhaMockup3D) return ok(); const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = () => no(new Error('Não consegui carregar o 3D.')); document.head.append(s); });
  const fechar3d = () => { if (mock) { try { mock.destruir(); } catch (e) {} mock = null; } };
  modal.addEventListener('hidden.bs.modal', fechar3d);
  $('auto3d').onchange = () => mock && mock.girarSozinho($('auto3d').checked);
  document.addEventListener('click', async ev => {
    const a = ev.target.closest('[data-ampliar]');
    if (a) { fechar3d(); $('arteGrande').src = a.dataset.ampliar; $('arteImgBox').hidden = false; $('arte3dBox').hidden = true; $('mArteT').textContent = 'Arte do pedido'; M.show(); return; }
    const b = ev.target.closest('[data-ver3d]');
    if (!b || abrindo) return;
    abrindo = true; fechar3d();
    $('arteGrande').src = b.dataset.src; $('mArteT').textContent = 'Sua arte em 3D';
    $('arteImgBox').hidden = true; $('arte3dBox').hidden = false; $('msg3d').textContent = 'Carregando o 3D…';
    M.show();
    try {
      const c = document.createElement('canvas');
      if (!(c.getContext('webgl2') || c.getContext('webgl'))) throw new Error('Este aparelho não liberou o 3D.');
      await carregarScript('assets/mockup3d.bundle.js');
      await new Promise(r => { if (modal.classList.contains('show')) setTimeout(r, 250); else modal.addEventListener('shown.bs.modal', () => setTimeout(r, 100), {once: true}); });
      mock = await window.RainhaMockup3D.criarMockup($('cena3d'), {src: b.dataset.src, modelo: b.dataset.modelo, cor: '#ffffff'});
      mock.girarSozinho($('auto3d').checked); $('msg3d').textContent = 'Arraste para girar o produto.';
    } catch (e) {   // sem 3D: mostra a imagem
      $('arteImgBox').hidden = false; $('arte3dBox').hidden = true; $('mArteT').textContent = 'Arte do pedido';
    }
    abrindo = false;
  });
})();
</script>
<?php endif; ?>
<?php if ($o && $o['status'] !== 'Entregue'): ?>
<script>
// Avisos: a página se atualiza sozinha (30 s) e, se a cliente ativar, recebe notificação push do navegador mesmo com a página fechada
(() => {
  const box = document.getElementById('resultado'), form = document.getElementById('formAcomp');
  let sec = box.querySelector('[data-status]'); if (!sec) return;
  const pixDe = r => { const x = r.querySelector('#secPix'); return x ? x.dataset.pix : ''; };
  let status = sec.dataset.status, arte = sec.dataset.arte || '', pix = pixDe(box), tentativas = 0, parar = false;
  const dados = new FormData(form);                       // número + telefone (+ token) do momento em que a página abriu
  const VAPID = <?= json_encode($vapid) ?>;
  const btn = document.getElementById('btnNotif'), info = document.getElementById('notifInfo'), mudou = document.getElementById('mudou');
  const temNotif = 'Notification' in window;
  const sw = ('serviceWorker' in navigator) ? navigator.serviceWorker.register('assets/loja-sw.js').catch(() => null) : Promise.resolve(null);
  let pushOk = false;

  const b64ParaBytes = s => { const p = '='.repeat((4 - s.length % 4) % 4), r = atob((s + p).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(r, c => c.charCodeAt(0)); };
  // O service worker fica em assets/, fora do "escopo" desta página: por isso espera ele ativar em vez de usar serviceWorker.ready
  async function swPronto() {
    const reg = await sw; if (!reg) return null;
    if (reg.active) return reg;
    const w = reg.installing || reg.waiting; if (!w) return null;
    return new Promise(res => { const t = setTimeout(() => res(null), 5000); w.addEventListener('statechange', () => { if (w.state === 'activated') { clearTimeout(t); res(reg); } }); });
  }
  function estadoAvisos() {
    if (!temNotif) { btn.hidden = true; info.textContent = 'Este navegador não permite notificações. A página continua se atualizando sozinha enquanto estiver aberta.'; return; }
    const p = Notification.permission;
    btn.hidden = p !== 'default';
    if (p === 'granted') info.textContent = pushOk ? 'Avisos ativados neste aparelho: você recebe uma notificação quando o status mudar ou a arte ficar pronta, mesmo com esta página fechada.' : 'Avisos ligados: você recebe uma notificação enquanto esta página estiver aberta.';
    else if (p === 'denied') info.textContent = 'As notificações estão bloqueadas neste navegador. A página continua se atualizando sozinha enquanto estiver aberta.';
  }
  async function inscrever() {                            // registra este aparelho no servidor (push de verdade)
    if (!VAPID || !('PushManager' in window)) return;
    try {
      const reg = await swPronto(); if (!reg) return;
      const sub = (await reg.pushManager.getSubscription()) || await reg.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: b64ParaBytes(VAPID)});
      const fd = new FormData(); fd.set('csrf', dados.get('csrf')); fd.set('numero', dados.get('numero')); fd.set('telefone', dados.get('telefone')); fd.set('sub', JSON.stringify(sub));
      const r = await fetch('push_inscrever.php', {method: 'POST', body: fd, credentials: 'same-origin'});
      pushOk = r.ok && (await r.json()).ok === true;
    } catch (e) { pushOk = false; }
    estadoAvisos();
  }
  btn.onclick = async () => { try { await Notification.requestPermission(); } catch (e) {} estadoAvisos(); if (temNotif && Notification.permission === 'granted') inscrever(); };
  estadoAvisos();
  if (temNotif && Notification.permission === 'granted') inscrever();

  async function notificar(titulo, corpo) {              // aviso com a página aberta (com push ligado, o mesmo "tag" evita aviso repetido)
    if (!temNotif || Notification.permission !== 'granted') return;
    const op = {body: corpo, icon: 'icons/icon-192.png', badge: 'icons/favicon-32.png', tag: 'pedido-' + sec.dataset.numero, data: {url: location.href}};
    try { const reg = await swPronto(); if (reg && reg.showNotification) { await reg.showNotification(titulo, op); return; } } catch (e) {}
    try { new Notification(titulo, op); } catch (e) {}
  }
  async function conferir() {
    if (parar || ++tentativas > 360) return;              // para depois de ~3 horas com a página aberta
    try {
      const r = await fetch(location.pathname, {method: 'POST', body: dados, credentials: 'same-origin', headers: {'Accept': 'text/html'}});
      if (!r.ok) { if (r.status === 419) parar = true; return; }
      const doc = new DOMParser().parseFromString(await r.text(), 'text/html');
      const novo = doc.querySelector('#resultado [data-status]');
      if (novo && (novo.dataset.status !== status || (novo.dataset.arte || '') !== arte || pixDe(doc) !== pix)) {
        const statusMudou = novo.dataset.status !== status, pixNovo = pixDe(doc), pagou = pixNovo === 'Pago' && pix !== 'Pago';
        status = novo.dataset.status; arte = novo.dataset.arte || ''; pix = pixNovo;
        box.innerHTML = doc.getElementById('resultado').innerHTML; sec = box.querySelector('[data-status]');
        const msg = pagou ? 'Pagamento confirmado! Recebemos o seu Pix. Obrigada!' : statusMudou ? 'Novidade no seu pedido: ' + sec.dataset.rotulo + '. ' + sec.dataset.texto : (arte.startsWith('Enviada') ? 'Sua arte está pronta! Veja abaixo e aprove.' : 'Seu pedido foi atualizado.');
        mudou.textContent = msg; mudou.hidden = false;
        if (pagou) notificar('Pedido nº ' + sec.dataset.numero + ': pagamento confirmado!', 'Recebemos o seu Pix. Obrigada!');
        else notificar(statusMudou ? 'Pedido nº ' + sec.dataset.numero + ': ' + sec.dataset.rotulo : 'Pedido nº ' + sec.dataset.numero + ': sua arte está pronta!', statusMudou ? sec.dataset.texto : 'Toque para ver e aprovar.');
        if (status === 'Entregue') parar = true;
      }
    } catch (e) { /* sem internet agora: tenta de novo no próximo ciclo */ }
    if (!parar) setTimeout(conferir, 30000);
  }
  setTimeout(conferir, 30000);
})();
</script>
<?php endif; ?>
</body>
</html>
