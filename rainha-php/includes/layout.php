<?php
function nav_itens(): array {
    return [
        'Principal' => ['index' => ['house', 'Início'], 'orcamentos' => ['file-earmark-text', 'Orçamentos'], 'pedidos' => ['clipboard-check', 'Pedidos'], 'vendas' => ['cart3', 'Vendas'], 'clientes' => ['people', 'Clientes'], 'produtos' => ['box-seam', 'Produtos'], 'scanner' => ['upc-scan', 'Scanner'], 'fornecedores' => ['truck', 'Fornecedores'], 'catalogo' => ['shop', 'Minha loja'], 'mockup' => ['badge-3d', 'Mockup 3D']],
        'Financeiro' => ['despesas' => ['wallet2', 'Despesas'], 'fluxo' => ['cash-stack', 'Fluxo de caixa'], 'relatorios' => ['bar-chart-line', 'Relatórios'], 'metas' => ['bullseye', 'Metas de vendas']],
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
function nav_html(string $ativo): void {
    foreach (nav_itens() as $secao => $itens) {
        echo '<div class="nv-sec">' . e($secao) . '</div>';
        foreach ($itens as $f => [$ico, $txt]) {
            $n = $f === 'pedidos' ? pedidos_site_novos() : 0;
            $nc = $f === 'pedidos' ? pedidos_cancel_pendentes() : 0;
            echo '<a class="nv" href="' . $f . '.php"' . ($f === $ativo ? ' aria-current="page"' : '') . '><i class="bi bi-' . $ico . '" aria-hidden="true"></i><span>' . $txt . '</span>'
                . ($nc ? '<span class="badge rounded-pill text-bg-danger ms-auto" title="Cliente pediu cancelamento">' . $nc . '<span class="visually-hidden"> pedido(s) com cancelamento solicitado</span></span>' : '')
                . ($n ? '<span class="badge rounded-pill text-bg-warning ' . ($nc ? 'ms-1' : 'ms-auto') . '" title="Pedidos novos feitos pelo site">' . $n . '<span class="visually-hidden"> pedido(s) novo(s) do site</span></span>' : '') . '</a>';
        }
    }
    echo '<button type="button" class="nv border-0 bg-transparent w-100" data-instalar hidden><i class="bi bi-phone" aria-hidden="true"></i><span>Instalar aplicativo</span></button>';
    $v = is_file(__DIR__ . '/../VERSION') ? trim((string)file_get_contents(__DIR__ . '/../VERSION')) : '';
    if ($v !== '') echo '<div class="small px-3 pt-2" style="color:var(--mut,#7a6670)">Versão ' . e($v) . '</div>';
    echo '<form method="post" action="logout.php" class="mt-2">' . csrf_field() . '<button class="nv border-0 bg-transparent w-100"><i class="bi bi-box-arrow-right" aria-hidden="true"></i><span>Sair</span></button></form>';
}
function page_start(string $title, string $active): void {
    $GLOBALS['ativo'] = $active;
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#fdeeea">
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
<link href="https://fonts.googleapis.com/css2?family=Great+Vibes&family=Nunito+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<link href="assets/style.css" rel="stylesheet">
</head>
<body>
<header class="topbar d-lg-none">
  <div class="brand"><i class="bi bi-gem" aria-hidden="true"></i><div><b>Rainha</b><small>DOS PERSONALIZADOS</small></div></div>
  <button class="btn btn-icon" data-bs-toggle="offcanvas" data-bs-target="#menuM" aria-label="Abrir menu"><i class="bi bi-list fs-3" aria-hidden="true"></i></button>
</header>
<div class="shell">
<aside class="side d-none d-lg-flex">
  <div class="brand"><i class="bi bi-gem" aria-hidden="true"></i><div><b>Rainha</b><small>DOS PERSONALIZADOS</small></div></div>
  <nav class="navv" aria-label="Menu principal"><?php nav_html($active); ?></nav>
</aside>
<main>
<?php if (!empty($_SESSION['flash'])): [$m, $t] = $_SESSION['flash']; unset($_SESSION['flash']); ?>
  <div class="alert alert-<?= e($t) ?> alert-dismissible" role="alert"><?= e($m) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button></div>
<?php endif;
}
function page_end(): void {
    $a = $GLOBALS['ativo'] ?? '';
    $atalhos = ['index' => ['house', 'Início'], 'pedidos' => ['clipboard-check', 'Pedidos'], 'vendas' => ['cart3', 'Vendas'], 'scanner' => ['upc-scan', 'Scanner'], 'clientes' => ['people', 'Clientes']];
?>
</main>
</div>
<nav class="bottombar d-lg-none" aria-label="Atalhos">
  <?php foreach ($atalhos as $f => [$ico, $txt]): ?>
    <a class="bb position-relative" href="<?= $f ?>.php"<?= $f === $a ? ' aria-current="page"' : '' ?>><i class="bi bi-<?= $ico ?>" aria-hidden="true"></i><span><?= $txt ?></span><?php if ($f === 'pedidos' && ($nn = pedidos_site_novos())): ?><span class="badge rounded-pill text-bg-warning position-absolute" style="top:2px;right:18%;font-size:.65rem"><?= $nn ?><span class="visually-hidden"> pedido(s) novo(s) do site</span></span><?php endif; ?><?php if ($f === 'pedidos' && ($nc = pedidos_cancel_pendentes())): ?><span class="badge rounded-pill text-bg-danger position-absolute" style="top:2px;left:18%;font-size:.65rem"><?= $nc ?><span class="visually-hidden"> pedido(s) com cancelamento solicitado</span></span><?php endif; ?></a>
  <?php endforeach; ?>
  <button class="bb" data-bs-toggle="offcanvas" data-bs-target="#menuM" aria-label="Abrir menu completo"><i class="bi bi-grid" aria-hidden="true"></i><span>Menu</span></button>
</nav>
<div class="offcanvas offcanvas-end" tabindex="-1" id="menuM" aria-labelledby="menuMT">
  <div class="offcanvas-header"><h2 class="offcanvas-title fs-5" id="menuMT">Menu</h2><button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Fechar"></button></div>
  <div class="offcanvas-body pt-0"><nav class="navv" aria-label="Menu completo"><?php nav_html($a); ?></nav></div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/app.js"></script>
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
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger">Excluir</button></div>
  </form>
</div></div>
<?php }
function modal_head(string $id, string $novo, string $editar, string $acao = 'salvar'): void { ?>
<div class="modal fade" id="<?= $id ?>" tabindex="-1" aria-hidden="true" data-new-title="<?= e($novo) ?>" data-edit-title="<?= e($editar) ?>"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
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
