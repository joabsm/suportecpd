<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';

require __DIR__ . '/includes/arte.php';
require __DIR__ . '/includes/whats.php';
require_once __DIR__ . '/includes/loja.php';
require_once __DIR__ . '/includes/webpush.php';
require_once __DIR__ . '/includes/mercadopago.php';
require_once __DIR__ . '/includes/contas.php';
require_once __DIR__ . '/includes/cancelamento.php';

const STATUS = ['Novo', 'Em produção', 'Pronto', 'Aguardando retirada', 'Saiu para entrega', 'Entregue'];

function pago_do_pedido(PDO $pdo, int $id): float {
    $s = $pdo->prepare('SELECT COALESCE(SUM(valor),0) FROM pedido_pagamentos WHERE pedido_id=?');
    $s->execute([$id]);
    return (float)$s->fetchColumn();
}

// Itens do pedido: a lista nova (pedido_itens) ou, em pedidos antigos, o produto único guardado no próprio pedido
function itens_do_pedido(PDO $pdo, array $o): array {
    $s = $pdo->prepare('SELECT produto_id, descricao, quantidade, valor_unit FROM pedido_itens WHERE pedido_id=? ORDER BY id');
    $s->execute([$o['id']]);
    if ($it = $s->fetchAll()) return $it;
    if ($o['produto_id']) {
        $p = $pdo->prepare('SELECT nome FROM produtos WHERE id=?'); $p->execute([$o['produto_id']]);
        if ($nome = $p->fetchColumn()) { $q = max(1, (int)$o['quantidade']); return [['produto_id' => $o['produto_id'], 'descricao' => $nome, 'quantidade' => $q, 'valor_unit' => $o['valor'] / $q]]; }
    }
    return [];
}

// Lê as linhas de produtos do formulário (p[] = produto, d[] = descrição, q[] = quantidade, v[] = valor unitário)
function pedido_itens_post(PDO $pdo): array {
    $ps = (array)($_POST['p'] ?? []); $ds = (array)($_POST['d'] ?? []); $qs = (array)($_POST['q'] ?? []); $vs = (array)($_POST['v'] ?? []);
    $nomes = $pdo->query('SELECT id, nome FROM produtos')->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = [];
    foreach ($ds as $i => $d) {
        $d = trim((string)$d); $p = (int)($ps[$i] ?? 0); $q = (int)($qs[$i] ?? 0);
        if ($p && !isset($nomes[$p])) $p = 0;
        if ($d === '' && $p) $d = $nomes[$p];
        if ($d === '' || $q < 1) continue;
        $out[] = ['produto_id' => $p ?: null, 'descricao' => mb_substr($d, 0, 200), 'quantidade' => $q, 'valor_unit' => max(0, (float)($vs[$i] ?? 0))];
    }
    return $out;
}

