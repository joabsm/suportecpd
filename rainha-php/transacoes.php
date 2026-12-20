<?php
// Transações do Mercado Pago (Pix e cartão): cada Pix gerado e cada pagamento com cartão aberto, pagos ou não,
// com taxa, valor líquido, parcelas, liberação do dinheiro e os códigos do Mercado Pago.
// "Consultar no Mercado Pago" busca na hora os detalhes completos (bandeira e final do cartão, e-mail de quem pagou, juros...).
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/cartao.php';

/* ---------------------------------------------------------------- consulta ao vivo no Mercado Pago (JSON) */
if (isset($_GET['mp'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $tipo = $_GET['tipo'] ?? ''; $rid = (int)($_GET['id'] ?? 0);
    $token = mp_token($pdo);
    $saida = fn(array $l, string $erro = '') => exit(json_encode(['ok' => $erro === '', 'erro' => $erro, 'linhas' => $l], JSON_UNESCAPED_UNICODE));
    if ($token === '') $saida([], 'Sem Access Token do Mercado Pago (Minha loja → Pagamento).');
    $dt = fn($v) => $v && strtotime((string)$v) ? date('d/m/Y H:i', strtotime((string)$v)) : '';
    $st = ['approved' => 'Aprovado', 'accredited' => 'Creditado', 'pending' => 'Pendente', 'in_process' => 'Em análise', 'authorized' => 'Autorizado', 'rejected' => 'Recusado', 'cancelled' => 'Cancelado', 'canceled' => 'Cancelado', 'refunded' => 'Devolvido', 'charged_back' => 'Contestado no banco', 'processed' => 'Pago', 'action_required' => 'Aguardando a cliente', 'expired' => 'Expirado', 'created' => 'Criado', 'waiting_payment' => 'Aguardando pagamento', 'released' => 'Liberado', 'pending_release' => 'A liberar', 'waiting_transfer' => 'aguardando o Pix', 'cc_rejected_insufficient_amount' => 'saldo insuficiente', 'cc_rejected_bad_filled_security_code' => 'código de segurança errado', 'cc_rejected_bad_filled_date' => 'validade errada', 'cc_rejected_bad_filled_other' => 'dados do cartão errados', 'cc_rejected_call_for_authorize' => 'precisa autorizar com o banco', 'cc_rejected_high_risk' => 'recusado por segurança', 'cc_rejected_other_reason' => 'recusado pelo banco', 'pending_contingency' => 'em análise', 'pending_review_manual' => 'em análise manual', 'by_payer' => 'pela cliente', 'by_collector' => 'pela loja', 'expired' => 'Expirado'];
    $tr = fn($v) => $st[(string)$v] ?? (string)$v;
    $sit = fn($s, $d) => $tr($s) . (!empty($d) && $tr($d) !== $tr($s) ? ' (' . $tr($d) . ')' : '');
    if ($tipo === 'pix') {
        $q = $pdo->prepare('SELECT mp_order FROM pedido_pix WHERE id = ?'); $q->execute([$rid]); $ord = (string)$q->fetchColumn();
        if ($ord === '') $saida([], 'Pix não encontrado.');
        $r = mp_http('GET', '/v1/orders/' . rawurlencode($ord), $token);
        if ($r['http'] !== 200 || !is_array($r['json'])) $saida([], 'O Mercado Pago não respondeu: ' . mp_erro_texto($r));
        $j = $r['json']; $pg = $j['transactions']['payments'][0] ?? [];
        $saida(array_values(array_filter([
            ['Situação no Mercado Pago', $sit($j['status'] ?? '', $j['status_detail'] ?? '')],
            ['Valor', isset($j['total_amount']) ? brl((float)$j['total_amount']) : ''],
            ['Valor pago', isset($j['total_paid_amount']) ? brl((float)$j['total_paid_amount']) : ''],
            ['Meio', strtoupper((string)($pg['payment_method']['id'] ?? 'pix'))],
            ['Situação do pagamento', $sit($pg['status'] ?? '', $pg['status_detail'] ?? '')],
            ['Criado em', $dt($j['created_date'] ?? '')],
            ['Última atualização', $dt($j['last_updated_date'] ?? '')],
            ['E-mail de quem pagou', (string)($j['payer']['email'] ?? '')],
            ['Código da order', (string)($j['id'] ?? $ord)],
            ['Código do pagamento', (string)($pg['id'] ?? '')],
            ['Referência', (string)($j['external_reference'] ?? '')],
        ], fn($x) => $x[1] !== '')));
    }
    if ($tipo === 'cartao') {
        $q = $pdo->prepare('SELECT pedido_id, mp_pagamento FROM pedido_cartao WHERE id = ?'); $q->execute([$rid]); $c = $q->fetch();
        if (!$c) $saida([], 'Pagamento não encontrado.');
        $tentativas = mp_buscar_pagamentos($pdo, 'sort=date_created&criteria=desc&limit=20&external_reference=' . rawurlencode(cartao_ref((int)$c['pedido_id'])));
        if ($tentativas === null) $saida([], 'O Mercado Pago não respondeu agora. Tente de novo.');
        $p = null;
        foreach ($tentativas as $x) if ((string)$x['id'] === (string)$c['mp_pagamento']) $p = $x;
        if (!$p && $c['mp_pagamento']) { $r = mp_http('GET', '/v1/payments/' . rawurlencode((string)$c['mp_pagamento']), $token); if ($r['http'] === 200 && is_array($r['json'])) $p = $r['json']; }
        $p ??= $tentativas[0] ?? null;
        if (!$p) $saida([['Situação', 'A cliente ainda não tentou pagar este link.']]);
        $fee = []; foreach ((array)($p['fee_details'] ?? []) as $f) $fee[] = ($f['type'] === 'mercadopago_fee' ? 'Mercado Pago' : ($f['type'] === 'financing_fee' ? 'Juros do parcelamento' : (string)$f['type'])) . ' ' . brl((float)($f['amount'] ?? 0)) . (($f['fee_payer'] ?? '') === 'payer' ? ' (pago pela cliente)' : '');
        $outras = array_values(array_filter($tentativas, fn($x) => (string)$x['id'] !== (string)$p['id']));
        $saida(array_values(array_filter([
            ['Situação no Mercado Pago', $sit($p['status'] ?? '', $p['status_detail'] ?? '')],
            ['Forma', cartao_forma($p) . (!empty($p['payment_method_id']) ? ' · ' . ucfirst((string)$p['payment_method_id']) : '')],
            ['Cartão', !empty($p['card']['last_four_digits']) ? 'final ' . $p['card']['last_four_digits'] . (!empty($p['card']['cardholder']['name']) ? ' · ' . $p['card']['cardholder']['name'] : '') : ''],
            ['Parcelas', !empty($p['installments']) ? $p['installments'] . 'x' . (!empty($p['transaction_details']['installment_amount']) ? ' de ' . brl((float)$p['transaction_details']['installment_amount']) : '') : ''],
            ['Valor da compra', isset($p['transaction_amount']) ? brl((float)$p['transaction_amount']) : ''],
            ['Total pago pela cliente (com juros)', isset($p['transaction_details']['total_paid_amount']) ? brl((float)$p['transaction_details']['total_paid_amount']) : ''],
            ['Taxas', implode(' · ', $fee)],
            ['Líquido para a loja', isset($p['transaction_details']['net_received_amount']) ? brl((float)$p['transaction_details']['net_received_amount']) : ''],
            ['Liberação do dinheiro', $dt($p['money_release_date'] ?? '') . (!empty($p['money_release_status']) ? ' (' . $tr($p['money_release_status']) . ')' : '')],
            ['Criado em', $dt($p['date_created'] ?? '')],
            ['Aprovado em', $dt($p['date_approved'] ?? '')],
            ['E-mail de quem pagou', (string)($p['payer']['email'] ?? '')],
            ['Código de autorização', (string)($p['authorization_code'] ?? '')],
            ['Código do pagamento', (string)($p['id'] ?? '')],
            ['Outras tentativas', $outras ? implode(' · ', array_map(fn($x) => $tr($x['status'] ?? '') . ' ' . brl((float)($x['transaction_amount'] ?? 0)) . ' em ' . $dt($x['date_created'] ?? ''), $outras)) : ''],
        ], fn($x) => trim((string)$x[1]) !== '')));
    }
    $saida([], 'Tipo inválido.');
}

/* ---------------------------------------------------------------- lista */
$per = in_array($_GET['p'] ?? '', ['mes', 'passado', '30', 'tudo', 'datas'], true) ? $_GET['p'] : 'mes';
$de = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['de'] ?? '')) ? $_GET['de'] : date('Y-m-01');
$ate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['ate'] ?? '')) ? $_GET['ate'] : date('Y-m-d');
[$ini, $fim] = match ($per) {
    'passado' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    '30' => [date('Y-m-d', strtotime('-30 days')), date('Y-m-d')],
    'tudo' => ['1970-01-01', '2999-12-31'],
    'datas' => [min($de, $ate), max($de, $ate)],
    default => [date('Y-m-01'), date('Y-m-t')],
};
$tipoF = in_array($_GET['t'] ?? '', ['pix', 'cartao'], true) ? $_GET['t'] : '';
$sitF = in_array($_GET['s'] ?? '', ['pagas', 'aguardando', 'nao', 'devolvidas'], true) ? $_GET['s'] : '';
$busca = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);

