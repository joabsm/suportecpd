<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/whats.php';
require __DIR__ . '/includes/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('acao') === 'restaurar') {
        $pdo->exec("DELETE FROM configuracoes WHERE chave LIKE 'msg%'");
        flash('Mensagens restauradas para o texto padrão.');
    } else {
        config_set($pdo, 'loja', post('loja'));
        config_set($pdo, 'pix', post('pix'));
        foreach (array_keys(MSG_PADRAO) as $k) {
            $t = trim((string)($_POST['msg_' . $k] ?? ''));
            if ($t === '' || $t === MSG_PADRAO[$k][1]) $pdo->prepare('DELETE FROM configuracoes WHERE chave=?')->execute(['msg_' . $k]);
            else config_set($pdo, 'msg_' . $k, $t);
        }
        flash('Mensagens salvas.');
    }
    go('mensagens.php');
}
$modelos = msg_modelos($pdo);
$loja = config_get($pdo, 'loja', 'Rainha dos Personalizados');
$pix = config_get($pdo, 'pix');

page_start('Mensagens', 'configuracoes');
?>
<h1 class="mb-2">Configurações</h1>
<?php config_abas('mensagens'); ?>
<h2 class="h4 mb-3">Mensagens de WhatsApp</h2>
<p class="text-secondary">Os textos abaixo aparecem nos botões de WhatsApp (pedidos, agradecimento de entrega, cobranças e aniversários). Você toca em enviar na própria conversa.</p>
<form method="post" class="cardx">
  <?= csrf_field() ?>
  <div class="row g-3 mb-3">
    <div class="col-12 col-md-6"><label class="form-label" for="loja">Nome da loja (<code>{loja}</code>)</label><input class="form-control" id="loja" name="loja" value="<?= e($loja) ?>"></div>
    <div class="col-12 col-md-6"><label class="form-label" for="pix">Chave Pix para cobrança (<code>{pix}</code>)</label><input class="form-control" id="pix" name="pix" value="<?= e($pix) ?>" placeholder="CPF, telefone, e-mail ou chave aleatória"></div>
  </div>
  <p class="form-text">Variáveis: <code>{nome}</code> <code>{pedido}</code> <code>{itens}</code> <code>{valor}</code> <code>{saldo}</code> <code>{entrega}</code> <code>{loja}</code> <code>{pix}</code> <code>{acompanhar}</code></p>
  <p class="form-text"><code>{acompanhar}</code> vira o link para a cliente acompanhar o pedido (só aparece com a loja online ligada).</p>
  <p class="form-text"><code>{link_pagamento}</code> vira o link para a cliente pagar o que falta do pedido (Pix ou cartão, conforme Minha loja). Na cobrança, se o texto não tiver o link, ele vai no final mesmo assim.</p>
  <p class="form-text"><code>{avaliar}</code> vira o link para a cliente avaliar o pedido entregue, com corações e foto (só com a loja online ligada).</p>
  <?php foreach ($modelos as $k => $m): ?>
    <div class="mb-3"><label class="form-label" for="m_<?= $k ?>"><?= e($m['titulo']) ?></label><textarea class="form-control" id="m_<?= $k ?>" name="msg_<?= $k ?>" rows="3"><?= e($m['texto']) ?></textarea></div>
  <?php endforeach; ?>
  <div class="d-flex flex-wrap gap-2"><button class="btn btn-primary">Salvar mensagens</button>
    <button class="btn btn-outline-secondary" name="acao" value="restaurar" formnovalidate onclick="return confirm('Restaurar todos os textos para o padrão?')">Restaurar padrão</button></div>
</form>
<?php page_end();
