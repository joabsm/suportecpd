<?php
// Detalhes completos de um pedido, também do cancelado e do excluído (aberto pelo Fluxo de caixa, Cancelados e Transações).
// ?parcial=1 devolve só o conteúdo, para a janela do Fluxo. ?baixa=N mostra o resumo de um pedido apagado em versões antigas.
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/cartao.php';
require_once __DIR__ . '/includes/provas.php';

$parcial = isset($_GET['parcial']);
$id = (int)($_GET['id'] ?? 0);
$o = null;
if ($id > 0) {
    $q = $pdo->prepare('SELECT p.*, c.telefone AS tel_cliente, NULL AS email_cliente FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.id = ?');
    $q->execute([$id]); $o = $q->fetch() ?: null;
}
$baixas = [];
try {
    if ($id > 0) { $q = $pdo->prepare('SELECT * FROM pedido_baixas WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]); }
    else { $q = $pdo->prepare('SELECT * FROM pedido_baixas WHERE id = ?'); $q->execute([(int)($_GET['baixa'] ?? 0)]); }
    $baixas = $q->fetchAll();
} catch (Throwable) {}
if (!$o && $baixas && $baixas[0]['pedido_id']) {   // baixa de um pedido que ainda existe
    $q = $pdo->prepare('SELECT p.*, c.telefone AS tel_cliente, NULL AS email_cliente FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.id = ?');
    $q->execute([(int)$baixas[0]['pedido_id']]); $o = $q->fetch() ?: null;
}
$dth = fn($v) => $v ? date('d/m/Y H:i', strtotime((string)$v)) : '';
$linha = fn(string $k, string $v) => $v === '' ? '' : '<div><dt>' . e($k) . '</dt><dd>' . $v . '</dd></div>';

ob_start();
if (!$o && !$baixas): ?>
  <div class="alert alert-warning mb-0">Pedido não encontrado.</div>
<?php elseif (!$o): $b = $baixas[0]; ?>
  <div data-titulo="Pedido<?= $b['pedido_id'] ? ' nº ' . (int)$b['pedido_id'] : '' ?> · <?= e($b['cliente_nome']) ?>"></div>
  <div class="alert alert-secondary">Este pedido foi apagado numa versão anterior do sistema. Ficou guardado só este resumo.</div>
  <dl class="tx-dl">
    <?= $linha('Cliente', e($b['cliente_nome'])) ?>
    <?= $linha('Situação', e($b['motivo'])) ?>
    <?= $linha('Data', dt($b['data'])) ?>
    <?= $linha('Itens', e((string)$b['descricao'])) ?>
    <?= $linha('Valor do pedido', brl($b['valor'])) ?>
    <?= $linha('Pago', brl($b['pago']) . ((float)$b['pago'] > 0 ? ($b['devolvido'] ? ' (devolvido à cliente)' : ' (ficou no caixa)') : '')) ?>
    <?= $linha('Observação', e((string)$b['obs'])) ?>
  </dl>
<?php else:
    $id = (int)$o['id'];
    $itens = []; try { $q = $pdo->prepare('SELECT * FROM pedido_itens WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]); $itens = $q->fetchAll(); } catch (Throwable) {}
    $q = $pdo->prepare('SELECT * FROM pedido_pagamentos WHERE pedido_id = ? ORDER BY data_pagamento, id'); $q->execute([$id]); $pags = $q->fetchAll();
    $pix = []; try { $q = $pdo->prepare('SELECT * FROM pedido_pix WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]); $pix = $q->fetchAll(); } catch (Throwable) {}
    $car = []; try { $q = $pdo->prepare('SELECT * FROM pedido_cartao WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]); $car = $q->fetchAll(); } catch (Throwable) {}
    $provas = []; try { $provas = provas_do_pedido($pdo, $id); } catch (Throwable) {}
    $venda = null; try { $q = $pdo->prepare('SELECT id, data_venda, total, forma_pagamento FROM vendas WHERE pedido_id = ? OR id = ? ORDER BY (pedido_id = ?) DESC LIMIT 1'); $q->execute([$id, (int)$o['venda_id'], $id]); $venda = $q->fetch() ?: null; } catch (Throwable) {}
    $pago = 0.0; $devolvido = 0.0; $taxas = 0.0;
    foreach ($pags as $g) { if ((int)$g['estornado']) $devolvido += (float)$g['valor']; else { $pago += (float)$g['valor']; $taxas += (float)$g['taxa']; } }
    $falta = round((float)$o['valor'] - $pago, 2);
    $subtotal = (float)$o['valor'] + (float)$o['desconto'];
    $tel = (string)($o['telefone_contato'] ?: $o['tel_cliente']);
    $excluido = !empty($o['excluido_em']); $cancelado = $o['status'] === 'Cancelado';
?>
  <div data-titulo="Pedido nº <?= $id ?> · <?= e($o['cliente_nome']) ?>"></div>
  <div class="det-selos mb-3">
    <span class="selo selo-status"><?= e($o['status']) ?></span>
    <?php if ($excluido): ?><span class="selo selo-excl">Excluído em <?= e($dth($o['excluido_em'])) ?></span><?php endif; ?>
    <?php if ($cancelado && $o['cancelado_em']): ?><span class="selo selo-neutro">Cancelado em <?= e($dth($o['cancelado_em'])) ?><?= $o['cancelado_por'] ? ' por ' . e(mb_strtolower($o['cancelado_por']) === 'cliente' ? 'a cliente' : 'você') : '' ?></span><?php endif; ?>
    <span class="selo selo-neutro"><?= $o['origem'] === 'Site' ? 'Loja online' : 'Balcão / WhatsApp' ?></span>
    <?php if ($falta > 0.009 && !$cancelado): ?><span class="selo selo-cancel">Faltou receber <?= brl($falta) ?></span><?php elseif ($pago > 0 && $falta <= 0.009): ?><span class="selo selo-ok">Pago</span><?php endif; ?>
  </div>
  <?php if ($excluido): ?><div class="alert alert-secondary small py-2">Excluído da lista de Pedidos. A venda, o caixa e o estoque continuam registrados.<?= $falta > 0.009 ? ' O que faltou receber aparece no Fluxo como “Excluído”, sem somar.' : '' ?></div><?php endif; ?>

  <h3 class="det-h">Cliente e entrega</h3>
  <dl class="tx-dl">
    <?= $linha('Cliente', e($o['cliente_nome'])) ?>
    <?= $linha('Telefone', e($tel)) ?>
    <?= $linha('E-mail', e((string)($o['email_contato'] ?: $o['email_cliente']))) ?>
    <?= $linha('Entrega', e((string)($o['entrega_tipo'] ?: ''))) ?>
    <?= $linha('Endereço', nl2br(e((string)$o['endereco_entrega']))) ?>
    <?= $linha('Feito em', e($dth($o['criado_em']))) ?>
    <?= $linha('Prazo', $o['data_entrega'] ? dt($o['data_entrega']) : '') ?>
    <?= $linha('Entregue', $venda ? dt($venda['data_venda']) : '') ?>
    <?= $linha('Motivo do cancelamento', e((string)$o['cancel_motivo'])) ?>
  </dl>

  <h3 class="det-h">Itens</h3>
  <?php if ($itens): ?>
  <ul class="det-itens">
    <?php foreach ($itens as $i): ?><li><span><?= (int)$i['quantidade'] ?>× <?= e($i['descricao']) ?></span><b><?= brl((float)$i['valor_unit'] * (int)$i['quantidade']) ?></b></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (trim((string)$o['descricao']) !== ''): ?><p class="small text-secondary mb-2" style="white-space:pre-line"><?= e($o['descricao']) ?></p><?php endif; ?>
  <div class="det-tot">
    <?php if ((float)$o['desconto'] > 0): ?><div><span>Subtotal</span><span><?= brl($subtotal) ?></span></div><div><span>Desconto</span><span>− <?= brl($o['desconto']) ?></span></div><?php endif; ?>
    <div class="forte"><span>Total</span><span><?= brl($o['valor']) ?></span></div>
    <div><span>Pago</span><span class="text-success"><?= brl($pago) ?></span></div>
    <?php if ($devolvido > 0): ?><div><span>Devolvido à cliente</span><span><?= brl($devolvido) ?></span></div><?php endif; ?>
    <?php if ($falta > 0.009 && !$cancelado): ?><div><span><?= $excluido || $o['status'] === 'Entregue' ? 'Faltou receber' : 'Falta pagar' ?></span><span class="text-danger"><?= brl($falta) ?></span></div><?php endif; ?>
    <?php if ($taxas > 0): ?><div><span>Taxas</span><span>− <?= brl($taxas) ?></span></div><?php endif; ?>
    <?php if ((float)$o['custo_extra'] > 0): ?><div><span>Custo extra (insumos, arte)</span><span><?= brl($o['custo_extra']) ?></span></div><?php endif; ?>
  </div>

  <h3 class="det-h">Pagamentos</h3>
  <?php if (!$pags): ?><p class="small text-secondary">Nenhum pagamento registrado.</p><?php else: ?>
  <ul class="det-itens">
    <?php foreach ($pags as $g): ?><li><span><?= dt($g['data_pagamento']) ?> · <?= e($g['forma']) ?><?= (int)$g['parcelas'] > 1 ? ' ' . (int)$g['parcelas'] . 'x' : '' ?><?= (float)$g['taxa'] > 0 ? ' · taxa ' . brl($g['taxa']) . ((int)$g['taxa_estimada'] ? '*' : '') : '' ?><?= (int)$g['estornado'] ? ' · <span class="text-danger">devolvido</span>' : '' ?>
      · <a href="<?= e(comprovante_url($pdo, (int)$g['id'])) ?>" target="_blank" rel="noopener">comprovante</a></span><b<?= (int)$g['estornado'] ? ' class="text-decoration-line-through"' : '' ?>><?= brl($g['valor']) ?></b></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <?php if ($pix || $car): ?>
  <h3 class="det-h">Mercado Pago</h3>
  <ul class="det-itens">
    <?php foreach ($pix as $x): ?><li><span><?= e($dth($x['criado_em'])) ?> · Pix · <?= e($x['status']) ?><br><small class="text-secondary"><?= e((string)$x['mp_order']) ?></small></span><b><?= brl($x['valor']) ?></b></li><?php endforeach; ?>
    <?php foreach ($car as $x): ?><li><span><?= e($dth($x['criado_em'])) ?> · Cartão · <?= e($x['status']) ?><?= $x['mp_pagamento'] ? '<br><small class="text-secondary">pagamento ' . e((string)$x['mp_pagamento']) . '</small>' : '' ?></span><b><?= brl($x['total']) ?></b></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <?php if ($venda): ?>
  <h3 class="det-h">Venda</h3>
  <p class="small mb-2">Venda nº <?= (int)$venda['id'] ?> em <?= dt($venda['data_venda']) ?> · <?= brl($venda['total']) ?> · <a href="vendas.php">ver em Vendas</a>. A baixa do estoque foi feita nessa venda.</p>
  <?php endif; ?>

  <?php if ($provas): ?>
  <h3 class="det-h">Artes</h3>
  <div class="det-artes">
    <?php foreach ($provas as $i => $x): ?><a href="arte.php?prova=<?= (int)$x['id'] ?>" target="_blank" rel="noopener"><img src="arte.php?prova=<?= (int)$x['id'] ?>&v=<?= e(substr((string)$x['arquivo'], 0, 8)) ?>" alt="<?= e(prova_nome($x, $i)) ?>" loading="lazy"><span><?= e(prova_nome($x, $i)) ?> · <?= e($x['status']) ?></span></a><?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php foreach ($baixas as $b): ?>
  <p class="small text-secondary mt-3 mb-0"><span class="badge <?= $b['motivo'] === 'Excluído' ? 'selo-excl' : 'text-bg-secondary' ?>"><?= e($b['motivo']) ?></span> no Fluxo de caixa em <?= dt($b['data']) ?>: <?= brl($b['valor']) ?>, não soma.<?= $b['obs'] ? ' ' . e($b['obs']) : '' ?></p>
  <?php endforeach; ?>

  <div class="d-flex flex-wrap gap-2 mt-3">
    <?php if ($excluido): ?>
      <form method="post" action="pedidos.php" onsubmit="return confirm('Trazer o pedido nº <?= $id ?> de volta para Pedidos?')"><?= csrf_field() ?><input type="hidden" name="acao" value="restaurar"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn btn-outline-primary"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Voltar para Pedidos</button></form>
    <?php elseif ($cancelado): ?>
      <a class="btn btn-outline-primary" href="cancelados.php#ped-<?= $id ?>"><i class="bi bi-x-circle" aria-hidden="true"></i> Abrir em Cancelados</a>
    <?php else: ?>
      <a class="btn btn-outline-primary" href="pedidos.php#ped-<?= $id ?>"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Abrir em Pedidos</a>
    <?php endif; ?>
  </div>
<?php endif;
$html = ob_get_clean();

if ($parcial) { header('Content-Type: text/html; charset=utf-8'); echo $html; exit; }
page_start('Detalhes do pedido', 'fluxo');
preg_match('/data-titulo="([^"]*)"/', $html, $t);
?>
<div class="adm-cab"><div><h1><?= $t ? $t[1] : 'Detalhes do pedido' ?></h1><p>Tudo o que aconteceu com este pedido.</p></div>
  <div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="javascript:history.back()"><i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar</a></div></div>
<div class="cardx"><?= $html ?></div>
<?php page_end();