$lista = [];
try {
    $q = $pdo->prepare("SELECT x.id, 'pix' AS tipo, x.pedido_id, p.cliente_nome, p.excluido_em, x.valor AS cobrado, 0 AS acrescimo, x.status, x.mp_order AS ref, NULL AS preferencia, NULL AS detalhe,
            x.criado_em, x.pago_em, x.expira, g.id AS gid, g.mp_pagamento, g.forma, g.valor AS pago_valor, g.taxa, g.taxa_estimada, g.liquido, g.parcelas, g.liberacao, g.estornado
        FROM pedido_pix x JOIN pedidos p ON p.id = x.pedido_id LEFT JOIN pedido_pagamentos g ON g.pedido_id = x.pedido_id AND g.mp_order = x.mp_order
        WHERE DATE(x.criado_em) BETWEEN ? AND ?");
    $q->execute([$ini, $fim]); $lista = $q->fetchAll();
} catch (Throwable) {}
try {
    $q = $pdo->prepare("SELECT c.id, 'cartao' AS tipo, c.pedido_id, p.cliente_nome, p.excluido_em, c.total AS cobrado, c.acrescimo, c.status, c.mp_pagamento AS ref, c.preferencia, c.detalhe,
            c.criado_em, c.pago_em, c.expira, g.id AS gid, g.mp_pagamento, g.forma, g.valor AS pago_valor, g.taxa, g.taxa_estimada, g.liquido, g.parcelas, g.liberacao, g.estornado
        FROM pedido_cartao c JOIN pedidos p ON p.id = c.pedido_id LEFT JOIN pedido_pagamentos g ON g.pedido_id = c.pedido_id AND g.mp_pagamento = c.mp_pagamento
        WHERE DATE(c.criado_em) BETWEEN ? AND ?");
    $q->execute([$ini, $fim]); $lista = array_merge($lista, $q->fetchAll());
} catch (Throwable) {}

/** Situação para mostrar: pago, devolvido, aguardando, em análise, expirado, cancelado, recusado. */
function tx_situacao(array $x): array {
    if ($x['gid'] && (int)$x['estornado']) return ['devolvida', 'Devolvido / contestado', 'neutro'];
    if ($x['status'] === 'Pago' || $x['gid']) return ['paga', 'Pago', 'ok'];
    if ($x['status'] === 'Em análise') return ['aguardando', 'Em análise', 'pend'];
    if ($x['status'] === 'Aguardando') {
        if ($x['expira'] && strtotime((string)$x['expira']) < time()) return ['nao', 'Expirado', 'neutro'];
        return ['aguardando', ($x['detalhe'] ?? '') === 'recusado' ? 'Aguardando (cartão recusado)' : 'Aguardando', 'pend'];
    }
    $rot = ['Expirado' => 'Expirado', 'Cancelado' => $x['tipo'] === 'cartao' ? 'Substituído por outro link' : 'Cancelado', 'Recusado' => 'Recusado', 'Erro' => 'Não gerado (erro)'][$x['status']] ?? $x['status'];
    return ['nao', $rot, 'neutro'];
}
$lista = array_values(array_filter($lista, function ($x) use ($tipoF, $sitF, $busca) {
    if ($tipoF && $x['tipo'] !== $tipoF) return false;
    if ($sitF) { $s = tx_situacao($x)[0]; if (($sitF === 'pagas' && $s !== 'paga') || ($sitF === 'aguardando' && $s !== 'aguardando') || ($sitF === 'nao' && $s !== 'nao') || ($sitF === 'devolvidas' && $s !== 'devolvida')) return false; }
    if ($busca !== '') {
        $b = mb_strtolower(trim(preg_replace('/^(pedido|n[º°o.]*|#)\s*/iu', '', $busca)));
        if (ctype_digit($b) && strlen($b) < 7) { if ((int)$b !== (int)$x['pedido_id']) return false; }   // número curto = nº do pedido
        elseif (!str_contains(mb_strtolower($x['cliente_nome'] . ' ' . $x['ref'] . ' ' . $x['preferencia'] . ' ' . $x['mp_pagamento']), $b)) return false;
    }
    return true;
}));
usort($lista, fn($a, $b) => strcmp((string)$b['criado_em'], (string)$a['criado_em']) ?: $b['id'] <=> $a['id']);

$tot = ['n' => count($lista), 'pagas' => 0, 'recebido' => 0.0, 'taxa' => 0.0, 'liquido' => 0.0, 'aliberar' => 0.0, 'aguardando' => 0.0, 'nAg' => 0, 'pix' => 0.0, 'cartao' => 0.0];
foreach ($lista as $x) {
    $s = tx_situacao($x)[0];
    if ($s === 'paga') {
        $bruto = (float)$x['pago_valor'] + (float)$x['acrescimo']; $liq = $x['liquido'] !== null ? (float)$x['liquido'] : $bruto - (float)$x['taxa'];
        $tot['pagas']++; $tot['recebido'] += $bruto; $tot['taxa'] += (float)$x['taxa']; $tot['liquido'] += $liq; $tot[$x['tipo']] += $bruto;
        if ($x['liberacao'] && $x['liberacao'] > date('Y-m-d')) $tot['aliberar'] += $liq;
    } elseif ($s === 'aguardando') { $tot['nAg']++; $tot['aguardando'] += (float)$x['cobrado']; }
}

/* ---------------------------------------------------------------- planilha (CSV) */
if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="transacoes-' . $ini . '-a-' . min($fim, date('Y-m-d')) . '.csv"');
    $f = fopen('php://output', 'w'); fwrite($f, "\xEF\xBB\xBF");
    $n = fn($v) => $v === null || $v === '' ? '' : number_format((float)$v, 2, ',', '');
    fputcsv($f, ['Criado em', 'Tipo', 'Pedido', 'Cliente', 'Valor cobrado', 'Acréscimo', 'Situação', 'Forma', 'Parcelas', 'Taxa', 'Taxa estimada', 'Líquido', 'Liberação', 'Pago em', 'Código Mercado Pago', 'Preferência'], ';');
    foreach ($lista as $x) fputcsv($f, [date('d/m/Y H:i', strtotime((string)$x['criado_em'])), $x['tipo'] === 'pix' ? 'Pix' : 'Cartão', $x['pedido_id'], $x['cliente_nome'], $n($x['cobrado']), $n($x['acrescimo']), tx_situacao($x)[1], (string)$x['forma'], (string)$x['parcelas'], $n($x['taxa']), (int)$x['taxa_estimada'] ? 'sim' : '', $n($x['liquido']), $x['liberacao'] ? date('d/m/Y', strtotime((string)$x['liberacao'])) : '', $x['pago_em'] ? date('d/m/Y H:i', strtotime((string)$x['pago_em'])) : '', $x['tipo'] === 'pix' ? $x['ref'] : (string)$x['mp_pagamento'], (string)$x['preferencia']], ';');
    exit;
}

$qs = fn(array $mudar) => 'transacoes.php?' . http_build_query(array_filter(array_merge(['p' => $per, 'de' => $per === 'datas' ? $de : null, 'ate' => $per === 'datas' ? $ate : null, 't' => $tipoF, 's' => $sitF, 'q' => $busca], $mudar), fn($v) => $v !== null && $v !== ''));
$dth = fn($v) => $v ? date('d/m/Y H:i', strtotime((string)$v)) : '';
page_start('Transações', 'transacoes');
?>
<div class="adm-cab"><div><h1>Transações</h1><p>Pix e cartão pelo Mercado Pago: cada cobrança gerada, paga ou não, com taxa, valor líquido e liberação do dinheiro.</p></div>
  <div class="d-flex gap-2 flex-wrap"><a class="btn btn-outline-primary" href="<?= e($qs(['csv' => 1])) ?>"><i class="bi bi-filetype-csv" aria-hidden="true"></i> Baixar planilha</a></div></div>

<form class="tx-filtros" method="get" action="transacoes.php">
  <div class="chips mb-3" role="group" aria-label="Período">
    <?php foreach (['mes' => 'Este mês', 'passado' => 'Mês passado', '30' => '30 dias', 'tudo' => 'Tudo', 'datas' => 'Escolher datas'] as $k => $rot): ?><a class="chip<?= $per === $k ? ' ativo' : '' ?>" href="<?= e($qs(['p' => $k])) ?>"<?= $per === $k ? ' aria-current="true"' : '' ?>><?= e($rot) ?></a><?php endforeach; ?>
  </div>
  <input type="hidden" name="p" value="<?= e($per === 'datas' ? 'datas' : $per) ?>">
  <div class="row g-2 align-items-end">
    <?php if ($per === 'datas'): ?>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="txDe">De</label><input class="form-control" type="date" id="txDe" name="de" value="<?= e($de) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="txAte">Até</label><input class="form-control" type="date" id="txAte" name="ate" value="<?= e($ate) ?>"></div>
    <?php endif; ?>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="txT">Tipo</label><select class="form-select" id="txT" name="t"><option value="">Pix e cartão</option><option value="pix"<?= $tipoF === 'pix' ? ' selected' : '' ?>>Só Pix</option><option value="cartao"<?= $tipoF === 'cartao' ? ' selected' : '' ?>>Só cartão</option></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="txS">Situação</label><select class="form-select" id="txS" name="s"><option value="">Todas</option><?php foreach (['pagas' => 'Pagas', 'aguardando' => 'Aguardando', 'nao' => 'Não pagas (expiradas, canceladas)', 'devolvidas' => 'Devolvidas / contestadas'] as $k => $rot): ?><option value="<?= $k ?>"<?= $sitF === $k ? ' selected' : '' ?>><?= e($rot) ?></option><?php endforeach; ?></select></div>
    <div class="col-12 col-md"><label class="form-label small mb-1" for="txQ">Buscar</label><input class="form-control" id="txQ" name="q" value="<?= e($busca) ?>" placeholder="Cliente, nº do pedido ou código do Mercado Pago"></div>
    <div class="col-12 col-md-auto"><button class="btn btn-primary w-100"><i class="bi bi-funnel" aria-hidden="true"></i> Filtrar</button></div>
  </div>
</form>

<div class="totais-linha mt-3">
  <div class="total-chip">Pagas<b><?= $tot['pagas'] ?> de <?= $tot['n'] ?></b></div>
  <div class="total-chip">Recebido<b class="text-success"><?= brl($tot['recebido']) ?></b></div>
  <div class="total-chip">Taxas<b class="text-danger"><?= brl($tot['taxa']) ?></b></div>
  <div class="total-chip">Líquido<b><?= brl($tot['liquido']) ?></b></div>
  <div class="total-chip" title="Dinheiro de cartão que o Mercado Pago ainda vai liberar">A liberar<b><?= brl($tot['aliberar']) ?></b></div>
  <div class="total-chip">Aguardando<b><?= $tot['nAg'] ?> · <?= brl($tot['aguardando']) ?></b></div>
  <?php if ($tot['recebido'] > 0): ?><div class="total-chip">Pix / cartão<b><?= brl($tot['pix']) ?> · <?= brl($tot['cartao']) ?></b></div><?php endif; ?>
</div>

<?php if (!$lista): ?>
  <div class="cardx text-center text-secondary py-5"><i class="bi bi-receipt fs-1 d-block mb-2" aria-hidden="true"></i>Nenhuma transação <?= $tipoF || $sitF || $busca !== '' ? 'com esses filtros' : 'neste período' ?>.<?php if (!mp_cfg($pdo)['token']): ?><br>O Pix e o cartão se ligam em <a href="catalogo.php#pagamento">Minha loja → Pagamento</a>.<?php endif; ?></div>
<?php else: ?>
<div class="tx-lista" role="list">
  <?php foreach ($lista as $x): [$sk, $srot, $scls] = tx_situacao($x); $ehPix = $x['tipo'] === 'pix'; $did = $x['tipo'] . $x['id'];
        $bruto = $x['gid'] ? (float)$x['pago_valor'] + (float)$x['acrescimo'] : (float)$x['cobrado']; ?>
  <details class="tx-item" role="listitem" id="tx-<?= e($did) ?>">
    <summary>
      <span class="tx-tipo <?= $ehPix ? 'pix' : 'cartao' ?>"><?= $ehPix ? '<img src="assets/pix.svg" alt="" width="20" height="20">' : '<i class="bi bi-credit-card-2-front" aria-hidden="true"></i>' ?><span class="visually-hidden"><?= $ehPix ? 'Pix' : 'Cartão' ?></span></span>
      <span class="tx-princ"><b>Pedido nº <?= (int)$x['pedido_id'] ?> · <?= e($x['cliente_nome']) ?><?= $x['excluido_em'] ? ' <span class="selo selo-excl">pedido excluído</span>' : '' ?></b>
        <small><?= e($dth($x['criado_em'])) ?> · <?= $ehPix ? 'Pix' : e($x['forma'] ?: 'Cartão (Checkout Pro)') ?><?= $x['taxa'] !== null && $sk === 'paga' ? ' · taxa ' . brl($x['taxa']) . ((int)$x['taxa_estimada'] ? '*' : '') : '' ?></small></span>
      <span class="tx-valor"><b><?= brl($bruto) ?></b><span class="selo selo-<?= $scls ?>"><?= e($srot) ?></span></span>
      <i class="bi bi-chevron-down tx-seta" aria-hidden="true"></i>
    </summary>
    <div class="tx-det">
      <dl class="tx-dl">
        <div><dt>Tipo</dt><dd><?= $ehPix ? 'Pix (Mercado Pago)' : 'Cartão · Checkout Pro' ?></dd></div>
        <div><dt>Situação</dt><dd><?= e($srot) ?></dd></div>
        <div><dt>Valor cobrado</dt><dd><?= brl($x['cobrado']) ?><?= (float)$x['acrescimo'] > 0 ? ' <span class="text-secondary">(inclui acréscimo de ' . brl($x['acrescimo']) . ')</span>' : '' ?></dd></div>
        <div><dt>Criado em</dt><dd><?= e($dth($x['criado_em'])) ?></dd></div>
        <?php if ($x['pago_em']): ?><div><dt>Pago em</dt><dd><?= e($dth($x['pago_em'])) ?></dd></div><?php endif; ?>
        <?php if ($x['expira'] && $sk !== 'paga'): ?><div><dt><?= strtotime((string)$x['expira']) < time() ? 'Expirou em' : 'Vale até' ?></dt><dd><?= e($dth($x['expira'])) ?></dd></div><?php endif; ?>
        <?php if ($x['gid']): ?>
          <div><dt>Forma</dt><dd><?= e($x['forma']) ?><?= $x['parcelas'] > 1 ? ' (' . (int)$x['parcelas'] . 'x)' : '' ?></dd></div>
          <div><dt>Taxa</dt><dd><?= $x['taxa'] !== null ? brl($x['taxa']) . ((int)$x['taxa_estimada'] ? ' <span class="text-secondary">(estimada pela % de Minha loja)</span>' : '') : '—' ?></dd></div>
          <div><dt>Líquido</dt><dd><?= $x['liquido'] !== null ? brl($x['liquido']) : '—' ?></dd></div>
          <?php if ($x['liberacao']): ?><div><dt>Liberação</dt><dd><?= dt($x['liberacao']) ?><?= $x['liberacao'] > date('Y-m-d') ? ' <span class="text-secondary">(a liberar)</span>' : ' <span class="text-secondary">(liberado)</span>' ?></dd></div><?php endif; ?>
        <?php endif; ?>
        <div><dt><?= $ehPix ? 'Código da order' : 'Código do pagamento' ?></dt><dd><code><?= e($ehPix ? (string)$x['ref'] : ((string)$x['mp_pagamento'] ?: '—')) ?></code></dd></div>
        <?php if (!$ehPix): ?><div><dt>Preferência</dt><dd><code class="text-break"><?= e((string)$x['preferencia']) ?></code></dd></div><?php endif; ?>
      </dl>
      <div class="d-flex flex-wrap gap-2 mt-2">
        <a class="btn btn-outline-primary btn-sm" href="pedido_detalhe.php?id=<?= (int)$x['pedido_id'] ?>"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Detalhes do pedido</a>
        <?php if ($x['gid']): ?><a class="btn btn-outline-primary btn-sm" href="<?= e(comprovante_url($pdo, (int)$x['gid'])) ?>" target="_blank" rel="noopener"><i class="bi bi-receipt" aria-hidden="true"></i> Comprovante</a><?php endif; ?>
        <button type="button" class="btn btn-primary btn-sm" data-consultar="<?= e($x['tipo']) ?>" data-id="<?= (int)$x['id'] ?>"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Consultar no Mercado Pago</button>
      </div>
      <div class="tx-mp" hidden aria-live="polite"></div>
    </div>
  </details>
  <?php endforeach; ?>
</div>
<?php if ($tot['pagas'] && array_filter($lista, fn($x) => (int)$x['taxa_estimada'])): ?><p class="small text-secondary mt-2">* Taxa estimada pela % configurada em Minha loja → Pagamento (no Pix o Mercado Pago não informa a taxa pelo sistema).</p><?php endif; ?>
<?php endif; ?>
<script>
document.querySelectorAll('[data-consultar]').forEach(b => b.addEventListener('click', async () => {
  const box = b.closest('.tx-det').querySelector('.tx-mp');
  b.disabled = true; const t = b.innerHTML; b.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Consultando…';
  box.hidden = false; box.innerHTML = window.RainhaEsqueleto ? RainhaEsqueleto(4) : '';
  try {
    const r = await fetch('transacoes.php?mp=1&tipo=' + encodeURIComponent(b.dataset.consultar) + '&id=' + encodeURIComponent(b.dataset.id), {credentials: 'same-origin', headers: {Accept: 'application/json'}});
    const j = await r.json();
    box.innerHTML = ''; box.classList.remove('revelando'); void box.offsetWidth; box.classList.add('revelando');
    if (!j.ok) { box.innerHTML = '<div class="alert alert-warning py-2 mb-0"></div>'; box.firstChild.textContent = j.erro; }
    else {
      const h = document.createElement('div'); h.className = 'tx-mp-cab'; h.innerHTML = '<img src="assets/mercadopago.svg" alt="" width="20" height="20"> Dados do Mercado Pago agora'; box.append(h);
      const dl = document.createElement('dl'); dl.className = 'tx-dl';
      j.linhas.forEach(([k, v]) => { const d = document.createElement('div'); const dt = document.createElement('dt'); dt.textContent = k; const dd = document.createElement('dd'); dd.textContent = v; d.append(dt, dd); dl.append(d); });
      box.append(dl);
    }
  } catch (e) { box.innerHTML = '<div class="alert alert-warning py-2 mb-0">Não foi possível consultar agora. Tente de novo.</div>'; }
  b.disabled = false; b.innerHTML = t;
}));
</script>
<?php page_end();
