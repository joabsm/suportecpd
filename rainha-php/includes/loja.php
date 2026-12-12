<?php
// Área do cliente (loja online): funções usadas pelas páginas públicas loja.php, loja_foto.php e acompanhar.php
require_once __DIR__ . '/whats.php';
require_once __DIR__ . '/arte.php';

const LOJA_MAX_ITENS = 12;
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
/** Produtos publicados (os que têm "No catálogo" = Mostrar). */
function loja_produtos(PDO $pdo): array {
    try { return $pdo->query('SELECT id, nome, descricao, detalhes, valor_venda, foto, foto_credito FROM produtos WHERE no_catalogo = 1 ORDER BY nome')->fetchAll(); }
    catch (Throwable) { return $pdo->query('SELECT id, nome, descricao, valor_venda, foto FROM produtos WHERE no_catalogo = 1 ORDER BY nome')->fetchAll(); }   // banco ainda sem a coluna "detalhes"/"foto_credito"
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
function loja_cabecalho(string $ativa = ''): void { ?>
<header class="lj-top">
  <div class="container lj-top-in">
    <a class="brand text-decoration-none" href="loja.php" aria-label="Rainha dos Personalizados, início da loja"><i class="bi bi-gem" aria-hidden="true"></i><div><b>Rainha</b><small>DOS PERSONALIZADOS</small></div></a>
    <nav class="lj-nav" aria-label="Menu da loja">
      <a class="btn btn-sm btn-outline-primary<?= $ativa === 'acompanhar' ? ' active' : '' ?>" href="acompanhar.php" aria-label="Acompanhar pedido"><i class="bi bi-search" aria-hidden="true"></i> <span>Acompanhar pedido</span></a>
      <?php if ($ativa === 'loja'): ?><button type="button" class="btn btn-sm btn-primary position-relative" id="btnCarrinho" aria-label="Abrir meu pedido"><i class="bi bi-bag-heart" aria-hidden="true"></i> <span>Meu pedido</span> <span class="badge rounded-pill bg-light text-primary ms-1" id="cartCount">0</span></button><?php endif; ?>
    </nav>
  </div>
</header>
<?php }
