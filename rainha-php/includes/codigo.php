<?php
// Busca de dados do produto pelo código de barras (GTIN/EAN) em bases abertas e gratuitas:
// Open Food Facts e as "irmãs" (Open Products Facts, Open Beauty Facts, Open Pet Food Facts). Não precisa de chave.
require_once __DIR__ . '/arte.php';
require_once __DIR__ . '/whats.php';

// As bases pedem um User-Agent que identifique o aplicativo (formato Nome/versão (contato))
const HTTP_UA = 'RainhaDosPersonalizados/1.0 (uso local)';

const BASES_ABERTAS = [
    'Open Food Facts'     => 'https://world.openfoodfacts.org',
    'Open Products Facts' => 'https://world.openproductsfacts.org',
    'Open Beauty Facts'   => 'https://world.openbeautyfacts.org',
    'Open Pet Food Facts' => 'https://world.openpetfoodfacts.org',
];

// Alguns leitores devolvem UPC-A (12 dígitos) como EAN-13 com um 0 na frente; procuramos as duas formas
function codigo_variantes(string $c): array {
    $v = [$c];
    if (ctype_digit($c)) {
        if (strlen($c) === 13 && $c[0] === '0') $v[] = substr($c, 1);
        if (strlen($c) === 12) $v[] = '0' . $c;
    }
    return array_values(array_unique($v));
}

function http_get(string $url, array $headers = [], int $timeout = 8): array {
    if (!function_exists('curl_init')) return ['corpo' => null, 'http' => 0, 'erro' => 'A extensão cURL do PHP não está ativada (php.ini: extension=curl).'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => HTTP_UA, CURLOPT_HTTPHEADER => $headers,
    ]);
    $corpo = curl_exec($ch);
    $erro = $corpo === false ? curl_error($ch) : null;
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($erro !== null && stripos($erro, 'certificate') !== false)
        $erro .= ' — configure curl.cainfo no php.ini (ex.: curl.cainfo="C:\xampp\apache\bin\curl-ca-bundle.crt") e reinicie o Apache.';
    return ['corpo' => $erro === null ? $corpo : null, 'http' => $http, 'erro' => $erro];
}

// Devolve ['dados' => [...]|null, 'msg' => texto|null]
function buscar_externo(string $gtin): array {
    if (!ctype_digit($gtin) || strlen($gtin) < 8) return ['dados' => null, 'msg' => 'Este código não é um GTIN/EAN. Preencha os dados manualmente.'];
    $campos = 'product_name,product_name_pt,generic_name,generic_name_pt,brands,quantity,categories,image_front_url,image_url';
    foreach (BASES_ABERTAS as $fonte => $base) {
        $r = http_get("$base/api/v2/product/$gtin.json?fields=$campos", [], 6);
        if ($r['erro']) return ['dados' => null, 'msg' => 'Não consegui consultar as bases abertas: ' . $r['erro']];
        if ($r['http'] === 404) continue;                                   // não existe nesta base; tenta a próxima
        if ($r['http'] !== 200) return ['dados' => null, 'msg' => 'As bases abertas estão indisponíveis no momento (erro ' . $r['http'] . '). Tente de novo mais tarde.'];
        $j = json_decode((string)$r['corpo'], true);
        $p = (is_array($j) && (int)($j['status'] ?? 0) === 1) ? ($j['product'] ?? null) : null;
        if (!is_array($p)) continue;
        $nome = trim((string)($p['product_name_pt'] ?? '') ?: (string)($p['product_name'] ?? '') ?: (string)($p['generic_name_pt'] ?? '') ?: (string)($p['generic_name'] ?? ''));
        if ($nome === '') continue;
        $qtd = trim((string)($p['quantity'] ?? ''));
        $marca = trim(explode(',', (string)($p['brands'] ?? ''))[0]);
        $cat = trim(explode(',', (string)($p['categories'] ?? ''))[0]);
        return ['dados' => [
            'nome' => mb_substr(trim($nome . ($qtd !== '' && stripos($nome, $qtd) === false ? ' ' . $qtd : '')), 0, 120),
            'descricao' => mb_substr(trim($marca . ($marca !== '' && $cat !== '' ? ' · ' : '') . $cat), 0, 200),
            'foto_url' => (string)($p['image_front_url'] ?? $p['image_url'] ?? ''),
            'preco_medio' => null,
            'fonte' => $fonte,
        ], 'msg' => null];
    }
    return ['dados' => null, 'msg' => 'Código não encontrado nas bases abertas (elas cobrem sobretudo alimentos, cosméticos e alguns produtos gerais). Preencha manualmente.'];
}

// Baixa a foto do produto (só dos servidores de imagens das bases abertas) e salva em uploads
function foto_externa(string $url): ?string {
    $p = parse_url($url);
    if (($p['scheme'] ?? '') !== 'https' || !preg_match('/^images\.open(food|products|beauty|petfood)facts\.org$/', $p['host'] ?? '')) return null;
    $r = http_get($url);
    if ($r['erro'] || $r['http'] !== 200 || !$r['corpo'] || strlen($r['corpo']) > 5 * 1024 * 1024) return null;
    return arte_salvar_bytes($r['corpo']);
}

