<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/whats.php';
require __DIR__ . '/includes/layout.php';

require __DIR__ . '/includes/loja.php';
require __DIR__ . '/includes/webpush.php';
require __DIR__ . '/includes/cartao.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('acao') === 'loja_alternar') {   // interruptor "Loja aberta" da barra do topo
        $abrir = !loja_ativa($pdo);
        config_set($pdo, 'loja_ativa', $abrir ? '1' : '0');
        flash($abrir ? 'Loja aberta: os clientes já podem fazer pedidos pelo site.' : 'Loja fechada: o site mostra que a loja não está recebendo pedidos agora.');
        $volta = basename((string)post('voltar'));
        go(preg_match('/^[a-z_]+\.php$/', $volta) && is_file(__DIR__ . '/' . $volta) ? $volta : 'index.php');
    } elseif (post('acao') === 'publicar') {
        $pdo->prepare('UPDATE produtos SET no_catalogo=? WHERE id=?')->execute([post('publicado') === '1' ? 1 : 0, (int)post('id')]);
        flash(post('publicado') === '1' ? 'Produto publicado na loja.' : 'Produto retirado da loja.'); go('catalogo.php#aba-produtos');
    } elseif (post('acao') === 'todos') {
        $pdo->exec('UPDATE produtos SET no_catalogo=' . (post('publicado') === '1' ? 1 : 0));
        flash(post('publicado') === '1' ? 'Todos os produtos foram publicados.' : 'Todos os produtos foram retirados da loja.'); go('catalogo.php#aba-produtos');
    } elseif (post('acao') === 'loja') {
        $zap = so_digitos(post('whatsapp'));
        if ($zap !== '' && (strlen($zap) < 10 || strlen($zap) > 13)) { flash('O WhatsApp parece incompleto. Use DDD + número, por exemplo (98) 91234-5678.', 'danger'); go('catalogo.php'); }
        if ($zap !== '' && strlen($zap) <= 11) $zap = '55' . $zap;
        config_set($pdo, 'loja_ativa', post('ativa') === '1' ? '1' : '0');
        config_set($pdo, 'loja_whatsapp', $zap);
        config_set($pdo, 'loja_endereco', mb_substr(trim(post('endereco')), 0, 200));
        config_set($pdo, 'loja_horario', mb_substr(trim(post('horario')), 0, 200));
        config_set($pdo, 'loja_instagram', mb_substr(trim(post('instagram')), 0, 80));
        config_set($pdo, 'loja_prazo', mb_substr(trim(post('prazo')), 0, 120));
        flash(post('ativa') === '1' ? 'Loja ligada: o link já funciona para os clientes.' : 'Loja desligada: os clientes não conseguem mais fazer pedidos.'); go('catalogo.php#aba-loja');
    } elseif (post('acao') === 'privacidade') {   // dados da página pública de política de privacidade (LGPD)
        $em = mb_strtolower(trim(post('priv_email')));
        if ($em !== '' && !filter_var($em, FILTER_VALIDATE_EMAIL)) { flash('O e-mail de contato parece incompleto.', 'danger'); go('catalogo.php#privacidade'); }
        config_set($pdo, 'loja_razao', mb_substr(trim(post('razao')), 0, 120));
        config_set($pdo, 'loja_doc', mb_substr(trim(post('doc')), 0, 30));
        config_set($pdo, 'loja_priv_email', $em);
        config_set($pdo, 'loja_priv_extra', mb_substr(trim(post('priv_extra')), 0, 2000));
        config_set($pdo, 'loja_priv_data', date('Y-m-d'));
        flash('Política de privacidade atualizada.'); go('catalogo.php#privacidade');
    } elseif (post('acao') === 'entrega') {
        $ret = post('retirada') === '1'; $del = post('delivery') === '1';
        if (!$ret && !$del) { flash('Deixe pelo menos uma forma de entrega ligada (retirada ou delivery).', 'danger'); go('catalogo.php#entrega'); }
        $num = fn(string $k) => number_format(max(0, min(9999, (float)str_replace(',', '.', post($k)))), 2, '.', '');
        config_set($pdo, 'loja_retirada', $ret ? '1' : '0'); config_set($pdo, 'loja_delivery', $del ? '1' : '0');
        config_set($pdo, 'loja_frete', $num('frete')); config_set($pdo, 'loja_frete_gratis', $num('frete_gratis'));
        config_set($pdo, 'loja_retirada_info', mb_substr(trim(post('info_retirada')), 0, 300));
        config_set($pdo, 'loja_delivery_info', mb_substr(trim(post('info_delivery')), 0, 300));
        flash('Entrega da loja salva.'); go('catalogo.php#entrega');
    } elseif (post('acao') === 'promo') {
        $id = (int)post('id'); $pp = round(max(0, (float)str_replace(',', '.', post('preco_promo'))), 2);
        $ate = post('promo_ate'); $d = DateTime::createFromFormat('Y-m-d', $ate); $ate = ($d && $d->format('Y-m-d') === $ate) ? $ate : null;
        $q = $pdo->prepare('SELECT valor_venda FROM produtos WHERE id=?'); $q->execute([$id]); $normal = $q->fetchColumn();
        if ($normal === false) flash('Produto não encontrado.', 'danger');
        elseif ($pp <= 0) { $pdo->prepare('UPDATE produtos SET preco_promo=NULL, promo_ate=NULL WHERE id=?')->execute([$id]); flash('Promoção encerrada.'); }
        elseif ($pp >= (float)$normal) flash('O preço promocional precisa ser menor que o preço normal (' . brl($normal) . ').', 'danger');
        else { $pdo->prepare('UPDATE produtos SET preco_promo=?, promo_ate=? WHERE id=?')->execute([$pp, $ate, $id]); flash('Promoção salva: ' . brl($pp) . ($ate ? ' até ' . dt($ate) : ' sem data para acabar') . '.'); }
        go('catalogo.php#promocoes');
    } elseif (post('acao') === 'promo_todos') {
        $pct = (float)str_replace(',', '.', post('percentual'));
        $ate = post('promo_ate'); $d = DateTime::createFromFormat('Y-m-d', $ate); $ate = ($d && $d->format('Y-m-d') === $ate) ? $ate : null;
        if ($pct < 1 || $pct > 90) flash('Informe um desconto entre 1% e 90%.', 'danger');
        else {
            $n = $pdo->prepare('UPDATE produtos SET preco_promo = ROUND(valor_venda * (1 - ? / 100), 2), promo_ate = ? WHERE no_catalogo = 1 AND valor_venda > 0');
            $n->execute([$pct, $ate]);
            flash("Promoção de " . rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . "% aplicada em {$n->rowCount()} produto(s) publicado(s)" . ($ate ? ' até ' . dt($ate) : '') . '.');
        }
        go('catalogo.php#promocoes');
    } elseif (post('acao') === 'promo_limpar') {
        $pdo->exec('UPDATE produtos SET preco_promo = NULL, promo_ate = NULL');
        flash('Todas as promoções foram encerradas.'); go('catalogo.php#promocoes');
    } elseif (post('acao') === 'cupom_salvar') {
        $cod = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', post('codigo')));
        $tipo = post('tipo') === 'valor' ? 'valor' : 'percent';
        $v = round(max(0, (float)str_replace(',', '.', post('valor'))), 2);
        $min = round(max(0, (float)str_replace(',', '.', post('minimo'))), 2);
        $ate = post('valido_ate'); $d = DateTime::createFromFormat('Y-m-d', $ate); $ate = ($d && $d->format('Y-m-d') === $ate) ? $ate : null;
        $lim = (int)post('limite') > 0 ? (int)post('limite') : null;
        if (strlen($cod) < 3) flash('O código do cupom precisa ter pelo menos 3 letras ou números (sem espaços).', 'danger');
        elseif ($v <= 0 || ($tipo === 'percent' && $v > 90)) flash($tipo === 'percent' ? 'O desconto do cupom deve ficar entre 1% e 90%.' : 'Informe o valor do desconto do cupom.', 'danger');
        else {
            try { $pdo->prepare('INSERT INTO loja_cupons (codigo, tipo, valor, minimo, valido_ate, limite) VALUES (?,?,?,?,?,?)')->execute([$cod, $tipo, $v, $min, $ate, $lim]); flash("Cupom $cod criado."); }
            catch (Throwable) { flash("Já existe um cupom com o código $cod.", 'danger'); }
        }
        go('catalogo.php#cupons');
    } elseif (post('acao') === 'cupom_ativo') {
        $pdo->prepare('UPDATE loja_cupons SET ativo=? WHERE id=?')->execute([post('ativo') === '1' ? 1 : 0, (int)post('id')]);
        flash(post('ativo') === '1' ? 'Cupom ligado.' : 'Cupom desligado.'); go('catalogo.php#cupons');
    } elseif (post('acao') === 'pix_salvar') {
        $t = preg_replace('/\s+/', '', post('mp_token'));
        if (post('mp_remover') === '1') { config_set($pdo, 'mp_token', ''); config_set($pdo, 'pix_ativo', '0'); config_set($pdo, 'cartao_ativo', '0'); flash('Access Token removido: Pix e cartão desligados.'); go('catalogo.php#pagamento'); }
        if ($t !== '' && !preg_match('/^(APP_USR|TEST)-[A-Za-z0-9_-]{20,250}$/', $t)) { flash('Esse Access Token parece incompleto ou errado. Ele começa com APP_USR- (ou TEST-). Copie de novo, inteiro, em Credenciais no painel do Mercado Pago.', 'danger'); go('catalogo.php#pagamento'); }
        if ($t !== '') config_set($pdo, 'mp_token', $t);
        $val = (int)post('pix_validade'); if (!isset(PIX_VALIDADES[$val])) $val = 60;
        config_set($pdo, 'pix_validade', (string)$val);
        config_set($pdo, 'pix_obrigatorio', post('pix_obrigatorio') === '1' ? '1' : '0');
        $quer = post('pix_ativo') === '1';
        $tem = mp_token($pdo) !== '';
        config_set($pdo, 'pix_ativo', $quer && $tem ? '1' : '0');
        if ($quer && !$tem) flash('Cole o Access Token do Mercado Pago para ligar o Pix.', 'danger');
        elseif ($quer) flash('Pix ligado. Use “Testar conexão” para conferir.');
        else flash('Configuração do Pix salva (Pix desligado na loja).');
        go('catalogo.php#pagamento');
    } elseif (post('acao') === 'cartao_salvar') {
        $pct = function (string $campo, string $nome) {
            $t = trim(str_replace(',', '.', post($campo)));
            if ($t === '') return 0.0;
            if (!is_numeric($t) || (float)$t < 0 || (float)$t > 30) { flash($nome . ': use um número entre 0 e 30 (por exemplo 4,99).', 'danger'); go('catalogo.php#cartao'); }
            return round((float)$t, 2);
        };
        $acr = $pct('cartao_acrescimo', 'Acréscimo no cartão');
        config_set($pdo, 'cartao_parcelas', (string)max(1, min(12, (int)post('cartao_parcelas'))));
        $val = (int)post('cartao_validade'); if (!isset(CARTAO_VALIDADES[$val])) $val = 24;
        config_set($pdo, 'cartao_validade', (string)$val);
        config_set($pdo, 'cartao_debito', post('cartao_debito') === '1' ? '1' : '0');
        config_set($pdo, 'cartao_boleto', post('cartao_boleto') === '1' ? '1' : '0');
        config_set($pdo, 'cartao_acrescimo', (string)$acr);
        $quer = post('cartao_ativo') === '1'; $tem = mp_token($pdo) !== '';
        config_set($pdo, 'cartao_ativo', $quer && $tem ? '1' : '0');
        if ($quer && !$tem) flash('Cole o Access Token do Mercado Pago (no quadro do Pix, acima) para ligar o cartão.', 'danger');
        elseif ($quer) flash('Cartão ligado. A cliente já pode pagar com cartão na loja e no link de pagamento.');
        else flash('Configuração do cartão salva (cartão desligado na loja).');
        go('catalogo.php#cartao');
    } elseif (post('acao') === 'taxas_salvar') {
        foreach (['taxa_pix' => 'Taxa do Pix', 'taxa_cartao' => 'Taxa do cartão'] as $k => $nome) {
            $t = trim(str_replace(',', '.', post($k)));
            if ($t !== '' && (!is_numeric($t) || (float)$t < 0 || (float)$t > 30)) { flash($nome . ': use um número entre 0 e 30 (por exemplo 0,99).', 'danger'); go('catalogo.php#taxas'); }
            config_set($pdo, $k, (string)($t === '' ? 0 : round((float)$t, 2)));
        }
        config_set($pdo, 'taxas_fluxo', post('taxas_fluxo') === '1' ? '1' : '0');
        flash('Taxas salvas. Elas valem para os próximos pagamentos.'); go('catalogo.php#taxas');
    } elseif (post('acao') === 'cartao_sincronizar') {
        $r = cartao_sincronizar($pdo, 90, true);
        if ($r['ok']) flash('Conferido com o Mercado Pago: ' . $r['vistos'] . ' pagamento(s) da loja nos últimos 90 dias' . ($r['novos'] ? ', ' . $r['novos'] . ' registrado(s) agora' : '') . ($r['estornos'] ? ', ' . $r['estornos'] . ' devolvido(s) ou contestado(s)' : '') . '. Taxas e datas de liberação atualizadas.');
        else flash('Não consegui conferir com o Mercado Pago agora. Veja o último problema registrado no quadro do Pix.', 'danger');
        go('catalogo.php' . (preg_match('/^\d{4}-\d{2}$/', post('m')) ? '?m=' . post('m') : '') . '#taxas');
    } elseif (post('acao') === 'pix_testar') {
        $r = mp_testar($pdo); flash($r['msg'], $r['ok'] ? 'success' : 'danger'); go('catalogo.php#pagamento');
    } elseif (post('acao') === 'contas_cfg') {
        config_set($pdo, 'loja_contas', post('contas') === '1' ? '1' : '0');
        flash(post('contas') === '1' ? 'Contas de clientes ligadas: a loja mostra “Entrar” e “Criar conta” (continua dando para comprar sem conta).' : 'Contas de clientes desligadas: a loja deixa de oferecer login.'); go('catalogo.php#aba-contas');
    } elseif (post('acao') === 'conta_senha') {
        $cid = (int)post('id'); $q = $pdo->prepare('SELECT nome FROM loja_contas WHERE id=?'); $q->execute([$cid]); $nm = $q->fetchColumn();
        if ($nm === false) flash('Conta não encontrada.', 'danger');
        else {
            $alf = 'abcdefghjkmnpqrstuvwxyzACDEFGHJKLMNPQRTUVWXY346789'; $nova = '';   // sem letras/números parecidos (0 O 1 l I)
            for ($i = 0; $i < 8; $i++) $nova .= $alf[random_int(0, strlen($alf) - 1)];
            $pdo->prepare('UPDATE loja_contas SET senha=?, falhas=0, bloqueada_ate=NULL WHERE id=?')->execute([password_hash($nova, PASSWORD_DEFAULT), $cid]);
            $pdo->prepare('DELETE FROM loja_conta_lembrar WHERE conta_id=?')->execute([$cid]);
            flash('Nova senha de ' . $nm . ': ' . $nova . ' — anote e envie para a cliente (ela pode trocar em Minha conta). Esta senha não aparece de novo.');
        }
        go('catalogo.php#aba-contas');
    } elseif (post('acao') === 'conta_excluir') {
        $cid = (int)post('id');
        $pdo->prepare('UPDATE pedidos SET conta_id=NULL WHERE conta_id=?')->execute([$cid]);
        $pdo->prepare('DELETE FROM loja_contas WHERE id=?')->execute([$cid]);
        flash('Conta excluída. Os pedidos dela continuam em Pedidos.'); go('catalogo.php#aba-contas');
    } elseif (post('acao') === 'cupom_excluir') {
        $pdo->prepare('DELETE FROM loja_cupons WHERE id=?')->execute([(int)post('id')]);
        flash('Cupom excluído.'); go('catalogo.php#cupons');
    }
    go('catalogo.php');
}
$todos = $pdo->query('SELECT id, nome, descricao, valor_venda, foto, foto_credito, no_catalogo, preco_promo, promo_ate FROM produtos ORDER BY no_catalogo DESC, nome')->fetchAll();
$cE = loja_entrega_cfg($pdo);
$cupons = [];
try { $cupons = $pdo->query('SELECT * FROM loja_cupons ORDER BY ativo DESC, id DESC')->fetchAll(); } catch (Throwable) {}
$hoje = date('Y-m-d');
$contas = []; $contasOn = true;
try {
    $contasOn = contas_ligadas($pdo);
    $contas = $pdo->query('SELECT c.id, c.nome, c.telefone, c.email, c.ultimo_acesso, c.criado_em, (SELECT COUNT(*) FROM pedidos p WHERE p.conta_id = c.id) AS pedidos FROM loja_contas c ORDER BY c.id DESC LIMIT 300')->fetchAll();
} catch (Throwable) {}
$pushSup = wp_suporte(); $pushInsc = 0; $pushUlt = '';
try { $pushInsc = (int)$pdo->query('SELECT COUNT(*) FROM push_inscricoes')->fetchColumn(); $pushUlt = config_get($pdo, 'push_ultimo'); } catch (Throwable) {}
$mpc = mp_cfg($pdo); $mpTok = mp_token($pdo); $pixUlt = config_get($pdo, 'pix_ultimo');
$pixAguard = 0; $pixPagos = 0; $cfgCart = cartao_cfg($pdo); $cartAguard = 0; $cartPagos = 0;
try { $cartAguard = (int)$pdo->query("SELECT COUNT(*) FROM pedido_cartao WHERE status IN ('Aguardando','Em análise')")->fetchColumn(); $cartPagos = (int)$pdo->query("SELECT COUNT(*) FROM pedido_cartao WHERE status='Pago'")->fetchColumn(); } catch (Throwable) {}
// Controle de taxas: mês escolhido (?m=2026-12)
$mesTx = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['m'] ?? '')) ? $_GET['m'] : date('Y-m');
$iniTx = $mesTx . '-01'; $fimTx = date('Y-m-t', strtotime($iniTx));
$txRes = ['linhas' => [], 'total' => ['n' => 0, 'bruto' => 0, 'taxa' => 0, 'acrescimo' => 0, 'liquido' => 0, 'a_liberar' => 0, 'estimadas' => 0]]; $txUlt = []; $aLiberarTudo = 0.0;
try {
    $txRes = taxas_resumo($pdo, $iniTx, $fimTx);
    $q = $pdo->prepare("SELECT g.*, p.cliente_nome FROM pedido_pagamentos g JOIN pedidos p ON p.id = g.pedido_id WHERE g.data_pagamento BETWEEN ? AND ? AND (g.mp_pagamento IS NOT NULL OR g.mp_order IS NOT NULL OR g.taxa IS NOT NULL) ORDER BY g.data_pagamento DESC, g.id DESC LIMIT 12");
    $q->execute([$iniTx, $fimTx]); $txUlt = $q->fetchAll();
    $aLiberarTudo = (float)$pdo->query('SELECT COALESCE(SUM(COALESCE(liquido, valor + acrescimo - COALESCE(taxa, 0))), 0) FROM pedido_pagamentos WHERE estornado = 0 AND liberacao > CURDATE()')->fetchColumn();
} catch (Throwable) {}
$mesesTx = []; for ($i = 0; $i < 12; $i++) { $t = strtotime(date('Y-m-01') . " -$i months"); $mesesTx[date('Y-m', $t)] = ucfirst(['janeiro','fevereiro','março','abril','maio','junho','julho','agosto','setembro','outubro','novembro','dezembro'][(int)date('n', $t) - 1]) . ' de ' . date('Y', $t); }
$pctTxt = fn(float $v) => rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
try { $pixAguard = (int)$pdo->query("SELECT COUNT(*) FROM pedido_pix WHERE status='Aguardando'")->fetchColumn(); $pixPagos = (int)$pdo->query("SELECT COUNT(*) FROM pedido_pix WHERE status='Pago'")->fetchColumn(); } catch (Throwable) {}
$emPromo = array_filter($todos, fn($p) => preco_loja($p, $hoje)['de'] !== null);
$lista = array_values(array_filter($todos, fn($p) => (int)$p['no_catalogo'] === 1));
$loja = config_wa($pdo)['loja'];
$lojaAtiva = loja_ativa($pdo);
$zap = loja_whatsapp($pdo);
$link = loja_url();
$texto = "Catálogo $loja:\n" . implode("\n", array_map(fn($p) => '• ' . $p['nome'] . ' – ' . brl(preco_loja($p)['preco']), $lista));
$novos = 0;
try { $novos = (int)$pdo->query("SELECT COUNT(*) FROM pedidos WHERE origem='Site' AND status='Novo'")->fetchColumn(); } catch (Throwable) {}

