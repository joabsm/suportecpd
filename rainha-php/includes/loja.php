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
const LOJA_STATUS_TEXTO = [
    'Novo'                => 'Recebemos o seu pedido! Em breve entraremos em contato para confirmar os detalhes e o valor.',
    'Em produção'         => 'Seu pedido está sendo produzido com carinho.',
    'Pronto'              => 'Seu pedido está pronto! Vamos combinar a retirada ou a entrega.',
    'Aguardando retirada' => 'Seu pedido está pronto e esperando você para retirada.',
    'Saiu para entrega'   => 'Seu pedido saiu para entrega e chegará em breve.',
    'Entregue'            => 'Pedido entregue. Obrigada pela preferência!',
];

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
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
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
<meta name="theme-color" content="#fdeeea">
<title><?= e($titulo) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Great+Vibes&family=Nunito+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<link href="assets/style.css" rel="stylesheet">
<link href="assets/loja.css?v=<?= e(is_file(__DIR__ . '/../VERSION') ? trim((string)file_get_contents(__DIR__ . '/../VERSION')) : '1') ?>" rel="stylesheet">
<link rel="icon" type="image/png" sizes="32x32" href="icons/favicon-32.png">
<?= $extraHead ?>
</head>
<body class="loja">
<?php }
function loja_cabecalho(string $ativa = ''): void {
    // Login opcional: "Entrar" (ou "Olá, Maria" se já entrou). Na vitrine abre uma janela, para não perder o pedido que está sendo montado.
    $contaHtml = '';
    try {
        require_once __DIR__ . '/contas.php';
        $pdo = $GLOBALS['pdo'] ?? null;
        if ($pdo instanceof PDO && contas_ligadas($pdo) && $ativa !== 'conta') {
            if ($c = conta_atual($pdo)) {
                $pri = e(explode(' ', trim((string)$c['nome']))[0]);
                $contaHtml = '<a class="btn btn-sm btn-outline-primary" id="btnConta" href="minha_conta.php" aria-label="Minha conta (' . $pri . ')"><i class="bi bi-person-check" aria-hidden="true"></i> <span>Olá, ' . $pri . '</span></a>';
            } elseif ($ativa === 'loja') {
                $contaHtml = '<button type="button" class="btn btn-sm btn-outline-primary" id="btnConta" aria-label="Entrar na minha conta"><i class="bi bi-person" aria-hidden="true"></i> <span>Entrar</span></button>';
            } else {
                $contaHtml = '<a class="btn btn-sm btn-outline-primary" id="btnConta" href="minha_conta.php?voltar=' . e($ativa === 'acompanhar' ? 'acompanhar' : 'loja') . '" aria-label="Entrar na minha conta"><i class="bi bi-person" aria-hidden="true"></i> <span>Entrar</span></a>';
            }
        }
    } catch (Throwable) { $contaHtml = ''; }
?>
<header class="lj-top">
  <div class="container lj-top-in">
    <a class="brand text-decoration-none" href="loja.php" aria-label="Rainha dos Personalizados, início da loja"><i class="bi bi-gem" aria-hidden="true"></i><div><b>Rainha</b><small>DOS PERSONALIZADOS</small></div></a>
    <nav class="lj-nav" aria-label="Menu da loja">
      <?= $contaHtml ?>
      <a class="btn btn-sm btn-outline-primary<?= $ativa === 'acompanhar' ? ' active' : '' ?>" href="acompanhar.php" aria-label="Acompanhar pedido"><i class="bi bi-search" aria-hidden="true"></i> <span>Acompanhar pedido</span></a>
      <?php if ($ativa === 'loja'): ?><button type="button" class="btn btn-sm btn-primary position-relative" id="btnCarrinho" aria-label="Abrir meu pedido"><i class="bi bi-bag-heart" aria-hidden="true"></i> <span>Meu pedido</span> <span class="badge rounded-pill bg-light text-primary ms-1" id="cartCount">0</span></button><?php endif; ?>
    </nav>
  </div>
</header>
<?php }
