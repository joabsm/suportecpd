<?php
// AVALIAÇÕES DAS CLIENTES: só de quem comprou (pedido Entregue), uma por item do pedido.
// A cliente avalia no acompanhamento do pedido (corações, comentário e foto opcional) e escolhe se autoriza mostrar na loja.
// Situações: Pendente (autorizou, esperando a Rainha aprovar) · Publicada (aparece na loja) · Oculta (a Rainha escondeu)
//            Privada (a cliente não autorizou mostrar: só a Rainha vê; não pode ser publicada).
require_once __DIR__ . '/whats.php';
require_once __DIR__ . '/arte.php';

const AVAL_STATUS = ['Pendente' => 'Esperando aprovação', 'Publicada' => 'Publicada na loja', 'Oculta' => 'Oculta da loja', 'Privada' => 'Só para a loja (sem autorização)'];
const AVAL_TEXTO_MAX = 600;
const AVAL_RESPOSTA_MAX = 400;

/** Primeiro nome + inicial do sobrenome (o que aparece na loja). */
function aval_nome_publico(string $nome): string {
    $p = preg_split('/\s+/u', trim($nome)) ?: [];
    $n = $p[0] ?? ''; if ($n === '') return 'Cliente';
    if (count($p) > 1) $n .= ' ' . mb_strtoupper(mb_substr((string)end($p), 0, 1)) . '.';
    return mb_substr(mb_convert_case(mb_strtolower($n), MB_CASE_TITLE), 0, 40);
}
function aval_auto(PDO $pdo): bool { return config_get($pdo, 'aval_auto', '0') === '1'; }

/** Avaliações de um pedido, por item. */
function aval_do_pedido(PDO $pdo, int $pedido): array {
    $r = [];
    try { $q = $pdo->prepare('SELECT * FROM avaliacoes WHERE pedido_id = ?'); $q->execute([$pedido]); foreach ($q->fetchAll() as $a) $r[(int)$a['item_id']] = $a; } catch (Throwable) {}
    return $r;
}

