<?php
// Metas de vendas: cálculo do progresso (mês, semana e dia) e o cartão exibido no Início e na tela de Metas.
declare(strict_types=1);

const META_TIPOS = ['mes' => 'Mensal', 'semana' => 'Semanal', 'dia' => 'Diária'];

function mes_extenso(string $ym): string {
    static $n = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    return $n[(int)substr($ym, 5, 2) - 1] . ' de ' . substr($ym, 0, 4);
}
function mes_valido(string $ym): bool { return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym); }
function data_valida(string $d): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return false;
    [$a, $m, $dia] = array_map('intval', explode('-', $d));
    return checkdate($m, $dia, $a);
}
/** A segunda-feira da semana da data informada (a semana vai de segunda a domingo). */
function semana_inicio(string $data): string { return (new DateTime($data))->modify('monday this week')->format('Y-m-d'); }
function meta_tipo_valido(string $t): bool { return isset(META_TIPOS[$t]); }

/** Chave canônica do período: mês = AAAA-MM; semana = a segunda-feira; dia = a data. Devolve null se a data for inválida. */
function meta_chave(string $tipo, string $ref): ?string {
    if ($tipo === 'mes') return mes_valido($ref) ? $ref : null;
    if (!data_valida($ref)) return null;
    return $tipo === 'semana' ? semana_inicio($ref) : ($tipo === 'dia' ? $ref : null);
}
/** @return array{0:string,1:string} primeiro e último dia do período */
function periodo_limites(string $tipo, string $chave): array {
    if ($tipo === 'mes') return ["$chave-01", date('Y-m-t', strtotime("$chave-01"))];
    if ($tipo === 'semana') return [$chave, (new DateTime($chave))->modify('+6 days')->format('Y-m-d')];
    return [$chave, $chave];
}
function dia_semana_curto(string $d): string {
    static $n = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
    return $n[(int)date('w', strtotime($d))];
}
function periodo_rotulo(string $tipo, string $chave): string {
    if ($tipo === 'mes') return mes_extenso($chave);
    if ($tipo === 'semana') { [$i, $f] = periodo_limites($tipo, $chave); return 'semana de ' . date('d/m', strtotime($i)) . ' a ' . date('d/m', strtotime($f)); }
    return dia_semana_curto($chave) . ', ' . date('d/m/Y', strtotime($chave));
}
/** Chave do período que contém hoje. */
function periodo_atual(string $tipo): string { return $tipo === 'mes' ? date('Y-m') : ($tipo === 'semana' ? semana_inicio(date('Y-m-d')) : date('Y-m-d')); }
/** A chave do período seguinte (para "repetir"). */
function periodo_proximo(string $tipo, string $chave, int $n = 1): string {
    $d = new DateTime($tipo === 'mes' ? "$chave-01" : $chave);
    $d->modify('+' . ($tipo === 'mes' ? "$n month" : ($tipo === 'semana' ? ($n * 7) . ' days' : "$n day")));
    return $d->format($tipo === 'mes' ? 'Y-m' : 'Y-m-d');
}

/** Vendido e lucro de cada mês (mesma conta do Início: total - custo das vendas). @return array<string,array{v:float,l:float}> */
function realizado_por_mes(PDO $pdo, string $de, string $ate): array {
    $s = $pdo->prepare("SELECT DATE_FORMAT(data_venda, '%Y-%m') m, SUM(total) v, SUM(total - custo_total) l FROM vendas WHERE data_venda BETWEEN ? AND ? GROUP BY DATE_FORMAT(data_venda, '%Y-%m')");
    $s->execute([$de, $ate]);
    $o = [];
    foreach ($s->fetchAll() as $r) $o[$r['m']] = ['v' => (float)$r['v'], 'l' => (float)$r['l']];
    return $o;
}
/** Vendido e lucro entre duas datas (inclusive). @return array{v:float,l:float} */
function realizado_periodo(PDO $pdo, string $de, string $ate): array {
    $s = $pdo->prepare('SELECT COALESCE(SUM(total),0) v, COALESCE(SUM(total - custo_total),0) l FROM vendas WHERE data_venda BETWEEN ? AND ?');
    $s->execute([$de, $ate]);
    $r = $s->fetch();
    return ['v' => (float)$r['v'], 'l' => (float)$r['l']];
}
/** Vendido e lucro de cada dia entre duas datas. @return array<string,array{v:float,l:float}> */
function realizado_por_dia(PDO $pdo, string $de, string $ate): array {
    $s = $pdo->prepare('SELECT data_venda d, SUM(total) v, SUM(total - custo_total) l FROM vendas WHERE data_venda BETWEEN ? AND ? GROUP BY data_venda');
    $s->execute([$de, $ate]);
    $o = [];
    foreach ($s->fetchAll() as $r) $o[$r['d']] = ['v' => (float)$r['v'], 'l' => (float)$r['l']];
    return $o;
}