page_start('Minha loja', 'catalogo');
?>
<h1 class="mb-2">Minha loja</h1>
<ul class="nav nav-tabs mb-3 flex-nowrap flex-lg-wrap lj-abas" id="abasLoja" role="tablist" aria-label="Seções da loja" style="overflow-x:auto;overflow-y:hidden;white-space:nowrap;scrollbar-width:thin">
  <li class="nav-item" role="presentation"><button class="nav-link active" id="tab-loja" data-bs-toggle="tab" data-bs-target="#aba-loja" type="button" role="tab" aria-controls="aba-loja" aria-selected="true"><i class="bi bi-shop" aria-hidden="true"></i> Loja<?php if ($novos): ?><span class="badge text-bg-danger ms-1" title="Pedidos novos do site"><?= $novos ?></span><?php endif; ?></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" id="tab-produtos" data-bs-toggle="tab" data-bs-target="#aba-produtos" type="button" role="tab" aria-controls="aba-produtos" aria-selected="false"><i class="bi bi-grid" aria-hidden="true"></i> Produtos<span class="badge text-bg-light border ms-1"><?= count($lista) ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" id="tab-entrega" data-bs-toggle="tab" data-bs-target="#aba-entrega" type="button" role="tab" aria-controls="aba-entrega" aria-selected="false"><i class="bi bi-truck" aria-hidden="true"></i> Entrega e frete</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" id="tab-promocoes" data-bs-toggle="tab" data-bs-target="#aba-promocoes" type="button" role="tab" aria-controls="aba-promocoes" aria-selected="false"><i class="bi bi-tags" aria-hidden="true"></i> Promoções<span class="badge text-bg-light border ms-1"><?= count($emPromo) ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" id="tab-pagamento" data-bs-toggle="tab" data-bs-target="#aba-pagamento" type="button" role="tab" aria-controls="aba-pagamento" aria-selected="false"><i class="bi bi-wallet2" aria-hidden="true"></i> Pagamento</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" id="tab-contas" data-bs-toggle="tab" data-bs-target="#aba-contas" type="button" role="tab" aria-controls="aba-contas" aria-selected="false"><i class="bi bi-people" aria-hidden="true"></i> Contas<span class="badge text-bg-light border ms-1"><?= count($contas) ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" id="tab-imagem" data-bs-toggle="tab" data-bs-target="#aba-imagem" type="button" role="tab" aria-controls="aba-imagem" aria-selected="false"><i class="bi bi-image" aria-hidden="true"></i> Imagem do catálogo</button></li>
