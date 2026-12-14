<?php
// Cartão pelo Mercado Pago (Checkout Pro). Também pode aceitar débito, boleto e saldo do Mercado Pago, conforme Minha loja.
// Fluxo: a cliente toca em "Pagar com cartão" → o sistema cria uma "preferência" com o valor que falta → ela paga na página do
// Mercado Pago (os dados do cartão nunca passam por este sistema) → volta para pagar.php → o sistema pergunta ao Mercado Pago
// se foi aprovado e registra o pagamento com a taxa, o valor líquido, as parcelas e a data de liberação do dinheiro.
// Não depende do aviso automático (webhook), que o InfinityFree bloqueia: o sistema confere quando a cliente volta ou abre o
// pedido/link, e quando a Rainha abre Pedidos ou Minha loja.
require_once __DIR__ . '/mercadopago.php';
require_once __DIR__ . '/contas.php';

const CARTAO_MINIMO = 1.00;
const CARTAO_VALIDADES = [1 => '1 hora', 6 => '6 horas', 24 => '24 horas', 72 => '3 dias', 168 => '7 dias'];
const CARTAO_ROTULO = ['Aguardando' => 'Aguardando o pagamento', 'Em análise' => 'Pagamento em análise', 'Pago' => 'Pago', 'Expirado' => 'Link expirado', 'Cancelado' => 'Link cancelado', 'Erro' => 'Link não gerado'];

/** Configuração do cartão e das taxas. 'pronto' = ligado, com token e com cURL no servidor. */
function cartao_cfg(PDO $pdo): array {
    $p = max(1, min(12, (int)config_get($pdo, 'cartao_parcelas', '6')));
    $v = (int)config_get($pdo, 'cartao_validade', '24'); if (!isset(CARTAO_VALIDADES[$v])) $v = 24;
    $ativo = config_get($pdo, 'cartao_ativo', '0') === '1';
    $token = mp_token($pdo) !== '';
    return ['ativo' => $ativo, 'token' => $token, 'curl' => function_exists('curl_init'), 'pronto' => $ativo && $token && function_exists('curl_init'),
        'parcelas' => $p, 'debito' => config_get($pdo, 'cartao_debito', '1') === '1', 'boleto' => config_get($pdo, 'cartao_boleto', '0') === '1',
        'acrescimo' => taxa_pct($pdo, 'cartao_acrescimo'), 'validade' => $v,
        'taxa_cartao' => taxa_pct($pdo, 'taxa_cartao'), 'taxa_pix' => taxa_pct($pdo, 'taxa_pix'), 'taxas_fluxo' => config_get($pdo, 'taxas_fluxo', '1') === '1'];
}
/** Quanto a cliente paga no cartão: o que falta do pedido + o acréscimo (repasse da taxa), se a Rainha configurou. */
function cartao_cobranca(array $cfg, float $saldo): array {
    $acr = round($saldo * $cfg['acrescimo'] / 100, 2);
    return ['valor' => round($saldo, 2), 'acrescimo' => $acr, 'total' => round($saldo + $acr, 2)];
}
function cartao_ref(int $pedido): string { return 'pedido-' . $pedido . '-cartao'; }
function cartao_volta_url(PDO $pdo, int $pedido): string { return pagar_url($pdo, $pedido) . '&cartao=volta'; }
function cartao_do_pedido(PDO $pdo, int $pedido): ?array {
    $q = $pdo->prepare('SELECT * FROM pedido_cartao WHERE pedido_id = ? ORDER BY id DESC LIMIT 1'); $q->execute([$pedido]);
    return $q->fetch() ?: null;
}
function cartao_vencido(array $c): bool { return $c['status'] === 'Aguardando' && $c['expira'] && strtotime((string)$c['expira']) < time(); }
/** Endereço do próprio computador/rede: o Mercado Pago não consegue voltar sozinho para ele (fica só o botão "Voltar ao site"). */
function cartao_url_local(string $u): bool {
    $h = (string)parse_url($u, PHP_URL_HOST);
    return $h === '' || $h === 'localhost' || !str_contains($h, '.') || (bool)preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $h);
}
/** Data no formato que o Mercado Pago pede (2026-12-14T17:30:00.000-03:00). */
function mp_data(int $t): string { return date('Y-m-d\TH:i:s.vP', $t); }

/**
 * Abre o pagamento com cartão do que falta pagar. Reaproveita o link atual se ainda vale e tem o valor certo.
 * Devolve ['ok' => bool, 'erro' => ?string, 'url' => ?string].
 */