// ---------------------------------------------------------------------------
// Sugestões de fotos na internet (Pixabay: banco de fotos gratuito, com uso comercial liberado).
// Precisa de uma chave gratuita (menu Configurações). As buscas são guardadas por 24 horas, como o Pixabay exige.
// ---------------------------------------------------------------------------
function variantes_busca(string $q): array {
    $q = trim((string)preg_replace('/\s+/', ' ', mb_strtolower($q)));
    $semNum = trim((string)preg_replace('/\s+/', ' ', (string)preg_replace('/\b\d+([.,]\d+)?\s*(ml|l|lt|litros?|g|kg|cm|mm|oz)?\b/u', '', $q)));
    $duas = implode(' ', array_slice($semNum === '' ? [] : explode(' ', $semNum), 0, 2));
    return array_values(array_unique(array_filter([$q, $semNum, $duas])));
}

function pixabay_cache(string $chave, ?array $grava = null): ?array {
    $arq = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rainha-fotos-' . md5($chave) . '.json';
    if ($grava === null) return (is_file($arq) && filemtime($arq) > time() - 86400) ? (json_decode((string)file_get_contents($arq), true) ?: null) : null;
    @file_put_contents($arq, json_encode($grava, JSON_UNESCAPED_UNICODE));
    return $grava;
}

// Devolve ['itens' => [...], 'msg' => texto|null, 'configurar' => bool]
function buscar_fotos(PDO $pdo, string $q): array {
    $chave = trim(config_get($pdo, 'pixabay_key'));
    if ($chave === '') return ['itens' => [], 'msg' => 'Falta configurar a chave gratuita do Pixabay.', 'configurar' => true];
    $itens = []; $vistos = []; $msg = null; $chamadas = 0;
    foreach (variantes_busca($q) as $v) {
        if (count($itens) >= 8 || $chamadas >= 3) break;
        $chamadas++;
        $dados = pixabay_cache('q:' . $v . ':pt');
        if ($dados === null) {
            $r = http_get('https://pixabay.com/api/?key=' . rawurlencode($chave) . '&q=' . rawurlencode(mb_substr($v, 0, 100)) . '&lang=pt&image_type=photo&safesearch=true&per_page=12', [], 10);
            if ($r['erro']) return ['itens' => [], 'msg' => 'Não consegui buscar fotos agora: ' . $r['erro']];
            if ($r['http'] === 429) return ['itens' => $itens, 'msg' => 'Muitas buscas seguidas no Pixabay. Espere um minuto e tente de novo.'];
            if (in_array($r['http'], [400, 401, 403], true)) return ['itens' => [], 'msg' => 'O Pixabay recusou a chave. Confira se ela foi copiada inteira em Configurações.', 'configurar' => true];
            if ($r['http'] !== 200) { $msg = 'A busca de fotos está indisponível no momento (erro ' . $r['http'] . ').'; continue; }
            $dados = pixabay_cache('q:' . $v . ':pt', json_decode((string)$r['corpo'], true) ?: ['hits' => []]);
        }
        foreach ((array)($dados['hits'] ?? []) as $x) {
            $id = (int)($x['id'] ?? 0);
            $url = (string)($x['webformatURL'] ?? '');
            $grande = (string)($x['largeImageURL'] ?? '');   // 1280 px: a foto do produto fica nítida na loja
            if (!$id || isset($vistos[$id]) || !preg_match('#^https://(cdn\.)?pixabay\.com/#', $url)) continue;
            if (!preg_match('#^https://(cdn\.)?pixabay\.com/#', $grande)) $grande = $url;
            $vistos[$id] = true;
            $itens[] = ['id' => $id, 'titulo' => mb_substr((string)($x['tags'] ?? 'Foto'), 0, 100), 'autor' => (string)($x['user'] ?? ''),
                        'origem' => (string)($x['pageURL'] ?? ''), 'thumb' => $url, 'url' => $grande];
            if (count($itens) >= 12) break;
        }
    }
    if (!$itens && !$msg) $msg = 'Nenhuma foto encontrada para esse nome. Tente um nome mais simples (ex.: "caneca branca") ou envie a sua própria foto.';
    return ['itens' => $itens, 'msg' => $msg, 'configurar' => false];
}

// Baixa a foto escolhida (só dos servidores do Pixabay) e salva em uploads: o Pixabay não permite usar a imagem direto do site deles
function foto_pixabay(string $url): ?string {
    $p = parse_url($url);
    if (($p['scheme'] ?? '') !== 'https' || !preg_match('/^(cdn\.)?pixabay\.com$/', $p['host'] ?? '')) return null;
    $r = http_get($url, [], 15);
    if ($r['erro'] || $r['http'] !== 200 || !$r['corpo'] || strlen($r['corpo']) > 5 * 1024 * 1024) return null;
    return arte_salvar_bytes($r['corpo']);
}