</ul>
<div class="tab-content">

<div class="tab-pane fade show active" id="aba-loja" role="tabpanel" aria-labelledby="tab-loja" tabindex="0">
<section class="cardx mb-3" aria-labelledby="hLoja">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
    <h2 class="fs-5 fw-bold mb-0" id="hLoja"><i class="bi bi-shop" aria-hidden="true"></i> Área do cliente (loja online)
      <?= $lojaAtiva ? '<span class="badge text-bg-success ms-1">Ligada</span>' : '<span class="badge text-bg-secondary ms-1">Desligada</span>' ?></h2>
    <?php if ($novos): ?><a class="btn btn-sm btn-warning" href="pedidos.php"><i class="bi bi-bell" aria-hidden="true"></i> <?= $novos ?> pedido(s) novo(s) do site</a><?php endif; ?>
  </div>
  <p class="text-secondary small mb-3">Os produtos marcados como <b>Publicado</b> abaixo aparecem para o cliente, sem precisar de login. Ele escolhe, descreve a personalização ou envia a própria arte, informa nome, telefone e endereço, e o pedido chega aqui em <a href="pedidos.php">Pedidos</a>, com o selo “Site”. O cliente recebe um número para acompanhar o andamento.</p>
  <form method="post" class="row g-3 align-items-end">
    <?= csrf_field() ?><input type="hidden" name="acao" value="loja">
    <div class="col-12 col-md-4">
      <div class="form-check form-switch fs-6"><input class="form-check-input" type="checkbox" role="switch" id="lojaAtiva" name="ativa" value="1"<?= $lojaAtiva ? ' checked' : '' ?>><label class="form-check-label" for="lojaAtiva">Loja ligada para os clientes</label></div>
    </div>
    <div class="col-12 col-md-5"><label class="form-label mb-1" for="lojaZap">WhatsApp da loja (aparece para o cliente)</label>
      <input class="form-control" id="lojaZap" name="whatsapp" inputmode="tel" autocomplete="off" placeholder="(98) 91234-5678" value="<?= e($zap !== '' ? preg_replace('/^55/', '', $zap) : '') ?>"></div>
    <div class="col-12 col-md-3 d-none d-md-block"></div>
    <div class="col-12"><hr class="my-1"><div class="fw-bold">Informações que aparecem na loja (rodapé e perguntas frequentes)</div><div class="form-text">Deixe em branco o que não quiser mostrar. Nada aparece para o cliente se estiver vazio.</div></div>
    <div class="col-12 col-md-6"><label class="form-label mb-1" for="lojaEnd">Endereço</label><input class="form-control" id="lojaEnd" name="endereco" maxlength="200" autocomplete="off" placeholder="Rua, número, bairro, cidade" value="<?= e(config_get($pdo, 'loja_endereco')) ?>"></div>
    <div class="col-12 col-md-6"><label class="form-label mb-1" for="lojaHor">Horário de atendimento</label><input class="form-control" id="lojaHor" name="horario" maxlength="200" autocomplete="off" placeholder="Seg a sex 9h às 18h · Sáb 9h às 13h" value="<?= e(config_get($pdo, 'loja_horario')) ?>"></div>
    <div class="col-12 col-md-6"><label class="form-label mb-1" for="lojaIg">Instagram</label><input class="form-control" id="lojaIg" name="instagram" maxlength="80" autocomplete="off" placeholder="@rainhadospersonalizados" value="<?= e(config_get($pdo, 'loja_instagram')) ?>"></div>
    <div class="col-12 col-md-6"><label class="form-label mb-1" for="lojaPrazo">Prazo de produção</label><input class="form-control" id="lojaPrazo" name="prazo" maxlength="120" autocomplete="off" placeholder="Produção em 2 a 3 dias úteis" value="<?= e(config_get($pdo, 'loja_prazo')) ?>"></div>
    <div class="col-12 col-md-3"><button class="btn btn-primary w-100">Salvar</button></div>
  </form>
  <hr>
  <label class="form-label mb-1" for="lojaLink">Link da loja para enviar aos clientes</label>
  <input class="form-control mb-2" id="lojaLink" value="<?= e($link) ?>" readonly onfocus="this.select()">
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-outline-primary" type="button" id="btnCopiar"><i class="bi bi-clipboard" aria-hidden="true"></i> Copiar</button>
    <a class="btn btn-outline-primary" href="loja.php" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Abrir</a>
    <a class="btn btn-outline-success" href="<?= e(wa_link(null, "Conheça a $loja e faça seu pedido personalizado: $link")) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Divulgar</a>
  </div>
  <div class="small mt-3" id="pushInfo"><i class="bi bi-bell" aria-hidden="true"></i> <b>Avisos no celular do cliente (push):</b>
    <?php if ($pushSup): ?><span class="text-success">disponíveis neste servidor</span> · <?= $pushInsc ?> aparelho(s) inscrito(s) em pedidos<?= $pushUlt !== '' ? ' · último envio: ' . e($pushUlt) : '' ?>.
      <span class="text-secondary">O cliente ativa em “Acompanhar pedido” e recebe o aviso quando você muda o status ou envia a arte.</span>
    <?php else: ?><span class="text-danger">indisponíveis</span> <span class="text-secondary">(o PHP deste servidor precisa das extensões openssl e curl).</span><?php endif; ?></div>
  <div class="form-text" id="copiado" role="status"><?= $lojaAtiva ? '' : 'Enquanto estiver desligada, quem abrir o link verá um aviso de loja fechada.' ?></div>
