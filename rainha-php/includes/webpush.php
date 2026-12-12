<?php
// Notificação push do navegador (Web Push): VAPID (RFC 8292) + criptografia aes128gcm (RFC 8291), em PHP puro (openssl + cURL).
// O cliente que abre "Acompanhar pedido" e toca em "Avisar quando mudar" fica inscrito naquele pedido; quando a Rainha muda o status
// (ou envia a arte), o sistema manda o aviso direto para o aparelho, mesmo com o navegador fechado.
require_once __DIR__ . '/whats.php';
require_once __DIR__ . '/loja.php';

const WP_SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';   // prefixo DER da chave pública P-256

function wp_b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
function wp_b64d(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true); }
function wp_pem_publica(string $ponto): string { return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(WP_SPKI) . $ponto), 64, "\n") . "-----END PUBLIC KEY-----\n"; }
function wp_pem_privada(string $d, string $ponto): string {
    $der = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $ponto;
    return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}
function wp_suporte(): bool { return function_exists('openssl_pkey_derive') && function_exists('curl_init') && in_array('aes-128-gcm', openssl_get_cipher_methods(), true); }

/** Gera um par de chaves P-256: [privada (32 bytes), pública (65 bytes)] */
function wp_gerar_par(): ?array {
    $k = @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $d = $k ? openssl_pkey_get_details($k) : null;
    if (!$d || empty($d['ec']['d'])) return null;
    $p = fn($v) => str_pad($v, 32, "\0", STR_PAD_LEFT);
    return [$p($d['ec']['d']), "\x04" . $p($d['ec']['x']) . $p($d['ec']['y'])];
}
/** Chaves VAPID da loja: criadas na primeira vez e guardadas em configuracoes. Devolve ['priv' => base64url, 'pub' => base64url] ou null. */
function wp_chaves(PDO $pdo): ?array {
    if (!wp_suporte()) return null;
    $priv = config_get($pdo, 'push_vapid_priv'); $pub = config_get($pdo, 'push_vapid_pub');
    if (strlen(wp_b64d($priv)) === 32 && strlen(wp_b64d($pub)) === 65) return ['priv' => $priv, 'pub' => $pub];
    $par = wp_gerar_par();
    if (!$par) return null;
    config_set($pdo, 'push_vapid_priv', wp_b64u($par[0])); config_set($pdo, 'push_vapid_pub', wp_b64u($par[1]));
    return ['priv' => wp_b64u($par[0]), 'pub' => wp_b64u($par[1])];
}

/** Assinatura ES256 do OpenSSL (DER) → formato JWT (r||s, 64 bytes). */
function wp_der_para_raw(string $der): string {
    $o = 2 + ((ord($der[1]) & 0x80) ? (ord($der[1]) & 0x7f) : 0);
    $lr = ord($der[$o + 1]); $r = substr($der, $o + 2, $lr); $o += 2 + $lr;
    $ls = ord($der[$o + 1]); $s = substr($der, $o + 2, $ls);
    $p = fn($v) => str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT);
    return $p($r) . $p($s);
}
function wp_jwt(string $audiencia, string $assunto, string $privD, string $pub, ?int $agora = null): string {
    $h = wp_b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = wp_b64u(json_encode(['aud' => $audiencia, 'exp' => ($agora ?? time()) + 12 * 3600, 'sub' => $assunto], JSON_UNESCAPED_SLASHES));
    openssl_sign("$h.$c", $der, openssl_pkey_get_private(wp_pem_privada($privD, $pub)), OPENSSL_ALGO_SHA256);
    return "$h.$c." . wp_b64u(wp_der_para_raw($der));
}

/**
 * Criptografa a mensagem para o aparelho (RFC 8291). $uaPub = chave pública do aparelho (65 bytes), $auth = segredo de 16 bytes.
 * $asPar e $salt só são passados nos testes (vetor do RFC); no uso normal nascem aleatórios.
 */