function mp_criar_cartao(PDO $pdo, int $pedido): array {
    $nao = fn(string $m) => ['ok' => false, 'erro' => $m, 'url' => null];
    $cfg = cartao_cfg($pdo);
    if (!$cfg['pronto']) return $nao('O pagamento com cartão não está disponível no momento.');
    $q = $pdo->prepare('SELECT id, cliente_nome, email_contato, status, valor FROM pedidos WHERE id = ?'); $q->execute([$pedido]);
    $p = $q->fetch();
    if (!$p) return $nao('Pedido não encontrado.');
    if ($p['status'] === 'Cancelado') return $nao('Este pedido foi cancelado.');
    mp_conferir_cartao($pdo, $pedido, true);   // se já pagou e não voltou para a loja, registra antes de cobrar de novo
    $ult = cartao_do_pedido($pdo, $pedido);
    if ($ult && $ult['status'] === 'Em análise') return $nao('Já existe um pagamento em análise no Mercado Pago para este pedido. Aguarde a confirmação antes de pagar de novo.');
    $saldo = pedido_saldo($pdo, $pedido);
    if ($saldo < CARTAO_MINIMO) return $nao((float)$p['valor'] > 0 ? 'Este pedido já está pago. Obrigada!' : 'O valor do pedido ainda será confirmado pela loja.');
    $cob = cartao_cobranca($cfg, $saldo);
    if ($ult && $ult['status'] === 'Aguardando' && !cartao_vencido($ult) && abs((float)$ult['total'] - $cob['total']) < 0.01 && abs((float)$ult['valor'] - $cob['valor']) < 0.01)
        return ['ok' => true, 'erro' => null, 'url' => (string)$ult['url']];
    $token = mp_token($pdo);
    // links antigos ainda abertos: encerra (se mesmo assim forem pagos, o pagamento é reconhecido e registrado)
    $velhos = $pdo->prepare("SELECT id, preferencia FROM pedido_cartao WHERE pedido_id = ? AND status = 'Aguardando'"); $velhos->execute([$pedido]);
    foreach ($velhos->fetchAll() as $v) {
        mp_http('PUT', '/checkout/preferences/' . rawurlencode((string)$v['preferencia']), $token, ['expires' => true, 'expiration_date_to' => mp_data(time())]);
        $pdo->prepare("UPDATE pedido_cartao SET status = 'Cancelado' WHERE id = ? AND status = 'Aguardando'")->execute([$v['id']]);
    }
    $loja = config_wa($pdo)['loja'];
    $exc = [['id' => 'bank_transfer'], ['id' => 'atm']];   // Pix e lotéricas: o Pix tem a opção própria da loja
    if (!$cfg['debito']) $exc[] = ['id' => 'debit_card'];
    if (!$cfg['boleto']) $exc[] = ['id' => 'ticket'];
    $agora = time(); $expira = $agora + $cfg['validade'] * 3600;
    $volta = cartao_volta_url($pdo, $pedido);
    $corpo = [
        'items' => [['id' => 'pedido-' . $pedido, 'title' => mb_substr('Pedido nº ' . $pedido . ' - ' . $loja, 0, 250), 'quantity' => 1, 'currency_id' => 'BRL', 'unit_price' => $cob['total']]],
        'external_reference' => cartao_ref($pedido),
        'back_urls' => ['success' => $volta, 'pending' => $volta, 'failure' => $volta],
        'payment_methods' => ['excluded_payment_types' => $exc, 'installments' => $cfg['parcelas']],
        'binary_mode' => !$cfg['boleto'],   // sem boleto: o cartão é aprovado ou recusado na hora, sem ficar "em análise"
        'expires' => true, 'expiration_date_from' => mp_data($agora - 60), 'expiration_date_to' => mp_data($expira),
    ];
    if ($cfg['parcelas'] === 1) $corpo['payment_methods']['default_installments'] = 1;
    if (!cartao_url_local($volta)) $corpo['auto_return'] = 'approved';   // pago: volta sozinho para a loja
    if (filter_var((string)$p['email_contato'], FILTER_VALIDATE_EMAIL)) {
        $nome = preg_split('/\s+/u', trim((string)$p['cliente_nome']), 2);
        $corpo['payer'] = ['email' => (string)$p['email_contato'], 'name' => mb_substr($nome[0], 0, 60)];
        if (!empty($nome[1])) $corpo['payer']['surname'] = mb_substr($nome[1], 0, 60);
    }
    $r = mp_http('POST', '/checkout/preferences', $token, $corpo, 'rainha-cartao-' . $pedido . '-' . bin2hex(random_bytes(8)));
    $j = $r['json'] ?? [];
    $url = (string)(str_starts_with($token, 'TEST-') && !empty($j['sandbox_init_point']) ? $j['sandbox_init_point'] : ($j['init_point'] ?? ''));
    $id = (string)($j['id'] ?? '');
    if ($r['erro'] !== null || !in_array($r['http'], [200, 201], true) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id) || !preg_match('#^https://[^\s"<>]{1,390}$#', $url)) {
        mp_registrar_erro($pdo, 'Pedido ' . $pedido . ' (cartão): ' . ($r['http'] === 200 || $r['http'] === 201 ? 'o Mercado Pago não devolveu o link de pagamento' : mp_erro_texto($r)));
        $pdo->prepare("UPDATE pedidos SET pgto_forma='Cartao', pgto_status='Erro' WHERE id=? AND (pgto_status IS NULL OR pgto_status <> 'Pago')")->execute([$pedido]);
        return $nao('Não foi possível abrir o pagamento com cartão agora. Tente de novo em instantes.');
    }
    $pdo->prepare('INSERT INTO pedido_cartao (pedido_id, preferencia, valor, acrescimo, total, url, status, expira) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$pedido, $id, $cob['valor'], $cob['acrescimo'], $cob['total'], $url, 'Aguardando', date('Y-m-d H:i:s', $expira)]);
    $pdo->prepare("UPDATE pedidos SET pgto_forma='Cartao', pgto_status='Aguardando' WHERE id=?")->execute([$pedido]);
    return ['ok' => true, 'erro' => null, 'url' => $url];
}