</section>
<section class="cardx mb-3" id="privacidade" aria-labelledby="hPriv">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
    <h2 class="fs-5 fw-bold mb-0" id="hPriv"><i class="bi bi-shield-lock" aria-hidden="true"></i> Política de privacidade (LGPD)</h2>
    <a class="btn btn-outline-primary btn-sm" href="privacidade.php" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Ver a página</a>
  </div>
  <p class="small text-secondary">A loja mostra uma página explicando quais dados guarda, para quê e como a cliente pede para ver, corrigir ou apagar. O texto já vem pronto com o que o sistema faz; preencha quem é a responsável e o contato. <b>Vale uma leitura com o contador ou um advogado.</b></p>
  <form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="acao" value="privacidade">
    <div class="col-12 col-md-6"><label class="form-label mb-1" for="prRazao">Nome da empresa ou da responsável</label><input class="form-control" id="prRazao" name="razao" maxlength="120" placeholder="Rainha dos Personalizados (Maria da Silva)" value="<?= e(config_get($pdo, 'loja_razao')) ?>"></div>
    <div class="col-12 col-md-6"><label class="form-label mb-1" for="prDoc">CNPJ <span class="text-secondary fw-normal">(opcional)</span></label><input class="form-control" id="prDoc" name="doc" maxlength="30" inputmode="numeric" placeholder="00.000.000/0001-00" value="<?= e(config_get($pdo, 'loja_doc')) ?>"></div>
    <div class="col-12 col-md-6"><label class="form-label mb-1" for="prEmail">E-mail para pedidos sobre dados <span class="text-secondary fw-normal">(opcional: sem ele, vale o WhatsApp da loja)</span></label><input class="form-control" id="prEmail" name="priv_email" type="email" maxlength="120" value="<?= e(config_get($pdo, 'loja_priv_email')) ?>"></div>
    <div class="col-12"><label class="form-label mb-1" for="prExtra">Texto a mais <span class="text-secondary fw-normal">(opcional, aparece no fim da página)</span></label><textarea class="form-control" id="prExtra" name="priv_extra" rows="3" maxlength="2000"><?= e(config_get($pdo, 'loja_priv_extra')) ?></textarea></div>
    <div class="col-12 d-flex flex-wrap align-items-center gap-2"><button class="btn btn-primary"><i class="bi bi-check-lg" aria-hidden="true"></i> Salvar</button>
      <span class="small text-secondary"><?= config_get($pdo, 'loja_priv_data') ? 'Atualizada em ' . dt(config_get($pdo, 'loja_priv_data')) . '.' : 'A data de atualização muda quando você salva.' ?></span></div>
  </form>
</section>

</div>

<div class="tab-pane fade" id="aba-produtos" role="tabpanel" aria-labelledby="tab-produtos" tabindex="0">
<section class="mb-4" aria-labelledby="hPub">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h2 class="fs-5 fw-bold mb-0" id="hPub">Produtos <span class="text-secondary fw-normal fs-6">(<?= count($lista) ?> publicados de <?= count($todos) ?>)</span></h2>
    <div class="d-flex flex-wrap gap-2">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="todos"><button class="btn btn-sm btn-outline-secondary" name="publicado" value="1">Publicar todos</button>
        <button class="btn btn-sm btn-outline-secondary" name="publicado" value="0" onclick="return confirm('Retirar TODOS os produtos da loja?')">Retirar todos</button></form>
      <a class="btn btn-sm btn-outline-primary" href="produtos.php"><i class="bi bi-pencil" aria-hidden="true"></i> Editar produtos e fotos</a>
    </div>
  </div>
  <?php if (!$todos): ?><p class="text-secondary">Nenhum produto cadastrado ainda. Cadastre em <a href="produtos.php">Produtos</a>.</p><?php endif; ?>
  <div class="row g-2">
    <?php foreach ($todos as $p): $pub = (int)$p['no_catalogo'] === 1; ?>
      <div class="col-12 col-md-6 col-xl-4"><div class="cardx p-2 d-flex gap-2 align-items-center h-100<?= $pub ? '' : ' opacity-75' ?>">
        <div class="flex-shrink-0 rounded-3 overflow-hidden d-grid" style="width:72px;height:72px;background:var(--bg2);place-items:center;color:var(--pri)">
          <?php if ($p['foto']): ?><img src="arte.php?produto=<?= (int)$p['id'] ?>&mini=1&v=<?= e(substr($p['foto'], 0, 8)) ?>" alt="" loading="lazy" width="72" height="72" style="width:72px;height:72px;object-fit:cover"><?php else: ?><i class="bi bi-image fs-3 opacity-50" aria-hidden="true"></i><?php endif; ?>
        </div>
        <div class="min-w-0 flex-grow-1">
          <div class="fw-bold text-truncate"><?= e($p['nome']) ?></div>
          <?php $pl = preco_loja($p, $hoje); ?>
          <div class="small" style="color:var(--gold)"><?php if ($pl['de']): ?><s class="text-secondary"><?= brl($pl['de']) ?></s> <b><?= brl($pl['preco']) ?></b> <span class="badge text-bg-danger">Promoção<?= $pl['ate'] ? ' até ' . dt($pl['ate']) : '' ?></span><?php else: ?><?= brl($p['valor_venda']) ?><?php endif; ?><?php if (!$p['foto']): ?> <span class="badge text-bg-light border text-secondary">sem foto</span><?php endif; ?></div>
          <form method="post" class="form-check form-switch mt-1 mb-0"><?= csrf_field() ?><input type="hidden" name="acao" value="publicar"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="publicado" value="<?= $pub ? 0 : 1 ?>">
            <input class="form-check-input" type="checkbox" role="switch" id="pub<?= (int)$p['id'] ?>"<?= $pub ? ' checked' : '' ?> onchange="this.form.submit()">
            <label class="form-check-label small" for="pub<?= (int)$p['id'] ?>"><?= $pub ? 'Publicado' : 'Oculto' ?><span class="visually-hidden"> — <?= e($p['nome']) ?></span></label></form>
          <button type="button" class="btn btn-sm btn-outline-primary mt-1" data-bs-toggle="modal" data-bs-target="#mPromo" data-json="<?= js(['id' => (int)$p['id'], 'preco_promo' => $pl['de'] ? $pl['preco'] : '', 'promo_ate' => $pl['de'] ? ($pl['ate'] ?? '') : '', 'nome' => $p['nome'], 'normal' => brl($p['valor_venda'])]) ?>"><i class="bi bi-tag" aria-hidden="true"></i> Promoção<span class="visually-hidden"> de <?= e($p['nome']) ?></span></button>
        </div>
      </div></div>
    <?php endforeach; ?>
  </div>
</section>

