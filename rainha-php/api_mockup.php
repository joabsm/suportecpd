<?php
// API do estúdio de Mockup 3D: listar, abrir, salvar e excluir mockups da galeria
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/arte.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const MK_PRODUTOS = ['caneca' => 'Caneca 325 ml', 'termico' => 'Copo térmico', 'longdrink' => 'Copo long drink', 'squeeze' => 'Garrafa squeeze',
    'garrafa' => 'Garrafa térmica', 'camiseta' => 'Camiseta', 'azulejo' => 'Azulejo 15x15', 'quadro' => 'Quadro com moldura'];
function resp(array $d, int $c = 200): void { http_response_code($c); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

$acao = $_SERVER['REQUEST_METHOD'] === 'POST' ? post('acao') : (string)($_GET['acao'] ?? '');
try {
    if ($acao === 'listar') {
        $r = $pdo->query('SELECT m.id, m.nome, m.produto, m.pedido_id, (m.arte_arquivo IS NOT NULL) AS tem_arte, m.criado_em, p.cliente_nome
            FROM mockups m LEFT JOIN pedidos p ON p.id = m.pedido_id ORDER BY m.id DESC LIMIT 200')->fetchAll();
        foreach ($r as &$x) { $x['produto_nome'] = MK_PRODUTOS[$x['produto']] ?? $x['produto']; $x['tem_arte'] = (bool)$x['tem_arte']; $x['data'] = dt($x['criado_em']); }
        resp(['ok' => true, 'itens' => $r]);
    }
    if ($acao === 'abrir') {
        $s = $pdo->prepare('SELECT id, nome, produto, pedido_id, projeto, (arte_arquivo IS NOT NULL) AS tem_arte FROM mockups WHERE id = ?');
        $s->execute([(int)($_GET['id'] ?? 0)]);
        $m = $s->fetch();
        if (!$m) resp(['ok' => false, 'msg' => 'Mockup não encontrado.'], 404);
        $m['projeto'] = json_decode((string)$m['projeto'], true) ?: new stdClass();
        $m['tem_arte'] = (bool)$m['tem_arte'];
        resp(['ok' => true] + $m);
    }
    if ($acao === 'salvar') {
        $id = (int)post('id');
        if (post('novo') === '1') $id = 0;
        $nome = mb_substr(post('nome'), 0, 120) ?: 'Mockup';
        $produto = post('produto');
        if (!isset(MK_PRODUTOS[$produto])) throw new RuntimeException('Produto inválido.');
        $pedido = (int)post('pedido_id') ?: null;
        if ($pedido) { $q = $pdo->prepare('SELECT COUNT(*) FROM pedidos WHERE id = ?'); $q->execute([$pedido]); if (!$q->fetchColumn()) $pedido = null; }
        $proj = json_decode(post('projeto'), true);
        if (!is_array($proj) || strlen(post('projeto')) > 30000) throw new RuntimeException('Projeto inválido.');
        $projJson = json_encode($proj, JSON_UNESCAPED_UNICODE);
        $velho = null;
        if ($id) { $q = $pdo->prepare('SELECT arquivo, arte_arquivo FROM mockups WHERE id = ?'); $q->execute([$id]); $velho = $q->fetch(); if (!$velho) $id = 0; }
        if (empty($_FILES['imagem'])) throw new RuntimeException('Faltou a imagem do mockup.');
        $img = arte_salvar($_FILES['imagem']);
        $arte = $velho['arte_arquivo'] ?? null;
        $arteNova = null;
        if (!empty($_FILES['arte']) && $_FILES['arte']['error'] !== UPLOAD_ERR_NO_FILE) {
            try { $arteNova = arte_salvar($_FILES['arte']); } catch (RuntimeException $x) { arte_apagar($img); throw $x; }
            $arte = $arteNova;
        } elseif (post('limpar_arte') === '1') $arte = null;
        if ($id) {
            $pdo->prepare('UPDATE mockups SET nome=?, produto=?, pedido_id=?, arquivo=?, arte_arquivo=?, projeto=? WHERE id=?')->execute([$nome, $produto, $pedido, $img, $arte, $projJson, $id]);
            arte_apagar($velho['arquivo']);
            if (($velho['arte_arquivo'] ?? null) && $velho['arte_arquivo'] !== $arte) arte_apagar($velho['arte_arquivo']);
        } else {
            $pdo->prepare('INSERT INTO mockups (nome, produto, pedido_id, arquivo, arte_arquivo, projeto) VALUES (?,?,?,?,?,?)')->execute([$nome, $produto, $pedido, $img, $arte, $projJson]);
            $id = (int)$pdo->lastInsertId();
        }
        resp(['ok' => true, 'id' => $id, 'msg' => 'Mockup salvo na galeria.']);
    }
    if ($acao === 'excluir') {
        $q = $pdo->prepare('SELECT arquivo, arte_arquivo FROM mockups WHERE id = ?');
        $q->execute([(int)post('id')]);
        if ($m = $q->fetch()) {
            $pdo->prepare('DELETE FROM mockups WHERE id = ?')->execute([(int)post('id')]);
            arte_apagar($m['arquivo']); arte_apagar($m['arte_arquivo']);
        }
        resp(['ok' => true]);
    }
    resp(['ok' => false, 'msg' => 'Ação inválida.'], 400);
} catch (RuntimeException $x) {
    resp(['ok' => false, 'msg' => $x->getMessage()], 422);
} catch (Throwable $x) {
    resp(['ok' => false, 'msg' => 'Não foi possível concluir (' . (str_contains($x->getMessage(), 'mockups') ? 'rode a atualização do banco' : 'erro no servidor') . ').'], 500);
}
