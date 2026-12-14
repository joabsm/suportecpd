<?php
// Pix automático pelo Mercado Pago (API de Orders, "Checkout Transparente").
// Fluxo: o cliente escolhe "Pagar agora com Pix" na loja → o sistema cria uma order Pix → mostra o QR Code e o "copia e cola" →
// o sistema pergunta ao Mercado Pago se já foi pago (quando o cliente olha o pedido, quando a Rainha abre Pedidos e, onde a hospedagem
// aceita, pelo aviso automático mp_webhook.php) → ao confirmar, registra o pagamento no pedido e avisa o cliente.
// O "Access Token" fica só no banco (configuracoes.mp_token), nunca nos arquivos do projeto.
require_once __DIR__ . '/whats.php';
require_once __DIR__ . '/loja.php';
require_once __DIR__ . '/webpush.php';

if (!defined('MP_API')) define('MP_API', 'https://api.mercadopago.com');
const PIX_MINIMO = 1.00;   // valor mínimo cobrado por Pix na loja
const PIX_VALIDADES = [30 => '30 minutos', 60 => '1 hora', 360 => '6 horas', 1440 => '24 horas', 4320 => '3 dias'];
const PIX_ROTULO = ['Aguardando' => 'Aguardando o pagamento', 'Pago' => 'Pago', 'Expirado' => 'Pix expirado', 'Recusado' => 'Pix recusado', 'Cancelado' => 'Pix cancelado', 'Erro' => 'Pix não gerado'];

function mp_token(PDO $pdo): string { return trim(config_get($pdo, 'mp_token')); }
/** Porcentagem configurada em Minha loja (taxas e acréscimo), entre 0 e 30. */
function taxa_pct(PDO $pdo, string $chave): float {
    return max(0.0, min(30.0, round((float)str_replace(',', '.', (string)config_get($pdo, $chave, '0')), 2)));
}

/** Configuração do Pix na loja. 'pronto' = ligado, com token e com cURL no servidor. */
function mp_cfg(PDO $pdo): array {
    $v = (int)config_get($pdo, 'pix_validade', '60');
    if (!isset(PIX_VALIDADES[$v])) $v = 60;
    $token = mp_token($pdo) !== '';
    $ativo = config_get($pdo, 'pix_ativo', '0') === '1';
    return ['ativo' => $ativo, 'token' => $token, 'curl' => function_exists('curl_init'), 'pronto' => $ativo && $token && function_exists('curl_init'),
        'obrigatorio' => config_get($pdo, 'pix_obrigatorio', '0') === '1', 'validade' => $v];
}

