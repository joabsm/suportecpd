<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require __DIR__ . '/includes/whats.php';
require __DIR__ . '/includes/metas.php';

$s = $pdo->prepare('SELECT COALESCE(SUM(total),0) f, COALESCE(SUM(total-custo_total),0) l FROM vendas WHERE data_venda >= ?');
$s->execute([date('Y-m-01')]);
$mes = $s->fetch();
$areceber = (float)$pdo->query('SELECT COALESCE(SUM(GREATEST(p.valor - COALESCE(g.t,0),0)),0) FROM pedidos p LEFT JOIN (SELECT pedido_id, SUM(valor) t FROM pedido_pagamentos GROUP BY pedido_id) g ON g.pedido_id = p.id WHERE p.status <> \'Cancelado\'')->fetchColumn();
$abertos = (int)$pdo->query("SELECT COUNT(*) FROM pedidos WHERE status NOT IN ('Entregue','Cancelado')")->fetchColumn();
$baixo = $pdo->query('SELECT nome, estoque FROM produtos WHERE estoque <= 5 ORDER BY estoque, nome')->fetchAll();
$entregas = $pdo->query("SELECT cliente_nome, descricao, data_entrega FROM pedidos WHERE status NOT IN ('Entregue','Cancelado') ORDER BY data_entrega IS NULL, data_entrega LIMIT 5")->fetchAll();
$aniv = [];
foreach ($pdo->query('SELECT nome, telefone, data_nascimento FROM clientes WHERE data_nascimento IS NOT NULL') as $c) {
    $d = dias_aniv($c['data_nascimento']);
    if ($d <= 30) $aniv[] = $c + ['d' => $d];
}
usort($aniv, fn($a, $b) => $a['d'] <=> $b['d']);
$modelos = msg_modelos($pdo);
$cfgw = config_wa($pdo);
$cobrar = $pdo->query("SELECT p.id, p.cliente_nome, p.status, c.telefone, p.valor - COALESCE(g.t, 0) AS saldo
    FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id
    LEFT JOIN (SELECT pedido_id, SUM(valor) t FROM pedido_pagamentos GROUP BY pedido_id) g ON g.pedido_id = p.id
    WHERE p.status <> 'Cancelado' AND p.valor - COALESCE(g.t, 0) > 0 ORDER BY (p.status = 'Entregue') DESC, p.data_entrega IS NULL, p.data_entrega LIMIT 6")->fetchAll();

try { $meta = meta_resumo($pdo, date('Y-m')); } catch (Throwable) { $meta = null; }   // tabela metas ainda não criada
$metasCurtas = [];   // metas de hoje e da semana: só aparecem se tiverem sido definidas
try { foreach (['dia', 'semana'] as $tp) { $r = meta_resumo($pdo, periodo_atual($tp), $tp); if ($r['meta'] !== null) $metasCurtas[] = $r; } } catch (Throwable) { $metasCurtas = []; }
$s = $pdo->prepare('SELECT COALESCE(SUM(valor),0) FROM despesas WHERE data_despesa >= ?'); $s->execute([date('Y-m-01')]);
$despMes = (float)$s->fetchColumn();
$nSite = pedidos_site_novos(); $nCancel = pedidos_cancel_pendentes();
// Entradas × saídas dos últimos 7 dias (mesmas regras do Fluxo de caixa)
$ini7 = date('Y-m-d', strtotime('-6 days'));
$dias = [];
for ($k = 6; $k >= 0; $k--) $dias[date('Y-m-d', strtotime("-$k days"))] = ['e' => 0.0, 's' => 0.0];
try {
    try { $q = $pdo->prepare("SELECT g.data_pagamento d, SUM(g.valor) t FROM pedido_pagamentos g WHERE g.estornado = 0 AND g.data_pagamento >= ? GROUP BY g.data_pagamento"); $q->execute([$ini7]); }
    catch (Throwable) { $q = $pdo->prepare('SELECT data_pagamento d, SUM(valor) t FROM pedido_pagamentos WHERE data_pagamento >= ? GROUP BY data_pagamento'); $q->execute([$ini7]); }
    foreach ($q as $r) if (isset($dias[$r['d']])) $dias[$r['d']]['e'] += (float)$r['t'];
    $q = $pdo->prepare('SELECT v.data_venda d, SUM(v.total) t FROM vendas v LEFT JOIN pedidos po ON po.venda_id = v.id WHERE po.id IS NULL AND v.data_venda >= ? GROUP BY v.data_venda'); $q->execute([$ini7]);
    foreach ($q as $r) if (isset($dias[$r['d']])) $dias[$r['d']]['e'] += (float)$r['t'];
    $q = $pdo->prepare('SELECT data_despesa d, SUM(valor) t FROM despesas WHERE data_despesa >= ? GROUP BY data_despesa'); $q->execute([$ini7]);
    foreach ($q as $r) if (isset($dias[$r['d']])) $dias[$r['d']]['s'] += (float)$r['t'];
} catch (Throwable) {}
$maxDia = max(1, ...array_map(fn($d) => max($d['e'], $d['s']), array_values($dias)));
$tot7e = array_sum(array_column($dias, 'e')); $tot7s = array_sum(array_column($dias, 's'));
// Mais vendidos do mês (pedidos não cancelados + vendas de balcão)
$top = [];
try {
    $q = $pdo->prepare("SELECT i.descricao n, SUM(i.quantidade) q FROM pedido_itens i JOIN pedidos p ON p.id = i.pedido_id WHERE p.status <> 'Cancelado' AND p.criado_em >= ? GROUP BY i.descricao"); $q->execute([date('Y-m-01')]);
    foreach ($q as $r) $top[$r['n']] = ($top[$r['n']] ?? 0) + (int)$r['q'];
    $q = $pdo->prepare('SELECT i.produto_nome n, SUM(i.quantidade) q FROM venda_itens i JOIN vendas v ON v.id = i.venda_id LEFT JOIN pedidos po ON po.venda_id = v.id WHERE po.id IS NULL AND v.data_venda >= ? GROUP BY i.produto_nome'); $q->execute([date('Y-m-01')]);
    foreach ($q as $r) $top[$r['n']] = ($top[$r['n']] ?? 0) + (int)$r['q'];
} catch (Throwable) {}
arsort($top); $top = array_slice($top, 0, 5, true);
$semana = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
$semanaLonga = ['Domingo', 'Segunda-feira', 'Terça-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sábado'];
$meses = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
$lojaAberta = adm_loja_aberta();
page_start('Início', 'index');
$pri = explode(' ', trim((string)($_SESSION['user']['nome'] ?? 'Rainha')))[0];
?>
<div class="adm-cab">
  <div><h1>Olá, <?= e($pri) ?>! 👑</h1>
    <p><?= $semanaLonga[(int)date('w')] ?>, <?= (int)date('j') ?> de <?= $meses[(int)date('n')] ?> de <?= date('Y') ?><?= $lojaAberta === null ? '' : ' · ' . ($lojaAberta ? 'loja aberta recebendo pedidos' : 'loja online fechada no momento') ?></p></div>
  <div class="acoes"><a class="btn btn-outline-primary" href="orcamentos.php"><i class="bi bi-file-earmark-plus" aria-hidden="true"></i> Novo orçamento</a><a class="btn btn-primary" href="pedidos.php?novo=1"><i class="bi bi-plus-lg" aria-hidden="true"></i> Novo pedido</a></div>
</div>
<?php if ($nCancel > 0): ?>
<div class="alert alert-danger d-flex flex-wrap align-items-center justify-content-between gap-2" role="alert"><div><i class="bi bi-exclamation-octagon" aria-hidden="true"></i> <b><?= $nCancel === 1 ? 'Uma cliente pediu' : $nCancel . ' clientes pediram' ?> para cancelar <?= $nCancel === 1 ? 'um pedido' : 'pedidos' ?>.</b> Veja e responda em Pedidos.</div><a class="btn btn-danger btn-sm" href="pedidos.php?filtro=cancelamento">Ver pedidos</a></div>
<?php endif; ?>
<div class="kpis">
  <a class="kpi" href="vendas.php"><span class="rotulo"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i> Vendas do mês</span><div class="valor"><?= brl($mes['f']) ?></div><span class="variacao <?= $mes['l'] > 0 ? 'boa' : '' ?>">lucro de <?= brl($mes['l']) ?></span></a>
  <a class="kpi" href="pedidos.php"><span class="rotulo"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Pedidos em aberto</span><div class="valor"><?= $abertos ?></div><span class="variacao <?= $nCancel ? 'ruim' : '' ?>"><?= $nCancel ? ($nCancel === 1 ? '1 cancelamento para decidir' : $nCancel . ' cancelamentos para decidir') : ($nSite ? ($nSite === 1 ? '1 novo do site' : $nSite . ' novos do site') : 'nenhuma pendência') ?></span></a>
  <a class="kpi" href="pedidos.php?filtro=falta"><span class="rotulo"><i class="bi bi-hourglass-split" aria-hidden="true"></i> A receber</span><div class="valor"><?= brl($areceber) ?></div><span class="variacao">de pedidos ainda não pagos</span></a>
  <a class="kpi" href="despesas.php"><span class="rotulo"><i class="bi bi-wallet2" aria-hidden="true"></i> Despesas do mês</span><div class="valor"><?= brl($despMes) ?></div><span class="variacao">insumos, embalagens e entregas</span></a>
</div>
<div class="adm-grade">
<div>
  <section class="cardx" aria-labelledby="hGraf"><h2 class="fs-5" id="hGraf"><i class="bi bi-bar-chart-line" aria-hidden="true"></i> Entradas × Saídas · últimos 7 dias</h2>
    <p class="text-secondary small mb-0">Entraram <b><?= brl($tot7e) ?></b> e saíram <b><?= brl($tot7s) ?></b>, dia a dia. <a href="fluxo.php">Ver fluxo de caixa</a></p>
    <div class="grafico" role="img" aria-label="Gráfico de barras: entradas de <?= e(brl($tot7e)) ?> e saídas de <?= e(brl($tot7s)) ?> nos últimos 7 dias">
      <?php foreach ($dias as $d => $v): ?><div class="dia"><div class="barras"><div class="barra entrada" style="height:<?= max(2, round($v['e'] / $maxDia * 100)) ?>%" title="Entradas <?= e(brl($v['e'])) ?>"></div><div class="barra saida" style="height:<?= max(2, round($v['s'] / $maxDia * 100)) ?>%" title="Saídas <?= e(brl($v['s'])) ?>"></div></div><span><?= $semana[(int)date('w', strtotime($d))] ?> <?= (int)date('j', strtotime($d)) ?></span></div><?php endforeach; ?>
    </div>
    <div class="legenda"><span><i style="background:var(--pri)"></i>Entradas</span><span><i style="background:var(--dourado)"></i>Saídas</span></div>
  </section>
  <section class="cardx" aria-labelledby="hAt"><h2 class="fs-5" id="hAt"><i class="bi bi-bell" aria-hidden="true"></i> Precisa da sua atenção</h2>
    <?php $avs = adm_avisos(); foreach ($avs as $av): ?><a class="aviso-item <?= e($av['cor']) ?>" href="<?= e($av['href']) ?>"><i class="bi bi-<?= e($av['ico']) ?> ico" aria-hidden="true"></i><span><b><?= e($av['titulo']) ?></b><span><?= e($av['texto']) ?></span></span><i class="bi bi-chevron-right seta" aria-hidden="true"></i></a><?php endforeach; ?>
    <?php if (!$avs): ?><p class="text-secondary mb-0">Tudo em dia por aqui. 🎉</p><?php endif; ?>
  </section>
  <section class="cardx" aria-labelledby="hCob"><h2 class="fs-5" id="hCob"><i class="bi bi-cash-coin" aria-hidden="true"></i> Cobranças pendentes</h2>
    <?php foreach ($cobrar as $c):
        $txt = msg_render($modelos['cobranca']['texto'], ['nome' => explode(' ', trim($c['cliente_nome']))[0], 'pedido' => $c['id'], 'saldo' => brl($c['saldo']), 'loja' => $cfgw['loja'], 'pix' => $cfgw['pix']]); ?>
      <div class="li"><span><b>Pedido nº <?= (int)$c['id'] ?> · <?= e($c['cliente_nome']) ?></b><br><small class="text-secondary"><?= e($c['status']) ?> · falta <b style="color:var(--vermelho)"><?= brl($c['saldo']) ?></b></small></span>
        <?php if (strlen(preg_replace('/\D/', '', (string)$c['telefone'])) >= 8): ?><a class="btn-mini" href="<?= e(wa_link($c['telefone'], $txt)) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Cobrar</a><?php endif; ?></div>
    <?php endforeach; if (!$cobrar) echo '<p class="text-secondary mb-0">Nada a cobrar.</p>'; ?>
  </section>
  <section class="cardx" aria-labelledby="hAniv"><h2 class="fs-5" id="hAniv"><i class="bi bi-balloon-heart" aria-hidden="true"></i> Aniversariantes (30 dias)</h2>
    <?php foreach ($aniv as $c):
        $tel = preg_replace('/\D/', '', (string)$c['telefone']);
        $msg = msg_render($modelos['aniversario']['texto'], ['nome' => explode(' ', $c['nome'])[0], 'loja' => $cfgw['loja']]); ?>
      <div class="li"><span><b><?= e($c['nome']) ?></b> · <?= date('d/m', strtotime($c['data_nascimento'])) ?><br>
        <small class="text-secondary"><?= $c['d'] ? "em {$c['d']} dia" . ($c['d'] > 1 ? 's' : '') : '<b>É hoje!</b>' ?></small></span>
        <?php if ($tel): ?><a class="btn-mini" href="<?= e(wa_link($tel, $msg)) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Parabéns</a><?php endif; ?></div>
    <?php endforeach; if (!$aniv) echo '<p class="text-secondary mb-0">Nenhum aniversário próximo.</p>'; ?>
  </section>
</div>
<div>
  <?php if ($meta): ?><div class="mb-3"><?= meta_card_html($meta) ?></div><?php endif; ?>
  <?php foreach ($metasCurtas as $mc): ?><div class="mb-3"><?= meta_card_html($mc) ?></div><?php endforeach; ?>
  <section class="cardx" aria-labelledby="hPrazo"><h2 class="fs-5" id="hPrazo"><i class="bi bi-calendar-event" aria-hidden="true"></i> Próximos prazos</h2>
    <?php foreach ($entregas as $o): $dd = $o['data_entrega']; $hoje = $dd === date('Y-m-d'); $atras = $dd && $dd < date('Y-m-d'); ?>
      <div class="li"><span class="min-w-0"><b><?= e($o['cliente_nome']) ?></b><br><small class="text-secondary"><?= e(mb_substr((string)$o['descricao'], 0, 50)) ?></small></span><b class="text-nowrap" style="color:<?= $atras ? 'var(--vermelho)' : 'var(--marinho)' ?>"><?= $dd ? ($hoje ? 'hoje' : ($atras ? 'atrasado ' . date('d/m', strtotime($dd)) : date('d/m', strtotime($dd)))) : 'sem data' ?></b></div>
    <?php endforeach; if (!$entregas) echo '<p class="text-secondary mb-0">Nenhum pedido em aberto.</p>'; ?>
  </section>
  <section class="cardx" aria-labelledby="hTop"><h2 class="fs-5" id="hTop"><i class="bi bi-trophy" aria-hidden="true"></i> Mais vendidos do mês</h2>
    <?php $med = ['🥇', '🥈', '🥉', '4º', '5º']; $k = 0; foreach ($top as $n => $q): ?>
      <div class="li"><span><span aria-hidden="true" class="me-2"><?= $med[$k++] ?></span><b><?= e($n) ?></b></span><span class="text-secondary text-nowrap"><?= $q ?> un.</span></div>
    <?php endforeach; if (!$top) echo '<p class="text-secondary mb-0">Ainda sem vendas neste mês.</p>'; ?>
    <a class="btn btn-outline-primary btn-sm mt-3" href="relatorios.php">Ver relatórios</a>
  </section>
  <section class="cardx" id="estoque" aria-labelledby="hEst"><h2 class="fs-5" id="hEst"><i class="bi bi-box-seam" aria-hidden="true"></i> Estoque baixo</h2>
    <?php foreach ($baixo as $p): ?>
      <div class="li"><span><?= e($p['nome']) ?></span><span class="badge text-bg-danger"><?= (int)$p['estoque'] ?> un</span></div>
    <?php endforeach; if (!$baixo) echo '<p class="text-secondary mb-0">Tudo em dia.</p>'; ?>
  </section>
</div>
</div>
<?php page_end();
