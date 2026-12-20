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
require __DIR__ . '/includes/cartao.php';

try { $ativa = loja_ativa($pdo); $loja = config_wa($pdo)['loja']; }
catch (Throwable) { $ativa = false; $loja = 'Rainha dos Personalizados'; }   // banco ainda sem atualização

/* ---------- Prévia de valores e envio do pedido (chamados pelo JavaScript da página) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $resp = function (bool $ok, string $msg, array $mais = []) { echo json_encode(['ok' => $ok, 'msg' => $msg] + $mais, JSON_UNESCAPED_UNICODE); exit; };
    $salvas = [];   // arquivos gravados (apagados se der erro)
    $limpa = function () use (&$salvas) { foreach ($salvas as $f) arte_apagar($f); };

    if (!$ativa) $resp(false, 'A loja está fechada no momento. Tente novamente mais tarde.');
    $itensIn = json_decode(post('itens'), true);
    if (!is_array($itensIn)) $itensIn = [];
    $codigoCupom = trim(post('cupom'));
    if ($codigoCupom !== '' && loja_limite_estourou($pdo, 'cupom', 25, 15)) $resp(false, 'Muitas tentativas de cupom. Aguarde alguns minutos.');

    // Prévia: devolve subtotal, desconto, frete e total já calculados pelo servidor
    if (post('acao') === 'cotar') {
        $q = loja_cotar($pdo, $itensIn, post('entrega'), $codigoCupom);
        if ($codigoCupom !== '' && !$q['cupom_ok']) loja_limite_marcar($pdo, 'cupom');
        $resp($q['erro'] === null, (string)$q['erro'], ['subtotal' => $q['subtotal'], 'desconto' => $q['desconto'], 'frete' => $q['frete'], 'total' => $q['total'],
            'cupom_ok' => $q['cupom_ok'], 'cupom_msg' => $q['cupom_msg'], 'entrega' => $q['entrega']]);
    }

    if (post('empresa') !== '') $resp(false, 'Não foi possível enviar o pedido.');            // campo-armadilha para robôs
    if (loja_limite_estourou($pdo, 'pedido', 6, 60)) $resp(false, 'Você enviou muitos pedidos em pouco tempo. Aguarde um pouco ou fale conosco pelo WhatsApp.');

    $nome = preg_replace('/\s+/u', ' ', post('nome'));
    $telefone = post('telefone');
    $dig = so_digitos($telefone);
    $endereco = trim(mb_substr(post('endereco'), 0, 400));
    $obs = trim(mb_substr(post('obs'), 0, 500));
    $data = post('data_desejada');
    $q = loja_cotar($pdo, $itensIn, post('entrega'), $codigoCupom);          // preços, promoção, cupom e frete SEMPRE do banco
    if ($q['erro'] !== null) $resp(false, $q['erro']);
    if ($codigoCupom !== '' && !$q['cupom_ok']) $resp(false, 'Cupom: ' . $q['cupom_msg'] . ' Remova o cupom ou use outro para continuar.');
    $delivery = $q['entrega'] === 'Delivery';
    if (count(preg_split('/\s+/u', $nome, -1, PREG_SPLIT_NO_EMPTY)) < 2 || mb_strlen($nome) < 5 || mb_strlen($nome) > 120) $resp(false, 'Informe seu nome completo (nome e sobrenome).');
    if (strlen($dig) < 10 || strlen($dig) > 13) $resp(false, 'Informe o telefone com DDD, por exemplo (98) 91234-5678.');
    if ($delivery && mb_strlen($endereco) < 10) $resp(false, 'Informe o endereço completo para a entrega (rua, número, bairro e cidade).');
    if (!$delivery) $endereco = '';
    // Pagamento: "Pix" ou "Cartao" (pagar agora) ou "Depois" (combinar com a loja). Só vale se estiver ligado e se todos os itens têm preço.
    $cfgPix = mp_cfg($pdo); $cfgCart = cartao_cfg($pdo);
    $semPreco = false; foreach ($q['itens'] as $it) if ($it['unit'] <= 0) $semPreco = true;
    $pixPossivel = $cfgPix['pronto'] && !$semPreco && $q['total'] >= PIX_MINIMO;
    $cartPossivel = $cfgCart['pronto'] && !$semPreco && $q['total'] >= CARTAO_MINIMO;
    $pgto = in_array(post('pgto'), ['Pix', 'Cartao'], true) ? post('pgto') : 'Depois';
    $email = mb_strtolower(trim(mb_substr(post('email'), 0, 120)));
    if ($pgto === 'Pix' && !$pixPossivel) $resp(false, 'O pagamento por Pix não está disponível para este pedido. Escolha outra forma ou fale com a loja.');
    if ($pgto === 'Cartao' && !$cartPossivel) $resp(false, 'O pagamento com cartão não está disponível para este pedido. Escolha outra forma ou fale com a loja.');
    if ($pgto === 'Depois' && ($pixPossivel || $cartPossivel) && $cfgPix['obrigatorio']) $resp(false, 'Para finalizar, escolha pagar ' . ($pixPossivel && $cartPossivel ? 'com Pix ou cartão.' : ($pixPossivel ? 'com Pix.' : 'com cartão.')));
    if ($pgto === 'Pix' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $resp(false, 'Informe um e-mail válido. O Mercado Pago exige o e-mail para gerar o Pix.');
    $pgtoGravar = $cfgPix['pronto'] || $cfgCart['pronto'] ? $pgto : null;   // sem pagamento online ligado, o pedido segue como sempre
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';   // e-mail válido é guardado mesmo sem Pix: serve para pagar depois pelo acompanhamento
    // Conta opcional: quem entrou tem o pedido ligado à conta; quem marcou "salvar meus dados" cria a conta junto com o pedido
    $conta = null; $criarConta = false; $senhaNova = '';
    try {
        if (contas_ligadas($pdo)) {
            $conta = conta_atual($pdo);
            $criarConta = !$conta && post('criar_conta') === '1';
        }
    } catch (Throwable) { $conta = null; $criarConta = false; }
    if ($criarConta) {
        $senhaNova = (string)($_POST['senha'] ?? '');
        if ($m = conta_validar($nome, $telefone, $email, $endereco, $senhaNova)) $resp(false, $m);
        if (post('aceite') !== '1') $resp(false, 'Para salvar seus dados numa conta, leia e aceite a Política de privacidade (ou desmarque “Salvar meus dados”).');
        if (post('lembrar') !== '1' && post('lembrar') !== '0') $_POST['lembrar'] = '1';
    }
    $d = DateTime::createFromFormat('Y-m-d', $data);
    $data = ($d && $d->format('Y-m-d') === $data && $data >= date('Y-m-d')) ? $data : null;

    $itens = []; $linhas = [];
    foreach ($q['itens'] as $it) {
        $arte = null;
        $f = $_FILES['arte_' . $it['idx']] ?? null;
        if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try { $arte = arte_salvar($f); $salvas[] = $arte; }
            catch (RuntimeException $x) { $limpa(); $resp(false, 'Arte do item ' . ($it['idx'] + 1) . ': ' . $x->getMessage()); }
        }
        $it['arte'] = $arte; $itens[] = $it;
        $linhas[] = '• ' . $it['qtd'] . '× ' . $it['nome'] . ($it['unit'] > 0 ? '' : ' (valor a combinar)') . ($it['obs'] !== '' ? "\n   Personalização: " . $it['obs'] : '') . ($arte ? "\n   (cliente enviou arte)" : '');
    }
    $extra = ($pgtoGravar === 'Pix' ? "Pagamento: PIX pelo site (Mercado Pago)\n" : ($pgtoGravar === 'Cartao' ? "Pagamento: CARTÃO pelo site (Mercado Pago)\n" : '')) . ($delivery ? 'Entrega: DELIVERY' . ($q['frete'] > 0 ? ' (frete ' . brl($q['frete']) . ')' : ' (frete grátis)') : 'Entrega: RETIRADA na loja')
        . ($q['cupom_ok'] ? "\nCupom " . $q['cupom']['codigo'] . ': -' . brl($q['desconto']) : '');
    $desc = "Pedido feito pelo site\n" . implode("\n", $linhas) . ($obs !== '' ? "\nObservações: $obs" : '') . "\n" . $extra . ($delivery ? "\nEndereço: $endereco" : '');
    $contaId = null;
    $pdo->beginTransaction();
    try {
        // cliente: reaproveita o cadastro que tiver o mesmo telefone; senão cria
        $cid = null;
        $cq = $pdo->prepare("SELECT id, endereco FROM clientes WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(telefone,' ',''),'-',''),'(',''),')',''),'+','') LIKE ? ORDER BY id LIMIT 1");
        $cq->execute(['%' . substr($dig, -8)]);
        if ($c = $cq->fetch()) {
            $cid = (int)$c['id'];
            if ($endereco !== '' && trim((string)$c['endereco']) === '') $pdo->prepare('UPDATE clientes SET endereco=? WHERE id=?')->execute([$endereco, $cid]);
        } else {
            $pdo->prepare('INSERT INTO clientes (nome, telefone, endereco) VALUES (?,?,?)')->execute([$nome, mb_substr($telefone, 0, 30), $endereco]);
            $cid = (int)$pdo->lastInsertId();
        }
        if ($q['cupom_ok']) {   // conta o uso do cupom (e barra se alguém usou o último agora há pouco)
            $u = $pdo->prepare('UPDATE loja_cupons SET usos = usos + 1 WHERE id = ? AND ativo = 1 AND (limite IS NULL OR usos < limite)');
            $u->execute([(int)$q['cupom']['id']]);
            if ($u->rowCount() !== 1) throw new RuntimeException('O cupom acabou de esgotar. Remova o cupom para continuar.');
        }
        $contaId = $conta ? (int)$conta['id'] : null;
        if ($criarConta) {
            $nc = conta_criar($pdo, $nome, $telefone, $email, $endereco, $senhaNova);
            if (!$nc['ok']) throw new RuntimeException($nc['msg']);
            $contaId = $nc['id'];
        } elseif ($conta && $endereco !== '' && trim((string)$conta['endereco']) === '') {   // primeira vez que informa endereço: guarda na conta
            $pdo->prepare('UPDATE loja_contas SET endereco = ? WHERE id = ?')->execute([$endereco, $conta['id']]);
        }
        $pdo->prepare("INSERT INTO pedidos (cliente_id, cliente_nome, descricao, data_entrega, valor, desconto, origem, telefone_contato, endereco_entrega, entrega_tipo, email_contato, pgto_forma, conta_id) VALUES (?,?,?,?,?,?,'Site',?,?,?,?,?,?)")
            ->execute([$cid, $nome, $desc, $data, $q['total'], $q['desconto'], mb_substr($telefone, 0, 30), $endereco !== '' ? $endereco : null, $delivery ? 'Delivery' : 'Retirada', $email !== '' ? $email : null, $pgtoGravar, $contaId]);
        $numero = (int)$pdo->lastInsertId();
        $ii = $pdo->prepare('INSERT INTO pedido_itens (pedido_id, produto_id, descricao, quantidade, valor_unit) VALUES (?,?,?,?,?)');
        $ia = $pdo->prepare('INSERT INTO pedido_artes (pedido_id, arquivo, rotulo) VALUES (?,?,?)');
        foreach ($itens as $it) {
            $ii->execute([$numero, $it['pid'], $it['nome'], $it['qtd'], $it['unit']]);
            if ($it['arte']) $ia->execute([$numero, $it['arte'], mb_substr($it['nome'], 0, 160)]);
        }
        if ($q['frete'] > 0) $ii->execute([$numero, null, 'Frete (delivery)', 1, $q['frete']]);
        $pdo->commit();
    } catch (RuntimeException $x) {
        $pdo->rollBack(); $limpa(); $resp(false, $x->getMessage());
    } catch (Throwable $x) {
        $pdo->rollBack(); $limpa();
        $resp(false, 'Não foi possível registrar o pedido agora. Tente de novo em instantes.');
    }
    loja_limite_marcar($pdo, 'pedido');
    $zapTxt = "Olá! Acabei de fazer o pedido nº $numero na loja online (" . $nome . "). Podem confirmar?";
    $mais = ['numero' => $numero, 'total' => $q['total'], 'whats' => loja_whats_link($pdo, $zapTxt)];
    if ($criarConta) {   // a conta nasceu junto com o pedido: já entra nela
        try { conta_entrar($pdo, (int)$contaId, post('lembrar') === '1'); $mais['conta'] = conta_publica(conta_atual($pdo)); } catch (Throwable) {}
    }
    $mais['logada'] = $conta !== null || $criarConta;
    if ($pgtoGravar === 'Pix') {   // gera o Pix agora; se o Mercado Pago falhar, o pedido já está salvo e a cliente pode gerar de novo no acompanhamento
        $g = mp_criar_pix($pdo, $numero);
        if ($g['ok']) $mais['pix'] = pix_para_json($g['pix']);
        else $mais['pix_erro'] = (string)$g['erro'];
    }
    if ($pgtoGravar === 'Cartao') {   // abre o pagamento no Mercado Pago; se falhar, a cliente paga depois pelo link do pedido
        $mais['pagar'] = pagar_url($pdo, $numero);
        try { $g = mp_criar_cartao($pdo, $numero); } catch (Throwable) { $g = ['ok' => false, 'erro' => 'Não foi possível abrir o pagamento com cartão agora.']; }
        if ($g['ok']) $mais['cartao'] = $g['url'];
        else $mais['cartao_erro'] = (string)$g['erro'];
    }
    $resp(true, 'Pedido recebido!', $mais);
}

/* ---------- Página ---------- */
$produtos = $ativa ? loja_produtos($pdo) : [];
$cfgE = loja_entrega_cfg($pdo);
$cfgPixP = $ativa ? mp_cfg($pdo) : ['pronto' => false, 'obrigatorio' => false];
try { $cfgCartP = $ativa ? cartao_cfg($pdo) : ['pronto' => false]; } catch (Throwable) { $cfgCartP = ['pronto' => false]; }
$online = $cfgPixP['pronto'] || $cfgCartP['pronto'];
$formasTxt = $cfgPixP['pronto'] && $cfgCartP['pronto'] ? 'com Pix ou cartão' : ($cfgPixP['pronto'] ? 'com Pix' : 'com cartão');
try { $contasOn = $ativa && contas_ligadas($pdo); $contaAtual = $contasOn ? conta_atual($pdo) : null; } catch (Throwable) { $contasOn = false; $contaAtual = null; }
require_once __DIR__ . '/includes/provas.php';
require_once __DIR__ . '/includes/avaliacoes.php';
$fotosExtra = $ativa ? produto_fotos_todas($pdo) : [];
$avalProd = $ativa ? aval_por_produto($pdo) : [];
$amaram = $ativa ? aval_recentes($pdo, 6) : [];
$dados = ['csrf' => csrf(), 'maxItens' => LOJA_MAX_ITENS, 'contas' => $contasOn, 'conta' => $contaAtual ? conta_publica($contaAtual) : null,
  'pix' => ['ativo' => (bool)$cfgPixP['pronto'], 'obrigatorio' => (bool)$cfgPixP['obrigatorio'], 'minimo' => PIX_MINIMO],
  'cartao' => ['ativo' => (bool)$cfgCartP['pronto'], 'minimo' => CARTAO_MINIMO, 'parcelas' => (int)($cfgCartP['parcelas'] ?? 1), 'acrescimo' => (float)($cfgCartP['acrescimo'] ?? 0), 'debito' => (bool)($cfgCartP['debito'] ?? false)],
  'entrega' => ['retirada' => $cfgE['retirada'], 'delivery' => $cfgE['delivery'], 'frete' => $cfgE['frete'], 'gratis' => $cfgE['gratis'], 'infoRetirada' => $cfgE['info_retirada'], 'infoDelivery' => $cfgE['info_delivery']],
  'produtos' => array_map(fn($p) => [
    'fotos' => array_map(fn($x) => ['g' => 'loja_foto.php?p=' . (int)$p['id'] . '&f=' . $x['id'] . '&g=2&v=' . substr($x['arquivo'], 0, 8), 'm' => 'loja_foto.php?p=' . (int)$p['id'] . '&f=' . $x['id'] . '&v=' . substr($x['arquivo'], 0, 8)], $fotosExtra[(int)$p['id']] ?? []),   // fotos extras (detalhe)
    'id' => (int)$p['id'], 'nome' => $p['nome'], 'desc' => (string)$p['descricao'], 'detalhes' => (string)($p['detalhes'] ?? ''), 'preco' => preco_loja($p)['preco'], 'de' => preco_loja($p)['de'], 'ate' => preco_loja($p)['ate'],
    'foto' => $p['foto'] ? 'loja_foto.php?p=' . (int)$p['id'] . '&g=1&v=' . substr($p['foto'], 0, 8) : null,        // 640 px (vitrine, carrinho)
    'fotoG' => $p['foto'] ? 'loja_foto.php?p=' . (int)$p['id'] . '&g=2&v=' . substr($p['foto'], 0, 8) : null,      // 1200 px (detalhe)
    'credito' => $p['foto'] ? (string)($p['foto_credito'] ?? '') : '',
    'aval' => $avalProd[(int)$p['id']] ?? null,
], $produtos)];
$zapLoja = loja_whatsapp($pdo);
try { $infoLoja = loja_info($pdo); } catch (Throwable) { $infoLoja = ['endereco' => '', 'horario' => '', 'instagram' => '', 'prazo' => '']; }
$cats = [];   // categorias dos produtos publicados (para os filtros da vitrine)
foreach ($produtos as $p) { $cn = trim((string)($p['categoria'] ?? '')); if ($cn !== '') $cats[loja_slug($cn)] = $cn; }