/** Grava a avaliação da cliente para um item do pedido entregue. $foto = $_FILES['foto'] (ou null). */
function aval_salvar(PDO $pdo, array $pedido, int $itemId, int $nota, string $texto, bool $autoriza, ?array $foto): array {
    if ($pedido['status'] !== 'Entregue' || !empty($pedido['excluido_em'])) return ['ok' => false, 'msg' => 'Dá para avaliar depois que o pedido for entregue.'];
    if ($nota < 1 || $nota > 5) return ['ok' => false, 'msg' => 'Escolha de 1 a 5 corações.'];
    $q = $pdo->prepare('SELECT id, produto_id, descricao FROM pedido_itens WHERE id = ? AND pedido_id = ?'); $q->execute([$itemId, (int)$pedido['id']]);
    $item = $q->fetch();
    if (!$item) return ['ok' => false, 'msg' => 'Item não encontrado neste pedido.'];
    $q = $pdo->prepare('SELECT id FROM avaliacoes WHERE item_id = ?'); $q->execute([$itemId]);
    if ($q->fetchColumn()) return ['ok' => false, 'msg' => 'Você já avaliou este item. Obrigada!'];
    $arq = null;
    if ($foto && ($foto['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        try { $arq = arte_salvar($foto); } catch (Throwable $e) { return ['ok' => false, 'msg' => $e->getMessage()]; }
    }
    $texto = mb_substr(trim(preg_replace('/[ \t]+/u', ' ', $texto)), 0, AVAL_TEXTO_MAX);
    $status = !$autoriza ? 'Privada' : (aval_auto($pdo) ? 'Publicada' : 'Pendente');
    try {
        $pdo->prepare('INSERT INTO avaliacoes (pedido_id, item_id, produto_id, produto_nome, cliente_nome, nome_publico, nota, texto, foto, status) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([(int)$pedido['id'], $itemId, $item['produto_id'] ? (int)$item['produto_id'] : null, mb_substr((string)$item['descricao'], 0, 160),
                       mb_substr((string)$pedido['cliente_nome'], 0, 120), aval_nome_publico((string)$pedido['cliente_nome']), $nota, $texto, $arq, $status]);
    } catch (Throwable) {
        if ($arq) @unlink(ARTE_DIR . '/' . $arq);
        return ['ok' => false, 'msg' => 'Não foi possível salvar a avaliação agora. Tente de novo.'];
    }
    return ['ok' => true, 'status' => $status, 'item' => (string)$item['descricao'], 'msg' => match ($status) {
        'Publicada' => 'Obrigada pela avaliação! Ela já aparece na loja.',
        'Pendente' => 'Obrigada pela avaliação! Ela aparece na loja depois que a loja conferir.',
        default => 'Obrigada pela avaliação! Ela fica só para a loja, como você escolheu.',
    }];
}

/** Média, quantidade e as avaliações publicadas de cada produto (para a vitrine). */
function aval_por_produto(PDO $pdo, int $porProduto = 20): array {
    $r = [];
    try {
        foreach ($pdo->query("SELECT produto_id, COUNT(*) n, AVG(nota) m FROM avaliacoes WHERE status = 'Publicada' AND produto_id IS NOT NULL GROUP BY produto_id") as $x)
            $r[(int)$x['produto_id']] = ['media' => round((float)$x['m'], 1), 'n' => (int)$x['n'], 'itens' => []];
        $q = $pdo->query("SELECT id, produto_id, nome_publico, nota, texto, foto, resposta, criado_em FROM avaliacoes WHERE status = 'Publicada' AND produto_id IS NOT NULL ORDER BY (foto IS NOT NULL) DESC, criado_em DESC, id DESC");
        foreach ($q as $a) {
            $p = (int)$a['produto_id'];
            if (isset($r[$p]) && count($r[$p]['itens']) < $porProduto) $r[$p]['itens'][] = aval_publica($a);
        }
        foreach ($r as &$x) usort($x['itens'], fn($a, $b) => strcmp($b['quando'], $a['quando']));
    } catch (Throwable) {}
    return $r;
}
/** As mais recentes publicadas (seção "Quem comprou, amou" da loja). */
function aval_recentes(PDO $pdo, int $max = 6): array {
    try {
        $q = $pdo->prepare("SELECT id, produto_id, produto_nome, nome_publico, nota, texto, foto, resposta, criado_em FROM avaliacoes WHERE status = 'Publicada' AND (texto <> '' OR foto IS NOT NULL) ORDER BY (foto IS NOT NULL) DESC, criado_em DESC, id DESC LIMIT " . max(1, min(24, $max)));
        $q->execute();
        $r = array_map(fn($a) => aval_publica($a) + ['produto' => (string)$a['produto_nome'], 'produtoId' => (int)$a['produto_id']], $q->fetchAll());
        usort($r, fn($a, $b) => strcmp($b['quando'], $a['quando']));
        return $r;
    } catch (Throwable) { return []; }
}
/** O que a loja pode mostrar de uma avaliação (sem sobrenome, telefone ou pedido). */
function aval_publica(array $a): array {
    return ['nome' => (string)$a['nome_publico'], 'nota' => (int)$a['nota'], 'texto' => (string)$a['texto'],
            'foto' => $a['foto'] ? 'loja_foto.php?a=' . (int)$a['id'] . '&v=' . substr((string)$a['foto'], 0, 8) : null,
            'fotoG' => $a['foto'] ? 'loja_foto.php?a=' . (int)$a['id'] . '&g=2&v=' . substr((string)$a['foto'], 0, 8) : null,
            'resposta' => (string)($a['resposta'] ?? ''), 'quando' => substr((string)$a['criado_em'], 0, 10)];
}
function aval_pendentes(PDO $pdo): int {
    static $n = null; if ($n !== null) return $n;
    try { $n = (int)$pdo->query("SELECT COUNT(*) FROM avaliacoes WHERE status = 'Pendente'")->fetchColumn(); } catch (Throwable) { $n = 0; }
    return $n;
}

/** Um coração (nível 0 a 1 de líquido), no mesmo desenho do assets/anima.js. */
function coracao_svg(float $nivel, string $classe = ''): string {
    static $n = 0; $id = 'cs' . (++$n) . substr(md5((string)mt_rand()), 0, 4);
    $cam = 'M16 28.6C6.4 21.4 1.6 16 1.6 9.9 1.6 5.3 5.1 1.8 9.5 1.8c2.8 0 5.1 1.5 6.5 3.7 1.4-2.2 3.7-3.7 6.5-3.7 4.4 0 7.9 3.5 7.9 8.1 0 6.1-4.8 11.5-14.4 18.7z';
    return '<svg class="coracao ' . e($classe) . '" viewBox="0 0 32 30" aria-hidden="true" focusable="false" style="--nivel:' . round(max(0, min(1, $nivel)), 2) . '"><defs><clipPath id="' . $id . '"><path d="' . $cam . '"/></clipPath></defs>'
        . '<g clip-path="url(#' . $id . ')"><rect class="cor-fundo" width="32" height="30"/><g class="cor-liq"><path class="cor-onda" d="M-32 2q4-3 8 0t8 0 8 0 8 0 8 0 8 0 8 0 8 0 8 0V40h-72z"/></g></g><path class="cor-borda" d="' . $cam . '"/></svg>';
}
/** Cinco corações cheios conforme a nota (para mostrar a avaliação). */
function coracoes_html(float $nota, string $classe = ''): string {
    $h = '<span class="coracoes ' . e($classe) . '" role="img" aria-label="' . e(str_replace('.', ',', (string)round($nota, 1))) . ' de 5 corações">';
    for ($i = 0; $i < 5; $i++) $h .= coracao_svg($nota - $i);
    return $h . '</span>';
}
