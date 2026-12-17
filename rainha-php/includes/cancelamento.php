<?php
// Cancelamento de pedidos (pela cliente ou pela Rainha) e baixas do fluxo de caixa.
// Regras:
//  - Só dá para cancelar pedido que ainda não saiu para entrega nem foi entregue.
//  - Cliente + pedido sem nenhum pagamento e ainda "Novo": cancela na hora.
//  - Cliente + pedido já pago ou já em produção: vira uma SOLICITAÇÃO; a Rainha vê o aviso em Pedidos e decide (aceitar ou recusar).
//  - Todo pedido cancelado ou excluído sem entrega entra em pedido_baixas: aparece no Fluxo de caixa só como controle (não soma).
require_once __DIR__ . '/mercadopago.php';

const CANCELAVEIS = ['Novo', 'Em produção', 'Pronto', 'Aguardando retirada'];

function pedido_cancelavel(array $o): bool { return in_array($o['status'], CANCELAVEIS, true); }
/** A cliente já pediu o cancelamento e a Rainha ainda não respondeu. */
function pedido_cancel_pendente(array $o): bool { return !empty($o['cancel_pedido_em']) && $o['status'] !== 'Cancelado'; }

function cancel_resumo_itens(PDO $pdo, int $id, string $descricao = ''): string {
    try {
        $q = $pdo->prepare('SELECT descricao, quantidade FROM pedido_itens WHERE pedido_id = ? ORDER BY id'); $q->execute([$id]);
        $it = $q->fetchAll();
        if ($it) return mb_substr(implode(', ', array_map(fn($i) => (int)$i['quantidade'] . '× ' . $i['descricao'], $it)), 0, 250);
    } catch (Throwable) {}
    return mb_substr(trim((string)preg_replace('/\s+/', ' ', $descricao)), 0, 250);
}

/** Pix ainda aberto no Mercado Pago: confere se já foi pago (se foi, entra como pagamento) e, se não, cancela. */
function cancel_pix_pendente(PDO $pdo, int $id): void {
    try {
        $px = pix_do_pedido($pdo, $id);
        if (!$px || $px['status'] !== 'Aguardando') return;
        mp_conferir_pix($pdo, $px, true);
        $px = pix_do_pedido($pdo, $id);
        if ($px && $px['status'] === 'Aguardando') {
            mp_cancelar($pdo, (string)$px['mp_order']);
            $pdo->prepare("UPDATE pedido_pix SET status='Cancelado' WHERE id=? AND status='Aguardando'")->execute([$px['id']]);
            $pdo->prepare("UPDATE pedidos SET pgto_status='Cancelado' WHERE id=? AND pgto_status='Aguardando'")->execute([$id]);
        }
    } catch (Throwable) { /* melhor esforço: o pedido é cancelado mesmo assim */ }
}

function pedido_pago_ativo(PDO $pdo, int $id): float {
    $s = $pdo->prepare('SELECT COALESCE(SUM(valor),0) FROM pedido_pagamentos WHERE pedido_id = ? AND estornado = 0'); $s->execute([$id]);
    return round((float)$s->fetchColumn(), 2);
}

/**
 * Cancela o pedido. $devolvido = o dinheiro já pago foi devolvido à cliente (os pagamentos saem das somas e ficam só como controle).
 * Devolve ['ok' => bool, 'msg' => string].
 */
