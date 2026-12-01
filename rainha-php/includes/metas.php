<?php
// Metas de vendas: cálculo do progresso do mês e o cartão exibido no Início e na tela de Metas.
declare(strict_types=1);

function mes_extenso(string $ym): string {
    static $n = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    return $n[(int)substr($ym, 5, 2) - 1] . ' de ' . substr($ym, 0, 4);
}
function mes_valido(string $ym): bool { return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym); }

/** Vendido e lucro de cada mês (mesma conta do Início: total - custo das vendas). @return array<string,array{v:float,l:float}> */
function realizado_por_mes(PDO $pdo, string $de, string $ate): array {
    $s = $pdo->prepare("SELECT DATE_FORMAT(data_venda, '%Y-%m') m, SUM(total) v, SUM(total - custo_total) l FROM vendas WHERE data_venda BETWEEN ? AND ? GROUP BY DATE_FORMAT(data_venda, '%Y-%m')");
    $s->execute([$de, $ate]);
    $o = [];
    foreach ($s->fetchAll() as $r) $o[$r['m']] = ['v' => (float)$r['v'], 'l' => (float)$r['l']];
    return $o;
}

/** Situação do mês frente à meta. 'meta' é null quando ainda não foi definida. */
function meta_resumo(PDO $pdo, string $mes): array {
    $s = $pdo->prepare('SELECT valor_vendas, valor_lucro FROM metas WHERE mes = ?');
    $s->execute([$mes]);
    $m = $s->fetch() ?: null;
    $ini = "$mes-01";
    $real = realizado_por_mes($pdo, $ini, date('Y-m-t', strtotime($ini)))[$mes] ?? ['v' => 0.0, 'l' => 0.0];
    $hoje = date('Y-m');
    $diasMes = (int)date('t', strtotime($ini));
    $atual = $mes === $hoje;
    $decorridos = $atual ? (int)date('j') : ($mes < $hoje ? $diasMes : 0);
    $restantes = $atual ? $diasMes - (int)date('j') + 1 : 0;       // contando hoje
    $r = ['mes' => $mes, 'meta' => $m ? (float)$m['valor_vendas'] : null, 'meta_lucro' => ($m && $m['valor_lucro'] !== null) ? (float)$m['valor_lucro'] : null,
        'vendido' => $real['v'], 'lucro' => $real['l'], 'atual' => $atual, 'passado' => $mes < $hoje, 'restantes' => $restantes,
        'pct' => null, 'pct_lucro' => null, 'falta' => null, 'por_dia' => null, 'projecao' => null, 'batida' => false];
    if ($r['meta'] !== null && $r['meta'] > 0) {
        $r['pct'] = $real['v'] / $r['meta'] * 100;
        $r['falta'] = max(0.0, $r['meta'] - $real['v']);
        $r['batida'] = $real['v'] >= $r['meta'];
        if ($atual && $restantes > 0 && !$r['batida']) $r['por_dia'] = $r['falta'] / $restantes;
        if ($atual && $decorridos > 0) $r['projecao'] = $real['v'] / $decorridos * $diasMes;
    }
    if ($r['meta_lucro'] !== null && $r['meta_lucro'] > 0) $r['pct_lucro'] = $real['l'] / $r['meta_lucro'] * 100;
    return $r;
}

function meta_barra(float $pct, string $rotulo): string {
    $w = max(0, min(100, $pct));
    return '<div class="progress" role="progressbar" aria-label="' . e($rotulo) . '" aria-valuenow="' . (int)round($w) . '" aria-valuemin="0" aria-valuemax="100">'
        . '<div class="progress-bar' . ($pct >= 100 ? ' ok' : '') . '" style="width:' . number_format($w, 1, '.', '') . '%"></div></div>';
}

/** Cartão de progresso (Início e tela de Metas). $link = true mostra o atalho para a tela de Metas. */
function meta_card_html(array $r, bool $link = true): string {
    $h = '<div class="cardx h-100"><div class="d-flex justify-content-between align-items-start gap-2"><h2 class="fs-6 fw-bold mb-2"><i class="bi bi-bullseye" aria-hidden="true"></i> Meta de vendas · ' . e(mes_extenso($r['mes'])) . '</h2>'
        . ($link ? '<a class="small text-nowrap" href="metas.php">' . ($r['meta'] === null ? 'Definir meta' : 'Ver metas') . '</a>' : '') . '</div>';
    if ($r['meta'] === null) {
        return $h . '<p class="text-secondary mb-0">Nenhuma meta definida para este mês.' . ($link ? '' : ' Toque em “Definir meta”.') . '</p></div>';
    }
    $pct = (float)$r['pct'];
    $h .= '<div class="d-flex justify-content-between align-items-baseline flex-wrap"><span class="fs-4 fw-bold meta-val">' . brl($r['vendido']) . '</span><span class="text-secondary">de ' . brl($r['meta']) . '</span></div>'
        . meta_barra($pct, 'Progresso da meta de vendas') . '<div class="d-flex justify-content-between mt-1 small"><b>' . number_format($pct, 0, ',', '.') . '%</b><span>';
    if ($r['batida']) $h .= '<i class="bi bi-trophy-fill" aria-hidden="true"></i> <b>Meta batida!</b>' . ($r['vendido'] > $r['meta'] ? ' +' . brl($r['vendido'] - $r['meta']) . ' acima' : '');
    elseif ($r['passado']) $h .= 'Não atingida · faltaram ' . brl($r['falta']);
    else $h .= 'Faltam <b>' . brl($r['falta']) . '</b>';
    $h .= '</span></div>';
    if ($r['atual'] && !$r['batida']) {
        $h .= '<p class="small text-secondary mt-2 mb-0">' . ($r['restantes'] > 1 ? 'Restam ' . $r['restantes'] . ' dias' : 'Hoje é o último dia')
            . ': precisa vender cerca de <b>' . brl((float)$r['por_dia']) . '</b> por dia.';
        if ($r['projecao'] !== null) $h .= ' No ritmo atual, o mês fecha em ' . brl($r['projecao']) . ' (' . number_format($r['projecao'] / $r['meta'] * 100, 0, ',', '.') . '% da meta).';
        $h .= '</p>';
    }
    if ($r['pct_lucro'] !== null) {
        $h .= '<hr class="my-3"><div class="d-flex justify-content-between align-items-baseline flex-wrap"><span class="fw-bold">Lucro ' . brl($r['lucro']) . '</span><span class="text-secondary">de ' . brl($r['meta_lucro']) . '</span></div>'
            . meta_barra((float)$r['pct_lucro'], 'Progresso da meta de lucro') . '<div class="small mt-1"><b>' . number_format((float)$r['pct_lucro'], 0, ',', '.') . '%</b>'
            . ($r['pct_lucro'] >= 100 ? ' · <i class="bi bi-trophy-fill" aria-hidden="true"></i> Meta de lucro batida!' : '') . '</div>';
    }
    return $h . '</div>';
}