<div class="modal fade" id="mPromo" tabindex="-1" aria-labelledby="mPromoT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content">
  <?= csrf_field() ?><input type="hidden" name="acao" value="promo"><input type="hidden" name="id">
  <div class="modal-header"><h2 class="modal-title fs-5" id="mPromoT">Promoção do produto</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
  <div class="modal-body">
    <p class="mb-2"><b id="promoNome"></b><br><span class="text-secondary small">Preço normal: <span id="promoNormal"></span></span></p>
    <div class="mb-3"><label class="form-label" for="promoPreco">Preço promocional (R$)</label><input class="form-control" id="promoPreco" name="preco_promo" type="number" min="0" step="0.01" inputmode="decimal" aria-describedby="promoAj"><div class="form-text" id="promoAj">Precisa ser menor que o preço normal. Deixe vazio para encerrar a promoção.</div></div>
    <div><label class="form-label" for="promoAte">Promoção vale até (opcional)</label><input class="form-control" id="promoAte" name="promo_ate" type="date"></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Salvar promoção</button></div>
</form></div></div>
<script>
document.getElementById('mPromo').addEventListener('show.bs.modal', ev => {
  const j = ev.relatedTarget && ev.relatedTarget.dataset.json; if (!j) return; const d = JSON.parse(j);
  document.getElementById('promoNome').textContent = d.nome; document.getElementById('promoNormal').textContent = d.normal;
});
</script>

</div>

<div class="tab-pane fade" id="aba-entrega" role="tabpanel" aria-labelledby="tab-entrega" tabindex="0">
<section class="cardx mb-3" id="entrega" aria-labelledby="hEnt">
  <h2 class="fs-5 fw-bold mb-1" id="hEnt"><i class="bi bi-truck" aria-hidden="true"></i> Entrega e frete</h2>
  <p class="text-secondary small mb-3">O cliente escolhe, ao finalizar, entre <b>retirar na loja</b> e <b>delivery</b>. O frete é somado ao total e vira uma linha no pedido (“Frete (delivery)”). O endereço só é pedido no delivery.</p>
  <form method="post" class="row g-3">
    <?= csrf_field() ?><input type="hidden" name="acao" value="entrega">
    <div class="col-12 col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="eRet" name="retirada" value="1"<?= $cE['retirada'] ? ' checked' : '' ?>><label class="form-check-label" for="eRet">Retirada na loja</label></div>
      <label class="form-label small mt-2 mb-1" for="eRetInfo">Onde e quando retirar (aparece para o cliente)</label><textarea class="form-control" id="eRetInfo" name="info_retirada" rows="2" maxlength="300" placeholder="Ex.: Rua das Flores, 100, Centro. Seg a sáb, 9h às 18h."><?= e($cE['info_retirada']) ?></textarea></div>
    <div class="col-12 col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="eDel" name="delivery" value="1"<?= $cE['delivery'] ? ' checked' : '' ?>><label class="form-check-label" for="eDel">Delivery (entrega no endereço do cliente)</label></div>
      <div class="row g-2 mt-1">
        <div class="col-6"><label class="form-label small mb-1" for="eFrete">Frete (R$)</label><input class="form-control" id="eFrete" name="frete" type="number" min="0" step="0.01" inputmode="decimal" value="<?= e(number_format($cE['frete'], 2, '.', '')) ?>"></div>
        <div class="col-6"><label class="form-label small mb-1" for="eGratis">Frete grátis a partir de (R$)</label><input class="form-control" id="eGratis" name="frete_gratis" type="number" min="0" step="0.01" inputmode="decimal" value="<?= e(number_format($cE['gratis'], 2, '.', '')) ?>" aria-describedby="eGratisAj"></div>
      </div><div class="form-text" id="eGratisAj">Deixe 0,00 para não ter frete grátis. O valor conta depois do desconto do cupom.</div>
      <label class="form-label small mt-2 mb-1" for="eDelInfo">Aviso sobre o delivery (bairros atendidos, prazo…)</label><textarea class="form-control" id="eDelInfo" name="info_delivery" rows="2" maxlength="300" placeholder="Ex.: Entregamos em São Luís e Raposa. Prazo combinado pelo WhatsApp."><?= e($cE['info_delivery']) ?></textarea></div>
    <div class="col-12"><button class="btn btn-primary">Salvar entrega</button></div>
  </form>
</section>

</div>

<div class="tab-pane fade" id="aba-promocoes" role="tabpanel" aria-labelledby="tab-promocoes" tabindex="0">
<section class="cardx mb-3" id="promocoes" aria-labelledby="hPromo">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
    <h2 class="fs-5 fw-bold mb-0" id="hPromo"><i class="bi bi-tags" aria-hidden="true"></i> Promoções <span class="text-secondary fw-normal fs-6">(<?= count($emPromo) ?> em promoção agora)</span></h2>
    <?php if ($emPromo): ?><form method="post" onsubmit="return confirm('Encerrar TODAS as promoções?')"><?= csrf_field() ?><input type="hidden" name="acao" value="promo_limpar"><button class="btn btn-sm btn-outline-danger">Encerrar todas</button></form><?php endif; ?>
  </div>
  <p class="text-secondary small">A promoção muda só o preço na <b>loja online</b> (aparece “de R$ X por R$ Y” e a etiqueta de desconto). Ela acaba sozinha na data final. Para promoção em um produto, use o botão <b>Promoção</b> no produto, mais abaixo.</p>
  <form method="post" class="row g-2 align-items-end">
    <?= csrf_field() ?><input type="hidden" name="acao" value="promo_todos">
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="ptPct">Promoção em todos os publicados (%)</label><input class="form-control" id="ptPct" name="percentual" type="number" min="1" max="90" step="0.5" inputmode="decimal" required placeholder="Ex.: 15"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="ptAte">Até o dia (opcional)</label><input class="form-control" id="ptAte" name="promo_ate" type="date" min="<?= e($hoje) ?>"></div>
    <div class="col-12 col-md-3"><button class="btn btn-outline-primary w-100" onclick="return confirm('Aplicar esta promoção em todos os produtos publicados? Isso troca as promoções que já existem.')">Aplicar em todos</button></div>
  </form>
</section>

<section class="cardx mb-3" id="cupons" aria-labelledby="hCup">
  <h2 class="fs-5 fw-bold mb-1" id="hCup"><i class="bi bi-ticket-perforated" aria-hidden="true"></i> Cupons de desconto</h2>
  <p class="text-secondary small">O cliente digita o código ao finalizar o pedido. O desconto vale sobre os produtos (não sobre o frete) e é somado ao pedido. Ex.: <b>BEMVINDA</b> com 10%.</p>
  <form method="post" class="row g-2 align-items-end mb-3">
    <?= csrf_field() ?><input type="hidden" name="acao" value="cupom_salvar">
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="cCod">Código</label><input class="form-control text-uppercase" id="cCod" name="codigo" maxlength="30" required autocomplete="off" placeholder="BEMVINDA"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="cTipo">Tipo</label><select class="form-select" id="cTipo" name="tipo"><option value="percent">Porcentagem (%)</option><option value="valor">Valor fixo (R$)</option></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="cVal">Desconto</label><input class="form-control" id="cVal" name="valor" type="number" min="0.01" step="0.01" inputmode="decimal" required></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="cMin">Pedido mínimo (R$)</label><input class="form-control" id="cMin" name="minimo" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0,00"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="cAte">Vale até</label><input class="form-control" id="cAte" name="valido_ate" type="date" min="<?= e($hoje) ?>"></div>
    <div class="col-6 col-md-1"><label class="form-label small mb-1" for="cLim">Usos</label><input class="form-control" id="cLim" name="limite" type="number" min="1" step="1" inputmode="numeric" placeholder="∞" aria-describedby="cLimAj"></div>
    <div class="col-12"><button class="btn btn-primary">Criar cupom</button> <span class="form-text" id="cLimAj">“Usos” em branco = sem limite.</span></div>
  </form>
  <?php if ($cupons): ?>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Cupom</th><th>Regras</th><th>Situação</th><th class="text-end"><span class="visually-hidden">Ações</span></th></tr></thead>
    <tbody>
    <?php foreach ($cupons as $c): $venc = $c['valido_ate'] && $c['valido_ate'] < $hoje; $esg = $c['limite'] !== null && (int)$c['usos'] >= (int)$c['limite']; ?>
      <tr>
        <td><b><?= e($c['codigo']) ?></b><div class="fw-bold" style="color:var(--gold)"><?= $c['tipo'] === 'percent' ? rtrim(rtrim(number_format((float)$c['valor'], 2, ',', ''), '0'), ',') . '% de desconto' : brl($c['valor']) . ' de desconto' ?></div></td>
        <td class="small text-secondary">
          <?= $c['minimo'] > 0 ? 'Pedido mínimo ' . brl($c['minimo']) : 'Sem pedido mínimo' ?><br>
          <?= $c['valido_ate'] ? 'Vale até ' . dt($c['valido_ate']) : 'Sem prazo' ?><br>
          Usado <?= (int)$c['usos'] ?><?= $c['limite'] !== null ? ' de ' . (int)$c['limite'] : '' ?> vez(es)
        </td>
        <td><?php if ($venc): ?><span class="badge text-bg-secondary">Vencido</span><?php elseif ($esg): ?><span class="badge text-bg-secondary">Esgotado</span><?php elseif ($c['ativo']): ?><span class="badge text-bg-success">Valendo</span><?php else: ?><span class="badge text-bg-light border text-secondary">Desligado</span><?php endif; ?></td>
        <td class="text-end">
          <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="acao" value="cupom_ativo"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="ativo" value="<?= $c['ativo'] ? 0 : 1 ?>"><button class="btn btn-sm btn-outline-secondary"><?= $c['ativo'] ? 'Desligar' : 'Ligar' ?><span class="visually-hidden"> o cupom <?= e($c['codigo']) ?></span></button></form>
          <form method="post" class="d-inline" onsubmit="return confirm('Excluir o cupom <?= e($c['codigo']) ?>?')"><?= csrf_field() ?><input type="hidden" name="acao" value="cupom_excluir"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm btn-icon" aria-label="Excluir o cupom <?= e($c['codigo']) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php else: ?><p class="text-secondary small mb-0">Nenhum cupom criado ainda.</p><?php endif; ?>