/** Nome da forma de pagamento, como aparece no pedido, no comprovante e no fluxo de caixa. */
function cartao_forma(array $p): string {
    $n = max(1, (int)($p['installments'] ?? 1));
    return match ((string)($p['payment_type_id'] ?? '')) {
        'credit_card' => 'Cartão de crédito' . ($n > 1 ? ' ' . $n . 'x' : ''),
        'debit_card' => 'Cartão de débito',
        'prepaid_card' => 'Cartão pré-pago',
        'ticket' => 'Boleto',
        'account_money' => 'Saldo Mercado Pago',
        'digital_currency' => 'Mercado Crédito' . ($n > 1 ? ' ' . $n . 'x' : ''),
        default => 'Mercado Pago',
    };
}
/** Taxa que o Mercado Pago descontou da loja (null se não veio no pagamento). */
function mp_taxa_do_pagamento(array $p): ?float {
    $fees = $p['fee_details'] ?? null;
    if (!is_array($fees) || !$fees) return null;
    $t = 0.0;
    foreach ($fees as $f) if (is_array($f) && ($f['fee_payer'] ?? 'collector') === 'collector') $t += (float)($f['amount'] ?? 0);
    return round($t, 2);
}
/** Taxa, líquido e liberação de um pagamento aprovado. */
function cartao_valores(PDO $pdo, array $p, float $cobrado): array {
    $taxa = mp_taxa_do_pagamento($p); $est = 0;
    if ($taxa === null) { $taxa = round($cobrado * taxa_pct($pdo, 'taxa_cartao') / 100, 2); $est = 1; }
    $net = $p['transaction_details']['net_received_amount'] ?? null;
    $liq = !$est && is_numeric($net) ? round((float)$net, 2) : round($cobrado - $taxa, 2);
    $lib = !empty($p['money_release_date']) && strtotime((string)$p['money_release_date']) ? date('Y-m-d', strtotime((string)$p['money_release_date'])) : null;
    return ['taxa' => $taxa, 'est' => $est, 'liquido' => $liq, 'liberacao' => $lib];
}

/**
 * Aplica ao pedido um pagamento vindo do Mercado Pago. Seguro para repetir: cada pagamento é registrado uma vez só.
 * Devolve 'novo' (pagamento registrado agora), 'estorno' (devolvido/contestado agora), 'analise', 'recusado' ou ''.
 */
