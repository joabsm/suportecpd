<?php
// Área do cliente (loja online): funções usadas pelas páginas públicas loja.php, loja_foto.php e acompanhar.php
require_once __DIR__ . '/whats.php';
require_once __DIR__ . '/arte.php';

const LOJA_MAX_ITENS = 12;
// Como o cliente vê a arte enviada pela Rainha para aprovação ('foto' = só a imagem; os demais = em 3D)
const LOJA_VISOES = ['caneca' => 'Caneca em 3D', 'copo' => 'Copo long drink em 3D', 'garrafa' => 'Garrafa squeeze em 3D', 'termico' => 'Copo térmico em 3D', 'foto' => 'Só a imagem (foto do produto já com a arte)'];
// Passos mostrados ao cliente no acompanhamento (o status interno "Aguardando retirada"/"Saiu para entrega" ocupa o 4º passo)
const LOJA_PASSOS = ['Pedido recebido', 'Em produção', 'Pronto', 'A caminho / para retirar', 'Entregue'];
const LOJA_STATUS_PASSO = ['Novo' => 0, 'Em produção' => 1, 'Pronto' => 2, 'Aguardando retirada' => 3, 'Saiu para entrega' => 3, 'Entregue' => 4];
const LOJA_ST_CLASSE = ['Novo' => 'st-recebido', 'Em produção' => 'st-producao', 'Pronto' => 'st-pronto', 'Aguardando retirada' => 'st-caminho', 'Saiu para entrega' => 'st-caminho', 'Entregue' => 'st-entregue', 'Cancelado' => 'st-cancelado'];
const LOJA_STATUS_TEXTO = [
    'Novo'                => 'Recebemos o seu pedido! Em breve entraremos em contato para confirmar os detalhes e o valor.',
    'Em produção'         => 'Seu pedido está sendo produzido com carinho.',
    'Pronto'              => 'Seu pedido está pronto! Vamos combinar a retirada ou a entrega.',
    'Aguardando retirada' => 'Seu pedido está pronto e esperando você para retirada.',
    'Saiu para entrega'   => 'Seu pedido saiu para entrega e chegará em breve.',
    'Entregue'            => 'Pedido entregue. Obrigada pela preferência!',
    'Cancelado'           => 'Este pedido foi cancelado.',
];

/** "Copos e garrafas" -> "copos-e-garrafas" (chave da categoria nos filtros da vitrine). */
function loja_slug(string $s): string {
    $s = mb_strtolower(trim($s)); $s = strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']);
    return trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-') ?: 'outros';
}
function loja_ativa(PDO $pdo): bool { return config_get($pdo, 'loja_ativa', '0') === '1'; }
function loja_whatsapp(PDO $pdo): string { return preg_replace('/\D/', '', config_get($pdo, 'loja_whatsapp')); }
function so_digitos(string $s): string { return preg_replace('/\D/', '', $s); }
/** Telefones "batem" se os 8 últimos dígitos forem iguais (ignora DDD, 55 e o 9 extra de formatos antigos). */
function tel_confere(string $a, string $b): bool {
    $a = so_digitos($a); $b = so_digitos($b);
    return strlen($a) >= 8 && strlen($b) >= 8 && substr($a, -8) === substr($b, -8);
}
function loja_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? ''); }

