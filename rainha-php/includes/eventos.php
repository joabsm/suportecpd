<?php
// Acontecimentos feitos pela cliente que o painel avisa com som (cancelou, pediu cancelamento, aprovou arte).
// Cada um ganha um número: o painel pergunta só pelos que vieram depois do último que já mostrou (novidades.php).
// Guarda só os 300 mais recentes.
function evento_registrar(PDO $pdo, string $tipo, int $pedido, string $titulo, string $texto = ''): void {
    try {
        $pdo->prepare('INSERT INTO painel_eventos (tipo, pedido_id, titulo, texto) VALUES (?,?,?,?)')->execute([mb_substr($tipo, 0, 20), $pedido, mb_substr($titulo, 0, 150), mb_substr($texto, 0, 250)]);
        $id = (int)$pdo->lastInsertId();
        if ($id % 50 === 0) $pdo->prepare('DELETE FROM painel_eventos WHERE id <= ?')->execute([$id - 300]);
    } catch (Throwable) {}   // sem a tabela (banco ainda não atualizado), segue sem o aviso
}