/** Meta cadastrada do período: [vendas, lucro|null] ou null. */
function meta_buscar(PDO $pdo, string $tipo, string $chave): ?array {
    if ($tipo === 'mes') { $s = $pdo->prepare('SELECT valor_vendas, valor_lucro FROM metas WHERE mes = ?'); $s->execute([$chave]); }
    else { $s = $pdo->prepare('SELECT valor_vendas, valor_lucro FROM metas_periodo WHERE tipo = ? AND chave = ?'); $s->execute([$tipo, $chave]); }
    return $s->fetch() ?: null;
}

/** Situação do período (mês, semana ou dia) frente à meta. 'meta' é null quando ainda não foi definida. */
function meta_resumo(PDO $pdo, string $chave, string $tipo = 'mes'): array {
    $m = meta_buscar($pdo, $tipo, $chave);
    [$ini, $fim] = periodo_limites($tipo, $chave);
    $real = realizado_periodo($pdo, $ini, $fim);
    $hoje = date('Y-m-d');
    $dias = (int)round((strtotime($fim) - strtotime($ini)) / 86400) + 1;
    $atual = $ini <= $hoje && $hoje <= $fim;
    $decorridos = $atual ? (int)round((strtotime($hoje) - strtotime($ini)) / 86400) + 1 : ($fim < $hoje ? $dias : 0);
    $restantes = $atual ? $dias - $decorridos + 1 : 0;       // contando hoje
    $r = ['tipo' => $tipo, 'mes' => $chave, 'chave' => $chave, 'rotulo' => periodo_rotulo($tipo, $chave), 'dias' => $dias,
        'meta' => $m ? (float)$m['valor_vendas'] : null, 'meta_lucro' => ($m && $m['valor_lucro'] !== null) ? (float)$m['valor_lucro'] : null,
        'vendido' => $real['v'], 'lucro' => $real['l'], 'atual' => $atual, 'passado' => $fim < $hoje, 'restantes' => $restantes,
        'pct' => null, 'pct_lucro' => null, 'falta' => null, 'por_dia' => null, 'projecao' => null, 'batida' => false];
    if ($r['meta'] !== null && $r['meta'] > 0) {
        $r['pct'] = $real['v'] / $r['meta'] * 100;
        $r['falta'] = max(0.0, $r['meta'] - $real['v']);
        $r['batida'] = $real['v'] >= $r['meta'];
        if ($atual && $dias > 1 && $restantes > 0 && !$r['batida']) $r['por_dia'] = $r['falta'] / $restantes;
        if ($atual && $dias > 1 && $decorridos > 0) $r['projecao'] = $real['v'] / $decorridos * $dias;
    }
    if ($r['meta_lucro'] !== null && $r['meta_lucro'] > 0) $r['pct_lucro'] = $real['l'] / $r['meta_lucro'] * 100;
    return $r;
}

function meta_barra(float $pct, string $rotulo): string {
    $w = max(0, min(100, $pct));
    return '<div class="progress" role="progressbar" aria-label="' . e($rotulo) . '" aria-valuenow="' . (int)round($w) . '" aria-valuemin="0" aria-valuemax="100">'
        . '<div class="progress-bar' . ($pct >= 100 ? ' ok' : '') . '" style="width:' . number_format($w, 1, '.', '') . '%"></div></div>';
}