/** Limite de ações por IP (pedidos enviados, tentativas de acompanhar) para barrar abuso. */
function loja_limite_estourou(PDO $pdo, string $tipo, int $max, int $minutos): bool {
    try {
        $pdo->prepare('DELETE FROM loja_limite WHERE criado_em < ?')->execute([date('Y-m-d H:i:s', time() - 86400)]);
        $s = $pdo->prepare('SELECT COUNT(*) FROM loja_limite WHERE ip=? AND tipo=? AND criado_em >= ?');
        $s->execute([loja_ip(), $tipo, date('Y-m-d H:i:s', time() - $minutos * 60)]);
        return (int)$s->fetchColumn() >= $max;
    } catch (Throwable) { return false; }
}
function loja_limite_marcar(PDO $pdo, string $tipo): void {
    try { $pdo->prepare('INSERT INTO loja_limite (ip, tipo, criado_em) VALUES (?,?,?)')->execute([loja_ip(), $tipo, date('Y-m-d H:i:s')]); } catch (Throwable) {}
}
function loja_whats_link(PDO $pdo, string $texto): string {
    $n = loja_whatsapp($pdo);
    return $n === '' ? '' : wa_link($n, $texto);
}
/** Endereço público da loja (para mostrar e copiar no painel). */
function loja_url(string $arquivo = 'loja.php'): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';   // hospedagens com proxy (InfinityFree e outras)
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/' . $arquivo;
}
/** Frase com o link para o cliente acompanhar o pedido (vazia se a loja está desligada: o link não funcionaria). */
function loja_frase_acompanhar(int $pedido, bool $lojaLigada): string {
    return $lojaLigada ? 'Acompanhe seu pedido: ' . loja_url('acompanhar.php?n=' . $pedido) : '';
}
/** Produtos publicados (os que têm "No catálogo" = Mostrar). SELECT * para funcionar mesmo se o banco ainda não tiver as colunas novas. */
function loja_produtos(PDO $pdo): array {
    return $pdo->query('SELECT * FROM produtos WHERE no_catalogo = 1 ORDER BY nome')->fetchAll();
}
/** Preço que vale hoje na loja: o promocional (se estiver no prazo e for menor) ou o normal. 'de' = preço normal riscado. */
function preco_loja(array $p, ?string $hoje = null): array {
    $v = (float)$p['valor_venda']; $pp = (float)($p['preco_promo'] ?? 0); $ate = $p['promo_ate'] ?? null; $hoje ??= date('Y-m-d');
    if ($pp > 0 && $pp < $v && (!$ate || $ate >= $hoje)) return ['preco' => round($pp, 2), 'de' => round($v, 2), 'ate' => $ate ?: null];
    return ['preco' => round($v, 2), 'de' => null, 'ate' => null];
}

/** Configuração de entrega da loja (Minha loja → Entrega). Sempre há pelo menos uma forma ligada. */
function loja_entrega_cfg(PDO $pdo): array {
    $ret = config_get($pdo, 'loja_retirada', '1') === '1'; $del = config_get($pdo, 'loja_delivery', '0') === '1';
    if (!$ret && !$del) $ret = true;
    return ['retirada' => $ret, 'delivery' => $del, 'frete' => max(0, (float)config_get($pdo, 'loja_frete', '0')), 'gratis' => max(0, (float)config_get($pdo, 'loja_frete_gratis', '0')),
        'info_retirada' => config_get($pdo, 'loja_retirada_info'), 'info_delivery' => config_get($pdo, 'loja_delivery_info')];
}
function loja_frete_valor(array $cfg, string $entrega, float $baseAposDesconto): float {
    if ($entrega !== 'Delivery') return 0.0;
    if ($cfg['gratis'] > 0 && $baseAposDesconto >= $cfg['gratis']) return 0.0;
    return round($cfg['frete'], 2);
}