function pedido_cancelar(PDO $pdo, int $id, string $por, string $motivo, bool $devolvido): array {
    cancel_pix_pendente($pdo, $id);   // antes: um Pix pago agora há pouco precisa entrar nos pagamentos
    $motivo = mb_substr(trim($motivo), 0, 300);
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM pedidos WHERE id = ? FOR UPDATE'); $s->execute([$id]);
        if (!($o = $s->fetch())) { $pdo->rollBack(); return ['ok' => false, 'msg' => 'Pedido não encontrado.']; }
        if ($o['status'] === 'Cancelado') { $pdo->rollBack(); return ['ok' => false, 'msg' => 'Este pedido já está cancelado.']; }
        if (!pedido_cancelavel($o)) { $pdo->rollBack(); return ['ok' => false, 'msg' => $o['status'] === 'Entregue' ? 'Pedido já entregue não pode ser cancelado.' : 'O pedido já saiu para entrega e não pode mais ser cancelado.']; }
        $pago = pedido_pago_ativo($pdo, $id);
        $dev = $pago > 0 && $devolvido;
        if ($dev) $pdo->prepare('UPDATE pedido_pagamentos SET estornado = 1 WHERE pedido_id = ?')->execute([$id]);
        $pdo->prepare("UPDATE pedidos SET status='Cancelado', cancelado_em=NOW(), cancelado_por=?, cancel_pedido_em=NULL, cancel_motivo=COALESCE(NULLIF(?, ''), cancel_motivo) WHERE id=?")->execute([$por, $motivo, $id]);
        $pdo->prepare('DELETE FROM pedido_baixas WHERE pedido_id = ? AND motivo = ?')->execute([$id, 'Cancelado']);
        $pdo->prepare('INSERT INTO pedido_baixas (pedido_id, cliente_nome, descricao, valor, pago, devolvido, motivo, quem, obs, data) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $o['cliente_nome'], cancel_resumo_itens($pdo, $id, (string)$o['descricao']), $o['valor'], $pago, $dev ? 1 : 0, 'Cancelado', $por, $motivo !== '' ? $motivo : ($o['cancel_motivo'] ?? null), date('Y-m-d')]);
        $pdo->commit();
    } catch (Throwable $x) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'msg' => 'Não foi possível cancelar o pedido agora.'];
    }
    return ['ok' => true, 'msg' => 'Pedido cancelado.'];
}

/** A cliente pede o cancelamento de um pedido que não pode ser cancelado na hora (já pago ou em produção). */
function pedido_pedir_cancelamento(PDO $pdo, int $id, string $motivo): bool {
    $u = $pdo->prepare("UPDATE pedidos SET cancel_pedido_em = NOW(), cancel_motivo = ?, cancel_resposta = NULL WHERE id = ? AND status IN ('Novo','Em produção','Pronto','Aguardando retirada') AND cancel_pedido_em IS NULL");
    $u->execute([mb_substr(trim($motivo), 0, 300) ?: null, $id]);
    return $u->rowCount() === 1;
}

function pedido_recusar_cancelamento(PDO $pdo, int $id, string $resposta): bool {
    $u = $pdo->prepare("UPDATE pedidos SET cancel_pedido_em = NULL, cancel_resposta = ? WHERE id = ? AND cancel_pedido_em IS NOT NULL AND status <> 'Cancelado'");
    $u->execute([mb_substr(trim($resposta), 0, 300) ?: 'A loja não pôde cancelar este pedido. Fale com a gente pelo WhatsApp.', $id]);
    return $u->rowCount() === 1;
}

/** Desfaz o cancelamento (a Rainha mudou de ideia ou cancelou sem querer): volta para "Novo" e os pagamentos voltam a contar. */
function pedido_reabrir(PDO $pdo, int $id): array {
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT status FROM pedidos WHERE id = ? FOR UPDATE'); $s->execute([$id]);
        if ($s->fetchColumn() !== 'Cancelado') { $pdo->rollBack(); return ['ok' => false, 'msg' => 'Este pedido não está cancelado.']; }
        $pdo->prepare('UPDATE pedido_pagamentos SET estornado = 0 WHERE pedido_id = ?')->execute([$id]);
        $pdo->prepare("UPDATE pedidos SET status='Novo', cancelado_em=NULL, cancelado_por=NULL, cancel_pedido_em=NULL, cancel_motivo=NULL, cancel_resposta=NULL WHERE id=?")->execute([$id]);
        $pdo->prepare('DELETE FROM pedido_baixas WHERE pedido_id = ? AND motivo = ?')->execute([$id, 'Cancelado']);
        $pdo->commit();
    } catch (Throwable) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'msg' => 'Não foi possível reabrir o pedido.'];
    }
    return ['ok' => true, 'msg' => 'Pedido reaberto como “Novo”.'];
}