/** Título do cartão conforme o período. */
function meta_titulo(array $r): string {
    $t = $r['tipo'] ?? 'mes';
    if ($t === 'dia') return ($r['atual'] ? 'Meta de hoje' : 'Meta do dia') . ' · ' . e($r['rotulo']);
    if ($t === 'semana') return 'Meta ' . ($r['atual'] ? 'da semana' : 'semanal') . ' · ' . e($r['rotulo']);
    return 'Meta de vendas · ' . e($r['rotulo']);
}

/** Cartão de progresso (Início e tela de Metas). $link = true mostra o atalho para a tela de Metas. */
function meta_card_html(array $r, bool $link = true): string {
    $t = $r['tipo'] ?? 'mes';
    $href = 'metas.php' . ($t === 'mes' ? '' : '?t=' . $t);
    $h = '<div class="cardx h-100"><div class="d-flex justify-content-between align-items-start gap-2"><h2 class="fs-6 fw-bold mb-2"><i class="bi bi-bullseye" aria-hidden="true"></i> ' . meta_titulo($r) . '</h2>'
        . ($link ? '<a class="small text-nowrap" href="' . $href . '">' . ($r['meta'] === null ? 'Definir meta' : 'Ver metas') . '</a>' : '') . '</div>';
    $este = ['mes' => 'este mês', 'semana' => 'esta semana', 'dia' => 'este dia'][$t];
    if ($r['meta'] === null) {
        return $h . '<p class="text-secondary mb-0">Nenhuma meta definida para ' . $este . '.' . ($link ? '' : ' Toque em “Definir meta”.') . '</p></div>';
    }
    $pct = (float)$r['pct'];
    $h .= '<div class="d-flex justify-content-between align-items-baseline flex-wrap"><span class="fs-4 fw-bold meta-val">' . brl($r['vendido']) . '</span><span class="text-secondary">de ' . brl($r['meta']) . '</span></div>'
        . meta_barra($pct, 'Progresso da meta de vendas') . '<div class="d-flex justify-content-between mt-1 small"><b>' . number_format($pct, 0, ',', '.') . '%</b><span>';
    if ($r['batida']) $h .= '<i class="bi bi-trophy-fill" aria-hidden="true"></i> <b>Meta batida!</b>' . ($r['vendido'] > $r['meta'] ? ' +' . brl($r['vendido'] - $r['meta']) . ' acima' : '');
    elseif ($r['passado']) $h .= 'Não atingida · faltaram ' . brl($r['falta']);
    else $h .= 'Faltam <b>' . brl($r['falta']) . '</b>';
    $h .= '</span></div>';
    if ($r['atual'] && !$r['batida'] && $r['por_dia'] !== null) {
        $h .= '<p class="small text-secondary mt-2 mb-0">' . ($r['restantes'] > 1 ? 'Restam ' . $r['restantes'] . ' dias' : 'Hoje é o último dia')
            . ': precisa vender cerca de <b>' . brl((float)$r['por_dia']) . '</b> por dia.';
        if ($r['projecao'] !== null) $h .= ' No ritmo atual, ' . ($t === 'mes' ? 'o mês fecha' : 'a semana fecha') . ' em ' . brl($r['projecao']) . ' (' . number_format($r['projecao'] / $r['meta'] * 100, 0, ',', '.') . '% da meta).';
        $h .= '</p>';
    }
    if ($r['pct_lucro'] !== null) {
        $h .= '<hr class="my-3"><div class="d-flex justify-content-between align-items-baseline flex-wrap"><span class="fw-bold">Lucro ' . brl($r['lucro']) . '</span><span class="text-secondary">de ' . brl($r['meta_lucro']) . '</span></div>'
            . meta_barra((float)$r['pct_lucro'], 'Progresso da meta de lucro') . '<div class="small mt-1"><b>' . number_format((float)$r['pct_lucro'], 0, ',', '.') . '%</b>'
            . ($r['pct_lucro'] >= 100 ? ' · <i class="bi bi-trophy-fill" aria-hidden="true"></i> Meta de lucro batida!' : '') . '</div>';
    }
    return $h . '</div>';
}