/** Cupom: confere e calcula o desconto sobre o subtotal dos produtos. Devolve ['ok', 'msg', 'desconto', 'cupom']. */
function loja_cupom_aplicar(PDO $pdo, string $codigo, float $subtotal): array {
    $codigo = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $codigo));
    if ($codigo === '') return ['ok' => false, 'msg' => '', 'desconto' => 0.0, 'cupom' => null];
    $falha = fn(string $m) => ['ok' => false, 'msg' => $m, 'desconto' => 0.0, 'cupom' => null];
    try { $q = $pdo->prepare('SELECT * FROM loja_cupons WHERE codigo = ?'); $q->execute([$codigo]); $c = $q->fetch(); }
    catch (Throwable) { return $falha('Cupons indisponíveis no momento.'); }
    if (!$c || !(int)$c['ativo']) return $falha('Cupom não encontrado.');
    if ($c['valido_ate'] && $c['valido_ate'] < date('Y-m-d')) return $falha('Este cupom já venceu.');
    if ($c['limite'] !== null && (int)$c['usos'] >= (int)$c['limite']) return $falha('Este cupom já foi usado o máximo de vezes.');
    if ($subtotal <= 0) return $falha('Adicione produtos com valor para usar o cupom.');
    if ($subtotal + 0.001 < (float)$c['minimo']) return $falha('Este cupom vale para pedidos a partir de ' . brl($c['minimo']) . '.');
    $d = $c['tipo'] === 'percent' ? $subtotal * min(100, (float)$c['valor']) / 100 : (float)$c['valor'];
    $d = round(min($d, $subtotal), 2);
    return ['ok' => true, 'msg' => 'Cupom ' . $codigo . ' aplicado: -' . brl($d), 'desconto' => $d, 'cupom' => $c];
}

/**
 * Calcula o pedido da loja SEMPRE a partir do banco (preços, promoções, cupom e frete). Usado na prévia (cotar) e ao finalizar.
 * $itensIn: [['id'=>, 'qtd'=>, 'nome'=>(sob medida), 'obs'=>], ...]
 */
function loja_cotar(PDO $pdo, array $itensIn, string $entrega, string $codigoCupom): array {
    $r = ['erro' => null, 'itens' => [], 'subtotal' => 0.0, 'desconto' => 0.0, 'frete' => 0.0, 'total' => 0.0, 'cupom' => null, 'cupom_ok' => false, 'cupom_msg' => '', 'entrega' => $entrega];
    $cfg = loja_entrega_cfg($pdo);
    if (!in_array($entrega, ['Retirada', 'Delivery'], true)) $entrega = $cfg['delivery'] && !$cfg['retirada'] ? 'Delivery' : 'Retirada';
    if (($entrega === 'Delivery' && !$cfg['delivery']) || ($entrega === 'Retirada' && !$cfg['retirada'])) { $r['erro'] = 'Essa forma de entrega não está disponível. Escolha outra.'; return $r; }
    $r['entrega'] = $entrega;
    if (!$itensIn) { $r['erro'] = 'Seu pedido está vazio. Escolha pelo menos um produto.'; return $r; }
    if (count($itensIn) > LOJA_MAX_ITENS) { $r['erro'] = 'O pedido pode ter até ' . LOJA_MAX_ITENS . ' itens. Finalize este e faça outro.'; return $r; }
    $pub = [];
    foreach (loja_produtos($pdo) as $p) $pub[(int)$p['id']] = $p;
    foreach (array_values($itensIn) as $i => $it) {
        if (!is_array($it)) continue;
        $qtd = max(1, min(999, (int)($it['qtd'] ?? 1)));
        $pid = (int)($it['id'] ?? 0);
        if ($pid) {
            if (!isset($pub[$pid])) { $r['erro'] = 'Um dos produtos não está mais disponível. Atualize a página e escolha de novo.'; return $r; }
            $nomeI = $pub[$pid]['nome']; $unit = preco_loja($pub[$pid])['preco'];
        } else {
            $nomeI = trim(mb_substr((string)($it['nome'] ?? ''), 0, 120));
            if (mb_strlen($nomeI) < 3) { $r['erro'] = 'Descreva qual produto você quer no pedido sob medida.'; return $r; }
            $nomeI = 'Sob medida: ' . $nomeI; $unit = 0.0;
        }
        $r['itens'][] = ['idx' => $i, 'pid' => $pid ?: null, 'nome' => mb_substr($nomeI, 0, 200), 'qtd' => $qtd, 'unit' => $unit, 'obs' => trim(mb_substr((string)($it['obs'] ?? ''), 0, 500))];
        $r['subtotal'] += $qtd * $unit;
    }
    if (!$r['itens']) { $r['erro'] = 'Seu pedido está vazio. Escolha pelo menos um produto.'; return $r; }
    $r['subtotal'] = round($r['subtotal'], 2);
    $c = loja_cupom_aplicar($pdo, $codigoCupom, $r['subtotal']);
    $r['cupom'] = $c['cupom']; $r['cupom_ok'] = $c['ok']; $r['cupom_msg'] = $c['msg']; $r['desconto'] = $c['desconto'];
    $r['frete'] = loja_frete_valor($cfg, $entrega, $r['subtotal'] - $r['desconto']);
    $r['total'] = round($r['subtotal'] - $r['desconto'] + $r['frete'], 2);
    return $r;
}
function loja_pagina_inicio(string $titulo, string $extraHead = ''): void { ?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#ffffff">
<meta name="color-scheme" content="light">
<title><?= e($titulo) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Great+Vibes&family=Nunito+Sans:opsz,wght@6..12,400;6..12,600;6..12,700;6..12,800&family=Nunito:wght@700;800;900&display=swap" rel="stylesheet">
<link href="assets/style.css" rel="stylesheet">
<link href="assets/loja.css?v=<?= e(is_file(__DIR__ . '/../VERSION') ? trim((string)file_get_contents(__DIR__ . '/../VERSION')) : '1') ?>" rel="stylesheet">
<link rel="icon" type="image/png" sizes="32x32" href="icons/favicon-32.png">
<?= $extraHead ?>
</head>
<body class="loja">
<?php }