/** Excluir um pedido que NÃO foi entregue: registra a baixa (só controle no fluxo de caixa). Pedido já cancelado já tem a sua baixa. */
function baixa_registrar_exclusao(PDO $pdo, int $id): void {
    try {
        $s = $pdo->prepare('SELECT * FROM pedidos WHERE id = ?'); $s->execute([$id]);
        if (!($o = $s->fetch()) || $o['status'] === 'Entregue') return;
        $ja = $pdo->prepare('SELECT COUNT(*) FROM pedido_baixas WHERE pedido_id = ?'); $ja->execute([$id]);
        if ((int)$ja->fetchColumn() > 0) return;
        $pago = pedido_pago_ativo($pdo, $id);
        $pdo->prepare('INSERT INTO pedido_baixas (pedido_id, cliente_nome, descricao, valor, pago, devolvido, motivo, quem, obs, data) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $o['cliente_nome'], cancel_resumo_itens($pdo, $id, (string)$o['descricao']), $o['valor'], $pago, 0, 'Excluído', 'Rainha', null, date('Y-m-d')]);
    } catch (Throwable) { /* tabela ainda não criada: a exclusão segue */ }
}

/**
 * Exclui um pedido ENTREGUE (os outros só podem ser cancelados). Nada é apagado: o pedido sai das listas,
 * mas a venda, os pagamentos no Fluxo de caixa e a baixa do estoque continuam. Se a cliente não pagou tudo,
 * o que faltou receber fica no Fluxo como "Excluído" (não soma), para a dona saber.
 */
function pedido_excluir(PDO $pdo, int $id): array {
    try {
        $pdo->beginTransaction();
        $s = $pdo->prepare('SELECT * FROM pedidos WHERE id = ? FOR UPDATE'); $s->execute([$id]);
        $o = $s->fetch();
        if (!$o || !empty($o['excluido_em'])) { $pdo->rollBack(); return ['ok' => false, 'msg' => 'Pedido não encontrado.']; }
        if ($o['status'] !== 'Entregue') { $pdo->rollBack(); return ['ok' => false, 'msg' => 'Só pedido entregue pode ser excluído. Para os outros, use Cancelar pedido.']; }
        $pago = pedido_pago_ativo($pdo, $id); $falta = round((float)$o['valor'] - $pago, 2);
        $pdo->prepare('UPDATE pedidos SET excluido_em = NOW() WHERE id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM pedido_baixas WHERE pedido_id = ? AND motivo = ?')->execute([$id, 'Excluído']);
        if ($falta > 0.009)
            $pdo->prepare('INSERT INTO pedido_baixas (pedido_id, cliente_nome, descricao, valor, pago, devolvido, motivo, quem, obs, data) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $o['cliente_nome'], cancel_resumo_itens($pdo, $id, (string)$o['descricao']), $falta, $pago, 0, 'Excluído', 'Rainha', 'Entregue sem receber tudo: faltaram ' . brl($falta) . ' de ' . brl((float)$o['valor']), date('Y-m-d')]);
        $pdo->commit();
        return ['ok' => true, 'msg' => $falta > 0.009
            ? 'Pedido nº ' . $id . ' excluído. A venda e o estoque continuam; o que faltou receber (' . brl($falta) . ') ficou no Fluxo de caixa como “Excluído”, sem somar.'
            : 'Pedido nº ' . $id . ' excluído. A venda, o dinheiro no Fluxo de caixa e o estoque continuam registrados.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'msg' => 'Não foi possível excluir agora. Tente de novo.'];
    }
}

/** Desfaz a exclusão: o pedido volta para a lista de Pedidos (coluna Entregues). */
function pedido_restaurar(PDO $pdo, int $id): array {
    $u = $pdo->prepare('UPDATE pedidos SET excluido_em = NULL WHERE id = ? AND excluido_em IS NOT NULL'); $u->execute([$id]);
    if (!$u->rowCount()) return ['ok' => false, 'msg' => 'Este pedido não está excluído.'];
    $pdo->prepare('DELETE FROM pedido_baixas WHERE pedido_id = ? AND motivo = ?')->execute([$id, 'Excluído']);
    return ['ok' => true, 'msg' => 'Pedido nº ' . $id . ' voltou para Pedidos (coluna Entregues).'];
}