</section>

</div>

<div class="tab-pane fade" id="aba-pagamento" role="tabpanel" aria-labelledby="tab-pagamento" tabindex="0">
<section class="cardx mb-3" id="pagamento" aria-labelledby="hPag">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
    <h2 class="fs-5 fw-bold mb-0" id="hPag"><img src="assets/pix.svg" alt="" width="22" height="22" class="align-text-bottom"> Pagamento por Pix <span class="text-secondary fw-normal fs-6">(Mercado Pago <img src="assets/mercadopago.svg" alt="" width="22" height="22" class="align-text-bottom">)</span>
      <?php if ($mpc['pronto']): ?><span class="badge text-bg-success ms-1">Ligado</span><?php elseif (!$mpc['curl']): ?><span class="badge text-bg-danger ms-1">cURL desligado no servidor</span><?php elseif (!$mpc['token']): ?><span class="badge text-bg-warning ms-1">Falta o Access Token</span><?php else: ?><span class="badge text-bg-secondary ms-1">Desligado</span><?php endif; ?></h2>
    <?php if ($pixAguard || $pixPagos): ?><span class="small text-secondary"><?= $pixPagos ?> Pix pago(s) · <?= $pixAguard ?> aguardando</span><?php endif; ?>
  </div>
  <p class="text-secondary small mb-3">Com o Pix ligado, o cliente pode escolher <b>pagar agora</b> ao finalizar o pedido: aparece o QR Code e o “copia e cola”, e o pagamento é confirmado sozinho (o pedido ganha o selo <b>Pago</b> e o valor entra nos pagamentos do pedido). O dinheiro cai direto na sua conta do Mercado Pago. Se o cliente preferir, ele ainda pode combinar o pagamento depois.</p>
  <form method="post" class="row g-3">
    <?= csrf_field() ?><input type="hidden" name="acao" value="pix_salvar">
    <div class="col-12 col-md-6">
      <label class="form-label mb-1" for="mpToken">Access Token de produção do Mercado Pago</label>
      <input class="form-control" id="mpToken" name="mp_token" type="password" autocomplete="new-password" spellcheck="false" placeholder="<?= $mpTok !== '' ? 'Já salvo (termina em ' . e(substr($mpTok, -4)) . '). Cole outro só para trocar.' : 'APP_USR-...' ?>">
      <div class="form-text">No painel do Mercado Pago: Suas integrações → sua aplicação → Credenciais de produção → Access Token. Fica guardado só no banco deste sistema e nunca aparece na tela. Para testes, use o Access Token de teste. O mesmo Access Token vale para o Pix e para o cartão.</div>
      <?php if ($mpTok !== ''): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="mpRem" name="mp_remover" value="1"><label class="form-check-label small" for="mpRem">Remover o Access Token e desligar o Pix e o cartão</label></div><?php endif; ?>
    </div>
    <div class="col-12 col-md-6">
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="pixAtivo" name="pix_ativo" value="1"<?= $mpc['ativo'] ? ' checked' : '' ?>><label class="form-check-label" for="pixAtivo">Oferecer Pix na loja</label></div>
      <div class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" role="switch" id="pixObr" name="pix_obrigatorio" value="1"<?= $mpc['obrigatorio'] ? ' checked' : '' ?>><label class="form-check-label" for="pixObr">Exigir pagamento na hora (Pix ou cartão)</label></div>
      <div class="form-text">Se ligado, o cliente só finaliza pagando com Pix ou cartão (o que estiver ligado). Pedidos com item “a combinar” (sem preço) continuam sendo combinados depois.</div>
      <label class="form-label small mt-2 mb-1" for="pixVal">O Pix vale por</label>
      <select class="form-select" id="pixVal" name="pix_validade" style="max-width:220px"><?php foreach (PIX_VALIDADES as $m => $rot): ?><option value="<?= $m ?>"<?= $mpc['validade'] === $m ? ' selected' : '' ?>><?= e($rot) ?></option><?php endforeach; ?></select>
    </div>
    <div class="col-12 d-flex flex-wrap gap-2"><button class="btn btn-primary">Salvar Pix</button></div>
  </form>
  <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="acao" value="pix_testar"><button class="btn btn-outline-primary btn-sm"<?= $mpc['token'] ? '' : ' disabled' ?>><i class="bi bi-plug" aria-hidden="true"></i> Testar conexão com o Mercado Pago</button></form>
  <?php if ($pixUlt !== ''): ?><div class="small mt-3 text-secondary"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <b>Último problema registrado:</b> <?= e($pixUlt) ?></div><?php endif; ?>
  <details class="small mt-3"><summary>Aviso automático de pagamento (opcional)</summary>
    <p class="text-secondary mt-2 mb-1">Sem configurar nada, o sistema já confere o Pix sozinho: quando o cliente olha o pedido e quando você abre <a href="pedidos.php">Pedidos</a>. Em hospedagem que aceita chamadas externas, você pode pedir ao Mercado Pago para avisar na hora: no painel, em Webhooks, use o evento <b>Order</b> e este endereço (precisa ser HTTPS):</p>
    <code class="user-select-all"><?= e(loja_url('mp_webhook.php')) ?></code>
    <p class="text-secondary mt-2 mb-0">Hospedagens gratuitas como o InfinityFree bloqueiam esse tipo de aviso. Nelas, use só a conferência automática.</p>
  </details>
</section>

<section class="cardx mb-3" id="cartao" aria-labelledby="hCart">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
    <h2 class="fs-5 fw-bold mb-0" id="hCart"><i class="bi bi-credit-card-2-front" aria-hidden="true"></i> Cartão de crédito e débito <span class="text-secondary fw-normal fs-6">(Mercado Pago Checkout Pro <img src="assets/mercadopago.svg" alt="" width="22" height="22" class="align-text-bottom">)</span>
      <?php if ($cfgCart['pronto']): ?><span class="badge text-bg-success ms-1">Ligado</span><?php elseif (!$cfgCart['curl']): ?><span class="badge text-bg-danger ms-1">cURL desligado no servidor</span><?php elseif (!$cfgCart['token']): ?><span class="badge text-bg-warning ms-1">Falta o Access Token</span><?php else: ?><span class="badge text-bg-secondary ms-1">Desligado</span><?php endif; ?></h2>
    <?php if ($cartAguard || $cartPagos): ?><span class="small text-secondary"><?= $cartPagos ?> pago(s) · <?= $cartAguard ?> aguardando</span><?php endif; ?>
  </div>
  <p class="text-secondary small mb-3">A cliente toca em <b>Pagar com cartão</b> (na loja, no acompanhamento ou no link de pagamento), paga na página segura do Mercado Pago e volta para a loja com a confirmação. <b>Os dados do cartão nunca passam por este sistema.</b> Se ela fechar a página antes de voltar, o sistema confere sozinho quando você abre <a href="pedidos.php">Pedidos</a>. Funciona no InfinityFree: não precisa do aviso automático.</p>
  <form method="post" class="row g-3">
    <?= csrf_field() ?><input type="hidden" name="acao" value="cartao_salvar">
    <div class="col-12 col-md-6">
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="cartAtivo" name="cartao_ativo" value="1"<?= $cfgCart['ativo'] ? ' checked' : '' ?>><label class="form-check-label" for="cartAtivo">Oferecer cartão na loja e nos links de pagamento</label></div>
      <div class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" role="switch" id="cartDeb" name="cartao_debito" value="1"<?= $cfgCart['debito'] ? ' checked' : '' ?>><label class="form-check-label" for="cartDeb">Aceitar cartão de débito</label></div>
      <div class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" role="switch" id="cartBol" name="cartao_boleto" value="1"<?= $cfgCart['boleto'] ? ' checked' : '' ?>><label class="form-check-label" for="cartBol">Aceitar boleto</label></div>
      <div class="form-text">O boleto pode levar até 3 dias úteis para compensar: até lá o pedido fica “em análise”. O saldo da conta Mercado Pago da cliente sempre aparece como opção (o Mercado Pago não deixa tirar).</div>
      <label class="form-label small mt-3 mb-1" for="cartVal">O link de pagamento vale por</label>
      <select class="form-select" id="cartVal" name="cartao_validade" style="max-width:220px"><?php foreach (CARTAO_VALIDADES as $h => $rot): ?><option value="<?= $h ?>"<?= $cfgCart['validade'] === $h ? ' selected' : '' ?>><?= e($rot) ?></option><?php endforeach; ?></select>
    </div>
    <div class="col-12 col-md-6">
      <label class="form-label mb-1" for="cartParc">Parcelar no crédito em até</label>
      <select class="form-select" id="cartParc" name="cartao_parcelas" style="max-width:220px"><?php for ($i = 1; $i <= 12; $i++): ?><option value="<?= $i ?>"<?= $cfgCart['parcelas'] === $i ? ' selected' : '' ?>><?= $i === 1 ? 'Só à vista (1x)' : $i . 'x' ?></option><?php endfor; ?></select>
      <div class="form-text">Os juros do parcelamento seguem o que está configurado na sua conta do Mercado Pago (por padrão, quem parcela paga os juros). Se você oferecer parcelas sem juros por lá, a taxa fica com você.</div>
      <label class="form-label mt-3 mb-1" for="cartAcr">Acréscimo no cartão (%) <span class="text-secondary fw-normal">opcional</span></label>
      <div class="input-group" style="max-width:220px"><input class="form-control" id="cartAcr" name="cartao_acrescimo" inputmode="decimal" placeholder="0" value="<?= $cfgCart['acrescimo'] > 0 ? e($pctTxt($cfgCart['acrescimo'])) : '' ?>"><span class="input-group-text">%</span></div>
      <div class="form-text">Repassa a taxa do cartão para a cliente: um pedido de R$ 100,00 com 5% fica R$ 105,00 no cartão (o Pix continua R$ 100,00). A lei permite preço diferente por forma de pagamento (Lei 13.455/2017), desde que a cliente veja o valor antes de pagar: o sistema mostra o valor com acréscimo antes de ela ir para o Mercado Pago.</div>
    </div>
    <div class="col-12"><button class="btn btn-primary">Salvar cartão</button></div>
  </form>