/** Ícones (SVG da demonstração) usados no cabeçalho e na barra do celular. */
function lj_svg(string $nome): string {
    $p = ['busca' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.8-3.8"/>',
          'pin' => '<path d="M12 21s-7-5.6-7-11a7 7 0 1 1 14 0c0 5.4-7 11-7 11z"/><circle cx="12" cy="10" r="2.6"/>',
          'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.4-3.6 4.4-5.4 8-5.4s6.6 1.8 8 5.4"/>',
          'bag' => '<path d="M5 8h14l-1.2 12H6.2L5 8z"/><path d="M8.5 10V6.5a3.5 3.5 0 0 1 7 0V10"/>',
          'home' => '<path d="M4 11l8-7 8 7v9a1 1 0 0 1-1 1h-4v-6h-6v6H5a1 1 0 0 1-1-1v-9z"/>'][$nome] ?? '';
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}
function lj_coroa(): string {
    return '<svg viewBox="0 0 64 64" aria-hidden="true"><path d="M8 44 L14 20 L26 34 L32 14 L38 34 L50 20 L56 44 Z" fill="#c9a227"/><rect x="8" y="46" width="48" height="7" rx="3" fill="#c9a227"/><circle cx="14" cy="17" r="4" fill="#c9a227"/><circle cx="32" cy="11" r="4.5" fill="#c9a227"/><circle cx="50" cy="17" r="4" fill="#c9a227"/><path d="M32 41c-3.2-3.4-8-1.2-8 2.2 0 3 4.4 5.4 8 7.8 3.6-2.4 8-4.8 8-7.8 0-3.4-4.8-5.6-8-2.2z" fill="#c2336a" transform="translate(0,-6) scale(.92) translate(2.8,3)"/></svg>';
}
/** Dados da loja que a Rainha preenche em Minha loja → Loja (endereço, horário, Instagram, prazo). Vazio = não aparece. */
function loja_info(PDO $pdo): array {
    $ig = trim(config_get($pdo, 'loja_instagram'));
    $igUser = ltrim(preg_replace('~^https?://(www\.)?instagram\.com/~i', '', $ig), '@/');
    $igUser = preg_replace('~[/?#].*$~', '', $igUser);
    return ['endereco' => trim(config_get($pdo, 'loja_endereco')), 'horario' => trim(config_get($pdo, 'loja_horario')),
        'instagram' => preg_match('/^[A-Za-z0-9._]{1,30}$/', $igUser) ? $igUser : '', 'prazo' => trim(config_get($pdo, 'loja_prazo'))];
}
function loja_cabecalho(string $ativa = ''): void {
    $pdo = $GLOBALS['pdo'] ?? null;
    $contaHtml = '';
    try {
        require_once __DIR__ . '/contas.php';
        if ($pdo instanceof PDO && contas_ligadas($pdo)) {
            $c = conta_atual($pdo);
            $pri = $c ? e(explode(' ', trim((string)$c['nome']))[0]) : '';
            $href = $c ? 'minha_conta.php' : 'minha_conta.php?voltar=' . ($ativa === 'acompanhar' ? 'acompanhar' : 'loja');
            $abre = (!$c && $ativa === 'loja') ? ' data-abrir-conta' : '';
            $contaHtml = '<a class="btn btn-outline-primary' . ($ativa === 'conta' ? ' active' : '') . '" id="btnConta" href="' . $href . '"' . $abre . ' aria-label="' . ($c ? 'Minha conta (' . $pri . ')' : 'Entrar na minha conta') . '">' . lj_svg('user') . ' <span class="lj-conta-rotulo">' . ($c ? 'Olá, ' . $pri : 'Entrar') . '</span></a>';
        }
    } catch (Throwable) { $contaHtml = ''; }
    $cart = $ativa === 'loja'
        ? '<button type="button" class="btn btn-primary" id="btnCarrinho" data-abrir-carrinho aria-label="Abrir meu pedido">' . lj_svg('bag') . ' Meu pedido <span class="lj-cartcount zero" id="cartCount">0</span></button>'
        : '<a class="btn btn-primary" href="loja.php?carrinho=1" aria-label="Abrir meu pedido">' . lj_svg('bag') . ' Meu pedido <span class="lj-cartcount zero">0</span></a>';
?>
<header class="lj-top">
  <div class="lj-top-in">
    <a class="lj-logo" href="loja.php" aria-label="Rainha dos Personalizados, início da loja"><?= lj_coroa() ?><span><span class="lj-logo-nome">Rainha</span><span class="lj-logo-sub">DOS PERSONALIZADOS</span></span></a>
    <?php if ($ativa === 'loja'): ?><div class="lj-busca" role="search"><?= lj_svg('busca') ?><input type="search" id="busca" placeholder="Buscar caneca, copo, garrafa…" aria-label="Buscar produtos" autocomplete="off"></div><?php endif; ?>
    <nav class="lj-nav" aria-label="Ações da loja">
      <a class="btn btn-outline-primary<?= $ativa === 'acompanhar' ? ' active' : '' ?>" href="acompanhar.php" aria-label="Acompanhar pedido"><?= lj_svg('pin') ?> Acompanhar pedido</a>
      <?= $contaHtml ?>
      <?= $cart ?>
    </nav>
  </div>
</header>
<?php }

