<?php
// ÁREA DO CLIENTE (sem login): vitrine dos produtos publicados, personalização, envio de arte e finalização do pedido.
define('PUBLICA', 1);
// Envio maior que o limite do servidor (post_max_size): o PHP descarta tudo, inclusive o token. Avisa em vez de dar "sessão expirada".
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['ok' => false, 'msg' => 'As imagens juntas ficaram grandes demais para enviar. Envie menos imagens ou imagens menores.'], JSON_UNESCAPED_UNICODE));
}
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';

try { $ativa = loja_ativa($pdo); $loja = config_wa($pdo)['loja']; }
catch (Throwable) { $ativa = false; $loja = 'Rainha dos Personalizados'; }   // banco ainda sem atualização

/* ---------- Envio do pedido (chamado pelo JavaScript da página) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $resp = function (bool $ok, string $msg, array $mais = []) { echo json_encode(['ok' => $ok, 'msg' => $msg] + $mais, JSON_UNESCAPED_UNICODE); exit; };
    $salvas = [];   // arquivos gravados (apagados se der erro)
    $limpa = function () use (&$salvas) { foreach ($salvas as $f) arte_apagar($f); };

    if (!$ativa) $resp(false, 'A loja está fechada no momento. Tente novamente mais tarde.');
    if (post('empresa') !== '') $resp(false, 'Não foi possível enviar o pedido.');            // campo-armadilha para robôs
    if (loja_limite_estourou($pdo, 'pedido', 6, 60)) $resp(false, 'Você enviou muitos pedidos em pouco tempo. Aguarde um pouco ou fale conosco pelo WhatsApp.');

    $nome = preg_replace('/\s+/u', ' ', post('nome'));
    $telefone = post('telefone');
    $dig = so_digitos($telefone);
    $endereco = trim(mb_substr(post('endereco'), 0, 400));
    $obs = trim(mb_substr(post('obs'), 0, 500));
    $data = post('data_desejada');
    if (count(preg_split('/\s+/u', $nome, -1, PREG_SPLIT_NO_EMPTY)) < 2 || mb_strlen($nome) < 5 || mb_strlen($nome) > 120) $resp(false, 'Informe seu nome completo (nome e sobrenome).');
    if (strlen($dig) < 10 || strlen($dig) > 13) $resp(false, 'Informe o telefone com DDD, por exemplo (98) 91234-5678.');
    if (mb_strlen($endereco) < 10) $resp(false, 'Informe o endereço completo (rua, número, bairro e cidade).');
    $d = DateTime::createFromFormat('Y-m-d', $data);
    $data = ($d && $d->format('Y-m-d') === $data && $data >= date('Y-m-d')) ? $data : null;

    $itensIn = json_decode(post('itens'), true);
    if (!is_array($itensIn) || !$itensIn) $resp(false, 'Seu pedido está vazio. Escolha pelo menos um produto.');
    if (count($itensIn) > LOJA_MAX_ITENS) $resp(false, 'O pedido pode ter até ' . LOJA_MAX_ITENS . ' itens. Finalize este e faça outro.');

    $pub = [];
    foreach ($pdo->query('SELECT id, nome, valor_venda FROM produtos WHERE no_catalogo = 1') as $p) $pub[(int)$p['id']] = $p;   // preço SEMPRE vem do banco
    $itens = []; $total = 0.0; $linhas = [];
    foreach (array_values($itensIn) as $i => $it) {
        if (!is_array($it)) continue;
        $qtd = max(1, min(999, (int)($it['qtd'] ?? 1)));
        $nota = trim(mb_substr((string)($it['obs'] ?? ''), 0, 500));
        $pid = (int)($it['id'] ?? 0);
        if ($pid) {
            if (!isset($pub[$pid])) $resp(false, 'Um dos produtos não está mais disponível. Atualize a página e escolha de novo.');
            $nomeI = $pub[$pid]['nome']; $unit = (float)$pub[$pid]['valor_venda'];
        } else {
            $nomeI = trim(mb_substr((string)($it['nome'] ?? ''), 0, 120));
            if (mb_strlen($nomeI) < 3) $resp(false, 'Descreva qual produto você quer no pedido sob medida.');
            $nomeI = 'Sob medida: ' . $nomeI; $unit = 0.0;
        }
        $arte = null;
        $f = $_FILES['arte_' . $i] ?? null;
        if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try { $arte = arte_salvar($f); $salvas[] = $arte; }
            catch (RuntimeException $x) { $limpa(); $resp(false, 'Arte do item ' . ($i + 1) . ': ' . $x->getMessage()); }
        }
        $itens[] = ['pid' => $pid ?: null, 'nome' => mb_substr($nomeI, 0, 200), 'qtd' => $qtd, 'unit' => $unit, 'arte' => $arte];
        $total += $qtd * $unit;
        $linhas[] = '• ' . $qtd . '× ' . $nomeI . ($unit > 0 ? '' : ' (valor a combinar)') . ($nota !== '' ? "\n   Personalização: " . $nota : '') . ($arte ? "\n   (cliente enviou arte)" : '');
    }
    if (!$itens) { $limpa(); $resp(false, 'Seu pedido está vazio. Escolha pelo menos um produto.'); }

    $desc = "Pedido feito pelo site\n" . implode("\n", $linhas) . ($obs !== '' ? "\nObservações: $obs" : '') . "\nEndereço: $endereco";
    $pdo->beginTransaction();
    try {
        // cliente: reaproveita o cadastro que tiver o mesmo telefone; senão cria
        $cid = null;
        $q = $pdo->prepare("SELECT id, endereco FROM clientes WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(telefone,' ',''),'-',''),'(',''),')',''),'+','') LIKE ? ORDER BY id LIMIT 1");
        $q->execute(['%' . substr($dig, -8)]);
        if ($c = $q->fetch()) {
            $cid = (int)$c['id'];
            if (trim((string)$c['endereco']) === '') $pdo->prepare('UPDATE clientes SET endereco=? WHERE id=?')->execute([$endereco, $cid]);
        } else {
            $pdo->prepare('INSERT INTO clientes (nome, telefone, endereco) VALUES (?,?,?)')->execute([$nome, mb_substr($telefone, 0, 30), $endereco]);
            $cid = (int)$pdo->lastInsertId();
        }
        $pdo->prepare("INSERT INTO pedidos (cliente_id, cliente_nome, descricao, data_entrega, valor, origem, telefone_contato, endereco_entrega) VALUES (?,?,?,?,?,'Site',?,?)")
            ->execute([$cid, $nome, $desc, $data, round($total, 2), mb_substr($telefone, 0, 30), $endereco]);
        $numero = (int)$pdo->lastInsertId();
        $ii = $pdo->prepare('INSERT INTO pedido_itens (pedido_id, produto_id, descricao, quantidade, valor_unit) VALUES (?,?,?,?,?)');
        $ia = $pdo->prepare('INSERT INTO pedido_artes (pedido_id, arquivo, rotulo) VALUES (?,?,?)');
        foreach ($itens as $it) {
            $ii->execute([$numero, $it['pid'], $it['nome'], $it['qtd'], $it['unit']]);
            if ($it['arte']) $ia->execute([$numero, $it['arte'], mb_substr($it['nome'], 0, 160)]);
        }
        $pdo->commit();
    } catch (Throwable $x) {
        $pdo->rollBack(); $limpa();
        $resp(false, 'Não foi possível registrar o pedido agora. Tente de novo em instantes.');
    }
    loja_limite_marcar($pdo, 'pedido');
    $zapTxt = "Olá! Acabei de fazer o pedido nº $numero na loja online (" . $nome . "). Podem confirmar?";
    $resp(true, 'Pedido recebido!', ['numero' => $numero, 'total' => round($total, 2), 'whats' => loja_whats_link($pdo, $zapTxt)]);
}

/* ---------- Página ---------- */
$produtos = $ativa ? loja_produtos($pdo) : [];
$dados = ['csrf' => csrf(), 'maxItens' => LOJA_MAX_ITENS, 'produtos' => array_map(fn($p) => [
    'id' => (int)$p['id'], 'nome' => $p['nome'], 'desc' => (string)$p['descricao'], 'detalhes' => (string)($p['detalhes'] ?? ''), 'preco' => (float)$p['valor_venda'],
    'foto' => $p['foto'] ? 'loja_foto.php?p=' . (int)$p['id'] . '&g=1&v=' . substr($p['foto'], 0, 8) : null,        // 640 px (vitrine, carrinho)
    'fotoG' => $p['foto'] ? 'loja_foto.php?p=' . (int)$p['id'] . '&g=2&v=' . substr($p['foto'], 0, 8) : null,      // 1200 px (detalhe)
    'credito' => $p['foto'] ? (string)($p['foto_credito'] ?? '') : '',
], $produtos)];
$zapLoja = loja_whatsapp($pdo);

