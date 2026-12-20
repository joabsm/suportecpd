<?php
// Mensagens prontas de WhatsApp (links wa.me: a pessoa só toca em enviar) e configurações simples
const MSG_PADRAO = [
    'confirmacao' => ['Confirmação do pedido', "Olá, {nome}! Recebemos o seu pedido nº {pedido}: {itens}.\nValor: {valor}. Previsão de entrega: {entrega}.\nObrigada pela confiança! {loja}\n{acompanhar}"],
    'arte'        => ['Arte para aprovação', "Olá, {nome}! A arte do seu pedido nº {pedido} ficou pronta. Veja e aprove por aqui, assim já começamos a produção:\n{acompanhar}"],
    'producao'    => ['Pedido em produção', "Olá, {nome}! Seu pedido nº {pedido} entrou em produção. Vou cuidar de cada detalhe com carinho! {loja}\n{acompanhar}"],
    'pronto'      => ['Pedido pronto', "Olá, {nome}! Seu pedido nº {pedido} está pronto! Vamos combinar a retirada ou a entrega? {loja}\n{acompanhar}"],
    'retirada'    => ['Aguardando retirada', "Olá, {nome}! Seu pedido nº {pedido} está te esperando para retirada. Qual o melhor horário para você passar? {loja}\n{acompanhar}"],
    'saiu'        => ['Saiu para entrega', "Olá, {nome}! Seu pedido nº {pedido} saiu para entrega e chegará em breve. Fique de olho! {loja}\n{acompanhar}"],
    'entrega'     => ['Lembrete de entrega', "Olá, {nome}! Passando para lembrar que a entrega do seu pedido nº {pedido} está prevista para {entrega}. Qualquer dúvida é só chamar!"],
    'agradecimento' => ['Agradecimento (pedido entregue)', "Olá, {nome}! Seu pedido nº {pedido} foi entregue. Muito obrigada pela preferência, foi um prazer fazer algo especial para você! 💖 Se puder, me conte o que achou e mande uma foto. Qualquer coisa é só chamar! {loja}"],
    'cobranca'    => ['Cobrança de saldo', "Olá, {nome}! Tudo bem? Passando para lembrar do saldo de {saldo} do pedido nº {pedido}.\nPara pagar é só abrir este link: {link_pagamento}\nObrigada! {loja}"],
    'avaliacao'   => ['Pedir avaliação (pedido entregue)', "Oi, {nome}! Espero que tenha amado o pedido nº {pedido} 💕 Se puder, conta pra gente o que achou e, se quiser, mande uma foto. Leva um minutinho:\n{avaliar}\nSua opinião ajuda muito outras clientes! {loja}"],
    'aniversario' => ['Parabéns de aniversário', "Parabéns, {nome}! 🎉 A {loja} deseja um dia lindo e cheio de alegria!"],
];

// Mensagem sugerida para avisar o cliente quando o status do pedido muda (chave de MSG_PADRAO)
const AVISO_STATUS = ['Novo' => 'confirmacao', 'Em produção' => 'producao', 'Pronto' => 'pronto', 'Aguardando retirada' => 'retirada', 'Saiu para entrega' => 'saiu', 'Entregue' => 'agradecimento'];

function config_get(PDO $pdo, string $k, string $padrao = ''): string {
    $s = $pdo->prepare('SELECT valor FROM configuracoes WHERE chave=?');
    $s->execute([$k]);
    $v = $s->fetchColumn();
    return $v === false ? $padrao : (string)$v;
}
function config_set(PDO $pdo, string $k, string $v): void {
    $pdo->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute([$k, $v]);
}
function config_wa(PDO $pdo): array {
    return ['loja' => config_get($pdo, 'loja', 'Rainha dos Personalizados') ?: 'Rainha dos Personalizados', 'pix' => config_get($pdo, 'pix') ?: 'a combinar'];
}
function msg_modelos(PDO $pdo): array {
    $m = [];
    foreach (MSG_PADRAO as $k => [$titulo, $texto]) $m[$k] = ['titulo' => $titulo, 'texto' => config_get($pdo, 'msg_' . $k) ?: $texto];
    return $m;
}
function msg_render(string $texto, array $v): string {
    $troca = [];
    foreach ($v as $k => $val) $troca['{' . $k . '}'] = (string)$val;
    return trim((string)preg_replace('/\{[a-z_]+\}/', '', strtr($texto, $troca)));
}
// Monta o link; se o número já tiver 55 na frente, não duplica
function wa_link(?string $tel, string $texto): string {
    $t = preg_replace('/\D/', '', (string)$tel);
    if ($t !== '' && strlen($t) <= 11) $t = '55' . $t;
    return 'https://wa.me/' . $t . '?text=' . rawurlencode($texto);
}
