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
page_start('Início', 'index');
?>
<h1 class="mb-3">Olá, Rainha!</h1>
<?php if (($nCancel = pedidos_cancel_pendentes()) > 0): ?>
<div class="alert alert-danger d-flex flex-wrap align-items-center justify-content-between gap-2" role="alert"><div><i class="bi bi-exclamation-octagon" aria-hidden="true"></i> <b><?= $nCancel === 1 ? 'Uma cliente pediu' : $nCancel . ' clientes pediram' ?> para cancelar <?= $nCancel === 1 ? 'um pedido' : 'pedidos' ?>.</b> Veja e responda em Pedidos.</div><a class="btn btn-danger btn-sm" href="pedidos.php">Ver pedidos</a></div>
<?php endif; ?>
<div class="row g-3 mb-3">
  <?php foreach ([['Vendas do mês', brl($mes['f'])], ['Lucro do mês', brl($mes['l'])], ['Pedidos em aberto', $abertos], ['A receber', brl($areceber)], ['Estoque baixo', count($baixo)]] as [$l, $v]): ?>
    <div class="col-6 col-lg"><div class="cardx stat"><small><?= $l ?></small><b><?= $v ?></b></div></div>
  <?php endforeach; ?>
</div>
<div class="row g-3">
  <?php foreach ($metasCurtas as $mc): ?><div class="col-12 col-md-6 col-lg-4"><?= meta_card_html($mc) ?></div><?php endforeach; ?>
  <?php if ($meta): ?><div class="col-12 col-lg-<?= $metasCurtas ? 4 : 8 ?>"><?= meta_card_html($meta) ?></div><?php endif; ?>
  <div class="col-lg-4"><div class="cardx h-100"><h2 class="fs-6 fw-bold"><i class="bi bi-balloon-heart" aria-hidden="true"></i> Aniversariantes (30 dias)</h2>
    <?php foreach ($aniv as $c):
        $tel = preg_replace('/\D/', '', (string)$c['telefone']);
        $msg = msg_render($modelos['aniversario']['texto'], ['nome' => explode(' ', $c['nome'])[0], 'loja' => $cfgw['loja']]); ?>
      <div class="li"><span><b><?= e($c['nome']) ?></b> · <?= date('d/m', strtotime($c['data_nascimento'])) ?><br>
        <small class="text-secondary"><?= $c['d'] ? "em {$c['d']} dia" . ($c['d'] > 1 ? 's' : '') : '<b>É hoje!</b>' ?></small></span>
        <?php if ($tel): ?><a href="<?= e(wa_link($tel, $msg)) ?>" target="_blank" rel="noopener">Enviar parabéns</a><?php endif; ?></div>
    <?php endforeach; if (!$aniv) echo '<p class="text-secondary mb-0">Nenhum aniversário próximo.</p>'; ?>
  </div></div>
  <div class="col-lg-4"><div class="cardx h-100"><h2 class="fs-6 fw-bold"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Próximas entregas</h2>
    <?php foreach ($entregas as $o): ?>
      <div class="li"><span><b><?= e($o['cliente_nome']) ?></b><br><small class="text-secondary"><?= e(mb_substr((string)$o['descricao'], 0, 50)) ?></small></span><span class="badge text-bg-light"><?= dt($o['data_entrega']) ?></span></div>
    <?php endforeach; if (!$entregas) echo '<p class="text-secondary mb-0">Nenhum pedido em aberto.</p>'; ?>
  </div></div>
  <div class="col-lg-4"><div class="cardx h-100"><h2 class="fs-6 fw-bold"><i class="bi bi-box-seam" aria-hidden="true"></i> Estoque baixo</h2>
    <?php foreach ($baixo as $p): ?>
      <div class="li"><span><?= e($p['nome']) ?></span><span class="badge text-bg-danger"><?= (int)$p['estoque'] ?> un</span></div>
    <?php endforeach; if (!$baixo) echo '<p class="text-secondary mb-0">Tudo em dia.</p>'; ?>
  </div></div>
  <div class="col-lg-4"><div class="cardx h-100"><h2 class="fs-6 fw-bold"><i class="bi bi-cash-coin" aria-hidden="true"></i> Cobranças pendentes</h2>
    <?php foreach ($cobrar as $c):
        $txt = msg_render($modelos['cobranca']['texto'], ['nome' => explode(' ', trim($c['cliente_nome']))[0], 'pedido' => $c['id'], 'saldo' => brl($c['saldo']), 'loja' => $cfgw['loja'], 'pix' => $cfgw['pix']]); ?>
      <div class="li"><span><b><?= e($c['cliente_nome']) ?></b> <small class="text-secondary">#<?= (int)$c['id'] ?></small><br><small class="text-secondary"><?= e($c['status']) ?> · saldo <b><?= brl($c['saldo']) ?></b></small></span>
        <a href="<?= e(wa_link($c['telefone'], $txt)) ?>" target="_blank" rel="noopener">Cobrar</a></div>
    <?php endforeach; if (!$cobrar) echo '<p class="text-secondary mb-0">Nada a cobrar.</p>'; ?>
  </div></div>
</div>
<?php page_end();