loja_pagina_inicio($loja . ' · Faça seu pedido personalizado');
loja_cabecalho($ativa ? 'loja' : '');
?>
<main class="lj-main">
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
    <span class="lj-hero-selo">✨ Sonhe, personalize, eternize!</span>
    <h1>Faça seu pedido <em>personalizado</em></h1>
    <p>Escolha o produto, conte como quer a personalização (ou envie a sua arte) e acompanhe tudo pelo celular.</p>
    <ol class="lj-passos">
      <li><span>1</span> Escolha o produto</li>
      <li><span>2</span> Personalize do seu jeito</li>
      <li><span>3</span> Finalize e acompanhe</li>
    </ol>
    <div class="lj-confianca">
      <?php if ($cfgPixP['pronto']): ?><span>✔ Pagamento por Pix com confirmação automática</span><?php endif; ?>
      <?php if ($cfgCartP['pronto']): ?><span>✔ Cartão <?= $cfgCartP['parcelas'] > 1 ? 'em até ' . (int)$cfgCartP['parcelas'] . 'x ' : '' ?>pelo Mercado Pago</span><?php endif; ?>
      <?php if ($infoLoja['prazo'] !== ''): ?><span>✔ <?= e($infoLoja['prazo']) ?></span><?php endif; ?>
      <span>✔ <?= $cfgE['retirada'] && $cfgE['delivery'] ? 'Retirada na loja ou delivery' : ($cfgE['delivery'] ? 'Entrega por delivery' : 'Retirada na loja') ?></span>
    </div>
  </section>

  <section class="lj-secao" aria-labelledby="hProd">
    <div class="lj-secao-cab"><h2 id="hProd">Escolha um produto</h2><span class="lj-contagem" id="contagem" role="status" aria-live="polite"></span></div>
    <?php if ($cats): ?>
    <div class="lj-chips" id="chips" role="group" aria-label="Filtrar por categoria">
      <button class="lj-chip ativo" type="button" data-cat="todos">Todos</button>
      <?php foreach ($cats as $cslug => $cnome): ?><button class="lj-chip" type="button" data-cat="<?= e($cslug) ?>"><?= e($cnome) ?></button><?php endforeach; ?>
      <button class="lj-chip" type="button" data-cat="sob-medida">Algo sob medida</button>
      <button class="lj-chip" type="button" data-cat="favoritos" id="chipFav" hidden><?= coracao_svg(1) ?> Favoritos <span id="favN"></span></button>
    </div>
    <?php endif; ?>
    <div class="lj-grade" id="vitrine">
      <?php foreach ($produtos as $i => $p): $pl = preco_loja($p); $cn = trim((string)($p['categoria'] ?? '')); ?>
        <article class="lj-card" data-nome="<?= e(mb_strtolower($p['nome'] . ' ' . $p['descricao'] . ' ' . $cn)) ?>" data-cat="<?= e($cn !== '' ? loja_slug($cn) : 'outros') ?>">
          <button type="button" class="lj-foto" data-detalhe="<?= (int)$p['id'] ?>" aria-label="Ver detalhes de <?= e($p['nome']) ?>">
            <?php if ($p['foto']): ?><img src="loja_foto.php?p=<?= (int)$p['id'] ?>&amp;g=1&amp;v=<?= e(substr($p['foto'], 0, 8)) ?>" alt="<?= e($p['nome']) ?>" loading="<?= $i < 4 ? 'eager' : 'lazy' ?>" decoding="async" width="320" height="320">
            <?php else: ?><span class="lj-sem-foto"><i class="bi bi-gift" aria-hidden="true"></i></span><?php endif; ?>
            <?php if ($pl['de']): ?><span class="lj-oferta">-<?= (int)round(100 - $pl['preco'] / $pl['de'] * 100) ?>%</span><?php endif; ?>
          </button>
          <button type="button" class="lj-fav" data-fav="<?= (int)$p['id'] ?>" aria-pressed="false" aria-label="Favoritar <?= e($p['nome']) ?>"><?= coracao_svg(0) ?></button>
          <div class="lj-corpo">
            <h3 class="lj-nome"><button type="button" class="lj-nome-btn" data-detalhe="<?= (int)$p['id'] ?>"><?= e($p['nome']) ?></button></h3>
            <?php if (!empty($avalProd[(int)$p['id']])): $av = $avalProd[(int)$p['id']]; ?><button type="button" class="lj-aval-media btn btn-link p-0 text-decoration-none" data-detalhe="<?= (int)$p['id'] ?>" data-ir-aval aria-label="<?= e(str_replace('.', ',', (string)$av['media'])) ?> de 5 corações, <?= $av['n'] ?> avaliação(ões). Ver avaliações"><?= coracoes_html((float)$av['media'], 'pequenos') ?><span><?= e(str_replace('.', ',', (string)$av['media'])) ?> (<?= $av['n'] ?>)</span></button><?php endif; ?>
            <?php if ($p['descricao']): ?><p class="lj-desc"><?= e($p['descricao']) ?></p><?php endif; ?>
            <div class="lj-mini-chips"><?php if ($cn !== ''): ?><span class="lj-mini-chip"><?= e($cn) ?></span><?php endif; ?><span class="lj-mini-chip">Personalizado</span><?php if ($pl['de']): ?><span class="lj-mini-chip">Promoção</span><?php endif; ?></div>
            <div class="lj-preco"><?php if ($pl['preco'] > 0): ?><small>valor da unidade</small><?php if ($pl['de']): ?><s class="lj-de"><?= brl($pl['de']) ?></s><?php endif; ?><?= brl($pl['preco']) ?><?php else: ?>Sob consulta<?php endif; ?></div>
            <button type="button" class="btn btn-primary" data-produto="<?= (int)$p['id'] ?>" aria-label="Personalizar <?= e($p['nome']) ?>"><i class="bi bi-brush" aria-hidden="true"></i> Personalizar</button>
          </div>
        </article>
      <?php endforeach; ?>
      <article class="lj-card lj-livre" data-nome="algo sob medida orçamento ideia" data-cat="sob-medida" data-livre>
        <button type="button" class="lj-foto" data-produto="0" aria-label="Pedir algo sob medida"><span class="lj-sem-foto"><i class="bi bi-stars" aria-hidden="true"></i></span><span class="lj-selo dourado">Sob medida</span></button>
        <div class="lj-corpo">
          <h3 class="lj-nome">Algo sob medida</h3>
          <p class="lj-desc">Não achou o que queria? Conte a sua ideia e nós preparamos um orçamento.</p>
          <div class="lj-preco"><small>valor</small>a combinar</div>
          <button type="button" class="btn btn-outline-primary" data-produto="0"><i class="bi bi-chat-heart" aria-hidden="true"></i> Descrever meu pedido</button>
        </div>
      </article>
    </div>
    <div class="lj-vazio" id="semResultado" hidden><div class="icone">🔍</div><h3>Nenhum produto encontrado</h3><p class="mb-3">Tente outra palavra, ou conte a sua ideia em “Algo sob medida”.</p><button type="button" class="btn btn-primary" data-produto="0">Descrever meu pedido</button></div>
    <?php if (!$produtos): ?><p class="text-secondary mt-3">Ainda não há produtos publicados. Você pode descrever o que deseja em “Algo sob medida”.</p><?php endif; ?>
  </section>

  <?php if ($amaram): ?>
  <section class="lj-secao" aria-labelledby="hAmaram">
    <div class="lj-secao-cab"><h2 id="hAmaram">Quem comprou, amou <?= coracao_svg(1) ?></h2><span class="lj-contagem">Avaliações de clientes que compraram</span></div>
    <div class="lj-amaram">
      <?php foreach ($amaram as $a): ?>
      <article class="lj-aval">
        <?php if ($a['foto']): ?><a class="lj-aval-foto" href="<?= e($a['fotoG']) ?>" target="_blank" rel="noopener" aria-label="Ver a foto de <?= e($a['nome']) ?> maior"><img src="<?= e($a['foto']) ?>" alt="Foto enviada por <?= e($a['nome']) ?>" loading="lazy"></a><?php endif; ?>
        <div class="lj-aval-cab"><?= coracoes_html((float)$a['nota'], 'pequenos') ?><span class="lj-aval-verif"><i class="bi bi-patch-check-fill" aria-hidden="true"></i> Compra verificada</span></div>
        <?php if ($a['texto'] !== ''): ?><p>“<?= e($a['texto']) ?>”</p><?php endif; ?>
        <small class="mt-2"><b><?= e($a['nome']) ?></b><?= $a['produto'] !== '' ? ' · ' . e($a['produto']) : '' ?></small>
      </article>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <section class="lj-secao" aria-labelledby="hDuvida">
    <div class="lj-secao-cab"><h2 id="hDuvida">Antes de pedir, tire a dúvida</h2></div>
    <div class="lj-como">
      <div class="lj-como-card"><div class="icone" aria-hidden="true">💳</div><h3>Como pago?</h3><p><?= $online ? 'Você pode pagar na hora ' . $formasTxt . ' (a confirmação é automática) ou combinar o pagamento depois com a loja.' : 'Você não paga nada agora. Depois do pedido, a loja confirma o valor e combina o pagamento com você.' ?></p></div>
      <div class="lj-como-card"><div class="icone" aria-hidden="true">⏱️</div><h3>Qual o prazo?</h3><p><?= $infoLoja['prazo'] !== '' ? e($infoLoja['prazo']) . '. ' : '' ?>Informamos a previsão de entrega ao confirmar o seu pedido, e você acompanha cada etapa pelo site.</p></div>
      <div class="lj-como-card"><div class="icone" aria-hidden="true">🚚</div><h3>Como recebo?</h3><p><?= $cfgE['retirada'] && $cfgE['delivery'] ? 'Você escolhe: retirar na loja ou receber por delivery' . ($cfgE['frete'] > 0 ? ' (frete ' . brl($cfgE['frete']) . ($cfgE['gratis'] > 0 ? ', grátis a partir de ' . brl($cfgE['gratis']) : '') . ')' : ' (sem custo de frete)') . '.' : ($cfgE['delivery'] ? 'Entregamos no seu endereço' . ($cfgE['frete'] > 0 ? ' (frete ' . brl($cfgE['frete']) . ')' : ' (sem custo de frete)') . '.' : 'Você retira o pedido na loja, sem custo de entrega.') ?></p></div>
    </div>
  </section>

  <!-- Detalhes do produto (ao clicar na foto ou no nome) -->
  <div class="modal fade lj-sheet" id="mDet" tabindex="-1" aria-labelledby="dtNome" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
      <div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5 text-truncate" id="dtTitulo">Detalhes do produto</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-12 col-md-6"><div class="lj-det-foto" id="dtFoto"></div><div class="form-text mt-1" id="dtCredito" hidden></div></div>
            <div class="col-12 col-md-6">
              <h3 class="fs-4 fw-bold mb-1" id="dtNome"></h3>
              <div class="fs-4 fw-bold mb-0" style="color:var(--gold)" id="dtPreco"></div>
              <div class="small mb-2" id="dtPromo" hidden></div>
              <p class="mb-2" id="dtDesc"></p>
              <div class="lj-det-texto" id="dtDetalhes" hidden></div>
              <button type="button" class="lj-fav lj-fav-det mt-2" id="dtFav" aria-pressed="false"><?= coracao_svg(0) ?> <span>Favoritar</span></button>
              <ul class="lj-det-pontos list-unstyled small text-secondary mt-3 mb-0">
                <li><i class="bi bi-brush" aria-hidden="true"></i> Personalizado do seu jeito: nome, tema, frase ou a sua própria arte.</li>
                <li><i class="bi bi-cash-coin" aria-hidden="true"></i> <?= $online ? 'Pague na hora ' . $formasTxt . ' ou combine o pagamento depois.' : 'Você não paga nada agora. Confirmamos o valor e combinamos o pagamento depois.' ?></li>
              </ul>
            </div>
            <div class="col-12" id="dtAval" hidden><h4 class="fs-5 fw-bold mt-2 mb-2" id="dtAvalT">Avaliações</h4><div class="lj-aval-lista" id="dtAvalLista"></div></div>
          </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Voltar</button><button type="button" class="btn btn-primary" id="dtEscolher"><i class="bi bi-plus-lg" aria-hidden="true"></i> Escolher e personalizar</button></div>
      </div>
    </div>
  </div>

  <!-- Escolher / personalizar um item -->
  <div class="modal fade lj-sheet" id="mItem" tabindex="-1" aria-labelledby="itTitulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="itTitulo">Produto</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
        <div class="modal-body">
          <div class="d-flex gap-3 mb-3 align-items-center" id="itResumo">
            <div class="lj-mini" id="itFoto"></div>
            <div class="min-w-0"><div class="fw-bold" id="itNome" style="font-family:Nunito,sans-serif;color:var(--marinho);font-size:1.1rem"></div><div class="small text-secondary" id="itDesc"></div><div class="fw-bold" style="color:#9a7b12" id="itPreco"></div></div>
          </div>
          <div class="mb-3" id="itLivreBox" hidden>
            <label class="form-label" for="itLivre">Qual produto você quer? <span class="text-danger" aria-hidden="true">*</span></label>
            <input class="form-control" id="itLivre" maxlength="120" placeholder="Ex.: caneca de porcelana, kit festa, lembrancinhas…">
          </div>
          <div class="mb-3">
            <label class="form-label" for="itFrase">Nome ou frase <span class="text-secondary fw-normal">(opcional)</span></label>
            <input class="form-control" id="itFrase" maxlength="120" placeholder="Ex.: Maria, ou “Feliz aniversário!”">
          </div>
          <div class="mb-3">
            <label class="form-label" for="itTema">Tema ou estilo <span class="text-secondary fw-normal">(opcional)</span></label>
            <input class="form-control" id="itTema" maxlength="80" placeholder="Ex.: unicórnio, flores, futebol, formatura…">
          </div>
          <div class="mb-3">
            <div class="form-label" id="itCorLbl">Cor principal <span class="text-secondary fw-normal">(opcional)</span></div>
            <div class="lj-cores" role="group" aria-labelledby="itCorLbl" id="itCores"></div>
          </div>
          <div class="mb-3">
            <label class="form-label" for="itObs">Mais detalhes <span class="text-secondary fw-normal">(opcional)</span></label>
            <textarea class="form-control" id="itObs" rows="3" maxlength="220" placeholder="Qualquer outra coisa que a gente precise saber…"></textarea>
          </div>
          <div class="mb-3">
            <label class="form-label" for="itArte">Enviar minha arte <span class="text-secondary fw-normal">(opcional)</span></label>
            <input class="form-control" id="itArte" type="file" accept="image/jpeg,image/png,image/webp" data-zona-titulo="Arraste sua arte aqui" data-zona-lista="nao">
            <div class="form-text">Imagem JPG, PNG ou WEBP. Fotos grandes são reduzidas automaticamente.</div>
            <div class="lj-previa" id="itPrevia" hidden><img alt="Pré-visualização da arte enviada" id="itPreviaImg"><button type="button" class="btn btn-sm btn-outline-danger" id="itArteRemover"><i class="bi bi-x-lg" aria-hidden="true"></i> Remover arte</button></div>
          </div>
          <div class="lj-qtd-linha">
            <div><label class="form-label mb-1" for="itQtd">Quantidade</label>
              <div class="lj-qtd-ctrl"><button type="button" id="qtdMenos" aria-label="Diminuir quantidade">−</button><input id="itQtd" type="number" inputmode="numeric" min="1" max="999" value="1"><button type="button" id="qtdMais" aria-label="Aumentar quantidade">+</button></div></div>
            <div class="lj-qtd-precos"><small id="itUnit"></small><b id="itTotal"></b></div>
          </div>
          <div class="alert alert-danger mt-3 mb-0" id="itErro" role="alert" hidden></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="button" class="btn btn-primary flex-grow-1" id="itAdd"><i class="bi bi-bag-plus" aria-hidden="true"></i> Adicionar ao pedido</button></div>
      </div>
    </div>
  </div>

  <!-- Meu pedido (carrinho) + dados para finalizar -->
  <div class="modal fade" id="mCarrinho" tabindex="-1" aria-labelledby="cartTitulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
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
            <p class="text-secondary small">Quase lá! Precisamos destes dados para entrar em contato e combinar a entrega do seu pedido.</p>
            <div class="lj-contabox mb-3" id="contaBox" hidden>
              <div id="contaOff"><i class="bi bi-person" aria-hidden="true"></i> Já tem conta? <button type="button" class="btn btn-link p-0 align-baseline" id="contaEntrar">Entre</button> e seus dados vêm preenchidos.</div>
              <div id="contaOn" hidden><i class="bi bi-person-check-fill text-success" aria-hidden="true"></i> Conectada como <b id="contaNome"></b>. Seus dados foram preenchidos; confira se estão certos. <a href="minha_conta.php?voltar=loja" target="_blank" rel="noopener">Minha conta</a></div>
            </div>
            <fieldset class="mb-3" id="grpEntrega">
              <legend class="form-label fs-6">Como você quer receber? <span class="text-danger" aria-hidden="true">*</span></legend>
              <div class="d-grid gap-2" id="entOpcoes">
                <label class="lj-op" id="opRetirada"><input class="form-check-input" type="radio" name="entrega" value="Retirada"><span><b><i class="bi bi-shop" aria-hidden="true"></i> Retirar na loja</b><small class="d-block text-secondary">Sem custo de entrega</small></span></label>
                <label class="lj-op" id="opDelivery"><input class="form-check-input" type="radio" name="entrega" value="Delivery"><span><b><i class="bi bi-truck" aria-hidden="true"></i> Delivery</b><small class="d-block text-secondary" id="opDelivInfo"></small></span></label>
              </div>
              <div class="form-text" id="entInfo"></div>
            </fieldset>
            <div class="mb-3"><label class="form-label" for="fNome">Nome completo <span class="text-danger" aria-hidden="true">*</span></label><input class="form-control" id="fNome" name="nome" autocomplete="name" maxlength="120" required></div>
            <div class="mb-3"><label class="form-label" for="fTel">Telefone / WhatsApp com DDD <span class="text-danger" aria-hidden="true">*</span></label><input class="form-control" id="fTel" name="telefone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="(98) 91234-5678" required></div>
            <div class="mb-3" id="grpEnd"><label class="form-label" for="fEnd">Endereço para entrega <span class="text-danger" aria-hidden="true">*</span></label><textarea class="form-control" id="fEnd" name="endereco" rows="3" maxlength="400" autocomplete="street-address" placeholder="Rua, número, bairro, cidade e ponto de referência" required></textarea></div>
            <div class="mb-3"><label class="form-label" for="fData">Para quando você precisa? <span class="text-secondary fw-normal">(opcional)</span></label><input class="form-control" id="fData" name="data_desejada" type="date"></div>
            <div class="mb-3"><label class="form-label" for="fObs">Observações <span class="text-secondary fw-normal">(opcional)</span></label><textarea class="form-control" id="fObs" name="obs" rows="2" maxlength="500"></textarea></div>
            <div class="mb-3 lj-contabox" id="grpCriar" hidden>
              <div class="form-check"><input class="form-check-input" type="checkbox" id="fCriar" name="criar_conta" value="1"><label class="form-check-label" for="fCriar"><b>Salvar meus dados para as próximas compras</b> <span class="text-secondary">(criar uma conta, opcional)</span></label></div>
              <div id="grpSenha" hidden class="mt-2">
                <label class="form-label small mb-1" for="fSenha">Crie uma senha <span class="text-secondary">(pelo menos <?= CONTA_SENHA_MIN ?> caracteres)</span></label>
                <input class="form-control" id="fSenha" name="senha" type="password" minlength="<?= CONTA_SENHA_MIN ?>" maxlength="72" autocomplete="new-password">
                <div class="form-text">Da próxima vez é só entrar com seu e-mail ou telefone e a senha. Usamos seus dados só para pedidos e contato sobre eles.</div>
                <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="fAceite" name="aceite" value="1"><label class="form-check-label" for="fAceite">Li e aceito a <a href="privacidade.php" target="_blank" rel="noopener">Política de privacidade</a></label></div>
              </div>
            </div>
            <fieldset class="mb-3" id="grpPgto" hidden>
              <legend class="form-label fs-6">Como você quer pagar? <span class="text-danger" aria-hidden="true">*</span></legend>
              <div class="d-grid gap-2" id="pgtoOpcoes">
                <label class="lj-op" id="opPix"><input class="form-check-input" type="radio" name="pgto" value="Pix"><span class="flex-grow-1"><b class="d-flex align-items-center gap-2"><img class="lj-logo-pix" src="assets/pix.svg" alt="" width="26" height="26"> Pagar agora com Pix</b><small class="d-block text-secondary">Aparece o QR Code e a confirmação é automática</small>
                  <small class="lj-selo-mp d-flex align-items-center gap-1 mt-1"><i class="bi bi-lock-fill" aria-hidden="true"></i> Pagamento seguro, confirmado pelo <img src="assets/mercadopago.svg" alt="" width="20" height="20"> <b>Mercado Pago</b></small></span></label>
                <label class="lj-op" id="opCartao"><input class="form-check-input" type="radio" name="pgto" value="Cartao"><span class="flex-grow-1"><b class="d-flex align-items-center gap-2"><i class="bi bi-credit-card-2-front fs-5" aria-hidden="true"></i> Pagar agora com cartão</b><small class="d-block text-secondary" id="opCartaoTxt">Crédito<?= ($cfgCartP['parcelas'] ?? 1) > 1 ? ' em até ' . (int)$cfgCartP['parcelas'] . 'x' : '' ?><?= !empty($cfgCartP['debito']) ? ' ou débito' : '' ?>, na página segura do Mercado Pago</small>
                  <small class="d-block lj-parcelas" id="opCartaoAcr" hidden></small>
                  <small class="lj-selo-mp d-flex align-items-center gap-1 mt-1"><i class="bi bi-lock-fill" aria-hidden="true"></i> Os dados do cartão ficam só com o <img src="assets/mercadopago.svg" alt="" width="20" height="20"> <b>Mercado Pago</b></small></span></label>
                <label class="lj-op" id="opDepois"><input class="form-check-input" type="radio" name="pgto" value="Depois"><span><b><i class="bi bi-chat-heart" aria-hidden="true"></i> Combinar o pagamento depois</b><small class="d-block text-secondary">Confirmamos o pedido com você e combinamos o pagamento</small></span></label>
              </div>
            </fieldset>
            <div class="mb-3" id="grpEmail" hidden><label class="form-label" for="fEmail">E-mail <span class="text-danger" aria-hidden="true">*</span></label><input class="form-control" id="fEmail" name="email" type="email" inputmode="email" autocomplete="email" maxlength="120" placeholder="voce@exemplo.com"><div class="form-text">O Mercado Pago exige o e-mail para gerar o Pix.</div></div>
            <div class="mb-3"><label class="form-label" for="fCupom">Cupom de desconto <span class="text-secondary fw-normal">(opcional)</span></label>
              <div class="input-group"><input class="form-control text-uppercase" id="fCupom" name="cupom" maxlength="30" autocomplete="off" autocapitalize="characters" spellcheck="false"><button class="btn btn-outline-primary" type="button" id="btnCupom">Aplicar</button></div>
              <div class="form-text" id="cupomMsg" role="status"></div></div>
            <div class="lj-resumo" id="resumo" aria-live="polite">
              <div><span>Produtos</span><span id="rsSub"></span></div>
              <div id="rsDescL" hidden><span>Desconto</span><span class="text-success" id="rsDesc"></span></div>
              <div id="rsFreteL" hidden><span>Frete</span><span id="rsFrete"></span></div>
              <div class="lj-resumo-total"><span>Total</span><span id="rsTotal"></span></div>
              <div class="form-text" id="rsAviso"></div>
            </div>
            <div class="lj-armadilha" aria-hidden="true"><label>Não preencha este campo <input name="empresa" tabindex="-1" autocomplete="off"></label></div>
          </form>
          <div class="alert alert-danger mt-3 mb-0" id="cartErro" role="alert" hidden></div>
          <div id="paneOk" hidden class="text-center py-3">
            <i class="bi bi-check-circle-fill fs-1 text-success" aria-hidden="true"></i>
            <h3 class="fs-4 mt-2">Pedido recebido!</h3>
            <p class="mb-1">O número do seu pedido é</p>
            <div class="lj-numero" id="okNumero">#0</div>
            <div class="fw-bold mt-1" id="okTotal"></div>
            <div class="lj-pix text-start mt-3" id="okPix" hidden>
              <h4 class="fs-6 fw-bold mb-2"><i class="bi bi-qr-code" aria-hidden="true"></i> Pagamento por Pix</h4>
              <div class="text-center"><img id="okPixImg" class="lj-pix-qr" alt="QR Code do Pix" hidden></div>
              <label class="form-label small mt-2 mb-1" for="okPixCopia" id="okPixLabel">Pix copia e cola</label>
              <div class="input-group"><input class="form-control" id="okPixCopia" readonly><button type="button" class="btn btn-primary" id="okPixCopiar"><i class="bi bi-clipboard" aria-hidden="true"></i> Copiar</button></div>
              <div class="form-text" id="okPixInfo">Abra o app do seu banco, escolha Pix e pague com o QR Code ou com o código copiado.</div>
              <div class="lj-selos mt-2"><span><img src="assets/pix.svg" alt="" width="16" height="16"> Pix</span><span><img src="assets/mercadopago.svg" alt="" width="20" height="20"> Pagamento processado pelo Mercado Pago</span></div>
              <div class="alert alert-success mt-2 mb-0" id="okPixPago" role="status" hidden><i class="bi bi-check-circle-fill" aria-hidden="true"></i> <b>Pagamento confirmado!</b> Obrigada.</div>
            </div>
            <div class="alert alert-warning text-start small mt-3 mb-0" id="okPixErro" role="alert" hidden></div>
            <div class="lj-cartao-ir text-start mt-3" id="okCartao" hidden>
              <h4 class="fs-6 fw-bold mb-1"><i class="bi bi-credit-card-2-front" aria-hidden="true"></i> Pagamento com cartão</h4>
              <p class="small mb-2" id="okCartaoTxt" role="status"><span class="spinner-border spinner-border-sm" style="color:var(--magenta)" aria-hidden="true"></span> Levando você para a página segura do Mercado Pago…</p>
              <a class="btn btn-primary w-100" id="okCartaoIr" href="#"><i class="bi bi-credit-card" aria-hidden="true"></i> Ir para o pagamento</a>
            </div>
            <div class="alert alert-success text-start small mt-3 mb-0" id="okConta" role="status" hidden><i class="bi bi-person-check-fill" aria-hidden="true"></i> <b>Conta criada!</b> Da próxima vez seus dados já vêm preenchidos.</div>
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
  <?php if ($contasOn): ?>
  <!-- Entrar / criar conta (opcional). Abre por cima da vitrine para não perder o pedido que está sendo montado -->
  <div class="modal fade lj-sheet" id="mConta" tabindex="-1" aria-labelledby="contaTitulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="contaTitulo">Minha conta</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
        <div class="modal-body">
          <p class="small text-secondary">A conta é opcional: serve só para você não digitar seus dados a cada compra.</p>
          <ul class="nav nav-pills mb-3" role="tablist">
            <li class="nav-item" role="presentation"><button class="nav-link active" id="tcEntrar" data-bs-toggle="pill" data-bs-target="#pcEntrar" type="button" role="tab" aria-controls="pcEntrar" aria-selected="true">Entrar</button></li>
            <li class="nav-item" role="presentation"><button class="nav-link" id="tcCriar" data-bs-toggle="pill" data-bs-target="#pcCriar" type="button" role="tab" aria-controls="pcCriar" aria-selected="false">Criar conta</button></li>
          </ul>
          <div class="tab-content">
            <div class="tab-pane fade show active" id="pcEntrar" role="tabpanel" aria-labelledby="tcEntrar">
              <form id="fLogin" autocomplete="on" novalidate>
                <div class="mb-3"><label class="form-label" for="lgIdent">E-mail ou telefone</label><input class="form-control" id="lgIdent" name="ident" autocomplete="username" required></div>
                <div class="mb-3"><label class="form-label" for="lgSenha">Senha</label><input class="form-control" id="lgSenha" name="senha" type="password" autocomplete="current-password" required></div>
                <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="lgLemb" name="lembrar" value="1" checked><label class="form-check-label" for="lgLemb">Manter conectada neste aparelho</label></div>
                <button class="btn btn-primary w-100" id="lgBtn">Entrar</button>
                <div class="form-text mt-2">Esqueceu a senha? Fale com a loja pelo WhatsApp: ela cria uma senha nova para você.</div>
              </form>
            </div>
            <div class="tab-pane fade" id="pcCriar" role="tabpanel" aria-labelledby="tcCriar">
              <form id="fNova" autocomplete="on" novalidate>
                <div class="mb-3"><label class="form-label" for="ncNome">Nome completo</label><input class="form-control" id="ncNome" name="nome" autocomplete="name" maxlength="120" required></div>
                <div class="mb-3"><label class="form-label" for="ncTel">Telefone / WhatsApp com DDD</label><input class="form-control" id="ncTel" name="telefone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="(98) 91234-5678" required></div>
                <div class="mb-3"><label class="form-label" for="ncEmail">E-mail</label><input class="form-control" id="ncEmail" name="email" type="email" autocomplete="email" maxlength="120" required></div>
                <div class="mb-3"><label class="form-label" for="ncEnd">Endereço para entrega <span class="text-secondary fw-normal">(opcional)</span></label><textarea class="form-control" id="ncEnd" name="endereco" rows="2" maxlength="400" autocomplete="street-address"></textarea></div>
                <div class="mb-3"><label class="form-label" for="ncSenha">Crie uma senha <span class="text-secondary fw-normal">(pelo menos <?= CONTA_SENHA_MIN ?> caracteres)</span></label><input class="form-control" id="ncSenha" name="senha" type="password" minlength="<?= CONTA_SENHA_MIN ?>" maxlength="72" autocomplete="new-password" required></div>
                <input type="hidden" name="lembrar" value="1">
                <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="ncAceite" name="aceite" value="1" required><label class="form-check-label" for="ncAceite">Li e aceito a <a href="privacidade.php" target="_blank" rel="noopener">Política de privacidade</a></label></div>
                <div class="lj-armadilha" aria-hidden="true"><label>Não preencha este campo <input name="empresa" tabindex="-1" autocomplete="off"></label></div>
                <button class="btn btn-primary w-100" id="ncBtn">Criar minha conta</button>
                <div class="form-text mt-2">Usamos seus dados só para pedidos e contato sobre eles. Você pode excluir a conta quando quiser. <a href="privacidade.php" target="_blank" rel="noopener">Saiba mais</a>.</div>
              </form>
            </div>
          </div>
          <div class="alert alert-danger mt-3 mb-0" id="contaErro" role="alert" hidden></div>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>
  <div class="lj-toast"><div id="toastAdd" class="toast align-items-center text-bg-success border-0" role="status" aria-live="polite" aria-atomic="true"><div class="d-flex"><div class="toast-body" id="toastTxt">Adicionado!</div></div></div></div>
  <script type="application/json" id="dados"><?= json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>
</main>
<?php loja_rodape($ativa ? 'loja' : ''); ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($ativa): ?><script src="assets/loja.js?v=<?= e(is_file(__DIR__ . '/VERSION') ? trim((string)file_get_contents(__DIR__ . '/VERSION')) : '1') ?>"></script><?php endif; ?>
</body>
</html>