/** Rodapé azul + barra inferior do celular + contador do carrinho (usado em todas as páginas da loja). */
function loja_rodape(string $ativa = ''): void {
    $pdo = $GLOBALS['pdo'] ?? null; $info = ['endereco' => '', 'horario' => '', 'instagram' => '', 'prazo' => '']; $zap = ''; $contas = false; $logada = false; $nome = 'Rainha dos Personalizados';
    try {
        if ($pdo instanceof PDO) {
            $info = loja_info($pdo); $zap = loja_whatsapp($pdo);
            require_once __DIR__ . '/contas.php';
            $contas = contas_ligadas($pdo); $logada = $contas && conta_atual($pdo);
        }
    } catch (Throwable) {}
    $lojaOn = $ativa === 'loja';
?>
<footer class="lj-rodape">
  <div class="lj-rodape-in">
    <div><a class="lj-logo" href="loja.php" style="padding:0"><?= lj_coroa() ?><span><span class="lj-logo-nome">Rainha</span><span class="lj-logo-sub">DOS PERSONALIZADOS</span></span></a>
      <p class="mt-3">Canecas, copos, garrafas e presentes personalizados com muito carinho, do seu jeito.</p></div>
    <div><h4>Fale com a gente</h4>
      <?php if ($info['endereco'] !== ''): ?><p><b style="color:#fff">Endereço:</b><br><?= nl2br(e($info['endereco'])) ?></p><?php endif; ?>
      <?php if ($info['horario'] !== ''): ?><p><b style="color:#fff">Horário:</b><br><?= nl2br(e($info['horario'])) ?></p><?php endif; ?>
      <?php if ($zap !== ''): ?><a href="<?= e(wa_link($zap, 'Olá! Tenho uma dúvida sobre os produtos.')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> WhatsApp</a><br><?php endif; ?>
      <?php if ($info['instagram'] !== ''): ?><a href="https://instagram.com/<?= e($info['instagram']) ?>" target="_blank" rel="noopener"><i class="bi bi-instagram" aria-hidden="true"></i> @<?= e($info['instagram']) ?></a><?php endif; ?></div>
    <div><h4>Links</h4><ul>
      <li><a href="loja.php">Loja</a></li><li><a href="acompanhar.php">Acompanhar pedido</a></li><li><a href="privacidade.php">Política de privacidade</a></li><?php if ($contas): ?><li><a href="minha_conta.php"<?= (!$logada && $lojaOn) ? ' data-abrir-conta' : '' ?>>Minha conta</a></li><?php endif; ?></ul></div>
  </div>
  <div class="lj-rodape-nota">© <?= date('Y') ?> Rainha dos Personalizados. Todos os direitos reservados.</div>
</footer>
<nav class="lj-bb" aria-label="Navegação principal">
  <a href="loja.php" class="<?= $lojaOn ? 'ativo' : '' ?>"<?= $lojaOn ? ' aria-current="page"' : '' ?>><?= lj_svg('home') ?>Início</a>
  <?php if ($lojaOn): ?><button type="button" data-busca-foco><?= lj_svg('busca') ?>Buscar</button><?php else: ?><a href="loja.php?buscar=1"><?= lj_svg('busca') ?>Buscar</a><?php endif; ?>
  <a href="acompanhar.php" class="<?= $ativa === 'acompanhar' ? 'ativo' : '' ?>"><?= lj_svg('pin') ?>Acompanhar</a>
  <?php if ($lojaOn): ?><button type="button" data-abrir-carrinho><?= lj_svg('bag') ?>Meu pedido<span class="lj-cartcount zero">0</span></button><?php else: ?><a href="loja.php?carrinho=1"><?= lj_svg('bag') ?>Meu pedido<span class="lj-cartcount zero">0</span></a><?php endif; ?>
  <?php if ($contas): ?><a href="<?= $logada ? 'minha_conta.php' : 'minha_conta.php?voltar=' . ($ativa === 'acompanhar' ? 'acompanhar' : 'loja') ?>" class="<?= $ativa === 'conta' ? 'ativo' : '' ?>"<?= (!$logada && $lojaOn) ? ' data-abrir-conta' : '' ?>><?= lj_svg('user') ?>Conta</a><?php endif; ?>
</nav>
<script>
// Número de itens do pedido em andamento (guardado neste aparelho) nos selos do cabeçalho e da barra do celular
(() => { try { const n = parseInt(localStorage.getItem('rainha_cart_n') || '0', 10) || 0; document.querySelectorAll('.lj-cartcount').forEach(b => { b.textContent = n; b.classList.toggle('zero', n < 1); }); } catch (e) {} })();
</script>
<?php $vAs = e(is_file(__DIR__ . '/../VERSION') ? trim((string)file_get_contents(__DIR__ . '/../VERSION')) : '1'); ?>
<script src="assets/zona.js?v=<?= $vAs ?>"></script>
<script src="assets/anima.js?v=<?= $vAs ?>"></script>
<?php }