// Entregar = gera a venda e baixa o estoque de TODOS os produtos do pedido (dentro de uma transação aberta pelo chamador)
function entregar(PDO $pdo, array $o): string {
    $it = itens_do_pedido($pdo, $o);
    // 1) confere o estoque de todos os produtos antes de baixar qualquer um
    $precisa = [];
    foreach ($it as $i) if ($i['produto_id']) $precisa[$i['produto_id']] = ($precisa[$i['produto_id']] ?? 0) + (int)$i['quantidade'];
    $custo = [];
    $sel = $pdo->prepare('SELECT nome, estoque, valor_custo FROM produtos WHERE id=? FOR UPDATE');
    foreach ($precisa as $pid => $n) {
        $sel->execute([$pid]);
        if (!($p = $sel->fetch())) { unset($precisa[$pid]); continue; }   // produto apagado: vira item avulso
        if ($n > $p['estoque']) throw new RuntimeException("Estoque insuficiente de {$p['nome']} (restam {$p['estoque']}, o pedido precisa de $n). Ajuste o estoque antes de entregar.");
        $custo[$pid] = (float)$p['valor_custo'];
    }
    // 2) baixa o estoque
    $upd = $pdo->prepare('UPDATE produtos SET estoque = estoque - ? WHERE id=?');
    foreach ($precisa as $pid => $n) $upd->execute([$n, $pid]);
    // 3) linhas da venda (valores ajustados para somar exatamente o valor do pedido, que pode ter desconto)
    if (!$it) {
        $desc = trim((string)$o['descricao']) ?: 'personalizado';
        $it = [['produto_id' => null, 'descricao' => 'Pedido #' . $o['id'] . ' – ' . mb_substr($desc, 0, 60), 'quantidade' => 1, 'valor_unit' => $o['valor']]];
    }
    $soma = 0; $qtdTotal = 0;
    foreach ($it as $i) { $soma += $i['quantidade'] * $i['valor_unit']; $qtdTotal += $i['quantidade']; }
    $linhas = []; $receita = 0;
    foreach ($it as $i) {
        $pid = isset($custo[$i['produto_id']]) ? (int)$i['produto_id'] : null;
        $unit = $soma > 0 ? $i['valor_unit'] * $o['valor'] / $soma : ($qtdTotal > 0 ? $o['valor'] / $qtdTotal : 0);
        $linhas[] = [$pid, $i['descricao'], (int)$i['quantidade'], $unit, $pid ? $custo[$pid] : 0.0];
        $receita += $i['quantidade'] * $unit;
    }
    // custo adicional (insumos, arte…) dividido entre as linhas conforme a receita de cada uma
    $extra = (float)$o['custo_extra'];
    foreach ($linhas as &$l) {
        $parte = $receita > 0 ? $l[2] * $l[3] / $receita : 1 / count($linhas);
        $l[4] += $l[2] > 0 ? $extra * $parte / $l[2] : 0;
    }
    unset($l);
    $custoTotal = 0;
    foreach ($linhas as $l) $custoTotal += $l[2] * $l[4];
    $f = $pdo->prepare('SELECT DISTINCT forma FROM pedido_pagamentos WHERE pedido_id=?');
    $f->execute([$o['id']]);
    $formas = $f->fetchAll(PDO::FETCH_COLUMN);
    $forma = count($formas) > 1 ? 'Misto' : ($formas[0] ?? 'A receber');
    $pdo->prepare('INSERT INTO vendas (cliente_id, data_venda, forma_pagamento, total, custo_total) VALUES (?,?,?,?,?)')
        ->execute([$o['cliente_id'], date('Y-m-d'), $forma, $o['valor'], round($custoTotal, 2)]);
    $vid = (int)$pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO venda_itens (venda_id, produto_id, produto_nome, quantidade, valor_unit, custo_unit) VALUES (?,?,?,?,?,?)');
    foreach ($linhas as [$pid, $nomeI, $q, $unit, $cu]) $ins->execute([$vid, $pid, $nomeI, $q, round($unit, 2), round($cu, 2)]);
    $pdo->prepare('UPDATE pedidos SET venda_id=? WHERE id=?')->execute([$vid, $o['id']]);
    $saldo = round($o['valor'] - pago_do_pedido($pdo, (int)$o['id']), 2);
    return 'Pedido entregue e venda registrada (' . brl($o['valor']) . ').' . ($saldo > 0 ? ' Atenção: ainda há saldo a receber de ' . brl($saldo) . '.' : '');
}
function desfazer_entrega(PDO $pdo, array $o): string {
    if ($o['venda_id']) {
        $pdo->prepare('UPDATE produtos p JOIN venda_itens i ON i.produto_id = p.id SET p.estoque = p.estoque + i.quantidade WHERE i.venda_id=?')->execute([$o['venda_id']]);
        $pdo->prepare('DELETE FROM vendas WHERE id=?')->execute([$o['venda_id']]);
    }
    return 'Entrega desfeita: a venda foi removida e o estoque devolvido.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)post('id');
    $a = post('acao');
    if ($a === 'salvar') {
        $nome = post('cliente_nome');
        if ($nome === '') { flash('Informe o cliente.', 'danger'); go('pedidos.php'); }
        $valorAntes = null;
        if ($id) {
            $st = $pdo->prepare('SELECT status, valor FROM pedidos WHERE id=?'); $st->execute([$id]);
            $stRow = $st->fetch();
            if (($stRow['status'] ?? '') === 'Entregue') { flash('Pedido entregue não pode ser editado. Volte o status para alterar.', 'danger'); go('pedidos.php'); }
            if (($stRow['status'] ?? '') === 'Cancelado') { flash('Pedido cancelado não pode ser editado. Reabra o pedido para alterar.', 'danger'); go('pedidos.php'); }
            $valorAntes = $stRow ? (float)$stRow['valor'] : null;
        }
        $itens = pedido_itens_post($pdo);              // produtos do pedido (opcional)
        $precisa = [];
        foreach ($itens as $i) if ($i['produto_id']) $precisa[$i['produto_id']] = ($precisa[$i['produto_id']] ?? 0) + $i['quantidade'];
        if ($precisa) {
            $q = $pdo->prepare('SELECT nome, estoque FROM produtos WHERE id=?');
            foreach ($precisa as $pid => $n) {
                $q->execute([$pid]); $p = $q->fetch();
                if ($p && $n > $p['estoque']) { flash("Estoque insuficiente de {$p['nome']} (disponível: {$p['estoque']}).", 'danger'); go('pedidos.php'); }
            }
        }
        // valor = subtotal - desconto (o desconto vem em R$ ou em %)
        $sub = max(0, (float)post('subtotal'));
        $dv = max(0, (float)post('desconto_valor'));
        $desconto = post('desconto_tipo') === '%' ? $sub * min($dv, 100) / 100 : $dv;
        $desconto = round(min($desconto, $sub), 2);
        $valor = round($sub - $desconto, 2);
        $sinal = max(0, (float)post('sinal'));
        if (!$id && round($sinal * 100) > round($valor * 100)) { flash('O sinal não pode ser maior que o valor do pedido.', 'danger'); go('pedidos.php'); }
        $c = $pdo->prepare('SELECT id FROM clientes WHERE nome=? LIMIT 1');
        $c->execute([$nome]);
        // Arte (imagem) opcional
        $antigo = null;
        $antesSt = 'Sem arte';
        if ($id) { $q = $pdo->prepare('SELECT arte_arquivo, arte_status FROM pedidos WHERE id=?'); $q->execute([$id]); $ra = $q->fetch(); $antigo = ($ra['arte_arquivo'] ?? null) ?: null; $antesSt = $ra['arte_status'] ?? 'Sem arte'; }
        $atual = $antigo; $novaArte = null;
        $arteStatus = in_array(post('arte_status'), ARTE_STATUS, true) ? post('arte_status') : 'Sem arte';
        try {
            if (!empty($_FILES['arte']['name'])) { $novaArte = arte_salvar($_FILES['arte']); $atual = $novaArte; }
            elseif ($antigo && post('arte_remover') === '1') $atual = null;
        } catch (RuntimeException $x) { flash($x->getMessage(), 'danger'); go('pedidos.php'); }
        if (!$atual) $arteStatus = 'Sem arte';
        elseif ($novaArte && $arteStatus === 'Sem arte') $arteStatus = 'Enviada';
        $visao = isset(LOJA_VISOES[post('arte_visao')]) ? post('arte_visao') : 'foto';
        $v = [$c->fetchColumn() ?: null, $nome, post('descricao'), null, 1, post('data_entrega') ?: null, $valor, $desconto, max(0, (float)post('custo_extra')), $atual, $arteStatus, $visao];
        $pdo->beginTransaction();
        try {
            if ($id) {
                $pdo->prepare('UPDATE pedidos SET cliente_id=?, cliente_nome=?, descricao=?, produto_id=?, quantidade=?, data_entrega=?, valor=?, desconto=?, custo_extra=?, arte_arquivo=?, arte_status=?, arte_visao=? WHERE id=?')->execute([...$v, $id]);
                $pdo->prepare('DELETE FROM pedido_itens WHERE pedido_id=?')->execute([$id]);
                $pedidoId = $id;
            } else {
                $pdo->prepare('INSERT INTO pedidos (cliente_id, cliente_nome, descricao, produto_id, quantidade, data_entrega, valor, desconto, custo_extra, arte_arquivo, arte_status, arte_visao) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute($v);
                $pedidoId = (int)$pdo->lastInsertId();
                if ($sinal > 0) {
                    $forma = in_array(post('forma_sinal'), FORMAS, true) ? post('forma_sinal') : 'Pix';
                    $pdo->prepare('INSERT INTO pedido_pagamentos (pedido_id, valor, forma, data_pagamento) VALUES (?,?,?,?)')->execute([$pedidoId, $sinal, $forma, date('Y-m-d')]);
                }
            }
            $ins = $pdo->prepare('INSERT INTO pedido_itens (pedido_id, produto_id, descricao, quantidade, valor_unit) VALUES (?,?,?,?,?)');
            foreach ($itens as $i) $ins->execute([$pedidoId, $i['produto_id'], $i['descricao'], $i['quantidade'], $i['valor_unit']]);
            $pdo->commit();
        } catch (Throwable $x) {
            $pdo->rollBack();
            if ($novaArte) arte_apagar($novaArte);
            flash('Não foi possível salvar o pedido.', 'danger'); go('pedidos.php');
        }
        if ($antigo && $antigo !== $atual) arte_apagar($antigo);
        flash('Pedido salvo.');
        if ($valorAntes !== null && abs($valorAntes - $valor) > 0.009 && $pedidoId) {   // o valor mudou: a cliente vê o novo valor em "Acompanhar pedido" e, se ativou avisos, recebe notificação
            $faltaAgora = round($valor - pago_do_pedido($pdo, (int)$pedidoId), 2);
            push_avisar($pdo, (int)$pedidoId, 'Pedido nº ' . $pedidoId . ': valor atualizado', 'Novo valor: ' . brl($valor) . ($faltaAgora > 0.009 ? '. Falta pagar ' . brl($faltaAgora) . '. Toque para ver e pagar.' : '. Toque para ver.'));
            flash('Pedido salvo. A cliente já vê o novo valor (' . brl($valor) . ') em “Acompanhar pedido”' . ($faltaAgora > 0.009 ? ' e pode pagar o que falta (' . brl($faltaAgora) . ') pelo Pix, se o Pix estiver ligado.' : '.'));
        }
        if ($atual && $arteStatus === 'Enviada' && ($novaArte || $antesSt !== 'Enviada') && $pedidoId)
            push_avisar($pdo, (int)$pedidoId, 'Pedido nº ' . $pedidoId . ': sua arte está pronta!', 'Toque para ver e aprovar a arte do seu pedido.');
    } elseif ($a === 'pagar') {
        $o = $pdo->prepare('SELECT valor, status FROM pedidos WHERE id=?'); $o->execute([$id]);
        $o = $o->fetch();
        $v = (float)post('valor');
        $saldo = $o ? round($o['valor'] - pago_do_pedido($pdo, $id), 2) : 0;
        if ($o && $o['status'] === 'Cancelado') flash('Este pedido está cancelado. Reabra o pedido para registrar pagamento.', 'danger');
        elseif (!$o || $v <= 0) flash('Informe um valor válido.', 'danger');
        elseif (round($v * 100) > round($saldo * 100)) flash('O valor é maior que o saldo a receber (' . brl($saldo) . ').', 'danger');
        else {
            $forma = in_array(post('forma'), FORMAS, true) ? post('forma') : 'Pix';
            $pdo->prepare('INSERT INTO pedido_pagamentos (pedido_id, valor, forma, data_pagamento) VALUES (?,?,?,?)')->execute([$id, $v, $forma, post('data') ?: date('Y-m-d')]);
            flash('Pagamento de ' . brl($v) . ' registrado.');
            push_avisar($pdo, $id, 'Pedido nº ' . $id . ': pagamento recebido', 'Recebemos ' . brl($v) . '. Toque para ver o comprovante.');
        }
    } elseif ($a === 'status' && in_array(post('status'), STATUS, true)) {
        $novo = post('status');
        $pdo->beginTransaction();
        try {
            $s = $pdo->prepare('SELECT * FROM pedidos WHERE id=? FOR UPDATE');
            $s->execute([$id]);
            if (!($o = $s->fetch())) throw new RuntimeException('Pedido não encontrado.');
            if ($o['status'] === 'Cancelado') throw new RuntimeException('Este pedido está cancelado. Use “Reabrir pedido” para mudar o status.');
            $msg = 'Status atualizado.'; $mudou = false;
            if ($o['status'] !== $novo) {
                $mudou = true;
                if ($novo === 'Entregue') $msg = entregar($pdo, $o);
                elseif ($o['status'] === 'Entregue') $msg = desfazer_entrega($pdo, $o);
                $pdo->prepare('UPDATE pedidos SET status=? WHERE id=?')->execute([$novo, $id]);
            }
            $pdo->commit();
            flash($msg);
            if ($mudou) {
                $_SESSION['avisar'] = $id;   // depois do redirecionamento, a tela oferece avisar o cliente no WhatsApp
                push_avisar($pdo, $id, 'Pedido nº ' . $id . ': ' . ($novo === 'Novo' ? 'Recebido' : $novo), LOJA_STATUS_TEXTO[$novo] ?? '');   // e, se ele ativou avisos no navegador, o aviso push vai sozinho
            }
        } catch (RuntimeException $x) {
            $pdo->rollBack(); flash($x->getMessage(), 'danger');
        } catch (Throwable $x) {
            $pdo->rollBack(); flash('Não foi possível atualizar o status.', 'danger');
        }
    } elseif ($a === 'arte_status' && in_array(post('arte_status'), ['Enviada', 'Aprovada'], true)) {
        $pdo->prepare('UPDATE pedidos SET arte_status=? WHERE id=? AND arte_arquivo IS NOT NULL')->execute([post('arte_status'), $id]);
        flash('Status da arte atualizado.');
    } elseif ($a === 'excluir_pagamento') {
        $pdo->prepare('DELETE FROM pedido_pagamentos WHERE id=?')->execute([$id]);
        flash('Pagamento excluído.');
    } elseif ($a === 'cancelar') {
        $pgAntes = pedido_pago_ativo($pdo, $id);
        if ($pgAntes > 0 && !in_array(post('devolvido'), ['0', '1'], true)) { flash('Diga se o dinheiro já pago foi devolvido à cliente.', 'danger'); go('pedidos.php'); }
        $dev = post('devolvido') === '1';
        $r = pedido_cancelar($pdo, $id, 'Rainha', post('motivo'), $dev);
        flash($r['ok'] ? 'Pedido nº ' . $id . ' cancelado. Ele ficou no Fluxo de caixa só como controle (não soma).' . ($pgAntes > 0 ? ($dev ? ' Os ' . brl($pgAntes) . ' pagos saíram das somas do caixa (devolvidos).' : ' Os ' . brl($pgAntes) . ' pagos continuam como entrada no caixa.') : '') : $r['msg'], $r['ok'] ? 'success' : 'danger');
        if ($r['ok']) push_avisar($pdo, $id, 'Pedido nº ' . $id . ': cancelado', 'Seu pedido foi cancelado.' . ($pgAntes > 0 ? ($dev ? ' O valor pago foi devolvido.' : ' A loja combina com você o valor já pago.') : ''));
    } elseif ($a === 'recusar_cancel') {
        if (pedido_recusar_cancelamento($pdo, $id, post('resposta'))) {
            $rp = $pdo->prepare('SELECT cancel_resposta FROM pedidos WHERE id=?'); $rp->execute([$id]);
            flash('Pedido de cancelamento recusado. A cliente vê a sua resposta em “Acompanhar pedido”.');
            push_avisar($pdo, $id, 'Pedido nº ' . $id . ': cancelamento não aceito', (string)$rp->fetchColumn());
        } else flash('Este pedido não tem pedido de cancelamento aberto.', 'danger');
    } elseif ($a === 'reabrir') {
        $r = pedido_reabrir($pdo, $id);
        flash($r['msg'], $r['ok'] ? 'success' : 'danger');
    } elseif ($a === 'excluir') {
        $q = $pdo->prepare('SELECT arte_arquivo, status FROM pedidos WHERE id=?'); $q->execute([$id]);
        $rowEx = $q->fetch() ?: ['arte_arquivo' => null, 'status' => ''];
        baixa_registrar_exclusao($pdo, $id);   // pedido que não foi entregue fica no Fluxo de caixa só como controle
        arte_apagar($rowEx['arte_arquivo'] ?: null);
        try { $qa = $pdo->prepare('SELECT arquivo FROM pedido_artes WHERE pedido_id=?'); $qa->execute([$id]); foreach ($qa->fetchAll(PDO::FETCH_COLUMN) as $fa) arte_apagar($fa); } catch (Throwable) {}
        $pdo->prepare('DELETE FROM pedidos WHERE id=?')->execute([$id]);
        flash($rowEx['status'] === 'Entregue' ? 'Pedido excluído.' : 'Pedido excluído. Ele ficou no Fluxo de caixa só como controle (não soma).');
    }
    go('pedidos.php');
}
$pedidos = $pdo->query('SELECT p.*, pr.nome AS produto, COALESCE(c.telefone, p.telefone_contato) AS telefone,
    COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago
    FROM pedidos p LEFT JOIN produtos pr ON pr.id = p.produto_id LEFT JOIN clientes c ON c.id = p.cliente_id ORDER BY p.data_entrega IS NULL, p.data_entrega, p.id')->fetchAll();
$devolvidos = [];   // valor já devolvido às clientes (pedidos cancelados)
try { foreach ($pdo->query('SELECT pedido_id, SUM(valor) t FROM pedido_pagamentos WHERE estornado = 1 GROUP BY pedido_id') as $dv) $devolvidos[$dv['pedido_id']] = (float)$dv['t']; } catch (Throwable) {}
$cancelPend = array_values(array_filter($pedidos, 'pedido_cancel_pendente'));
$cancelados = array_values(array_filter($pedidos, fn($o) => $o['status'] === 'Cancelado'));
usort($cancelados, fn($a, $b) => strcmp((string)$b['cancelado_em'], (string)$a['cancelado_em']));
$produtos = $pdo->query('SELECT id, nome, estoque, valor_venda, foto FROM produtos ORDER BY nome')->fetchAll();
$fotoProd = [];
foreach ($produtos as $pr0) if ($pr0['foto']) $fotoProd[(int)$pr0['id']] = substr($pr0['foto'], 0, 8);
foreach ($produtos as &$pr) { $pr['foto'] = $pr['foto'] ? substr($pr['foto'], 0, 8) : null; $pr['id'] = (int)$pr['id']; } unset($pr);
$clientes = $pdo->query('SELECT id, nome, telefone, foto FROM clientes ORDER BY nome')->fetchAll();
foreach ($clientes as &$cl) { $cl['foto'] = $cl['foto'] ? substr($cl['foto'], 0, 8) : null; $cl['id'] = (int)$cl['id']; } unset($cl);

$itensPorPedido = [];
foreach ($pdo->query('SELECT pedido_id, produto_id, descricao, quantidade, valor_unit FROM pedido_itens ORDER BY id') as $i)
    $itensPorPedido[$i['pedido_id']][] = ['produto_id' => $i['produto_id'] ? (int)$i['produto_id'] : null, 'descricao' => $i['descricao'], 'quantidade' => (int)$i['quantidade'], 'valor_unit' => $i['valor_unit']];
foreach ($pedidos as $o)   // pedidos antigos: um único produto guardado direto no pedido
    if (empty($itensPorPedido[$o['id']]) && $o['produto_id'] && $o['produto'])
        $itensPorPedido[$o['id']] = [['produto_id' => (int)$o['produto_id'], 'descricao' => $o['produto'], 'quantidade' => (int)$o['quantidade'], 'valor_unit' => $o['quantidade'] > 0 ? round($o['valor'] / $o['quantidade'], 2) : 0]];
$artesCli = [];   // artes enviadas pelo cliente na loja online
try { foreach ($pdo->query('SELECT id, pedido_id, rotulo, arquivo FROM pedido_artes ORDER BY id') as $a) $artesCli[$a['pedido_id']][] = $a; } catch (Throwable) {}
$modelos = msg_modelos($pdo);
$cfgw = config_wa($pdo);
try { $lojaOn = loja_ativa($pdo); } catch (Throwable) { $lojaOn = false; }
/** Variáveis dos textos de WhatsApp de um pedido. */
function vars_msg(array $o, array $its, float $saldo, array $cfgw, bool $lojaOn): array {
    return ['nome' => explode(' ', trim($o['cliente_nome']))[0], 'pedido' => $o['id'],
        'itens' => mb_substr($its ? implode(', ', array_map(fn($i) => $i['quantidade'] . '× ' . $i['descricao'], $its)) : trim((string)preg_replace('/\s+/', ' ', (string)$o['descricao'])), 0, 200) ?: 'seu pedido',
        'valor' => brl($o['valor']), 'saldo' => brl($saldo), 'entrega' => $o['data_entrega'] ? dt($o['data_entrega']) : 'a combinar',
        'loja' => $cfgw['loja'], 'pix' => $cfgw['pix'], 'acompanhar' => loja_frase_acompanhar((int)$o['id'], $lojaOn)];
}
// Logo depois de mudar o status: oferece avisar o cliente no WhatsApp (1 toque)
$aviso = null;
if (!empty($_SESSION['avisar'])) {
    $idAv = (int)$_SESSION['avisar']; unset($_SESSION['avisar']);
    foreach ($pedidos as $o) if ((int)$o['id'] === $idAv && strlen(so_digitos((string)$o['telefone'])) >= 8 && isset(AVISO_STATUS[$o['status']])) {
        $sal = round($o['valor'] - $o['pago'], 2);
        $aviso = ['id' => $idAv, 'nome' => $o['cliente_nome'], 'status' => $o['status'],
            'link' => wa_link($o['telefone'], msg_render($modelos[AVISO_STATUS[$o['status']]]['texto'], vars_msg($o, $itensPorPedido[$idAv] ?? [], $sal, $cfgw, $lojaOn)))];
        break;
    }
}
$pags = [];
$telPedido = []; $nomePedido = [];
foreach ($pedidos as $o) { $telPedido[$o['id']] = $o['telefone']; $nomePedido[$o['id']] = explode(' ', trim($o['cliente_nome']))[0]; }
foreach ($pdo->query('SELECT id, pedido_id, valor, forma, data_pagamento FROM pedido_pagamentos ORDER BY data_pagamento, id') as $g) {
    $link = comprovante_url($pdo, (int)$g['id']);   // link assinado: abre o comprovante sem login
    $pags[$g['pedido_id']][] = ['id' => (int)$g['id'], 'valor' => $g['valor'], 'forma' => $g['forma'], 'data' => $g['data_pagamento'], 'link' => $link,
        'wa' => wa_link($telPedido[$g['pedido_id']] ?? '', 'Olá, ' . ($nomePedido[$g['pedido_id']] ?? '') . '! Segue o comprovante do pagamento de ' . brl($g['valor']) . ' do pedido nº ' . $g['pedido_id'] . ': ' . $link)];
}

page_start('Pedidos', 'pedidos');
?>
<?php if ($aviso): ?>
<div class="alert alert-success d-flex flex-wrap align-items-center justify-content-between gap-2" role="status" id="avisoCliente">
  <div><i class="bi bi-bell" aria-hidden="true"></i> Pedido <b>#<?= (int)$aviso['id'] ?></b> de <b><?= e($aviso['nome']) ?></b> agora está em <b><?= e($aviso['status']) ?></b>. Avisar a cliente?</div>
  <div class="d-flex gap-2"><a class="btn btn-success btn-sm" href="<?= e($aviso['link']) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Avisar no WhatsApp</a><button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="alert">Agora não</button></div>
</div>
<?php endif; ?>
<?php if ($cancelPend): ?>
<div class="alert alert-danger" role="alert" id="avisoCancel">
  <b><i class="bi bi-exclamation-octagon" aria-hidden="true"></i> <?= count($cancelPend) === 1 ? 'Uma cliente pediu para cancelar o pedido' : count($cancelPend) . ' clientes pediram para cancelar pedidos' ?>:</b>
  <?php foreach ($cancelPend as $k => $cp): ?><a class="alert-link" href="#ped-<?= (int)$cp['id'] ?>">#<?= (int)$cp['id'] ?> <?= e($cp['cliente_nome']) ?></a><?= $k < count($cancelPend) - 1 ? ' · ' : '' ?><?php endforeach; ?>
  <div class="small">Abra o pedido e escolha <b>Aceitar e cancelar</b> ou <b>Recusar</b>. Se já houve pagamento, você decide se o dinheiro foi devolvido.</div>
</div>
<?php endif; ?>
<div class="adm-cab mb-3">
  <div><h1 class="mb-0">Pedidos</h1><p class="d-none d-md-block">Colunas lado a lado: deslize o quadro para o lado e role cada coluna por dentro.</p></div>
  <div class="acoes">
    <button class="btn btn-outline-secondary" id="btnBancada" type="button" aria-pressed="false" title="Mantém a tela ligada e atualiza os pedidos a cada minuto"><i class="bi bi-display" aria-hidden="true"></i> <span>Modo bancada</span></button>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#mPed" id="btnNovoPed"><i class="bi bi-plus-lg" aria-hidden="true"></i> Novo pedido</button>
  </div>
</div>
<?php
$ativosP = array_filter($pedidos, fn($o) => $o['status'] !== 'Cancelado');
$fltN = ['todos' => count($ativosP), 'site' => count(array_filter($ativosP, fn($o) => ($o['origem'] ?? '') === 'Site')), 'falta' => count(array_filter($ativosP, fn($o) => $o['valor'] - $o['pago'] > 0.009)), 'cancelamento' => count($cancelPend)];
$prox = ['Novo' => ['Em produção' => 'Começar produção'], 'Em produção' => ['Pronto' => 'Marcar pronto'], 'Aguardando retirada' => ['Entregue' => 'Marcar retirado'], 'Saiu para entrega' => ['Entregue' => 'Marcar entregue']];
$curto = ['Novo' => 'Novos', 'Em produção' => 'Produção', 'Pronto' => 'Prontos', 'Aguardando retirada' => 'Retirada', 'Saiu para entrega' => 'Entrega', 'Entregue' => 'Entregues'];
?>
<div class="ped-filtros">
  <div class="ped-busca"><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" type="search" id="pedBusca" placeholder="Buscar por cliente, número ou item…" aria-label="Buscar pedidos por cliente, número ou item"></div>
  <div class="chips" role="group" aria-label="Filtrar pedidos" id="pedChips">
    <?php foreach (['todos' => 'Todos', 'site' => 'Do site', 'falta' => 'Falta pagar', 'cancelamento' => 'Cancelamento'] as $k => $t): ?><button type="button" class="chip<?= $k === 'todos' ? ' ativo' : '' ?>" data-filtro="<?= $k ?>" aria-pressed="<?= $k === 'todos' ? 'true' : 'false' ?>"><?= $t ?> <span class="n"><?= $fltN[$k] ?></span></button><?php endforeach; ?>
  </div>
</div>
<nav class="kanban-nav mb-2" aria-label="Ir para uma coluna" id="kNav">
  <?php foreach (STATUS as $k => $st): ?><button type="button" data-col="<?= $k ?>"><?= $curto[$st] ?><span data-n><?= count(array_filter($pedidos, fn($o) => $o['status'] === $st)) ?></span></button><?php endforeach; ?>
</nav>
<div class="board" id="board">
<?php foreach (STATUS as $kc => $st): $col = array_filter($pedidos, fn($o) => $o['status'] === $st); $soma = array_sum(array_column($col, 'valor')); ?>
  <section class="st-c<?= $kc + 1 ?>" data-col="<?= $kc ?>" aria-labelledby="hc<?= $kc ?>">
  <div class="coluna-cab"><h2 id="hc<?= $kc ?>"><span class="coluna-ponto" aria-hidden="true"></span><?= $st ?> <span class="cont" data-cont><?= count($col) ?></span></h2><?php if ($col): ?><span class="coluna-soma"><?= brl($soma) ?></span><?php endif; ?></div>
  <div class="col-body" tabindex="0" aria-label="Pedidos em <?= $st ?>">
  <?php foreach ($col as $o):
      $saldo = round($o['valor'] - $o['pago'], 2);
      $its = $itensPorPedido[$o['id']] ?? [];
      $pend = pedido_cancel_pendente($o);
      $resumo = $its ? implode(' + ', array_map(fn($i) => (int)$i['quantidade'] . '× ' . $i['descricao'], $its)) : '';
      // miniatura: arte do pedido, arte enviada pela cliente ou foto do produto
      $thumb = '';
      if ($o['arte_arquivo']) $thumb = 'arte.php?id=' . (int)$o['id'] . '&mini=1&v=' . substr($o['arte_arquivo'], 0, 8);
      elseif (!empty($artesCli[$o['id']])) $thumb = 'arte.php?pa=' . (int)$artesCli[$o['id']][0]['id'] . '&mini=1';
      else foreach ($its as $i) if ($i['produto_id'] && !empty($fotoProd[$i['produto_id']])) { $thumb = 'arte.php?produto=' . $i['produto_id'] . '&mini=1&v=' . $fotoProd[$i['produto_id']]; break; }
      $busca = mb_strtolower('#' . $o['id'] . ' pedido ' . $o['id'] . ' ' . $o['cliente_nome'] . ' ' . $resumo . ' ' . $o['descricao']); ?>
    <article class="pedido-adm<?= $pend ? ' alerta' : '' ?>" id="ped-<?= (int)$o['id'] ?>" data-busca="<?= e($busca) ?>" data-site="<?= ($o['origem'] ?? '') === 'Site' ? 1 : 0 ?>" data-falta="<?= $saldo > 0.009 ? 1 : 0 ?>" data-cancel="<?= $pend ? 1 : 0 ?>">
      <div class="pedido-adm-topo">
        <?php if ($thumb): ?><img class="pedido-thumb" src="<?= e($thumb) ?>" alt="" loading="lazy" width="58" height="58"><?php else: ?><span class="pedido-thumb" aria-hidden="true"><i class="bi bi-gift"></i></span><?php endif; ?>
        <div class="pedido-adm-info">
          <h3>Pedido nº <?= (int)$o['id'] ?> · <?= e($o['cliente_nome']) ?></h3>
          <div class="pedido-selos mt-1">
            <?php if (($o['origem'] ?? '') === 'Site'): ?><span class="selo selo-site" title="Pedido feito pela cliente na loja online"><i class="bi bi-shop" aria-hidden="true"></i> Site</span><?php endif; ?>
            <?php if ($pend): ?><span class="selo selo-cancel">Cancelamento solicitado</span><?php endif; ?>
            <?php if ($o['desconto'] > 0): ?><span class="selo selo-neutro" title="Desconto já aplicado no valor">desc. <?= brl($o['desconto']) ?></span><?php endif; ?>
          </div>
          <?php if ($resumo !== ''): ?><p class="pedido-itens"><?= e($resumo) ?></p><?php endif; ?>
        </div>
      </div>
      <?php if (trim((string)$o['descricao']) !== '' && trim((string)$o['descricao']) !== $resumo): ?><p class="pedido-desc"><?= e($o['descricao']) ?></p><?php endif; ?>
      <p class="pedido-prazo"><i class="bi bi-calendar-event" aria-hidden="true"></i> Prazo: <b><?= $o['data_entrega'] ? dt($o['data_entrega']) : 'a combinar' ?></b><?php if (($o['entrega_tipo'] ?? '') === 'Delivery'): ?> · <i class="bi bi-truck" aria-hidden="true"></i> Entrega<?php elseif (($o['entrega_tipo'] ?? '') === 'Retirada'): ?> · <i class="bi bi-shop" aria-hidden="true"></i> Retirada na loja<?php endif; ?></p>
      <?php if (!empty($artesCli[$o['id']]) || $o['arte_arquivo']): ?>
        <div class="d-flex align-items-center flex-wrap gap-2 mt-2">
          <?php if ($o['arte_arquivo']): $src = 'arte.php?id=' . (int)$o['id'] . '&v=' . substr($o['arte_arquivo'], 0, 8); ?>
            <button type="button" class="p-0 border-0 bg-transparent" data-bs-toggle="modal" data-bs-target="#mArte" data-src="<?= e($src) ?>" data-titulo="Arte de <?= e($o['cliente_nome']) ?>" aria-label="Ver arte de <?= e($o['cliente_nome']) ?>"><img class="arte-thumb" style="width:52px;height:52px" src="<?= e($src) ?>&amp;mini=1" alt="Miniatura da arte" loading="lazy"></button>
            <span class="selo <?= $o['arte_status'] === 'Aprovada' ? 'selo-ok' : 'selo-pend' ?>"><?= $o['arte_status'] === 'Aprovada' ? '✓ Arte aprovada' : 'Arte em conferência' ?></span>
            <?php if ($o['arte_status'] === 'Enviada'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="arte_status"><input type="hidden" name="arte_status" value="Aprovada"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn-mini">Aprovar arte</button></form><?php endif; ?>
          <?php endif; ?>
          <?php foreach ($artesCli[$o['id']] ?? [] as $a): $srcA = 'arte.php?pa=' . (int)$a['id']; ?>
            <button type="button" class="p-0 border-0 bg-transparent" data-bs-toggle="modal" data-bs-target="#mArte" data-src="<?= e($srcA) ?>" data-titulo="<?= e($a['rotulo'] ?: 'Arte da cliente') ?>" aria-label="Ver arte enviada pela cliente: <?= e($a['rotulo'] ?: 'Arte da cliente') ?>"><img class="arte-thumb" style="width:52px;height:52px" src="<?= e($srcA) ?>&amp;mini=1" alt="" loading="lazy"></button>
          <?php endforeach; ?>
          <?php if (!empty($artesCli[$o['id']])): ?><span class="small text-secondary">arte enviada pela cliente</span><?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if ($o['valor'] > 0): ?>
      <div class="pedido-valores">
        <span><small>Total</small><b><?= brl($o['valor']) ?></b></span>
        <span><small>Pago</small><b><?= brl($o['pago']) ?></b></span>
        <?php if ($saldo > 0.009): ?><span><small>Falta pagar</small><b class="falta"><?= brl($saldo) ?></b></span><?php else: ?><span><small>Situação</small><b class="ok">Tudo pago ✓</b></span><?php endif; ?>
      </div>
      <?php else: ?><div class="pedido-valores" style="grid-template-columns:1fr"><span><small>Valor</small><b>a combinar com a cliente</b></span></div><?php endif; ?>
      <?php $pgSt = (string)($o['pgto_status'] ?? ''); if (($o['pgto_forma'] ?? '') === 'Pix'): ?>
        <div class="pedido-selos"><?php if ($pgSt === 'Pago'): ?><span class="selo selo-ok" title="Pago pelo Pix da loja online (Mercado Pago)"><i class="bi bi-qr-code" aria-hidden="true"></i> Pix pago</span>
          <?php elseif ($pgSt === 'Aguardando'): ?><span class="selo selo-pend" title="A cliente gerou o Pix e ainda não pagou. O sistema confere sozinho."><i class="bi bi-hourglass-split" aria-hidden="true"></i> Aguardando o Pix</span>
          <?php else: ?><span class="selo selo-neutro" title="A cliente pode gerar um novo Pix em Acompanhar pedido"><i class="bi bi-qr-code" aria-hidden="true"></i> <?= e(PIX_ROTULO[$pgSt] ?? 'Pix') ?></span><?php endif; ?></div>
      <?php elseif (($o['pgto_forma'] ?? '') === 'Depois'): ?><div class="pedido-selos"><span class="selo selo-neutro" title="A cliente escolheu combinar o pagamento depois">Pagar depois</span></div><?php endif; ?>
      <?php if (($o['origem'] ?? '') === 'Site' && $o['status'] === 'Novo'): ?><div class="small text-secondary mt-2"><i class="bi bi-info-circle" aria-hidden="true"></i> Confirme os detalhes e o valor com a cliente e depois comece a produção.</div><?php endif; ?>
      <?php if ($pend): ?>
        <div class="cancel-box" role="alert"><b><i class="bi bi-exclamation-octagon" aria-hidden="true"></i> Cliente pediu o cancelamento</b> · <?= e(date('d/m H:i', strtotime((string)$o['cancel_pedido_em']))) ?>
          <?php if ((string)$o['cancel_motivo'] !== ''): ?><div>Motivo: <?= e($o['cancel_motivo']) ?></div><?php endif; ?>
          <?php if ($o['pago'] > 0): ?><div>Já pago: <b><?= brl($o['pago']) ?></b> (você decide se devolve)</div><?php endif; ?>
          <div class="d-flex flex-wrap gap-2 mt-2">
            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#mCancel" data-json="<?= js(['id' => $o['id'], 'motivo' => $o['cancel_motivo'] ?? '', 'cliente' => $o['cliente_nome'], 'pago' => round((float)$o['pago'], 2)]) ?>">Aceitar e cancelar</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#mRecusa" data-json="<?= js(['id' => $o['id'], 'cliente' => $o['cliente_nome']]) ?>">Recusar</button>
          </div></div>
      <?php elseif ((string)($o['cancel_resposta'] ?? '') !== ''): ?><div class="small text-secondary mt-2"><i class="bi bi-chat-left-text" aria-hidden="true"></i> Pedido de cancelamento recusado: <?= e($o['cancel_resposta']) ?></div><?php endif; ?>
      <?php
        $av = $prox[$o['status']] ?? [];
        if ($o['status'] === 'Pronto') $av = ($o['entrega_tipo'] ?? '') === 'Retirada' ? ['Aguardando retirada' => 'Aguardando retirada'] : (($o['entrega_tipo'] ?? '') === 'Delivery' ? ['Saiu para entrega' => 'Saiu para entrega'] : ['Aguardando retirada' => 'Aguardando retirada', 'Saiu para entrega' => 'Saiu para entrega']);
        if ($av): ?>
      <div class="acoes-avancar">
        <?php foreach ($av as $dest => $rot): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="status"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><input type="hidden" name="status" value="<?= e($dest) ?>"><button class="btn btn-primary"><i class="bi bi-arrow-right" aria-hidden="true"></i> <?= e($rot) ?></button></form><?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="acoes-mini">
        <?php $vars = vars_msg($o, $its, $saldo, $cfgw, $lojaOn); ?>
        <div class="dropdown">
          <button class="btn-mini" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Enviar mensagem de WhatsApp para <?= e($o['cliente_nome']) ?>"><i class="bi bi-whatsapp" aria-hidden="true"></i> WhatsApp <i class="bi bi-chevron-down" aria-hidden="true"></i></button>
          <ul class="dropdown-menu">
            <?php foreach ($o['status'] === 'Entregue' ? ['agradecimento', 'cobranca'] : ['confirmacao', 'arte', 'producao', 'pronto', 'retirada', 'saiu', 'entrega', 'cobranca'] as $k): if ($k === 'cobranca' && $saldo <= 0) continue; ?>
              <li><a class="dropdown-item py-2" href="<?= e(wa_link($o['telefone'], msg_render($modelos[$k]['texto'], $vars))) ?>" target="_blank" rel="noopener"><?= e($modelos[$k]['titulo']) ?></a></li>
            <?php endforeach; ?>
          </ul>
        </div>
        <span class="d-flex flex-wrap">
          <div class="dropdown">
            <button class="btn btn-icon" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Mudar o status do pedido de <?= e($o['cliente_nome']) ?> (agora: <?= e($o['status']) ?>)" title="Mudar status"><i class="bi bi-arrow-left-right" aria-hidden="true"></i></button>
            <form method="post" class="dropdown-menu"><?= csrf_field() ?><input type="hidden" name="acao" value="status"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
              <h4 class="dropdown-header">Mudar status para</h4>
              <?php foreach (STATUS as $x): ?><button class="dropdown-item<?= $x === $o['status'] ? ' active' : '' ?>" name="status" value="<?= e($x) ?>"<?= $x === $o['status'] ? ' aria-current="true"' : '' ?>><?= e($x) ?></button><?php endforeach; ?>
            </form>
          </div>
          <?php if ($o['pago'] > 0): ?><button class="btn btn-icon" aria-label="Ver pagamentos e comprovantes de <?= e($o['cliente_nome']) ?>" title="Pagamentos e comprovantes" data-bs-toggle="modal" data-bs-target="#mPags" data-json="<?= js(['id' => $o['id'], 'cliente' => $o['cliente_nome'], 'pags' => $pags[$o['id']] ?? []]) ?>"><i class="bi bi-receipt" aria-hidden="true"></i></button><?php endif; ?>
          <?php if ($saldo > 0): ?><button class="btn btn-icon" aria-label="Receber pagamento de <?= e($o['cliente_nome']) ?>" title="Receber pagamento" data-bs-toggle="modal" data-bs-target="#mPag" data-json="<?= js(['id' => $o['id'], 'valor' => number_format($saldo, 2, '.', '')]) ?>"><i class="bi bi-cash-coin" aria-hidden="true"></i></button><?php endif; ?>
          <?php if ($o['status'] !== 'Entregue'): ?><button class="btn btn-icon" aria-label="Editar pedido de <?= e($o['cliente_nome']) ?>" title="Editar" data-bs-toggle="modal" data-bs-target="#mPed" data-json="<?= js($o + ['itens' => $itensPorPedido[$o['id']] ?? [], 'subtotal' => round($o['valor'] + $o['desconto'], 2), 'desconto_valor' => $o['desconto'] > 0 ? $o['desconto'] : '', 'desconto_tipo' => 'R$']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button><?php endif; ?>
          <?php if (pedido_cancelavel($o) && !$pend): ?><button class="btn btn-icon" aria-label="Cancelar pedido de <?= e($o['cliente_nome']) ?>" title="Cancelar pedido" data-bs-toggle="modal" data-bs-target="#mCancel" data-json="<?= js(['id' => $o['id'], 'motivo' => '', 'cliente' => $o['cliente_nome'], 'pago' => round((float)$o['pago'], 2)]) ?>"><i class="bi bi-x-circle" aria-hidden="true"></i></button><?php endif; ?>
          <button class="btn btn-icon" aria-label="Excluir pedido de <?= e($o['cliente_nome']) ?>" title="Excluir" data-bs-toggle="modal" data-bs-target="#mDel" data-json="<?= js(['id' => $o['id']]) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
        </span>
      </div>
    </article>
  <?php endforeach; ?>
  <p class="vazia"<?= $col ? ' hidden' : '' ?>>Nenhum pedido aqui</p>
  </div>
  </section>
<?php endforeach; ?>
</div>

<?php if ($cancelados): ?>
<details class="cancelados" id="cancelados"<?= isset($_GET['cancelados']) ? ' open' : '' ?>>
  <summary class="fw-bold"><i class="bi bi-x-circle" aria-hidden="true"></i> Pedidos cancelados <span class="badge text-bg-light"><?= count($cancelados) ?></span></summary>
  <p class="small text-secondary mt-2 mb-2">Cancelados ficam registrados no <a href="fluxo.php">Fluxo de caixa</a> só como controle: o valor deles não entra nas somas.</p>
  <ul class="list-unstyled mb-0">
  <?php foreach (array_slice($cancelados, 0, 40) as $c): $dvl = $devolvidos[$c['id']] ?? 0; ?>
    <li class="d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 border-bottom">
      <div><b><?= e($c['cliente_nome']) ?></b> <small class="text-secondary">#<?= (int)$c['id'] ?></small> · <?= brl($c['valor']) ?>
        <div class="small text-secondary">Cancelado <?= $c['cancelado_em'] ? e(date('d/m/Y H:i', strtotime((string)$c['cancelado_em']))) : '' ?> por <?= e($c['cancelado_por'] === 'Cliente' ? 'a cliente' : 'você') ?><?= (string)$c['cancel_motivo'] !== '' ? ' · motivo: ' . e($c['cancel_motivo']) : '' ?>
          <?php if ($c['pago'] > 0): ?> · pago <?= brl($c['pago']) ?> (<?= $dvl > 0 ? 'devolvido' : 'mantido como entrada' ?>)<?php endif; ?></div></div>
      <form method="post" onsubmit="return confirm('Reabrir este pedido como Novo? Os pagamentos dele voltam a contar no caixa.')"><?= csrf_field() ?><input type="hidden" name="acao" value="reabrir"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Reabrir pedido</button></form>
    </li>
  <?php endforeach; ?>
  </ul>
</details>
<?php endif; ?>

<?php modal_head('mCancel', 'Cancelar pedido', 'Cancelar pedido', 'cancelar'); ?>
  <p class="mb-2" id="cInfo"></p>
  <div class="mb-3"><label class="form-label" for="cMotivo">Motivo <span class="text-secondary fw-normal">(opcional)</span></label><textarea class="form-control" id="cMotivo" name="motivo" rows="2" maxlength="300"></textarea></div>
  <fieldset class="mb-1" id="cDev" hidden>
    <legend class="form-label fs-6">O pedido já tem pagamento. E o dinheiro? <span class="text-danger" aria-hidden="true">*</span></legend>
    <label class="d-flex gap-2 align-items-start mb-2"><input class="form-check-input mt-1" type="radio" name="devolvido" value="1"><span><b>Já devolvi à cliente</b><small class="d-block text-secondary">O valor pago sai das somas do caixa e fica só como controle.</small></span></label>
    <label class="d-flex gap-2 align-items-start"><input class="form-check-input mt-1" type="radio" name="devolvido" value="0"><span><b>Vou ficar com o valor (ou devolvo depois)</b><small class="d-block text-secondary">O valor pago continua como entrada no caixa.</small></span></label>
  </fieldset>
<?php modal_foot('Cancelar o pedido'); ?>
<div class="modal fade" id="mRecusa" tabindex="-1" aria-labelledby="mRecusaT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down">
  <form method="post" class="modal-content"><?= csrf_field() ?><input type="hidden" name="acao" value="recusar_cancel"><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5" id="mRecusaT">Recusar o cancelamento</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
    <div class="modal-body"><p class="small text-secondary">O pedido continua normal. A cliente vê a sua resposta em “Acompanhar pedido”.</p>
      <label class="form-label" for="rResp">Sua resposta para a cliente</label><textarea class="form-control" id="rResp" name="resposta" rows="3" maxlength="300" placeholder="Ex.: A arte já foi impressa, por isso não consigo cancelar. Vamos conversar pelo WhatsApp?"></textarea></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Voltar</button><button class="btn btn-primary">Recusar o cancelamento</button></div>
  </form></div></div>
<?php modal_head('mPed', 'Novo pedido', 'Editar pedido'); ?>
  <div class="mb-3"><label class="form-label" id="oCliLb">Cliente</label>
    <input type="hidden" id="oCli" name="cliente_nome">
    <button type="button" class="sel-campo" id="oCliBtn" aria-labelledby="oCliLb oCliTxt"><span id="oCliAv"></span><span class="sel-txt" id="oCliTxt"></span><i class="bi bi-search text-secondary" aria-hidden="true"></i></button></div>
  <h3 class="fs-6 fw-bold">Produtos do pedido <span class="text-secondary fw-normal">(opcional)</span></h3>
  <p class="form-text mt-0">Os produtos do estoque escolhidos aqui saem do estoque quando o pedido for entregue.</p>
  <div id="pedRows"></div>
  <div class="d-flex flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-outline-primary" id="addPedProd"><i class="bi bi-grid" aria-hidden="true"></i> Escolher produtos</button>
    <button type="button" class="btn btn-outline-secondary" id="addPedItem"><i class="bi bi-plus-lg" aria-hidden="true"></i> Item avulso</button>
  </div>
  <div class="mb-3"><label class="form-label" for="oDesc">O que será personalizado (nome, cor, tema…)</label><textarea class="form-control" id="oDesc" name="descricao" rows="3"></textarea></div>
  <div class="mb-3"><label class="form-label" for="oArte">Arte / foto <span class="text-secondary fw-normal">(opcional · JPG, PNG ou WEBP até 5 MB)</span></label>
    <input class="form-control" id="oArte" name="arte" type="file" accept="image/jpeg,image/png,image/webp">
    <div class="form-text" id="arteAtual" hidden>Este pedido já tem uma arte. Enviar outra substitui a atual.
      <label class="d-flex align-items-center gap-2 mt-1"><input class="form-check-input mt-0" type="checkbox" name="arte_remover" value="1"> Remover a arte atual</label></div></div>
  <div class="mb-3"><label class="form-label" for="oArteVis">Como a cliente vê a arte no “Acompanhar pedido”</label>
    <select class="form-select" id="oArteVis" name="arte_visao" aria-describedby="oArteVisAj"><?php foreach (LOJA_VISOES as $k => $x): ?><option value="<?= e($k) ?>"><?= e($x) ?></option><?php endforeach; ?></select>
    <div class="form-text" id="oArteVisAj">Se o arquivo for <b>só a arte</b>, escolha o produto e a cliente vê em 3D, podendo girar. Se for a <b>foto do produto já com a arte</b>, escolha “Só a imagem”: ela vê a foto como está, sem 3D.</div></div>
  <div class="mb-3"><label class="form-label" for="oArteSt">Status da arte</label>
    <select class="form-select" id="oArteSt" name="arte_status" aria-describedby="oArteStAj"><?php foreach (ARTE_STATUS as $x): ?><option><?= $x ?></option><?php endforeach; ?></select>
    <div class="form-text" id="oArteStAj">Com <b>Enviada</b> a cliente passa a ver a arte no acompanhamento e recebe o aviso para aprovar (se ativou os avisos). A cliente também pode aprovar por lá.</div></div>
  <div class="mb-3"><label class="form-label" for="oEnt">Data de entrega</label><input class="form-control" id="oEnt" name="data_entrega" type="date"></div>
  <div class="row g-3 mb-1">
    <div class="col-12 col-sm-4"><label class="form-label" for="pValor">Subtotal (R$)</label><input class="form-control" id="pValor" name="subtotal" type="number" min="0" step="0.01" value="0" inputmode="decimal"></div>
    <div class="col-12 col-sm-8"><label class="form-label" for="pDesc">Desconto</label>
      <div class="input-group"><input class="form-control" id="pDesc" name="desconto_valor" type="number" min="0" step="0.01" placeholder="0" inputmode="decimal" aria-describedby="hDesc">
        <select class="form-select flex-grow-0" style="width:5.5rem" name="desconto_tipo" id="pDescTipo" aria-label="Tipo do desconto"><option value="R$">R$</option><option value="%">%</option></select></div></div>
  </div>
  <div class="d-flex justify-content-between align-items-baseline border rounded-3 px-3 py-2 mb-3" style="background:var(--bg2)">
    <span class="fw-bold">Total do pedido <small class="text-secondary fw-normal" id="hDesc"></small></span><span class="fs-4 fw-bold" id="pTotal" aria-live="polite">R$ 0,00</span>
  </div>
  <div class="mb-3"><label class="form-label" for="oCusto">Custo adicional (insumos, arte…) <span class="text-secondary fw-normal">(opcional)</span></label><input class="form-control" id="oCusto" name="custo_extra" type="number" min="0" step="0.01" value="0" aria-describedby="hCusto"><div class="form-text" id="hCusto">Entra no cálculo do lucro quando o pedido for entregue.</div></div>
  <div class="row g-3" id="grpSinal">
    <div class="col-6"><label class="form-label" for="oSinal">Sinal / entrada (R$)</label><input class="form-control" id="oSinal" name="sinal" type="number" min="0" step="0.01" value="0"></div>
    <div class="col-6"><label class="form-label" for="oFormaS">Forma do sinal</label><select class="form-select" id="oFormaS" name="forma_sinal"><?php foreach (FORMAS as $f): ?><option><?= $f ?></option><?php endforeach; ?></select></div>
  </div>
<?php modal_foot(); modal_head('mPag', 'Receber pagamento', 'Receber pagamento', 'pagar'); ?>
  <div class="mb-3"><label class="form-label" for="gValor">Valor recebido (R$)</label><input class="form-control" id="gValor" name="valor" type="number" min="0.01" step="0.01" required></div>
  <div class="row g-3">
    <div class="col-6"><label class="form-label" for="gForma">Forma</label><select class="form-select" id="gForma" name="forma"><?php foreach (FORMAS as $f): ?><option><?= $f ?></option><?php endforeach; ?></select></div>
    <div class="col-6"><label class="form-label" for="gData">Data</label><input class="form-control" id="gData" name="data" type="date" value="<?= date('Y-m-d') ?>"></div>
  </div>
<?php modal_foot('Registrar pagamento'); delete_modal('Excluir pedido?'); ?>
<div class="modal fade" id="mPags" tabindex="-1" aria-labelledby="mPagsT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title fs-5" id="mPagsT">Pagamentos</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
  <div class="modal-body" id="pagsLista"></div>
</div></div></div>
<div class="modal fade" id="mArte" tabindex="-1" aria-labelledby="mArteT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable modal-fullscreen-sm-down"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title fs-5" id="mArteT">Arte</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
  <div class="modal-body">
    <div id="arteImgBox" class="text-center"><img id="arteGrande" class="img-fluid" alt="Arte do pedido"></div>
    <div id="arte3dBox" hidden>
      <div id="cena3d" class="rounded-3 overflow-hidden" style="height:min(55vh,420px);background:#fdeeea" role="img" aria-label="Mockup em 3D da arte. Arraste para girar."></div>
      <div class="row g-2 mt-2">
        <div class="col-12 col-sm-6"><label class="form-label small mb-0" for="mkModelo">Modelo</label>
          <select class="form-select" id="mkModelo"><option value="caneca">Caneca (325 ml)</option><option value="copo">Copo long drink</option><option value="garrafa">Garrafa squeeze</option><option value="termico">Copo térmico com alça</option></select></div>
        <div class="col-6 col-sm-3"><label class="form-label small mb-0" for="mkCor">Cor do produto</label><input class="form-control form-control-color w-100" type="color" id="mkCor" value="#ffffff"></div>
        <div class="col-6 col-sm-3"><label class="form-label small mb-0" for="mkCob">Estampa: <span id="mkCobV"></span></label><input class="form-range" type="range" id="mkCob" min="40" max="100" step="5"></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="mkAuto" checked><label class="form-check-label" for="mkAuto">Girar sozinho</label></div></div>
      </div>
      <div class="form-text" id="mkInfo" role="status"></div>
    </div>
  </div>
  <div class="modal-footer flex-wrap">
    <button type="button" class="btn btn-primary" id="btn3d"><i class="bi bi-badge-3d" aria-hidden="true"></i> <span>Ver em 3D</span></button>
    <button type="button" class="btn btn-outline-success" id="btnMock" hidden><i class="bi bi-share" aria-hidden="true"></i> Compartilhar mockup</button>
    <a class="btn btn-outline-primary" id="arteBaixar" href="#"><i class="bi bi-download" aria-hidden="true"></i> Baixar imagem</a>
    <a class="btn btn-outline-primary" id="arteEstudio" href="mockup.php"><i class="bi bi-box" aria-hidden="true"></i> Abrir no estúdio 3D</a>
  </div>
</div></div></div>
<script src="assets/seletor.js?v=<?= e(is_file(__DIR__ . '/VERSION') ? trim((string)file_get_contents(__DIR__ . '/VERSION')) : '0') ?>"></script>
<script>
// O quadro ocupa o resto da tela: a página não rola, só os pedidos dentro de cada coluna (e o quadro para os lados)
(() => {
  const b = document.querySelector('.board'); if (!b) return;
  const ajustar = () => {
    const m = document.querySelector('main');
    const baixo = m ? parseFloat(getComputedStyle(m).paddingBottom) || 16 : 16;   // espaço de baixo da página (no celular já inclui a barra de abas)
    const topo = b.getBoundingClientRect().top + window.scrollY;
    const h = window.innerHeight - topo - baixo - 8;
    b.style.setProperty('--board-h', Math.max(300, h) + 'px');
  };
  ajustar(); addEventListener('resize', ajustar); addEventListener('orientationchange', ajustar); addEventListener('load', ajustar);
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(ajustar);
})();
</script>
<script>
// Produtos do pedido: cada linha é um produto do estoque (sai do estoque na entrega) ou um item avulso
const PROD = <?= json_encode($produtos, JSON_UNESCAPED_UNICODE) ?>;
const CLIS = <?= json_encode($clientes, JSON_UNESCAPED_UNICODE) ?>;
const pRows = document.getElementById('pedRows'), pv = document.getElementById('pValor');
const pDesc = document.getElementById('pDesc'), pTipo = document.getElementById('pDescTipo'), pTotal = document.getElementById('pTotal'), hDesc = document.getElementById('hDesc');
const fmt = v => Number(v).toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
let auto = true;   // enquanto o subtotal não for editado à mão, ele acompanha a soma dos itens
function somarItens() {
  let s = 0;
  pRows.querySelectorAll('.item').forEach(r => { s += (+r.querySelector('[name="q[]"]').value || 0) * (+r.querySelector('[name="v[]"]').value || 0); });
  return s;
}
function descontoReais(sub) {
  const d = Math.max(0, +pDesc.value || 0);
  return Math.min(sub, pTipo.value === '%' ? sub * Math.min(d, 100) / 100 : d);
}
function totalizar() {
  const sub = Math.max(0, +pv.value || 0), d = descontoReais(sub);
  pTotal.textContent = fmt(sub - d);
  hDesc.textContent = d > 0 ? '(desconto de ' + fmt(d) + ')' : '';
}
function recalcular() { if (auto && pRows.children.length) pv.value = somarItens().toFixed(2); totalizar(); }
function addItem(d = {}) {
  const el = document.createElement('div'); el.className = 'row g-2 border rounded-3 p-2 mb-2 mx-0 item';
  el.innerHTML = '<input type="hidden" name="p[]">' +
    '<div class="col-12 d-flex align-items-center gap-2"><span class="thumb"></span><div class="flex-grow-1 min-w-0"><input class="form-control" name="d[]" placeholder="Descrição do item" aria-label="Descrição do item" maxlength="200"><div class="form-text est mt-0"></div></div></div>' +
    '<div class="col-5"><input class="form-control" name="q[]" type="number" min="1" value="1" aria-label="Quantidade"></div>' +
    '<div class="col-5"><input class="form-control" name="v[]" type="number" min="0" step="0.01" placeholder="Valor unit." aria-label="Valor unitário"></div>' +
    '<div class="col-2 d-flex justify-content-end"><button type="button" class="btn btn-icon" aria-label="Remover item"><i class="bi bi-trash" aria-hidden="true"></i></button></div>';
  const prod = PROD.find(x => x.id == d.produto_id) || null;
  el.querySelector('[name="p[]"]').value = prod ? prod.id : '';
  el.querySelector('.thumb').innerHTML = prod ? RainhaSel.miniProduto(prod, 48) : '<span class="pt pt-vazio" style="width:48px;height:48px" title="Item avulso"><i class="bi bi-pencil-square"></i></span>';
  el.querySelector('.est').textContent = prod ? 'Do estoque · em estoque agora: ' + prod.estoque : 'Item avulso (não sai do estoque)';
  el.querySelector('[name="d[]"]').value = d.descricao ?? '';
  el.querySelector('[name="q[]"]').value = d.quantidade ?? 1;
  el.querySelector('[name="v[]"]').value = d.valor_unit ?? '';
  el.querySelector('button').onclick = () => { el.remove(); recalcular(); };
  el.oninput = recalcular;
  pRows.appendChild(el);
}
function montarItens(itens) { pRows.innerHTML = ''; (itens || []).forEach(addItem); recalcular(); }
function qtdDoProduto(id) { let n = 0; pRows.querySelectorAll('.item').forEach(r => { if (r.querySelector('[name="p[]"]').value == id) n += +r.querySelector('[name="q[]"]').value || 0; }); return n; }
function adicionarProduto(p) {   // tocar de novo no mesmo produto soma 1 na quantidade
  const linha = [...pRows.querySelectorAll('.item')].find(r => r.querySelector('[name="p[]"]').value == p.id);
  if (linha) { const q = linha.querySelector('[name="q[]"]'); q.value = (+q.value || 0) + 1; }
  else addItem({produto_id: p.id, descricao: p.nome, quantidade: 1, valor_unit: p.valor_venda});
  recalcular();
}
const modalPed = document.getElementById('mPed'), hostPed = modalPed.querySelector('.modal-content');
document.getElementById('addPedProd').onclick = () => RainhaSel.escolherProdutos(hostPed, PROD, {qtd: qtdDoProduto, adicionar: adicionarProduto, avulso: () => { addItem(); recalcular(); }});
document.getElementById('addPedItem').onclick = () => { addItem(); recalcular(); };
pv.oninput = () => { auto = false; totalizar(); };
pDesc.oninput = totalizar; pTipo.onchange = totalizar;
// Cliente: campo que abre a busca com miniaturas
const oCli = document.getElementById('oCli'), oCliBtn = document.getElementById('oCliBtn');
function mostrarCliente() {
  const nome = oCli.value.trim(), c = CLIS.find(x => x.nome.toLowerCase() === nome.toLowerCase());
  document.getElementById('oCliAv').innerHTML = nome ? RainhaSel.avatar(c || {nome, id: 0}, 40) : '<span class="av av-ini" style="width:40px;height:40px;--h:330"><i class="bi bi-person"></i></span>';
  document.getElementById('oCliTxt').innerHTML = nome ? '<b></b><small></small>' : '<span class="vazio">Buscar cliente…</span>';
  if (nome) { document.querySelector('#oCliTxt b').textContent = nome; document.querySelector('#oCliTxt small').textContent = c ? (c.telefone || 'Cliente cadastrado') : 'Sem cadastro'; }
}
oCliBtn.onclick = () => RainhaSel.escolherCliente(hostPed, CLIS, oCli.value, c => { oCli.value = c.nome; mostrarCliente(); });
modalPed.querySelector('form').addEventListener('submit', ev => { if (!oCli.value.trim()) { ev.preventDefault(); oCliBtn.click(); } });
const CSRF = '<?= csrf() ?>';
document.getElementById('mArte').addEventListener('show.bs.modal', ev => {
  document.getElementById('arteGrande').src = ev.relatedTarget.dataset.src;
  document.getElementById('mArteT').textContent = ev.relatedTarget.dataset.titulo;
  document.getElementById('arteBaixar').href = ev.relatedTarget.dataset.src + '&baixar=1';
  const idArte = (ev.relatedTarget.dataset.src.match(/[?&]id=(\d+)/) || [])[1] || '';
  document.getElementById('arteEstudio').href = 'mockup.php?pedido=' + idArte;
  document.getElementById('arteEstudio').hidden = !idArte;   // artes enviadas pelo cliente na loja não têm estúdio 3D direto
});
document.getElementById('mCancel').addEventListener('show.bs.modal', ev => {   // pedido pago: pergunta se o dinheiro foi devolvido
  const d = JSON.parse(ev.relatedTarget.dataset.json), pago = +d.pago || 0, grp = document.getElementById('cDev');
  document.getElementById('cInfo').innerHTML = 'Cancelar o pedido <b>#' + d.id + '</b> de <b></b>?' + (pago > 0 ? ' Já foram pagos <b>' + fmt(pago) + '</b>.' : '');
  document.getElementById('cInfo').querySelectorAll('b')[1].textContent = d.cliente;
  grp.hidden = pago <= 0; grp.querySelectorAll('input').forEach(i => { i.required = pago > 0; i.checked = false; });
});
document.getElementById('mPags').addEventListener('show.bs.modal', ev => {
  const d = JSON.parse(ev.relatedTarget.dataset.json), box = document.getElementById('pagsLista');
  document.getElementById('mPagsT').textContent = 'Pagamentos de ' + d.cliente;
  box.innerHTML = '';
  d.pags.forEach(p => {
    const row = document.createElement('div'); row.className = 'li';
    const info = document.createElement('span');
    info.textContent = p.data.split('-').reverse().join('/') + ' · ' + p.forma + ' · ' + fmt(p.valor);
    const ac = document.createElement('span'); ac.className = 'd-flex gap-1';
    ac.innerHTML = '<a class="btn btn-icon" target="_blank" rel="noopener" href="' + p.link + '" aria-label="Ver o comprovante deste pagamento" title="Comprovante"><i class="bi bi-receipt" aria-hidden="true"></i></a><a class="btn btn-icon" target="_blank" rel="noopener" href="' + p.wa + '" aria-label="Enviar o comprovante pelo WhatsApp" title="Enviar comprovante no WhatsApp"><i class="bi bi-whatsapp" aria-hidden="true"></i></a>';
    const f = document.createElement('form'); f.method = 'post';
    f.innerHTML = '<input type="hidden" name="csrf" value="' + CSRF + '"><input type="hidden" name="acao" value="excluir_pagamento"><input type="hidden" name="id" value="' + p.id + '"><button class="btn btn-icon" aria-label="Excluir este pagamento"><i class="bi bi-trash" aria-hidden="true"></i></button>';
    f.onsubmit = () => confirm('Excluir este pagamento?');
    ac.append(f); row.append(info, ac); box.append(row);
  });
});
document.getElementById('mPed').addEventListener('show.bs.modal', ev => {
  const editando = !!(ev.relatedTarget && ev.relatedTarget.dataset.json);
  auto = !editando;
  document.getElementById('grpSinal').hidden = editando; // sinal só na criação; depois use "Receber pagamento"
  const dj = editando ? JSON.parse(ev.relatedTarget.dataset.json) : {};
  document.getElementById('arteAtual').hidden = !dj.arte_arquivo;
  setTimeout(() => { montarItens(dj.itens); mostrarCliente(); totalizar(); });   // depois do preenchimento padrão dos campos
});
</script>
<script>
// Mockup 3D da arte (caneca, copo, garrafa): three.js é carregado só quando alguém toca em "Ver em 3D"
(() => {
  const $ = id => document.getElementById(id);
  const modal = $('mArte'), imgBox = $('arteImgBox'), box3d = $('arte3dBox'), btn3d = $('btn3d'), btnMock = $('btnMock'), info = $('mkInfo');
  const selModelo = $('mkModelo'), inpCor = $('mkCor'), inpCob = $('mkCob'), cobV = $('mkCobV'), auto = $('mkAuto');
  let mock = null, aberto = false, carregando = false;
  function carregarScript(src) {
    return new Promise((ok, erro) => {
      if (window.RainhaMockup3D) return ok();
      const s = document.createElement('script');
      s.src = src; s.onload = ok;
      s.onerror = () => erro(new Error('Não consegui carregar ' + src + '. Confira se o arquivo foi copiado para a pasta assets do sistema.'));
      document.head.append(s);
    });
  }

  function atualizarInfo() {
    if (!mock) return;
    const m = mock.medidas(), r = m.img.w / m.img.h, ra = m.area.w / m.area.h;
    const f = n => n.toFixed(1).replace('.', ',');
    let t = 'Área de impressão aproximada: ' + f(m.area.w) + ' × ' + f(m.area.h) + ' cm. Sua arte: ' + m.img.w + ' × ' + m.img.h + ' px.';
    if (Math.abs(r / ra - 1) > 0.2) t += ' A proporção da arte (' + f(r) + ':1) é diferente da área (' + f(ra) + ':1): ela aparece esticada ou espremida. Ajuste a arte para cerca de ' + f(ra) + ':1.';
    info.textContent = t;
  }
  async function abrir3d() {
    if (carregando) return;
    carregando = true; btn3d.disabled = true; info.textContent = 'Carregando o 3D…';
    imgBox.hidden = true; box3d.hidden = false;
    try {
      const c = document.createElement('canvas');
      if (!(c.getContext('webgl2') || c.getContext('webgl'))) throw new Error('O navegador não liberou o WebGL (confira se a aceleração de hardware está ligada nas configurações).');
      await carregarScript('assets/mockup3d.bundle.js');   // arquivo comum do próprio sistema: não depende de internet
      mock = await window.RainhaMockup3D.criarMockup($('cena3d'), {src: $('arteGrande').src, modelo: selModelo.value, cor: inpCor.value});
      inpCob.value = Math.round(mock.cobertura() * 100); cobV.textContent = inpCob.value + '%';
      mock.girarSozinho(auto.checked);
      aberto = true; btn3d.querySelector('span').textContent = 'Ver imagem'; btnMock.hidden = false;
      atualizarInfo();
    } catch (e) {
      console.error(e);
      imgBox.hidden = false; box3d.hidden = true; mock = null;
      alert('Não foi possível abrir o 3D.\n\nDetalhe: ' + (e && e.message ? e.message : e));
    }
    carregando = false; btn3d.disabled = false;
  }
  function fechar3d() {
    if (mock) { mock.destruir(); mock = null; }
    aberto = false; imgBox.hidden = false; box3d.hidden = true; btnMock.hidden = true; btn3d.querySelector('span').textContent = 'Ver em 3D';
  }
  btn3d.onclick = () => aberto ? fechar3d() : abrir3d();
  modal.addEventListener('hidden.bs.modal', fechar3d);
  selModelo.onchange = () => { mock.definir({modelo: selModelo.value}); inpCob.value = Math.round(mock.cobertura() * 100); cobV.textContent = inpCob.value + '%'; atualizarInfo(); };
  inpCor.oninput = () => mock && mock.definir({cor: inpCor.value});
  inpCob.oninput = () => { cobV.textContent = inpCob.value + '%'; mock && (mock.definir({cobertura: inpCob.value / 100}), atualizarInfo()); };
  auto.onchange = () => mock && mock.girarSozinho(auto.checked);
  btnMock.onclick = async () => {
    if (!mock) return;
    const blob = await (await fetch(mock.imagem())).blob(), file = new File([blob], 'mockup-pedido.png', {type: 'image/png'});
    if (navigator.canShare && navigator.canShare({files: [file]})) {
      try { await navigator.share({files: [file], text: 'Mockup do seu pedido – Rainha dos Personalizados'}); return; }
      catch (e) { if (e.name === 'AbortError') return; }
    }
    const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'mockup-pedido.png'; document.body.append(a); a.click(); a.remove();
    info.textContent = 'Mockup baixado (mockup-pedido.png). Anexe o arquivo na conversa do WhatsApp.';
  };
})();
</script>
<script>
// Filtros, busca e atalhos das colunas do quadro de pedidos
(() => {
  const board = document.getElementById('board'); if (!board) return;
  const cards = [...board.querySelectorAll('.pedido-adm')], chips = [...document.querySelectorAll('#pedChips [data-filtro]')], nav = [...document.querySelectorAll('#kNav [data-col]')];
  const busca = document.getElementById('pedBusca');
  const norm = t => String(t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  let filtro = new URLSearchParams(location.search).get('filtro') || 'todos';
  if (!chips.some(c => c.dataset.filtro === filtro)) filtro = 'todos';
  function aplicar() {
    const t = norm(busca.value.trim());
    cards.forEach(c => {
      const ok = (filtro === 'todos' || (filtro === 'site' && c.dataset.site === '1') || (filtro === 'falta' && c.dataset.falta === '1') || (filtro === 'cancelamento' && c.dataset.cancel === '1')) && (!t || norm(c.dataset.busca).includes(t));
      c.hidden = !ok;
    });
    board.querySelectorAll('section').forEach((sec, k) => {
      const n = sec.querySelectorAll('.pedido-adm:not([hidden])').length;
      sec.querySelector('[data-cont]').textContent = n;
      sec.querySelector('.vazia').hidden = n > 0;
      if (nav[k]) nav[k].querySelector('[data-n]').textContent = n;
    });
    chips.forEach(c => { const on = c.dataset.filtro === filtro; c.classList.toggle('ativo', on); c.setAttribute('aria-pressed', String(on)); });
  }
  chips.forEach(c => c.addEventListener('click', () => { filtro = c.dataset.filtro; aplicar(); }));
  busca.addEventListener('input', aplicar);
  const reduz = matchMedia('(prefers-reduced-motion: reduce)').matches;
  nav.forEach(b => b.addEventListener('click', () => { const sec = board.querySelector(`section[data-col="${b.dataset.col}"]`); if (sec) board.scrollTo({left: sec.offsetLeft - board.offsetLeft, behavior: reduz ? 'auto' : 'smooth'}); }));
  const marcar = () => { let melhor = 0, dist = Infinity; board.querySelectorAll('section').forEach((sec, k) => { const d = Math.abs(sec.offsetLeft - board.offsetLeft - board.scrollLeft); if (d < dist) { dist = d; melhor = k; } }); nav.forEach((b, k) => b.classList.toggle('ativo', k === melhor)); };
  board.addEventListener('scroll', marcar, {passive: true});
  // Pedido aberto pelo link (#ped-12, busca do topo, sino): leva até a coluna e destaca o cartão
  const alvo = location.hash && document.getElementById(location.hash.slice(1));
  if (alvo && alvo.classList.contains('pedido-adm')) { const sec = alvo.closest('section'); board.scrollLeft = sec.offsetLeft - board.offsetLeft; alvo.closest('.col-body').scrollTop = alvo.offsetTop - alvo.closest('.col-body').offsetTop - 8; alvo.style.boxShadow = '0 0 0 3px var(--pri)'; setTimeout(() => { alvo.style.boxShadow = ''; }, 2600); }
  aplicar(); marcar();
  if (new URLSearchParams(location.search).has('novo')) { const b = document.getElementById('btnNovoPed'); history.replaceState(null, '', 'pedidos.php'); addEventListener('load', () => b.click()); }
})();
</script>
<script>
// Modo bancada: tela sempre ligada e quadro atualizado a cada minuto (para deixar o celular/tablet na bancada de produção)
(() => {
  const btn = document.getElementById('btnBancada'), rot = btn.querySelector('span'), CH = 'rainha-bancada';
  let lock = null, timer = null;
  const ligado = () => { try { return localStorage.getItem(CH) === '1'; } catch (e) { return false; } };
  const guardar = on => { try { on ? localStorage.setItem(CH, '1') : localStorage.removeItem(CH); } catch (e) {} };
  async function telaLigada() { try { if ('wakeLock' in navigator) lock = await navigator.wakeLock.request('screen'); } catch (e) {} }
  function ligar() {
    telaLigada();
    timer = setInterval(() => {   // só atualiza se ninguém estiver usando a página
      const a = document.activeElement ? document.activeElement.tagName : '';
      if (document.hidden || document.querySelector('.modal.show') || /INPUT|SELECT|TEXTAREA/.test(a)) return;
      location.reload();
    }, 60000);
  }
  function desligar() { clearInterval(timer); if (lock) { lock.release().catch(() => {}); lock = null; } }
  function mostrar() {
    const on = ligado();
    btn.setAttribute('aria-pressed', on); btn.classList.toggle('btn-primary', on); btn.classList.toggle('btn-outline-secondary', !on);
    rot.textContent = on ? 'Modo bancada: ligado' : 'Modo bancada';
  }
  btn.onclick = () => { if (ligado()) { guardar(false); desligar(); } else { guardar(true); ligar(); } mostrar(); };
  document.addEventListener('visibilitychange', () => { if (ligado() && !document.hidden && !lock) telaLigada(); });
  if (ligado()) ligar();
  mostrar();
})();
</script>
<?php $temPixAguardando = (bool)array_filter($pedidos, fn($o) => ($o['pgto_status'] ?? '') === 'Aguardando'); if ($temPixAguardando): ?>
<script>
// Há Pix aguardando pagamento: pergunta ao Mercado Pago (pelo servidor) ao abrir e a cada 30 s. Se algum foi pago, recarrega a tela.
(() => {
  const csrf = <?= json_encode(csrf()) ?>;
  async function conferir(forcar) {
    if (document.hidden && !forcar) return;
    try {
      const fd = new FormData(); fd.set('csrf', csrf); if (forcar) fd.set('forcar', '1');
      const r = await fetch('pix_conferir.php', {method: 'POST', body: fd, credentials: 'same-origin'});
      const j = await r.json();
      if (j.ok && j.mudou > 0) { const esperar = () => document.querySelector('.modal.show') ? setTimeout(esperar, 5000) : location.reload(); esperar(); }
    } catch (e) { /* sem conexão agora */ }
  }
  setTimeout(() => conferir(false), 800);
  setInterval(() => conferir(false), 30000);
})();
</script>
<?php endif; ?>
<?php page_end();