function cartao_aplicar(PDO $pdo, int $pedido, array $p): string {
    $id = (string)($p['id'] ?? '');
    if (!preg_match('/^\d{1,30}$/', $id) || ($p['external_reference'] ?? '') !== cartao_ref($pedido)) return '';
    $st = (string)($p['status'] ?? '');
    $valor = round((float)($p['transaction_amount'] ?? 0), 2);
    $q = $pdo->prepare('SELECT id, estornado, taxa_estimada, liberacao, valor, acrescimo FROM pedido_pagamentos WHERE pedido_id = ? AND mp_pagamento = ?'); $q->execute([$pedido, $id]);
    if ($reg = $q->fetch()) {
        if (in_array($st, ['refunded', 'charged_back', 'cancelled'], true) && !(int)$reg['estornado']) {
            $pdo->prepare('UPDATE pedido_pagamentos SET estornado = 1 WHERE id = ?')->execute([$reg['id']]);
            $pdo->prepare("UPDATE pedidos SET pgto_status = 'Cancelado' WHERE id = ? AND pgto_forma = 'Cartao'")->execute([$pedido]);
            mp_registrar_erro($pdo, 'Pedido ' . $pedido . ': o pagamento nº ' . $id . ' (' . brl($valor) . ') foi ' . ($st === 'charged_back' ? 'contestado pela cliente no banco' : 'devolvido') . ' no Mercado Pago. Ele saiu das somas do pedido.');
            return 'estorno';
        }
        if ($st === 'approved' && ((int)$reg['taxa_estimada'] === 1 || $reg['liberacao'] === null)) {   // a taxa e a liberação podem chegar depois
            $v = cartao_valores($pdo, $p, $valor);
            if (!$v['est']) $pdo->prepare('UPDATE pedido_pagamentos SET taxa = ?, taxa_estimada = 0, liquido = ?, liberacao = COALESCE(?, liberacao) WHERE id = ?')->execute([$v['taxa'], $v['liquido'], $v['liberacao'], $reg['id']]);
            elseif ($v['liberacao']) $pdo->prepare('UPDATE pedido_pagamentos SET liberacao = ? WHERE id = ?')->execute([$v['liberacao'], $reg['id']]);
        }
        return '';
    }
    // qual link deste pedido foi pago: o de mesmo valor (o mais recente primeiro)
    $q = $pdo->prepare("SELECT * FROM pedido_cartao WHERE pedido_id = ? AND status <> 'Pago' ORDER BY id DESC"); $q->execute([$pedido]);
    $linha = null;
    foreach ($q->fetchAll() as $c) if (abs((float)$c['total'] - $valor) < 0.01) { $linha = $c; break; }
    if ($st === 'approved') {
        if (!$linha) {
            mp_registrar_erro($pdo, 'Pedido ' . $pedido . ': o Mercado Pago aprovou um pagamento de ' . brl($valor) . ' (nº ' . $id . ') que não bate com nenhum link de cartão deste pedido. Confira no Mercado Pago e registre à mão.');
            return '';
        }
        $v = cartao_valores($pdo, $p, $valor);
        $dia = !empty($p['date_approved']) && strtotime((string)$p['date_approved']) ? date('Y-m-d', strtotime((string)$p['date_approved'])) : date('Y-m-d');
        $novo = false;
        $pdo->beginTransaction();
        try {
            $u = $pdo->prepare("UPDATE pedido_cartao SET status = 'Pago', pago_em = ?, mp_pagamento = ?, detalhe = ? WHERE id = ? AND status <> 'Pago'");
            $u->execute([date('Y-m-d H:i:s'), $id, mb_substr((string)($p['status_detail'] ?? 'accredited'), 0, 60), $linha['id']]);
            $ja = $pdo->prepare('SELECT 1 FROM pedido_pagamentos WHERE pedido_id = ? AND mp_pagamento = ?'); $ja->execute([$pedido, $id]);
            if ($u->rowCount() === 1 && !$ja->fetchColumn()) {
                $pdo->prepare('INSERT INTO pedido_pagamentos (pedido_id, valor, forma, data_pagamento, mp_pagamento, taxa, taxa_estimada, acrescimo, liquido, parcelas, liberacao) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$pedido, $linha['valor'], cartao_forma($p), $dia, $id, $v['taxa'], $v['est'], $linha['acrescimo'], $v['liquido'], max(1, min(99, (int)($p['installments'] ?? 1))), $v['liberacao']]);
                $pdo->prepare("UPDATE pedidos SET pgto_forma = 'Cartao', pgto_status = 'Pago' WHERE id = ?")->execute([$pedido]);
                $novo = true;
            }
            $pdo->commit();
        } catch (Throwable $x) { $pdo->rollBack(); throw $x; }
        if ($novo) push_avisar($pdo, $pedido, 'Pedido nº ' . $pedido . ': pagamento confirmado!', 'Recebemos o seu pagamento. Obrigada!');
        return $novo ? 'novo' : '';
    }
    if (in_array($st, ['pending', 'in_process', 'authorized'], true)) {
        if ($linha && $linha['status'] === 'Aguardando') {
            $pdo->prepare("UPDATE pedido_cartao SET status = 'Em análise', detalhe = ?, mp_pagamento = ? WHERE id = ? AND status = 'Aguardando'")->execute([mb_substr((string)($p['status_detail'] ?? $st), 0, 60), $id, $linha['id']]);
            $pdo->prepare("UPDATE pedidos SET pgto_status = 'Em análise' WHERE id = ? AND (pgto_status IS NULL OR pgto_status <> 'Pago')")->execute([$pedido]);
        }
        return 'analise';
    }
    if (in_array($st, ['rejected', 'cancelled'], true) && $linha) {
        if ($linha['status'] === 'Em análise' && (string)$linha['mp_pagamento'] === $id) {   // boleto vencido ou análise negada: o link volta a valer
            $pdo->prepare("UPDATE pedido_cartao SET status = 'Aguardando' WHERE id = ?")->execute([$linha['id']]);
            $pdo->prepare("UPDATE pedidos SET pgto_status = 'Aguardando' WHERE id = ? AND pgto_status = 'Em análise'")->execute([$pedido]);
        }
        $pdo->prepare('UPDATE pedido_cartao SET detalhe = ? WHERE id = ?')->execute([$st === 'rejected' ? 'recusado' : 'cancelado', $linha['id']]);
        return 'recusado';
    }
    return '';
}

/** Lista de pagamentos da busca do Mercado Pago (ou null se a consulta falhou). */
function mp_buscar_pagamentos(PDO $pdo, string $filtro): ?array {
    $token = mp_token($pdo); if ($token === '') return null;
    $r = mp_http('GET', '/v1/payments/search?' . $filtro, $token);
    if ($r['http'] !== 200 || !is_array($r['json']['results'] ?? null)) {
        if (in_array($r['http'], [0, 401, 403], true)) mp_registrar_erro($pdo, 'conferindo pagamentos com cartão: ' . mp_erro_texto($r));
        return null;
    }
    return array_values(array_filter($r['json']['results'], 'is_array'));
}

/**
 * Pergunta ao Mercado Pago pelos pagamentos com cartão de um pedido e atualiza o sistema.
 * Sem $forcar, só consulta se há link aguardando/em análise e no máximo a cada 10 s. Devolve ['mudou' => bool, 'estado' => string].
 */
function mp_conferir_cartao(PDO $pdo, int $pedido, bool $forcar = false): array {
    $igual = ['mudou' => false, 'estado' => ''];
    try {
        $c = cartao_do_pedido($pdo, $pedido);
        if (!$c) return $igual;
        $igual['estado'] = $c['status'];
        if (!$forcar && !in_array($c['status'], ['Aguardando', 'Em análise'], true)) return $igual;
        if (!$forcar && $c['checado'] && time() - strtotime((string)$c['checado']) < 10) return $igual;
        $pdo->prepare('UPDATE pedido_cartao SET checado = ? WHERE pedido_id = ?')->execute([date('Y-m-d H:i:s'), $pedido]);
        $lista = mp_buscar_pagamentos($pdo, 'sort=date_created&criteria=asc&limit=50&external_reference=' . rawurlencode(cartao_ref($pedido)));
        if ($lista === null) return $igual;
        $mudou = false;
        foreach ($lista as $p) if (in_array(cartao_aplicar($pdo, $pedido, $p), ['novo', 'estorno'], true)) $mudou = true;
        $c2 = cartao_do_pedido($pdo, $pedido);
        if ($c2 && cartao_vencido($c2)) {   // o prazo do link acabou sem pagamento
            $pdo->prepare("UPDATE pedido_cartao SET status = 'Expirado' WHERE id = ? AND status = 'Aguardando'")->execute([$c2['id']]);
            $pdo->prepare("UPDATE pedidos SET pgto_status = 'Expirado' WHERE id = ? AND pgto_forma = 'Cartao' AND pgto_status = 'Aguardando'")->execute([$pedido]);
            $c2 = cartao_do_pedido($pdo, $pedido);
        }
        return ['mudou' => $mudou || ($c2['status'] ?? '') !== $c['status'], 'estado' => (string)($c2['status'] ?? '')];
    } catch (Throwable $x) {
        mp_registrar_erro($pdo, 'erro ao conferir o cartão do pedido ' . $pedido . ': ' . $x->getMessage());
        return $igual;
    }
}

/**
 * Confere de uma vez os pagamentos com cartão dos últimos $dias dias: registra os que a cliente pagou sem voltar para a loja,
 * atualiza taxas e liberação e marca devoluções e contestações. Sem $forcar, roda no máximo a cada 3 minutos.
 * Devolve ['ok' => bool, 'novos' => int, 'estornos' => int, 'vistos' => int].
 */
function cartao_sincronizar(PDO $pdo, int $dias = 60, bool $forcar = false): array {
    $r = ['ok' => false, 'novos' => 0, 'estornos' => 0, 'vistos' => 0];
    try {
        if (mp_token($pdo) === '') return $r;
        if (!$forcar && time() - (int)config_get($pdo, 'cartao_sinc', '0') < 180) { $r['ok'] = true; return $r; }
        config_set($pdo, 'cartao_sinc', (string)time());
        $existe = $pdo->prepare('SELECT 1 FROM pedidos WHERE id = ?');
        for ($pag = 0; $pag < 5; $pag++) {
            $lista = mp_buscar_pagamentos($pdo, 'sort=date_created&criteria=asc&range=date_created&begin_date=NOW-' . max(1, min(365, $dias)) . 'DAYS&end_date=NOW&limit=100&offset=' . ($pag * 100));
            if ($lista === null) return $r;
            foreach ($lista as $p) {
                if (!preg_match('/^pedido-(\d{1,10})-cartao$/', (string)($p['external_reference'] ?? ''), $m)) continue;   // pagamentos de fora da loja: ignora
                $existe->execute([(int)$m[1]]); if (!$existe->fetchColumn()) continue;
                $r['vistos']++;
                $x = cartao_aplicar($pdo, (int)$m[1], $p);
                if ($x === 'novo') $r['novos']++; elseif ($x === 'estorno') $r['estornos']++;
            }
            if (count($lista) < 100) break;
        }
        $r['ok'] = true;
    } catch (Throwable $x) { mp_registrar_erro($pdo, 'erro ao conferir os pagamentos com cartão: ' . $x->getMessage()); }
    return $r;
}

/** Confere o pagamento online do pedido (Pix ou cartão) que está aguardando. */
function mp_conferir_online(PDO $pdo, int $pedido, bool $forcar = false): void {
    mp_conferir_pedido($pdo, $pedido, $forcar);
    mp_conferir_cartao($pdo, $pedido, $forcar);
}

/** Resumo dos recebimentos e taxas entre duas datas (para Minha loja). */
function taxas_resumo(PDO $pdo, string $ini, string $fim): array {
    $q = $pdo->prepare("SELECT forma, COUNT(*) n, SUM(valor + acrescimo) bruto, SUM(COALESCE(taxa, 0)) taxa, SUM(acrescimo) acrescimo,
            SUM(COALESCE(liquido, valor + acrescimo - COALESCE(taxa, 0))) liquido, SUM(CASE WHEN liberacao > CURDATE() THEN COALESCE(liquido, valor + acrescimo - COALESCE(taxa, 0)) ELSE 0 END) a_liberar,
            SUM(taxa_estimada) estimadas
        FROM pedido_pagamentos WHERE estornado = 0 AND data_pagamento BETWEEN ? AND ? AND (mp_pagamento IS NOT NULL OR mp_order IS NOT NULL OR taxa IS NOT NULL)
        GROUP BY forma ORDER BY bruto DESC");
    $q->execute([$ini, $fim]);
    $linhas = $q->fetchAll();
    $t = ['n' => 0, 'bruto' => 0.0, 'taxa' => 0.0, 'acrescimo' => 0.0, 'liquido' => 0.0, 'a_liberar' => 0.0, 'estimadas' => 0];
    foreach ($linhas as $l) foreach ($t as $k => $_) $t[$k] += $k === 'n' || $k === 'estimadas' ? (int)$l[$k] : (float)$l[$k];
    return ['linhas' => $linhas, 'total' => $t];
}
