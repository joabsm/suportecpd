<?php
function nav_itens(): array {
    return [
        'Principal' => ['index' => ['house', 'Início'], 'orcamentos' => ['file-earmark-text', 'Orçamentos'], 'pedidos' => ['clipboard-check', 'Pedidos'], 'cancelados' => ['x-circle', 'Cancelados'], 'vendas' => ['cart3', 'Vendas'], 'clientes' => ['people', 'Clientes'], 'produtos' => ['box-seam', 'Produtos'], 'scanner' => ['upc-scan', 'Scanner'], 'fornecedores' => ['truck', 'Fornecedores'], 'catalogo' => ['shop', 'Minha loja'], 'avaliacoes' => ['heart', 'Avaliações'], 'mockup' => ['badge-3d', 'Mockup 3D']],
        'Financeiro' => ['despesas' => ['wallet2', 'Despesas'], 'fluxo' => ['cash-stack', 'Fluxo de caixa'], 'transacoes' => ['arrow-left-right', 'Transações'], 'relatorios' => ['bar-chart-line', 'Relatórios'], 'metas' => ['bullseye', 'Metas de vendas']],
        'Sistema' => ['configuracoes' => ['gear', 'Configurações']],
    ];
}
/** Quantos pedidos feitos pelo site ainda estão como "Novo" (aviso no menu). Guarda o resultado na requisição. */
function pedidos_site_novos(): int {
    static $n = null;
    if ($n !== null) return $n;
    global $pdo;
    try { $n = (int)$pdo->query("SELECT COUNT(*) FROM pedidos WHERE origem='Site' AND status='Novo'")->fetchColumn(); } catch (Throwable) { $n = 0; }
    return $n;
}
/** Quantas avaliações autorizadas pela cliente esperam a aprovação da Rainha. */
function avaliacoes_pendentes(): int {
    static $n = null;
    if ($n !== null) return $n;
    global $pdo;
    try { $n = (int)$pdo->query("SELECT COUNT(*) FROM avaliacoes WHERE status = 'Pendente'")->fetchColumn(); } catch (Throwable) { $n = 0; }
    return $n;
}
/** Quantos pedidos têm um pedido de cancelamento da cliente esperando a resposta da Rainha (aviso vermelho no menu). */
function pedidos_cancel_pendentes(): int {
    static $n = null;
    if ($n !== null) return $n;
    global $pdo;
    try { $n = (int)$pdo->query("SELECT COUNT(*) FROM pedidos WHERE cancel_pedido_em IS NOT NULL AND status <> 'Cancelado'")->fetchColumn(); } catch (Throwable) { $n = 0; }
    return $n;
}
/** Miniatura de perfil do cliente: a foto, ou as iniciais num círculo colorido. */
function cli_avatar(array $c, int $px = 40): string {
    $nome = trim((string)($c['nome'] ?? $c['cliente_nome'] ?? ''));
    $st = 'width:' . $px . 'px;height:' . $px . 'px;font-size:' . round($px * .4) . 'px';
    if (!empty($c['foto'])) return '<img class="av" style="' . $st . '" src="arte.php?cliente=' . (int)$c['id'] . '&mini=1&v=' . substr((string)$c['foto'], 0, 8) . '" alt="" loading="lazy">';
    $ini = '';
    foreach (array_slice(preg_split('/\s+/u', $nome, -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $w) $ini .= mb_strtoupper(mb_substr($w, 0, 1));
    return '<span class="av av-ini" style="' . $st . ';--h:' . (crc32($nome) % 360) . '" aria-hidden="true">' . e($ini ?: '?') . '</span>';
}
/** Abas de Configurações: mensagens, backup, atualizações e conta ficam todas aqui dentro. */
function config_abas(string $ativa): void {
    $abas = ['configuracoes' => ['sliders', 'Geral'], 'mensagens' => ['chat-dots', 'Mensagens'], 'backup' => ['cloud-arrow-down', 'Backup'], 'atualizar' => ['arrow-repeat', 'Atualizações'], 'conta' => ['person-gear', 'Minha conta']];
    echo '<nav class="cfg-abas" aria-label="Seções de Configurações">';
    foreach ($abas as $f => [$ico, $txt]) echo '<a href="' . $f . '.php"' . ($f === $ativa ? ' class="on" aria-current="page"' : '') . '><i class="bi bi-' . $ico . '" aria-hidden="true"></i><span>' . $txt . '</span></a>';
    echo '</nav>';
}
function versao_sistema(): string {
    static $v = null;
    if ($v === null) $v = is_file(__DIR__ . '/../VERSION') ? trim((string)file_get_contents(__DIR__ . '/../VERSION')) : '';
    return $v;
}
/** Coroa dourada da marca (mesma da loja online). */
function adm_coroa(string $cls = 'coroa'): string {
    return '<svg class="' . $cls . '" viewBox="0 0 64 64" aria-hidden="true"><path d="M8 44 L14 20 L26 34 L32 14 L38 34 L50 20 L56 44 Z" fill="#c9a227"/><rect x="8" y="46" width="48" height="7" rx="3" fill="#c9a227"/><circle cx="14" cy="17" r="4" fill="#c9a227"/><circle cx="32" cy="11" r="4.5" fill="#c9a227"/><circle cx="50" cy="17" r="4" fill="#c9a227"/><path d="M32 41c-3.2-3.4-8-1.2-8 2.2 0 3 4.4 5.4 8 7.8 3.6-2.4 8-4.8 8-7.8 0-3.4-4.8-5.6-8-2.2z" fill="#e75480" transform="translate(0,-6) scale(.92) translate(2.8,3)"/></svg>';
}
function adm_logo(string $href = 'index.php'): string {
    return '<a class="adm-logo" href="' . $href . '" aria-label="Rainha dos Personalizados, início do sistema">' . adm_coroa() . '<span><span class="adm-logo-nome">Rainha</span><span class="adm-logo-sub">DOS PERSONALIZADOS</span></span></a>';
}
/** Avisos do sino: o que precisa da atenção da Rainha agora. */
function adm_avisos(): array {
    static $av = null;
    if ($av !== null) return $av;
    global $pdo; $av = [];
    try {
        foreach ($pdo->query("SELECT id, cliente_nome FROM pedidos WHERE cancel_pedido_em IS NOT NULL AND status <> 'Cancelado' ORDER BY cancel_pedido_em LIMIT 5") as $r)
            $av[] = ['ico' => 'exclamation-octagon', 'cor' => 'perigo', 'titulo' => 'Cancelamento solicitado · Pedido nº ' . $r['id'], 'texto' => $r['cliente_nome'] . ' pediu para cancelar. Aceite ou recuse.', 'href' => 'pedidos.php#ped-' . $r['id']];
    } catch (Throwable) {}
    if (($na = avaliacoes_pendentes()) > 0) $av[] = ['ico' => 'heart', 'cor' => 'pago', 'titulo' => $na === 1 ? '1 avaliação para aprovar' : $na . ' avaliações para aprovar', 'texto' => 'Confira e publique na loja.', 'href' => 'avaliacoes.php?f=aprovar'];
    if (($n = pedidos_site_novos()) > 0) $av[] = ['ico' => 'shop', 'cor' => 'site', 'titulo' => $n === 1 ? 'Pedido novo do site' : $n . ' pedidos novos do site', 'texto' => 'Confira os detalhes e o valor com a cliente.', 'href' => 'pedidos.php?filtro=site'];
    try {
        $nb = (int)$pdo->query('SELECT COUNT(*) FROM produtos WHERE estoque <= 5')->fetchColumn();
        if ($nb > 0) $av[] = ['ico' => 'box-seam', 'cor' => 'ouro', 'titulo' => $nb === 1 ? '1 produto com estoque baixo' : $nb . ' produtos com estoque baixo', 'texto' => 'Hora de repor o estoque.', 'href' => 'index.php#estoque'];
    } catch (Throwable) {}
    return $av;
}
function adm_loja_aberta(): ?bool {
    global $pdo;
    try { require_once __DIR__ . '/whats.php'; return config_get($pdo, 'loja_ativa', '0') === '1'; } catch (Throwable) { return null; }
}
function nav_html(string $ativo, bool $grade = false): void {
    foreach (nav_itens() as $secao => $itens) {
        if (!$grade) echo '<div class="nv-sec">' . e($secao) . '</div>';
        foreach ($itens as $f => [$ico, $txt]) {
            $n = $f === 'pedidos' ? pedidos_site_novos() : ($f === 'avaliacoes' ? avaliacoes_pendentes() : 0);
            $nc = $f === 'pedidos' ? pedidos_cancel_pendentes() : 0;
            echo '<a class="nv" href="' . $f . '.php"' . ($f === $ativo ? ' aria-current="page"' : '') . '><i class="bi bi-' . $ico . '" aria-hidden="true"></i><span>' . $txt . '</span>'
                . ($nc ? '<span class="nv-alerta" title="Cliente pediu cancelamento">' . $nc . '<span class="visually-hidden"> pedido(s) com cancelamento solicitado</span></span>' : '')
                . ($n ? '<span class="nv-alerta site' . ($nc ? ' ms-1' : '') . '" title="' . ($f === 'avaliacoes' ? 'Avaliações para aprovar' : 'Pedidos novos feitos pelo site') . '">' . $n . '<span class="visually-hidden">' . ($f === 'avaliacoes' ? ' avaliação(ões) para aprovar' : ' pedido(s) novo(s) do site') . '</span></span>' : '') . '</a>';
        }
    }
}
function nav_rodape(): void {
    $nome = $_SESSION['user']['nome'] ?? 'Rainha';
    echo '<div class="adm-side-rodape">';
    echo '<button type="button" class="nv" data-instalar hidden><i class="bi bi-phone" aria-hidden="true"></i><span>Instalar aplicativo</span></button>';
    echo '<div class="px-2"><b>' . e(explode(' ', trim($nome))[0]) . '</b> · administradora</div>';
    if (versao_sistema() !== '') echo '<div class="px-2 small">Versão ' . e(versao_sistema()) . '</div>';
    echo '<form method="post" action="logout.php" class="mt-1">' . csrf_field() . '<button class="nv"><i class="bi bi-box-arrow-right" aria-hidden="true"></i><span>Sair</span></button></form>';
    echo '</div>';
}
function page_start(string $title, string $active): void {
    $GLOBALS['ativo'] = $active;
    $v = e(versao_sistema() ?: '1');
    $avisos = adm_avisos();
    $loja = adm_loja_aberta();
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#fff8f3">
<meta name="color-scheme" content="light">
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" type="image/png" sizes="32x32" href="icons/favicon-32.png">
<link rel="apple-touch-icon" href="icons/apple-touch-icon.png">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Rainha">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<title><?= e($title) ?> · Rainha dos Personalizados</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Great+Vibes&family=Nunito+Sans:opsz,wght@6..12,400;6..12,600;6..12,700;6..12,800&family=Nunito:wght@700;800;900&display=swap" rel="stylesheet">
<link href="assets/style.css?v=<?= $v ?>" rel="stylesheet">
</head>
<?php $nov = [0, 0, 0]; global $pdo;
  try { $nov[0] = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM pedidos WHERE origem = 'Site'")->fetchColumn(); $nov[1] = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM pedido_pagamentos WHERE mp_pagamento IS NOT NULL OR mp_order IS NOT NULL')->fetchColumn(); } catch (Throwable) {}
  try { $nov[2] = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM painel_eventos')->fetchColumn(); } catch (Throwable) {} ?>
<body class="adm adm-<?= e($active) ?>" data-novidades="<?= implode(',', $nov) ?>">
<a class="visually-hidden-focusable adm-pular" href="#conteudo">Pular para o conteúdo</a>
<div class="adm-shell">
<aside class="adm-side d-none d-lg-flex" aria-label="Menu do sistema">
  <?= adm_logo() ?>
  <nav class="navv" aria-label="Menu principal"><?php nav_html($active); ?></nav>
  <?php nav_rodape(); ?>
</aside>
<div class="adm-main">
<header class="adm-topo">
  <div class="adm-topo-logo d-lg-none"><?= adm_logo() ?></div>
  <div class="adm-busca" role="search">
    <i class="bi bi-search" aria-hidden="true"></i>
    <input type="search" id="buscaGlobal" placeholder="Buscar pedido, cliente, produto…" aria-label="Busca no sistema: pedido, cliente ou produto" autocomplete="off" aria-controls="buscaRes" aria-expanded="false">
    <div class="adm-busca-res" id="buscaRes" role="listbox" aria-label="Resultados da busca" hidden></div>
  </div>
  <?php if ($loja !== null): ?>
  <form method="post" action="catalogo.php" class="adm-loja-form">
    <?= csrf_field() ?><input type="hidden" name="acao" value="loja_alternar"><input type="hidden" name="voltar" value="<?= e(basename($_SERVER['SCRIPT_NAME'] ?? 'index.php')) ?>">
    <button class="interruptor" role="switch" aria-checked="<?= $loja ? 'true' : 'false' ?>" title="<?= $loja ? 'A loja online está recebendo pedidos. Toque para fechar.' : 'A loja online está fechada. Toque para abrir.' ?>"><span class="trilho" aria-hidden="true"></span><span class="rotulo-loja"><?= $loja ? 'Loja aberta' : 'Loja fechada' ?></span></button>
  </form>
  <?php endif; ?>
  <a class="btn btn-primary d-none d-md-inline-flex" href="pedidos.php?novo=1"><i class="bi bi-plus-lg" aria-hidden="true"></i> Novo pedido</a>
  <div class="dropdown">
    <button class="btn-sino" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Avisos<?= $avisos ? ': ' . count($avisos) . ' novos' : ': nenhum' ?>"><i class="bi bi-bell" aria-hidden="true"></i><?php if ($avisos): ?><span class="sino-n"><?= count($avisos) ?></span><?php endif; ?></button>
    <div class="dropdown-menu dropdown-menu-end adm-avisos">
      <div class="adm-avisos-cab">Avisos</div>
      <?php foreach ($avisos as $a): ?>
        <a class="aviso-item <?= e($a['cor']) ?>" href="<?= e($a['href']) ?>"><i class="bi bi-<?= e($a['ico']) ?> ico" aria-hidden="true"></i><span><b><?= e($a['titulo']) ?></b><span><?= e($a['texto']) ?></span></span><i class="bi bi-chevron-right seta" aria-hidden="true"></i></a>
      <?php endforeach; if (!$avisos): ?><p class="text-secondary small m-0 px-2 pb-2">Tudo em dia. Nenhum aviso agora. 🎉</p><?php endif; ?>
      <div class="adm-som" id="admSom">
        <div class="adm-avisos-cab mb-1"><i class="bi bi-volume-up" aria-hidden="true"></i> Som dos avisos <span class="fw-normal text-secondary">(neste aparelho)</span></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="somPedido"><label class="form-check-label" for="somPedido">Pedido novo do site</label></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="somPago"><label class="form-check-label" for="somPago">Pagamento confirmado (Pix ou cartão)</label></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="somCancel"><label class="form-check-label" for="somCancel">Cancelamento pela cliente</label></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="somArte"><label class="form-check-label" for="somArte">Arte aprovada ou avaliação nova</label></div>
        <div class="d-flex gap-2 align-items-center mt-2">
          <label class="visually-hidden" for="somTipo">Som do pedido novo</label>
          <select class="form-select form-select-sm" id="somTipo"><option value="sino">Sino (ding-dong)</option><option value="plim">Plim</option><option value="fanfarra">Fanfarra</option></select>
          <label class="visually-hidden" for="somVol">Volume</label>
          <input type="range" class="form-range" id="somVol" min="0.1" max="1" step="0.1" style="max-width:90px" aria-label="Volume">
        </div>
        <div class="d-flex gap-2 mt-2 flex-wrap">
          <button type="button" class="btn btn-outline-primary btn-sm" id="somTestar"><i class="bi bi-play-fill" aria-hidden="true"></i> Testar</button>
          <button type="button" class="btn btn-outline-secondary btn-sm" id="somNotif" hidden><i class="bi bi-window-stack" aria-hidden="true"></i> Avisar também na tela do computador</button>
        </div>
      </div>
    </div>
  </div>
</header>
<main id="conteudo" class="adm-conteudo">
<?php if (!empty($_SESSION['flash'])): [$m, $t] = $_SESSION['flash']; unset($_SESSION['flash']); ?>
  <div class="alert alert-<?= e($t) ?> alert-dismissible" role="alert"><?= e($m) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button></div>
<?php endif;
}
function page_end(): void {
    $a = $GLOBALS['ativo'] ?? '';
    $fin = in_array($a, ['fluxo', 'despesas', 'relatorios', 'metas', 'vendas'], true);
    $nPed = pedidos_site_novos() + pedidos_cancel_pendentes();
    $v = e(versao_sistema() ?: '1');
?>
</main>
</div>
</div>
<nav class="adm-bb d-lg-none" aria-label="Navegação do sistema">
  <a href="index.php"<?= $a === 'index' ? ' class="ativo" aria-current="page"' : '' ?>><i class="bi bi-house" aria-hidden="true"></i>Início</a>
  <a href="pedidos.php"<?= $a === 'pedidos' ? ' class="ativo" aria-current="page"' : '' ?>><i class="bi bi-clipboard-check" aria-hidden="true"></i>Pedidos<?php if ($nPed): ?><span class="bb-n"><?= $nPed ?><span class="visually-hidden"> aviso(s)</span></span><?php endif; ?></a>
  <a href="pedidos.php?novo=1" class="destaque"><span class="bb-mais" aria-hidden="true"><i class="bi bi-plus-lg"></i></span>Novo</a>
  <a href="fluxo.php"<?= $fin ? ' class="ativo"' : '' ?>><i class="bi bi-cash-stack" aria-hidden="true"></i>Financeiro</a>
  <button type="button" data-bs-toggle="offcanvas" data-bs-target="#menuM" aria-controls="menuM"><i class="bi bi-grid" aria-hidden="true"></i>Mais</button>
</nav>
<div class="offcanvas offcanvas-bottom adm-menu-mais" tabindex="-1" id="menuM" aria-labelledby="menuMT">
  <div class="offcanvas-header"><h2 class="offcanvas-title" id="menuMT">Sistema da Rainha</h2><button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Fechar"></button></div>
  <div class="offcanvas-body pt-0"><nav class="grade-menu" aria-label="Todos os módulos"><?php nav_html($a, true); ?></nav><?php nav_rodape(); ?></div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/app.js?v=<?= $v ?>"></script>
<script src="assets/zona.js?v=<?= $v ?>"></script>
<script src="assets/anima.js?v=<?= $v ?>"></script>
<script src="assets/pwa.js"></script>
<?= $GLOBALS['scripts_extra'] ?? '' ?>
</body>
</html>
<?php }
function delete_modal(string $titulo): void { ?>
<div class="modal fade" id="mDel" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered">
  <form method="post" class="modal-content">
    <?= csrf_field() ?><input type="hidden" name="acao" value="excluir"><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5"><?= e($titulo) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
    <div class="modal-body">Esta ação não pode ser desfeita.</div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger" data-segurar="Segure para excluir" data-segurar-feito="Excluído">Excluir</button></div>
  </form>
</div></div>
<?php }
function modal_head(string $id, string $novo, string $editar, string $acao = 'salvar', string $tamanho = ''): void { ?>
<div class="modal fade" id="<?= $id ?>" tabindex="-1" aria-hidden="true" data-new-title="<?= e($novo) ?>" data-edit-title="<?= e($editar) ?>"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down<?= $tamanho ? ' ' . e($tamanho) : '' ?>">
  <form method="post" class="modal-content" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="acao" value="<?= e($acao) ?>"><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5"><?= e($novo) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
    <div class="modal-body">
<?php }
function modal_foot(string $btn = 'Salvar'): void { ?>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary"><?= e($btn) ?></button></div>
  </form>
</div></div>
<?php }