</section>

<section class="cardx mb-3" id="taxas" aria-labelledby="hTaxas">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h2 class="fs-5 fw-bold mb-0" id="hTaxas"><i class="bi bi-percent" aria-hidden="true"></i> Taxas e recebimentos</h2>
    <form method="get" action="catalogo.php#taxas" class="d-flex gap-2 align-items-center"><label class="visually-hidden" for="txMes">Mês</label>
      <select class="form-select form-select-sm" id="txMes" name="m" onchange="this.form.action='catalogo.php#taxas';this.form.submit()"><?php foreach ($mesesTx as $k => $rot): ?><option value="<?= $k ?>"<?= $k === $mesTx ? ' selected' : '' ?>><?= e($rot) ?></option><?php endforeach; ?></select></form>
  </div>
  <p class="text-secondary small mb-3">Pagamentos pela loja (Pix e cartão) e os que você registrou com taxa (ex.: maquininha). A taxa do cartão vem do Mercado Pago; a do Pix é calculada pela % abaixo.</p>
  <?php $tt = $txRes['total']; ?>
  <div class="totais-linha">
    <div class="total-chip">Recebido<b><?= brl($tt['bruto']) ?></b></div>
    <div class="total-chip">Taxas<b class="text-danger"><?= brl($tt['taxa']) ?></b></div>
    <div class="total-chip">Líquido<b class="text-success"><?= brl($tt['liquido']) ?></b></div>
    <div class="total-chip" title="Dinheiro de cartão que o Mercado Pago ainda vai liberar (todos os meses)">A liberar<b><?= brl($aLiberarTudo) ?></b></div>
    <?php if ($tt['acrescimo'] > 0): ?><div class="total-chip" title="Acréscimo pago pelas clientes no cartão">Acréscimos<b><?= brl($tt['acrescimo']) ?></b></div><?php endif; ?>
  </div>
  <?php if ($txRes['linhas']): ?>
  <div class="table-responsive"><table class="table table-sm align-middle small mb-2">
    <thead><tr><th scope="col">Forma</th><th scope="col" class="text-end">Qtd.</th><th scope="col" class="text-end">Recebido</th><th scope="col" class="text-end">Taxa</th><th scope="col" class="text-end">% média</th><th scope="col" class="text-end">Líquido</th></tr></thead>
    <tbody><?php foreach ($txRes['linhas'] as $l): ?><tr><td><?= e($l['forma']) ?><?= (int)$l['estimadas'] > 0 ? ' <span class="text-secondary" title="Taxa estimada pela % configurada">*</span>' : '' ?></td><td class="text-end"><?= (int)$l['n'] ?></td><td class="text-end"><?= brl($l['bruto']) ?></td><td class="text-end text-danger"><?= brl($l['taxa']) ?></td><td class="text-end"><?= (float)$l['bruto'] > 0 ? e($pctTxt((float)$l['taxa'] / (float)$l['bruto'] * 100)) . '%' : '–' ?></td><td class="text-end"><?= brl($l['liquido']) ?></td></tr><?php endforeach; ?></tbody>
  </table></div>
  <?php if ($tt['estimadas'] > 0): ?><p class="small text-secondary mb-2">* Taxa estimada pela % configurada (o Mercado Pago não informou o valor exato).</p><?php endif; ?>
  <details class="small mb-3"><summary>Últimos pagamentos do mês</summary>
    <ul class="list-unstyled mt-2 mb-0"><?php foreach ($txUlt as $g): ?><li class="d-flex flex-wrap justify-content-between gap-2 py-1 border-bottom"><span><?= dt($g['data_pagamento']) ?> · <a href="pedidos.php#ped-<?= (int)$g['pedido_id'] ?>">Pedido #<?= (int)$g['pedido_id'] ?></a> · <?= e($g['cliente_nome']) ?> · <?= e($g['forma']) ?><?= (int)$g['estornado'] ? ' <span class="selo selo-neutro">devolvido</span>' : '' ?></span>
      <span><?= brl((float)$g['valor'] + (float)$g['acrescimo']) ?><?= $g['taxa'] !== null ? ' · taxa ' . brl($g['taxa']) : '' ?><?= $g['liberacao'] ? ($g['liberacao'] > date('Y-m-d') ? ' · libera ' . dt($g['liberacao']) : ' · liberado') : '' ?></span></li><?php endforeach; ?></ul>
  </details>
  <?php else: ?><p class="text-secondary small">Nenhum pagamento com taxa neste mês.</p><?php endif; ?>
  <form method="post" class="row g-3 align-items-end">
    <?= csrf_field() ?><input type="hidden" name="acao" value="taxas_salvar">
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="txPix">Taxa do Pix (%)</label><div class="input-group"><input class="form-control" id="txPix" name="taxa_pix" inputmode="decimal" placeholder="0" value="<?= $cfgCart['taxa_pix'] > 0 ? e($pctTxt($cfgCart['taxa_pix'])) : '' ?>"><span class="input-group-text">%</span></div></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="txCart">Taxa do cartão (%)</label><div class="input-group"><input class="form-control" id="txCart" name="taxa_cartao" inputmode="decimal" placeholder="0" value="<?= $cfgCart['taxa_cartao'] > 0 ? e($pctTxt($cfgCart['taxa_cartao'])) : '' ?>"><span class="input-group-text">%</span></div></div>
    <div class="col-12 col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="txFluxo" name="taxas_fluxo" value="1"<?= $cfgCart['taxas_fluxo'] ? ' checked' : '' ?>><label class="form-check-label" for="txFluxo">Mostrar as taxas como saída no Fluxo de caixa</label></div></div>
    <div class="col-12"><div class="form-text mt-0">Confira as suas taxas no painel do Mercado Pago. A taxa do cartão aqui só é usada se o Mercado Pago não informar o valor exato do pagamento.</div></div>
    <div class="col-12 d-flex flex-wrap gap-2"><button class="btn btn-primary">Salvar taxas</button></div>
  </form>
  <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="acao" value="cartao_sincronizar"><input type="hidden" name="m" value="<?= e($mesTx) ?>"><button class="btn btn-outline-primary btn-sm"<?= $mpc['token'] ? '' : ' disabled' ?>><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Conferir pagamentos com o Mercado Pago (90 dias)</button><div class="form-text">Registra pagamentos com cartão de clientes que não voltaram para a loja, atualiza taxas e liberação e mostra devoluções e contestações.</div></form>
</section>

</div>