function wp_cifrar(string $texto, string $uaPub, string $auth, ?array $asPar = null, ?string $salt = null): ?string {
    $asPar ??= wp_gerar_par(); $salt ??= random_bytes(16);
    if (!$asPar || strlen($uaPub) !== 65 || strlen($auth) !== 16 || strlen($texto) > 3800) return null;
    [$asPriv, $asPub] = $asPar;
    $segredo = openssl_pkey_derive(openssl_pkey_get_public(wp_pem_publica($uaPub)), openssl_pkey_get_private(wp_pem_privada($asPriv, $asPub)), 32);
    if ($segredo === false) return null;
    $ikm = hash_hkdf('sha256', $segredo, 32, "WebPush: info\0" . $uaPub . $asPub, $auth);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $cifrado = openssl_encrypt($texto . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($cifrado === false) return null;
    return $salt . pack('N', 4096) . chr(65) . $asPub . $cifrado . $tag;
}

/** Só aceita endereços dos serviços de push dos navegadores (evita que alguém faça o servidor chamar um endereço qualquer). */
function wp_endpoint_ok(string $url): bool {
    $p = parse_url($url);
    if (defined('WEBPUSH_TESTE') && WEBPUSH_TESTE) return isset($p['host']) && strlen($url) <= 600;   // só nos testes automáticos (servidor de mentira)
    if (($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || strlen($url) > 600) return false;
    return (bool)preg_match('/^(fcm\.googleapis\.com|android\.googleapis\.com|updates\.push\.services\.mozilla\.com|[a-z0-9.-]+\.push\.services\.mozilla\.com|web\.push\.apple\.com|[a-z0-9.-]+\.push\.apple\.com|[a-z0-9.-]+\.notify\.windows\.com)$/i', $p['host']);
}

/** Envia uma mensagem a um aparelho. Devolve ['ok' => bool, 'http' => int, 'erro' => ?string]. */
function wp_enviar(array $sub, string $json, array $chaves, string $assunto, int $ttl = 86400): array {
    $corpo = wp_cifrar($json, wp_b64d($sub['p256dh']), wp_b64d($sub['auth']));
    if ($corpo === null) return ['ok' => false, 'http' => 0, 'erro' => 'não foi possível criptografar a mensagem'];
    $p = parse_url($sub['endpoint']);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $jwt = wp_jwt($aud, $assunto, wp_b64d($chaves['priv']), wp_b64d($chaves['pub']));
    $ch = curl_init($sub['endpoint']);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $corpo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'RainhaPush/1',
        CURLOPT_HTTPHEADER => ['Authorization: vapid t=' . $jwt . ', k=' . $chaves['pub'], 'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream', 'TTL: ' . $ttl, 'Urgency: high']]);
    $r = curl_exec($ch); $erro = $r === false ? curl_error($ch) : null; $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return ['ok' => $erro === null && $http >= 200 && $http < 300, 'http' => $http, 'erro' => $erro ?? ($http >= 300 ? 'resposta ' . $http . ' do serviço de push' : null)];
}

/** Avisa todos os aparelhos inscritos no pedido. Nunca lança erro (aviso é "extra"). Devolve quantos receberam. */
function push_avisar(PDO $pdo, int $pedido, string $titulo, string $corpo): int {
    try {
        if (!wp_suporte()) return 0;
        $q = $pdo->prepare('SELECT id, endpoint, p256dh, auth FROM push_inscricoes WHERE pedido_id = ?'); $q->execute([$pedido]);
        $subs = $q->fetchAll();
        if (!$subs || !($chaves = wp_chaves($pdo))) return 0;
        $json = json_encode(['title' => $titulo, 'body' => $corpo, 'tag' => 'pedido-' . $pedido, 'url' => loja_url('acompanhar.php?n=' . $pedido)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $assunto = preg_replace('#/[^/]*$#', '', loja_url('x'));   // "contato" do VAPID: o endereço do próprio site
        $ok = 0; $ultimo = '';
        foreach ($subs as $s) {
            $r = wp_enviar($s, $json, $chaves, $assunto);
            if ($r['ok']) { $ok++; continue; }
            if (in_array($r['http'], [404, 410], true)) $pdo->prepare('DELETE FROM push_inscricoes WHERE id = ?')->execute([$s['id']]);   // aparelho cancelou
            $ultimo = $r['erro'] ?? 'erro';
        }
        config_set($pdo, 'push_ultimo', date('Y-m-d H:i') . ' · ' . ($ok ? "enviado para $ok aparelho(s)" : 'falhou: ' . $ultimo) . ($ok && $ultimo !== '' ? " (falhou em outros: $ultimo)" : ''));
        return $ok;
    } catch (Throwable $x) { return 0; }
}
