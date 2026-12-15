<?php
// Artes para aprovação (várias por pedido) e fotos extras dos produtos.
// pedidos.arte_arquivo / arte_status / arte_visao viram um resumo, atualizado por provas_sync():
//   arte_arquivo = primeira arte (miniatura do pedido), arte_status = Enviada (alguma aguarda a cliente) | Aprovada (todas aprovadas) | Sem arte.
require_once __DIR__ . '/arte.php';

const PROVA_STATUS = ['Rascunho' => 'Rascunho (só você vê)', 'Enviada' => 'Enviada para a cliente aprovar', 'Aprovada' => 'Aprovada'];
const PROVAS_MAX = 12;          // artes por pedido
const PRODUTO_FOTOS_MAX = 8;    // fotos extras por produto (além da principal)

/** Copia uma imagem guardada para um arquivo novo (cada lugar tem a sua cópia: apagar uma não apaga a outra). */
function arte_copiar(?string $f): ?string {
    if (!$f || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f) || !is_file(ARTE_DIR . '/' . $f)) return null;
    $b = @file_get_contents(ARTE_DIR . '/' . $f);
    return $b === false ? null : arte_salvar_bytes($b);
}
/** Arquivos de um campo <input type="file" multiple name="x[]">, um por um (ignora os vazios). */
function arquivos_enviados(string $campo): array {
    $f = $_FILES[$campo] ?? null; $r = [];
    if (!$f || !is_array($f['name'] ?? null)) return $r;
    foreach ($f['name'] as $i => $n) {
        if ((int)$f['error'][$i] === UPLOAD_ERR_NO_FILE || $n === '') continue;
        $r[] = ['name' => $n, 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => (int)$f['error'][$i], 'size' => (int)$f['size'][$i]];
    }
    return $r;
}

function provas_do_pedido(PDO $pdo, int $pedido, bool $soVisiveis = false): array {
    $q = $pdo->prepare('SELECT * FROM pedido_provas WHERE pedido_id = ?' . ($soVisiveis ? " AND status IN ('Enviada','Aprovada')" : '') . ' ORDER BY ordem, id');
    $q->execute([$pedido]);
    return $q->fetchAll();
}
/** Todas as artes, agrupadas por pedido (para a tela de Pedidos). */
function provas_por_pedido(PDO $pdo): array {
    $r = [];
    try { foreach ($pdo->query('SELECT * FROM pedido_provas ORDER BY pedido_id, ordem, id') as $x) $r[(int)$x['pedido_id']][] = $x; } catch (Throwable) {}
    return $r;
}
/** Atualiza o resumo da arte no pedido (miniatura e situação geral). */
function provas_sync(PDO $pdo, int $pedido): void {
    $l = provas_do_pedido($pdo, $pedido);
    $vis = array_filter($l, fn($x) => in_array($x['status'], ['Enviada', 'Aprovada'], true));
    $st = 'Sem arte';
    if (array_filter($vis, fn($x) => $x['status'] === 'Enviada')) $st = 'Enviada';
    elseif ($vis) $st = 'Aprovada';
    $pdo->prepare('UPDATE pedidos SET arte_arquivo = ?, arte_status = ?, arte_visao = ? WHERE id = ?')
        ->execute([$l[0]['arquivo'] ?? null, $st, $l[0]['visao'] ?? 'foto', $pedido]);
}
function prova_adicionar(PDO $pdo, int $pedido, string $arquivo, ?string $rotulo, string $visao, string $status, ?int $mockup = null): int {
    $o = $pdo->prepare('SELECT COALESCE(MAX(ordem), 0) + 1 FROM pedido_provas WHERE pedido_id = ?'); $o->execute([$pedido]);
    $pdo->prepare('INSERT INTO pedido_provas (pedido_id, arquivo, rotulo, visao, status, mockup_id, ordem, aprovado_em) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$pedido, $arquivo, $rotulo !== null && trim($rotulo) !== '' ? mb_substr(trim($rotulo), 0, 120) : null, $visao, $status, $mockup, (int)$o->fetchColumn(), $status === 'Aprovada' ? date('Y-m-d H:i:s') : null]);
    return (int)$pdo->lastInsertId();
}
/** Aprova a arte $prova (ou todas as que aguardam, se null). Devolve quantas foram aprovadas. */
function provas_aprovar(PDO $pdo, int $pedido, ?int $prova = null): int {
    $sql = "UPDATE pedido_provas SET status = 'Aprovada', aprovado_em = ? WHERE pedido_id = ? AND status = 'Enviada'" . ($prova ? ' AND id = ?' : '');
    $u = $pdo->prepare($sql); $u->execute($prova ? [date('Y-m-d H:i:s'), $pedido, $prova] : [date('Y-m-d H:i:s'), $pedido]);
    provas_sync($pdo, $pedido);
    return $u->rowCount();
}
/** Apaga os arquivos das artes de um pedido (antes de excluir o pedido). */
function provas_apagar_arquivos(PDO $pdo, int $pedido): void {
    try { foreach (provas_do_pedido($pdo, $pedido) as $x) arte_apagar($x['arquivo']); } catch (Throwable) {}
}
/** Nome da arte para a cliente: o rótulo, ou "Arte 1", "Arte 2"... */
function prova_nome(array $x, int $i): string { return trim((string)$x['rotulo']) !== '' ? (string)$x['rotulo'] : 'Arte ' . ($i + 1); }

/* ----------------------------------------------------------------- fotos extras dos produtos */
function produto_fotos(PDO $pdo, int $produto): array {
    try { $q = $pdo->prepare('SELECT id, arquivo FROM produto_fotos WHERE produto_id = ? ORDER BY ordem, id'); $q->execute([$produto]); return $q->fetchAll(); }
    catch (Throwable) { return []; }
}
/** [produto_id => [ [id, arquivo], ... ]] */
function produto_fotos_todas(PDO $pdo): array {
    $r = [];
    try { foreach ($pdo->query('SELECT id, produto_id, arquivo FROM produto_fotos ORDER BY produto_id, ordem, id') as $x) $r[(int)$x['produto_id']][] = ['id' => (int)$x['id'], 'arquivo' => $x['arquivo']]; } catch (Throwable) {}
    return $r;
}
function produto_foto_adicionar(PDO $pdo, int $produto, string $arquivo): void {
    $o = $pdo->prepare('SELECT COALESCE(MAX(ordem), 0) + 1 FROM produto_fotos WHERE produto_id = ?'); $o->execute([$produto]);
    $pdo->prepare('INSERT INTO produto_fotos (produto_id, arquivo, ordem) VALUES (?,?,?)')->execute([$produto, $arquivo, (int)$o->fetchColumn()]);
}