<div class="tab-pane fade" id="aba-contas" role="tabpanel" aria-labelledby="tab-contas" tabindex="0">
<section class="cardx mb-3" id="contas" aria-labelledby="hContas">
  <h2 class="fs-5 fw-bold mb-1" id="hContas"><i class="bi bi-people" aria-hidden="true"></i> Contas de clientes <span class="text-secondary fw-normal fs-6">(login opcional)</span></h2>
  <p class="text-secondary small">O cliente pode criar uma conta na loja para não digitar nome, telefone, e-mail e endereço de novo. <b>Quem não quer conta continua comprando normalmente, sem login.</b> Com a conta, ele também vê todos os pedidos dele em “Acompanhar pedido” sem digitar o telefone.</p>
  <form method="post" class="d-flex flex-wrap align-items-center gap-3">
    <?= csrf_field() ?><input type="hidden" name="acao" value="contas_cfg">
    <div class="form-check form-switch fs-6 mb-0"><input class="form-check-input" type="checkbox" role="switch" id="contasOn" name="contas" value="1"<?= $contasOn ? ' checked' : '' ?>><label class="form-check-label" for="contasOn">Oferecer contas de clientes na loja</label></div>
    <button class="btn btn-primary btn-sm">Salvar</button>
  </form>
</section>
<section class="cardx mb-3" aria-labelledby="hContasLista">
  <h2 class="fs-6 fw-bold" id="hContasLista">Contas criadas (<?= count($contas) ?>)</h2>
  <?php if (!$contas): ?><p class="text-secondary small mb-0">Ainda não há contas. Elas aparecem aqui quando os clientes criarem.</p><?php else: ?>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Cliente</th><th>Contato</th><th class="text-center">Pedidos</th><th>Último acesso</th><th class="text-end"><span class="visually-hidden">Ações</span></th></tr></thead>
    <tbody>
    <?php foreach ($contas as $c): ?>
      <tr>
        <td><b><?= e($c['nome']) ?></b><div class="small text-secondary">desde <?= dt(substr((string)$c['criado_em'], 0, 10)) ?></div></td>
        <td class="small"><?= e($c['telefone']) ?><br><span class="text-secondary"><?= e($c['email']) ?></span></td>
        <td class="text-center"><?= (int)$c['pedidos'] ?></td>
        <td class="small text-secondary"><?= $c['ultimo_acesso'] ? e(date('d/m/Y H:i', strtotime((string)$c['ultimo_acesso']))) : '—' ?></td>
        <td class="text-end text-nowrap">
          <form method="post" class="d-inline" onsubmit="return confirm('Criar uma nova senha para <?= e(addslashes($c['nome'])) ?>? A senha antiga deixa de valer.')"><?= csrf_field() ?><input type="hidden" name="acao" value="conta_senha"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm btn-outline-secondary" title="Para quando a cliente esqueceu a senha"><i class="bi bi-key" aria-hidden="true"></i> Nova senha<span class="visually-hidden"> de <?= e($c['nome']) ?></span></button></form>
          <form method="post" class="d-inline" onsubmit="return confirm('Excluir a conta de <?= e(addslashes($c['nome'])) ?>? Os pedidos dela continuam em Pedidos.')"><?= csrf_field() ?><input type="hidden" name="acao" value="conta_excluir"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm btn-icon" aria-label="Excluir a conta de <?= e($c['nome']) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <div class="form-text mt-2">Não há recuperação de senha por e-mail. Se a cliente esquecer, use “Nova senha”: o sistema cria uma senha temporária que aparece uma vez na tela, e você envia para ela.</div>
  <?php endif; ?>
</section>
</div>

<div class="tab-pane fade" id="aba-imagem" role="tabpanel" aria-labelledby="tab-imagem" tabindex="0">
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
  <h2 class="fs-5 fw-bold mb-0" id="hImg">Imagem do catálogo <span class="text-secondary fw-normal fs-6">(para WhatsApp ou impressão)</span></h2>
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-primary" id="btnBaixar"><i class="bi bi-image" aria-hidden="true"></i> Baixar imagem</button>
    <button class="btn btn-outline-primary" onclick="print()"><i class="bi bi-printer" aria-hidden="true"></i> Imprimir / PDF</button>
    <a class="btn btn-outline-success" href="<?= e(wa_link(null, $texto)) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> Lista em texto</a>
  </div>
</div>
<div class="alert alert-info" id="dica" role="status" hidden></div>
<script>
document.getElementById('btnCopiar').onclick = async () => {
  const campo = document.getElementById('lojaLink'), aviso = document.getElementById('copiado');
  try { await navigator.clipboard.writeText(campo.value); aviso.textContent = 'Link copiado!'; }
  catch (e) { campo.select(); document.execCommand('copy'); aviso.textContent = 'Link copiado!'; }
};
</script>
<?php if (!$lista): ?>
  <p class="text-secondary">Nenhum produto publicado. Ligue o botão “Publicado” em um ou mais produtos acima.</p>
<?php else: ?>
<div id="folha" class="bg-white p-3 rounded-4">
  <div class="brand mb-3"><i class="bi bi-gem" aria-hidden="true"></i><div><b>Rainha</b><small>DOS PERSONALIZADOS</small></div></div>
  <div class="row g-3">
    <?php foreach ($lista as $p): ?>
      <div class="col-6 col-md-4"><div class="cardx h-100 p-2">
        <div class="ratio ratio-1x1 mb-2 rounded-3 overflow-hidden" style="background:var(--bg2)">
          <?php if ($p['foto']): ?><img src="arte.php?produto=<?= (int)$p['id'] ?>&v=<?= e(substr($p['foto'], 0, 8)) ?>" alt="<?= e($p['nome']) ?>" style="object-fit:cover" loading="lazy">
          <?php else: ?><div class="d-grid place-items-center text-secondary" style="place-items:center"><i class="bi bi-image fs-1" aria-hidden="true"></i></div><?php endif; ?>
        </div>
        <div class="fw-bold"><?= e($p['nome']) ?></div>
        <?php if ($p['descricao']): ?><div class="small text-secondary"><?= e($p['descricao']) ?></div><?php endif; ?>
        <div class="fw-bold mt-1" style="color:var(--gold)"><?= brl($p['valor_venda']) ?></div>
      </div></div>
    <?php endforeach; ?>
  </div>
  <?php $creditos = array_filter($lista, fn($p) => $p['foto'] && $p['foto_credito']); if ($creditos): ?>
    <div class="text-secondary mt-3" style="font-size:.7rem"><b>Créditos das fotos:</b>
      <?php foreach ($creditos as $p): ?><div><?= e($p['nome']) ?>: <?= e($p['foto_credito']) ?></div><?php endforeach; ?></div>
  <?php endif; ?>
  <p class="text-secondary small mt-3 mb-0">Sonhe, personalize, eternize!</p>
</div>
<script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
<script>
document.getElementById('btnBaixar').onclick = async ev => {
  const btn = ev.currentTarget, txt = btn.innerHTML, dica = document.getElementById('dica');
  btn.disabled = true; btn.textContent = 'Gerando imagem…';
  try {
    await document.fonts.ready;
    const canvas = await html2canvas(document.getElementById('folha'), {scale: 2, backgroundColor: '#ffffff', useCORS: true, windowWidth: 900,
      onclone: d => { d.getElementById('folha').style.width = '860px'; }});
    canvas.toBlob(blob => {
      const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'catalogo-rainha.png'; document.body.appendChild(a); a.click(); a.remove();
      dica.hidden = false; dica.textContent = 'Imagem baixada. No WhatsApp, anexe o arquivo "catalogo-rainha.png" na conversa.';
    }, 'image/png');
  } catch (e) { dica.hidden = false; dica.textContent = 'Não foi possível gerar a imagem. Use "Imprimir / PDF".'; }
  btn.disabled = false; btn.innerHTML = txt;
};
</script>
<?php endif; ?>
</div><!-- /aba imagem -->
</div><!-- /tab-content -->
<script>
// Abas de Minha loja: lembra a aba pelo endereço (#aba-entrega) e abre a aba certa quando o endereço aponta para uma seção dentro dela (ex.: #cupons)
(() => {
  const abas = document.getElementById('abasLoja'); if (!abas) return;
  const botao = pane => document.getElementById('tab-' + pane.id.replace(/^aba-/, ''));
  function abrir() {
    const h = decodeURIComponent(location.hash.slice(1)); if (!h) return;
    const alvo = document.getElementById(h); if (!alvo) return;
    const pane = alvo.classList.contains('tab-pane') ? alvo : alvo.closest('.tab-pane'); if (!pane) return;
    const b = botao(pane); if (b) { bootstrap.Tab.getOrCreateInstance(b).show(); if (!alvo.classList.contains('tab-pane')) setTimeout(() => alvo.scrollIntoView({block: 'start'}), 200); }
  }
  abas.addEventListener('shown.bs.tab', ev => { history.replaceState(null, '', '#' + ev.target.dataset.bsTarget.slice(1)); ev.target.scrollIntoView({block: 'nearest', inline: 'center'}); });
  window.addEventListener('hashchange', abrir);
  // o Bootstrap só carrega no fim da página: espera o carregamento antes de abrir a aba do endereço
  if (window.bootstrap) abrir(); else window.addEventListener('load', abrir);
})();
</script>
<?php page_end();