loja_pagina_inicio($loja . ' · Faça seu pedido personalizado');
loja_cabecalho($ativa ? 'loja' : '');
?>
<main class="container lj-main">
<?php if (!$ativa): ?>
  <section class="cardx text-center mx-auto my-5 p-4" style="max-width:520px">
    <i class="bi bi-shop fs-1" style="color:var(--pri)" aria-hidden="true"></i>
    <h1 class="fs-4 mt-2">Nossa loja está fechada no momento</h1>
    <p class="text-secondary">Volte em breve para fazer seu pedido personalizado.</p>
    <?php if ($zapLoja !== ''): ?><a class="btn btn-success" href="<?= e(wa_link($zapLoja, 'Olá! Gostaria de fazer um pedido personalizado.')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Falar pelo WhatsApp</a><?php endif; ?>
    <div class="mt-3"><a href="acompanhar.php">Já fez um pedido? Acompanhe aqui</a></div>
  </section>
<?php else: ?>
  <section class="lj-hero">
    <p class="lj-script mb-1">Sonhe, personalize, eternize!</p>
    <h1 class="fs-3 fw-bold mb-3">Faça seu pedido personalizado</h1>
    <ol class="lj-passos">
      <li><span>1</span> Escolha o produto</li>
      <li><span>2</span> Conte como quer ou envie sua arte</li>
      <li><span>3</span> Informe seus dados e finalize</li>
    </ol>
  </section>

  <section aria-labelledby="hProd">
    <h2 class="fs-5 fw-bold mb-3" id="hProd">Escolha um produto</h2>
    <div class="row g-3" id="vitrine">
      <?php foreach ($produtos as $i => $p): ?>
        <div class="col-6 col-md-4 col-lg-3">
          <article class="lj-card h-100">
            <button type="button" class="lj-foto" data-detalhe="<?= (int)$p['id'] ?>" aria-label="Ver detalhes de <?= e($p['nome']) ?>">
              <?php if ($p['foto']): ?><img src="loja_foto.php?p=<?= (int)$p['id'] ?>&amp;g=1&amp;v=<?= e(substr($p['foto'], 0, 8)) ?>" alt="<?= e($p['nome']) ?>" loading="<?= $i < 4 ? 'eager' : 'lazy' ?>" decoding="async" width="320" height="320">
              <?php else: ?><span class="lj-sem-foto"><i class="bi bi-gift" aria-hidden="true"></i></span><?php endif; ?>
            </button>
            <div class="lj-corpo">
              <h3 class="lj-nome"><button type="button" class="lj-nome-btn" data-detalhe="<?= (int)$p['id'] ?>"><?= e($p['nome']) ?></button></h3>
              <?php if ($p['descricao']): ?><p class="lj-desc"><?= e($p['descricao']) ?></p><?php endif; ?>
              <div class="lj-preco"><?= $p['valor_venda'] > 0 ? brl($p['valor_venda']) : 'Sob consulta' ?></div>
              <div class="d-flex gap-2 mt-auto">
                <button type="button" class="btn btn-outline-primary btn-sm lj-b-det" data-detalhe="<?= (int)$p['id'] ?>" aria-label="Ver detalhes de <?= e($p['nome']) ?>"><i class="bi bi-eye" aria-hidden="true"></i><span> Detalhes</span></button>
                <button type="button" class="btn btn-primary btn-sm flex-grow-1" data-produto="<?= (int)$p['id'] ?>" aria-label="Escolher <?= e($p['nome']) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Escolher</button>
              </div>
            </div>
          </article>
        </div>
      <?php endforeach; ?>
      <div class="col-6 col-md-4 col-lg-3">
        <article class="lj-card lj-livre h-100">
          <button type="button" class="lj-foto" data-produto="0" aria-label="Pedir algo sob medida"><span class="lj-sem-foto"><i class="bi bi-stars" aria-hidden="true"></i></span></button>
          <div class="lj-corpo">
            <h3 class="lj-nome">Algo sob medida</h3>
            <p class="lj-desc">Não achou o que queria? Conte a sua ideia e nós preparamos um orçamento.</p>
            <div class="lj-preco">Valor a combinar</div>
            <button type="button" class="btn btn-outline-primary btn-sm w-100 mt-auto" data-produto="0"><i class="bi bi-chat-heart" aria-hidden="true"></i> Descrever meu pedido</button>
          </div>
        </article>
      </div>
    </div>
    <?php if (!$produtos): ?><p class="text-secondary mt-3">Ainda não há produtos publicados. Você pode descrever o que deseja em “Algo sob medida”.</p><?php endif; ?>
  </section>

  <footer class="lj-rodape">
    <p class="mb-1">Os valores são confirmados pela <?= e($loja) ?> depois do pedido. Você não paga nada agora.</p>
    <?php if ($zapLoja !== ''): ?><a href="<?= e(wa_link($zapLoja, 'Olá! Tenho uma dúvida sobre os produtos.')) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Dúvidas? Fale pelo WhatsApp</a><?php endif; ?>
  </footer>

  <!-- Detalhes do produto (ao clicar na foto ou no nome) -->
  <div class="modal fade" id="mDet" tabindex="-1" aria-labelledby="dtNome" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg modal-fullscreen-sm-down">
      <div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5 text-truncate" id="dtTitulo">Detalhes do produto</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-12 col-md-6"><div class="lj-det-foto" id="dtFoto"></div><div class="form-text mt-1" id="dtCredito" hidden></div></div>
            <div class="col-12 col-md-6">
              <h3 class="fs-4 fw-bold mb-1" id="dtNome"></h3>
              <div class="fs-4 fw-bold mb-2" style="color:var(--gold)" id="dtPreco"></div>
              <p class="mb-2" id="dtDesc"></p>
              <div class="lj-det-texto" id="dtDetalhes" hidden></div>
              <ul class="lj-det-pontos list-unstyled small text-secondary mt-3 mb-0">
                <li><i class="bi bi-brush" aria-hidden="true"></i> Personalizado do seu jeito: nome, tema, frase ou a sua própria arte.</li>
                <li><i class="bi bi-cash-coin" aria-hidden="true"></i> Você não paga nada agora. Confirmamos o valor e combinamos o pagamento depois.</li>
              </ul>
            </div>
          </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Voltar</button><button type="button" class="btn btn-primary" id="dtEscolher"><i class="bi bi-plus-lg" aria-hidden="true"></i> Escolher e personalizar</button></div>
      </div>
    </div>
  </div>

  <!-- Escolher / personalizar um item -->
  <div class="modal fade" id="mItem" tabindex="-1" aria-labelledby="itTitulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
      <div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="itTitulo">Produto</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
        <div class="modal-body">
          <div class="d-flex gap-3 mb-3 align-items-center" id="itResumo">
            <div class="lj-mini" id="itFoto"></div>
            <div class="min-w-0"><div class="fw-bold" id="itNome"></div><div class="small text-secondary" id="itDesc"></div><div class="fw-bold" style="color:var(--gold)" id="itPreco"></div></div>
          </div>
          <div class="mb-3" id="itLivreBox" hidden>
            <label class="form-label" for="itLivre">Qual produto você quer? <span class="text-danger" aria-hidden="true">*</span></label>
            <input class="form-control" id="itLivre" maxlength="120" placeholder="Ex.: caneca de porcelana, kit festa, lembrancinhas…">
          </div>
          <div class="mb-3">
            <label class="form-label" for="itQtd">Quantidade</label>
            <div class="input-group" style="max-width:190px">
              <button class="btn btn-outline-secondary" type="button" id="qtdMenos" aria-label="Diminuir quantidade"><i class="bi bi-dash-lg" aria-hidden="true"></i></button>
              <input class="form-control text-center" id="itQtd" type="number" inputmode="numeric" min="1" max="999" value="1">
              <button class="btn btn-outline-secondary" type="button" id="qtdMais" aria-label="Aumentar quantidade"><i class="bi bi-plus-lg" aria-hidden="true"></i></button>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label" for="itObs">Como você quer a personalização?</label>
            <textarea class="form-control" id="itObs" rows="4" maxlength="500" placeholder="Ex.: nome “Maria”, tema unicórnio, cores rosa e dourado, frase “Feliz aniversário”…"></textarea>
            <div class="form-text">Pode deixar em branco se for enviar a sua arte. Quanto mais detalhes, melhor.</div>
          </div>
          <div class="mb-1">
            <label class="form-label" for="itArte">Enviar minha arte <span class="text-secondary fw-normal">(opcional)</span></label>
            <input class="form-control" id="itArte" type="file" accept="image/jpeg,image/png,image/webp">
            <div class="form-text">Imagem JPG, PNG ou WEBP. Fotos grandes são reduzidas automaticamente.</div>
            <div class="lj-previa" id="itPrevia" hidden><img alt="Pré-visualização da arte enviada" id="itPreviaImg"><button type="button" class="btn btn-sm btn-outline-danger" id="itArteRemover"><i class="bi bi-x-lg" aria-hidden="true"></i> Remover arte</button></div>
          </div>
          <div class="alert alert-danger mt-3 mb-0" id="itErro" role="alert" hidden></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="button" class="btn btn-primary" id="itAdd"><i class="bi bi-bag-plus" aria-hidden="true"></i> Adicionar ao pedido</button></div>
      </div>
    </div>
  </div>

  <!-- Meu pedido (carrinho) + dados para finalizar -->
  <div class="modal fade" id="mCarrinho" tabindex="-1" aria-labelledby="cartTitulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
      <div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="cartTitulo">Meu pedido</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
        <div class="modal-body">
          <div id="paneItens">
            <div id="cartVazio" class="text-center text-secondary py-4" hidden><i class="bi bi-bag fs-1" aria-hidden="true"></i><p class="mb-0">Seu pedido está vazio.</p></div>
            <ul class="lj-lista list-unstyled mb-0" id="cartLista"></ul>
            <div class="d-flex justify-content-between align-items-center border-top pt-3 mt-3" id="cartTotalBox"><span class="fw-bold">Total estimado</span><span class="fs-5 fw-bold" style="color:var(--pri)" id="cartTotal"></span></div>
            <p class="form-text mb-0" id="cartAviso">Itens “a combinar” não entram no total. O valor final é confirmado por nós depois.</p>
          </div>
          <form id="paneDados" hidden novalidate autocomplete="on">
            <p class="text-secondary small">Quase lá! Precisamos destes dados para entrar em contato e entregar seu pedido.</p>
            <div class="mb-3"><label class="form-label" for="fNome">Nome completo <span class="text-danger" aria-hidden="true">*</span></label><input class="form-control" id="fNome" name="nome" autocomplete="name" maxlength="120" required></div>
            <div class="mb-3"><label class="form-label" for="fTel">Telefone / WhatsApp com DDD <span class="text-danger" aria-hidden="true">*</span></label><input class="form-control" id="fTel" name="telefone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="(98) 91234-5678" required></div>
            <div class="mb-3"><label class="form-label" for="fEnd">Endereço completo <span class="text-danger" aria-hidden="true">*</span></label><textarea class="form-control" id="fEnd" name="endereco" rows="3" maxlength="400" autocomplete="street-address" placeholder="Rua, número, bairro, cidade e ponto de referência" required></textarea></div>
            <div class="mb-3"><label class="form-label" for="fData">Para quando você precisa? <span class="text-secondary fw-normal">(opcional)</span></label><input class="form-control" id="fData" name="data_desejada" type="date"></div>
            <div class="mb-3"><label class="form-label" for="fObs">Observações <span class="text-secondary fw-normal">(opcional)</span></label><textarea class="form-control" id="fObs" name="obs" rows="2" maxlength="500"></textarea></div>
            <div class="lj-armadilha" aria-hidden="true"><label>Não preencha este campo <input name="empresa" tabindex="-1" autocomplete="off"></label></div>
          </form>
          <div class="alert alert-danger mt-3 mb-0" id="cartErro" role="alert" hidden></div>
          <div id="paneOk" hidden class="text-center py-3">
            <i class="bi bi-check-circle-fill fs-1 text-success" aria-hidden="true"></i>
            <h3 class="fs-4 mt-2">Pedido recebido!</h3>
            <p class="mb-1">O número do seu pedido é</p>
            <div class="lj-numero" id="okNumero">#0</div>
            <p class="text-secondary small mt-2">Guarde este número. Com ele e o seu telefone você acompanha cada etapa do pedido.</p>
            <div class="d-grid gap-2 mt-3">
              <a class="btn btn-primary" id="okAcompanhar" href="acompanhar.php"><i class="bi bi-search" aria-hidden="true"></i> Acompanhar meu pedido</a>
              <a class="btn btn-success" id="okZap" href="#" target="_blank" rel="noopener" hidden><i class="bi bi-whatsapp" aria-hidden="true"></i> Avisar no WhatsApp</a>
              <button type="button" class="btn btn-outline-secondary" id="okNovo">Fazer outro pedido</button>
            </div>
          </div>
        </div>
        <div class="modal-footer" id="cartRodape">
          <button type="button" class="btn btn-outline-secondary" id="cartMais"><i class="bi bi-plus-lg" aria-hidden="true"></i> Adicionar mais</button>
          <button type="button" class="btn btn-primary" id="cartAvancar">Continuar <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
          <button type="button" class="btn btn-outline-secondary" id="cartVoltar" hidden><i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar</button>
          <button type="button" class="btn btn-primary" id="cartEnviar" hidden><i class="bi bi-send" aria-hidden="true"></i> <span>Finalizar pedido</span></button>
        </div>
      </div>
    </div>
  </div>
  <div class="toast-container position-fixed bottom-0 start-50 translate-middle-x p-3" style="z-index:1090"><div id="toastAdd" class="toast align-items-center text-bg-success border-0" role="status" aria-live="polite" aria-atomic="true"><div class="d-flex"><div class="toast-body" id="toastTxt">Adicionado!</div></div></div></div>
  <script type="application/json" id="dados"><?= json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($ativa): ?><script src="assets/loja.js?v=<?= e(is_file(__DIR__ . '/VERSION') ? trim((string)file_get_contents(__DIR__ . '/VERSION')) : '1') ?>"></script><?php endif; ?>
</body>
</html>