/** Chamada à API. Devolve ['http' => int, 'json' => ?array, 'erro' => ?string]. Nada aqui lança exceção. */
function mp_http(string $metodo, string $caminho, string $token, ?array $corpo = null, ?string $idem = null): array {
    if (!function_exists('curl_init')) return ['http' => 0, 'json' => null, 'erro' => 'a extensão cURL do PHP não está ligada neste servidor'];
    $h = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
    if ($corpo !== null) $h[] = 'Content-Type: application/json';
    if ($idem !== null) $h[] = 'X-Idempotency-Key: ' . $idem;
    $ch = curl_init(MP_API . $caminho);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'RainhaPix/1', CURLOPT_HTTPHEADER => $h]);
    if ($corpo !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    elseif ($metodo === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    $r = curl_exec($ch); $erro = $r === false ? curl_error($ch) : null; $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $j = is_string($r) ? json_decode($r, true) : null;
    return ['http' => $http, 'json' => is_array($j) ? $j : null, 'erro' => $erro];
}

/** Texto curto e legível do erro de uma chamada (sem dados sensíveis), para a Rainha ver em Minha loja. */
function mp_erro_texto(array $r): string {
    if ($r['erro'] !== null) return 'sem conexão com o Mercado Pago (' . mb_substr($r['erro'], 0, 120) . ')';
    $j = $r['json'] ?? [];
    $msg = '';
    if (!empty($j['errors']) && is_array($j['errors'])) {
        foreach (array_slice($j['errors'], 0, 3) as $e) $msg .= (is_array($e) ? trim(($e['code'] ?? '') . ' ' . ($e['message'] ?? '')) : (string)$e) . '; ';
    }
    if ($msg === '') $msg = (string)($j['message'] ?? $j['error'] ?? '');
    if ($r['http'] === 401) $msg = 'o Access Token foi recusado (confira se copiou inteiro e se é da conta certa). ' . $msg;
    return 'HTTP ' . $r['http'] . ($msg !== '' ? ': ' . mb_substr(trim($msg), 0, 220) : '');
}
function mp_registrar_erro(PDO $pdo, string $txt): void {
    try { config_set($pdo, 'pix_ultimo', date('d/m/Y H:i') . ' · ' . mb_substr($txt, 0, 300)); } catch (Throwable) {}
}

/** Traduz o status da order do Mercado Pago para a situação do Pix no sistema. */
function mp_estado(array $o): string {
    $mapa = ['processed' => 'Pago', 'refunded' => 'Cancelado', 'charged_back' => 'Cancelado', 'expired' => 'Expirado', 'canceled' => 'Cancelado', 'cancelled' => 'Cancelado', 'failed' => 'Recusado'];
    $s = (string)($o['status'] ?? '');
    $pg = (string)($o['transactions']['payments'][0]['status'] ?? '');
    if (isset($mapa[$s])) return $mapa[$s];
    if (isset($mapa[$pg])) return $mapa[$pg];
    return 'Aguardando';   // created, processing, action_required (aguardando a transferência)
}

function pix_do_pedido(PDO $pdo, int $pedido): ?array {
    $q = $pdo->prepare('SELECT * FROM pedido_pix WHERE pedido_id = ? ORDER BY id DESC LIMIT 1'); $q->execute([$pedido]);
    return $q->fetch() ?: null;
}
function pix_vencido(array $px): bool { return $px['status'] === 'Aguardando' && $px['expira'] && strtotime((string)$px['expira']) < time(); }
function pedido_saldo(PDO $pdo, int $pedido): float {
    $q = $pdo->prepare('SELECT valor, COALESCE((SELECT SUM(g.valor) FROM pedido_pagamentos g WHERE g.pedido_id = p.id), 0) AS pago FROM pedidos p WHERE p.id = ?'); $q->execute([$pedido]);
    $r = $q->fetch();
    return $r ? round((float)$r['valor'] - (float)$r['pago'], 2) : 0.0;
}

/** Cancela uma order ainda não paga (melhor esforço: se der erro, tudo bem). */
function mp_cancelar(PDO $pdo, string $orderId): void {
    $t = mp_token($pdo); if ($t === '' || $orderId === '') return;
    mp_http('POST', '/v1/orders/' . rawurlencode($orderId) . '/cancel', $t, null, 'rainha-cancel-' . bin2hex(random_bytes(8)));
}

/**
 * Cria o Pix de um pedido (cobra o saldo que falta pagar). Devolve ['ok' => bool, 'erro' => ?string, 'pix' => ?array].
 * Marca o pedido como Pix; se não conseguir gerar, o pedido fica com pgto_status 'Erro' (a cliente pode gerar de novo em "Acompanhar pedido").
 */
function mp_criar_pix(PDO $pdo, int $pedido): array {
    $cfg = mp_cfg($pdo);
    if (!$cfg['pronto']) return ['ok' => false, 'erro' => 'O pagamento por Pix não está disponível no momento.', 'pix' => null];
    $q = $pdo->prepare('SELECT id, cliente_nome, email_contato, status FROM pedidos WHERE id = ?'); $q->execute([$pedido]);
    $p = $q->fetch();
    if (!$p) return ['ok' => false, 'erro' => 'Pedido não encontrado.', 'pix' => null];
    if ($p['status'] === 'Cancelado') return ['ok' => false, 'erro' => 'Este pedido foi cancelado.', 'pix' => null];
    $valor = pedido_saldo($pdo, $pedido);
    $falha = function (string $publico, string $tecnico = '') use ($pdo, $pedido) {
        $pdo->prepare("UPDATE pedidos SET pgto_forma='Pix', pgto_status='Erro' WHERE id=? AND (pgto_status IS NULL OR pgto_status <> 'Pago')")->execute([$pedido]);
        if ($tecnico !== '') mp_registrar_erro($pdo, 'Pedido ' . $pedido . ': ' . $tecnico);
        return ['ok' => false, 'erro' => $publico, 'pix' => null];
    };
    if ($valor < PIX_MINIMO) return ['ok' => false, 'erro' => 'Não há valor a pagar neste pedido.', 'pix' => null];
    if (!filter_var((string)$p['email_contato'], FILTER_VALIDATE_EMAIL)) return $falha('Falta o seu e-mail para gerar o Pix. Fale com a loja.', 'pedido sem e-mail válido');
    $nome = preg_split('/\s+/u', trim((string)$p['cliente_nome']), 2);
    $total = number_format($valor, 2, '.', '');
    $min = $cfg['validade'];
    $exp = $min % 60 === 0 ? 'PT' . ($min / 60) . 'H' : 'PT' . $min . 'M';
    $corpo = ['type' => 'online', 'total_amount' => $total, 'external_reference' => 'pedido-' . $pedido, 'processing_mode' => 'automatic',
        'description' => 'Pedido ' . $pedido . ' - ' . mb_substr(config_wa($pdo)['loja'], 0, 60),
        'payer' => ['email' => (string)$p['email_contato'], 'first_name' => mb_substr($nome[0], 0, 60), 'last_name' => mb_substr($nome[1] ?? '', 0, 60)],
        'transactions' => ['payments' => [['amount' => $total, 'payment_method' => ['id' => 'pix', 'type' => 'bank_transfer'], 'expiration_time' => $exp]]]];
    if ($corpo['payer']['last_name'] === '') unset($corpo['payer']['last_name']);
    $token = mp_token($pdo);
    $r = mp_http('POST', '/v1/orders', $token, $corpo, 'rainha-' . $pedido . '-' . bin2hex(random_bytes(10)));
    if ($r['erro'] !== null || !in_array($r['http'], [200, 201], true) || empty($r['json']['id'])) return $falha('Não foi possível gerar o Pix agora. Tente de novo em instantes.', mp_erro_texto($r));
    $o = $r['json'];
    $pm = $o['transactions']['payments'][0]['payment_method'] ?? [];
    for ($i = 0; $i < 2 && empty($pm['qr_code']); $i++) {   // a order pode demorar um instante para trazer o código
        sleep(1);
        $g = mp_http('GET', '/v1/orders/' . rawurlencode((string)$o['id']), $token);
        if ($g['http'] === 200 && $g['json']) { $o = $g['json']; $pm = $o['transactions']['payments'][0]['payment_method'] ?? []; }
    }
    if (empty($pm['qr_code'])) { mp_cancelar($pdo, (string)$o['id']); return $falha('O Mercado Pago não devolveu o código do Pix. Tente de novo.', 'a order ' . $o['id'] . ' veio sem qr_code'); }
    $img = (string)($pm['qr_code_base64'] ?? '');
    if (!preg_match('/^[A-Za-z0-9+\/=]+$/', $img) || strlen($img) > 60000) $img = '';
    $url = (string)($pm['ticket_url'] ?? ''); if (!preg_match('#^https://#i', $url) || strlen($url) > 300) $url = '';
    $pdo->prepare('INSERT INTO pedido_pix (pedido_id, mp_order, valor, status, qr, qr_img, url, expira) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$pedido, mb_substr((string)$o['id'], 0, 40), $valor, 'Aguardando', mb_substr((string)$pm['qr_code'], 0, 1000), $img !== '' ? $img : null, $url !== '' ? $url : null, date('Y-m-d H:i:s', time() + $min * 60)]);
    $pdo->prepare("UPDATE pedidos SET pgto_forma='Pix', pgto_status='Aguardando' WHERE id=?")->execute([$pedido]);
    return ['ok' => true, 'erro' => null, 'pix' => pix_do_pedido($pdo, $pedido)];
}

/**
 * Pergunta ao Mercado Pago como está um Pix e atualiza o sistema. Seguro para chamar várias vezes (e ao mesmo tempo):
 * o pagamento só é registrado uma vez. $forcar ignora o intervalo mínimo de 10 s entre consultas.
 * Devolve ['mudou' => bool, 'estado' => string].
 */
function mp_conferir_pix(PDO $pdo, array $px, bool $forcar = false): array {
    $igual = ['mudou' => false, 'estado' => (string)$px['status']];
    try {
        if ($px['status'] !== 'Aguardando') return $igual;
        if (!$forcar && $px['checado'] && time() - strtotime((string)$px['checado']) < 10) return $igual;
        $token = mp_token($pdo); if ($token === '') return $igual;
        $pdo->prepare('UPDATE pedido_pix SET checado = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $px['id']]);
        $r = mp_http('GET', '/v1/orders/' . rawurlencode((string)$px['mp_order']), $token);
        if ($r['http'] !== 200 || !$r['json']) { if ($r['http'] === 401 || $r['http'] === 403) mp_registrar_erro($pdo, 'conferindo o Pix: ' . mp_erro_texto($r)); return $igual; }
        $o = $r['json'];
        if (($o['external_reference'] ?? '') !== 'pedido-' . $px['pedido_id']) return $igual;   // não é a order deste pedido: ignora
        $estado = mp_estado($o);
        if ($estado === 'Aguardando') return $igual;
        if ($estado === 'Pago') {
            $valorOrder = (float)($o['total_amount'] ?? 0);   // a order só fica "processed" quando o valor total foi pago
            if (abs($valorOrder - (float)$px['valor']) > 0.009) { mp_registrar_erro($pdo, 'Pedido ' . $px['pedido_id'] . ': o valor da order (' . $valorOrder . ') não bate com o do Pix (' . $px['valor'] . '). Confira no Mercado Pago.'); return $igual; }
        }
        $primeiraVez = false;
        $pdo->beginTransaction();
        try {
            $u = $pdo->prepare("UPDATE pedido_pix SET status = ?, pago_em = ? WHERE id = ? AND status = 'Aguardando'");
            $u->execute([$estado, $estado === 'Pago' ? date('Y-m-d H:i:s') : null, $px['id']]);
            if ($u->rowCount() === 1) {
                if ($estado === 'Pago') {
                    $idPag = (string)($o['transactions']['payments'][0]['id'] ?? '');
                    $idPag = preg_match('/^[A-Za-z0-9_-]{1,60}$/', $idPag) ? $idPag : null;
                    $pct = taxa_pct($pdo, 'taxa_pix'); $taxa = $pct > 0 ? round((float)$px['valor'] * $pct / 100, 2) : null;   // a taxa do Pix é estimada pela % de Minha loja
                    try {   // com os códigos do Mercado Pago (aparecem no comprovante) e a taxa; se o banco ainda não tem as colunas, grava sem eles
                        $pdo->prepare('INSERT INTO pedido_pagamentos (pedido_id, valor, forma, data_pagamento, mp_order, mp_pagamento, taxa, taxa_estimada, liquido) VALUES (?,?,?,?,?,?,?,?,?)')
                            ->execute([$px['pedido_id'], $px['valor'], 'Pix', date('Y-m-d'), $px['mp_order'], $idPag, $taxa, $taxa !== null ? 1 : 0, $taxa !== null ? round((float)$px['valor'] - $taxa, 2) : null]);
                    } catch (Throwable) {
                        try {
                            $pdo->prepare('INSERT INTO pedido_pagamentos (pedido_id, valor, forma, data_pagamento, mp_order, mp_pagamento) VALUES (?,?,?,?,?,?)')->execute([$px['pedido_id'], $px['valor'], 'Pix', date('Y-m-d'), $px['mp_order'], $idPag]);
                        } catch (Throwable) {
                            $pdo->prepare('INSERT INTO pedido_pagamentos (pedido_id, valor, forma, data_pagamento) VALUES (?,?,?,?)')->execute([$px['pedido_id'], $px['valor'], 'Pix', date('Y-m-d')]);
                        }
                    }
                    $primeiraVez = true;
                }
                // o selo do pedido acompanha o Pix mais recente (um Pix pago sempre vale)
                $pdo->prepare('UPDATE pedidos SET pgto_status = ? WHERE id = ? AND (? = \'Pago\' OR NOT EXISTS (SELECT 1 FROM pedido_pix x WHERE x.pedido_id = ? AND x.id > ?))')
                    ->execute([$estado, $px['pedido_id'], $estado, $px['pedido_id'], $px['id']]);
            }
            $pdo->commit();
        } catch (Throwable $x) { $pdo->rollBack(); throw $x; }
        if ($primeiraVez) push_avisar($pdo, (int)$px['pedido_id'], 'Pedido nº ' . $px['pedido_id'] . ': pagamento confirmado!', 'Recebemos o seu Pix. Obrigada!');
        return ['mudou' => $u->rowCount() === 1, 'estado' => $estado];
    } catch (Throwable $x) {
        mp_registrar_erro($pdo, 'erro ao conferir o Pix do pedido ' . ($px['pedido_id'] ?? '?') . ': ' . $x->getMessage());
        return $igual;
    }
}

/** Confere o Pix mais recente do pedido (se estiver aguardando). */
function mp_conferir_pedido(PDO $pdo, int $pedido, bool $forcar = false): array {
    $px = pix_do_pedido($pdo, $pedido);
    return $px ? mp_conferir_pix($pdo, $px, $forcar) : ['mudou' => false, 'estado' => ''];
}

/**
 * Gera um novo Pix para o pedido, cobrando o que ainda falta pagar. Se o Pix atual ainda vale E tem o valor certo, devolve ele mesmo.
 * Se venceu, foi recusado, nunca saiu ou ficou com valor diferente (a Rainha mudou o pedido ou registrou um pagamento), cancela o antigo e cria outro.
 * Antes de cancelar, confere o antigo uma última vez: se já foi pago, o pagamento é registrado e não se cobra duas vezes.
 */
function mp_novo_pix(PDO $pdo, int $pedido): array {
    $px = pix_do_pedido($pdo, $pedido);
    if ($px) {
        mp_conferir_pix($pdo, $px, true);
        $px = pix_do_pedido($pdo, $pedido);
        if ($px['status'] === 'Aguardando') {
            if (!pix_vencido($px) && abs((float)$px['valor'] - pedido_saldo($pdo, $pedido)) < 0.01) return ['ok' => true, 'erro' => null, 'pix' => $px];
            $venceu = pix_vencido($px);
            mp_cancelar($pdo, (string)$px['mp_order']);
            mp_conferir_pix($pdo, $px, true);   // se pagou no meio do caminho, registra agora
            $fim = $venceu ? 'Expirado' : 'Cancelado';   // venceu pelo prazo x ficou com valor errado
            $pdo->prepare("UPDATE pedido_pix SET status=? WHERE id=? AND status IN ('Aguardando','Cancelado')")->execute([$fim, $px['id']]);
            $pdo->prepare("UPDATE pedidos SET pgto_status=? WHERE id=? AND pgto_status IN ('Aguardando','Cancelado')")->execute([$fim, $pedido]);
        }
    }
    if (pedido_saldo($pdo, $pedido) < PIX_MINIMO) {
        $v = $pdo->prepare('SELECT valor FROM pedidos WHERE id = ?'); $v->execute([$pedido]);
        return ['ok' => false, 'erro' => (float)$v->fetchColumn() > 0 ? 'Este pedido já está pago. Obrigada!' : 'O valor do pedido ainda será confirmado pela loja.', 'pix' => pix_do_pedido($pdo, $pedido)];
    }
    return mp_criar_pix($pdo, $pedido);
}

/** Testa o Access Token (consulta os dados da conta). Devolve ['ok' => bool, 'msg' => string]. */
function mp_testar(PDO $pdo): array {
    $t = mp_token($pdo);
    if ($t === '') return ['ok' => false, 'msg' => 'Cole o Access Token e salve antes de testar.'];
    $r = mp_http('GET', '/users/me', $t);
    if ($r['http'] !== 200 || !$r['json']) return ['ok' => false, 'msg' => 'Não conectou: ' . mp_erro_texto($r)];
    $nick = (string)($r['json']['nickname'] ?? ''); $id = (string)($r['json']['id'] ?? '');
    $teste = stripos($nick, 'TEST') === 0;
    return ['ok' => true, 'msg' => 'Conectado à conta ' . ($nick !== '' ? $nick . ' ' : '') . '(nº ' . $id . ')' . ($teste ? '. É uma conta de TESTE: os pagamentos não são de verdade.' : '.')];
}

/** Imagem do QR Code como endereço "data:" (o Mercado Pago manda em base64; PNG na prática, JPEG se começar com /9j/). */
function pix_img_src(array $px): string {
    $b = (string)($px['qr_img'] ?? ''); if ($b === '') return '';
    return 'data:image/' . (str_starts_with($b, '/9j/') ? 'jpeg' : 'png') . ';base64,' . $b;
}
/** Dados do Pix que a página da cliente precisa (JSON). */
function pix_para_json(array $px): array {
    return ['status' => $px['status'], 'copia' => (string)$px['qr'], 'img' => pix_img_src($px), 'valor' => (float)$px['valor'], 'expira' => $px['expira'] ? date('c', strtotime((string)$px['expira'])) : null,
        'expiraTxt' => $px['expira'] ? date('d/m H:i', strtotime((string)$px['expira'])) : '', 'url' => (string)($px['url'] ?? '')];
}
