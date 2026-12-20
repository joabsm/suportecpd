<?php
// POLÍTICA DE PRIVACIDADE (pública). O texto descreve o que este sistema realmente guarda e faz;
// a Rainha completa quem é a responsável e o contato em Minha loja → Loja → Política de privacidade.
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';

$cfg = ['loja' => 'Rainha dos Personalizados'];
try { $cfg = config_wa($pdo); } catch (Throwable) {}
$g = function (string $k) use ($pdo): string { try { return trim((string)config_get($pdo, $k)); } catch (Throwable) { return ''; } };
$loja = (string)($cfg['loja'] ?? 'Rainha dos Personalizados') ?: 'Rainha dos Personalizados';
$razao = $g('loja_razao'); $doc = $g('loja_doc'); $email = $g('loja_priv_email'); $extra = $g('loja_priv_extra'); $data = $g('loja_priv_data');
try { $zap = loja_whatsapp($pdo); $info = loja_info($pdo); } catch (Throwable) { $zap = ''; $info = ['endereco' => '']; }
$contato = [];
if ($email !== '') $contato[] = 'e-mail <a href="mailto:' . e($email) . '">' . e($email) . '</a>';
if ($zap !== '') $contato[] = '<a href="' . e(wa_link($zap, 'Olá! Tenho um pedido sobre os meus dados pessoais (LGPD).')) . '" target="_blank" rel="noopener">WhatsApp da loja</a>';
$contatoTxt = $contato ? implode(' ou ', $contato) : 'os contatos da loja que aparecem no rodapé';

loja_pagina_inicio('Política de privacidade · ' . $loja);
loja_cabecalho('privacidade');
?>
<main class="lj-main">
<div class="lj-pagina lj-privacidade">
  <div class="lj-pagina-cab"><h1>Política de privacidade</h1>
    <p>Como a <?= e($loja) ?> cuida dos seus dados, em linguagem simples.<?= $data ? ' Atualizada em ' . e(dt($data)) . '.' : '' ?></p></div>

  <nav class="lj-cartao lj-priv-indice" aria-label="Nesta página">
    <b>Nesta página</b>
    <ol><li><a href="#quem">Quem cuida dos seus dados</a></li><li><a href="#quais">Quais dados e para quê</a></li><li><a href="#compartilha">Com quem compartilhamos</a></li>
      <li><a href="#tempo">Por quanto tempo guardamos</a></li><li><a href="#direitos">Seus direitos e como pedir</a></li><li><a href="#aparelho">O que fica no seu aparelho</a></li><li><a href="#seguranca">Segurança</a></li></ol>
  </nav>

  <section class="lj-cartao" id="quem" aria-labelledby="h1q">
    <h2 id="h1q">1. Quem cuida dos seus dados</h2>
    <p>A responsável pelos seus dados (a “controladora”, como diz a Lei Geral de Proteção de Dados, LGPD) é
      <b><?= e($razao !== '' ? $razao : $loja) ?></b><?= $doc !== '' ? ', CNPJ ' . e($doc) : '' ?><?= $info['endereco'] !== '' ? ', ' . e(preg_replace('/\s*\n\s*/', ', ', $info['endereco'])) : '' ?>.</p>
    <p>Para qualquer pedido sobre os seus dados, fale com a gente pelo <?= $contatoTxt ?>. Esse é o nosso canal de privacidade.</p>
  </section>

  <section class="lj-cartao" id="quais" aria-labelledby="h2q">
    <h2 id="h2q">2. Quais dados guardamos e para quê</h2>
    <div class="lj-priv-tabela" role="table" aria-label="Dados, para que servem e base legal">
      <div role="row" class="cab"><span role="columnheader">Quando</span><span role="columnheader">Dados</span><span role="columnheader">Para quê</span></div>
      <div role="row"><span role="cell"><b>Ao fazer um pedido</b></span><span role="cell">Nome, telefone/WhatsApp, e-mail (quando informado), endereço (se for entrega), os itens, frases, nomes, cores e as artes ou fotos que você enviar para personalizar.</span><span role="cell">Produzir, entregar e conversar com você sobre o pedido (execução do contrato).</span></div>
      <div role="row"><span role="cell"><b>Conta na loja</b> (opcional)</span><span role="cell">Nome, telefone, e-mail, endereço e senha. A senha é guardada embaralhada (nem a loja consegue lê-la).</span><span role="cell">Não precisar digitar tudo de novo e ver seus pedidos (seu consentimento, ao criar a conta).</span></div>
      <div role="row"><span role="cell"><b>Pagamento online</b></span><span role="cell">O Pix e o cartão são feitos no Mercado Pago. Não vemos nem guardamos o número do seu cartão: ficam só o valor, a situação e o código da transação.</span><span role="cell">Confirmar o pagamento, emitir comprovante e cumprir obrigações fiscais (obrigação legal).</span></div>
      <div role="row"><span role="cell"><b>Avaliação</b> (opcional)</span><span role="cell">Corações, comentário e foto que você enviar.</span><span role="cell">Melhorar nosso trabalho. Só aparece na loja, com seu primeiro nome e a inicial do sobrenome, se você autorizar (consentimento).</span></div>
      <div role="row"><span role="cell"><b>Avisos no celular</b> (opcional)</span><span role="cell">A inscrição do navegador para receber avisos do pedido.</span><span role="cell">Avisar quando o pedido muda de etapa (seu consentimento, ao ativar).</span></div>
      <div role="row"><span role="cell"><b>Segurança</b></span><span role="cell">Endereço IP e tentativas recentes (por exemplo, senha errada).</span><span role="cell">Evitar abusos e tentativas de invasão (interesse legítimo). Guardado por pouco tempo.</span></div>
    </div>
    <p class="mt-3 mb-0">Não vendemos seus dados e não usamos seus dados para propaganda de terceiros. Fotos e artes de crianças só devem ser enviadas pelo pai, mãe ou responsável e são usadas apenas para produzir o pedido.</p>
  </section>

  <section class="lj-cartao" id="compartilha" aria-labelledby="h3q">
    <h2 id="h3q">3. Com quem compartilhamos</h2>
    <ul class="mb-0">
      <li><b>Mercado Pago</b>, quando você paga com Pix ou cartão (nome, e-mail e valor).</li>
      <li><b>Entregador ou transportadora</b>, quando há entrega (nome, telefone e endereço).</li>
      <li><b>WhatsApp</b>, quando conversamos por lá sobre o pedido.</li>
      <li><b>Empresa de hospedagem</b> onde este site e os dados ficam guardados.</li>
      <li>As páginas da loja carregam letras e componentes visuais de serviços externos (Google Fonts e jsDelivr), que recebem dados técnicos do acesso, como o endereço IP.</li>
      <li>Autoridades, só quando a lei exigir.</li>
    </ul>
  </section>

  <section class="lj-cartao" id="tempo" aria-labelledby="h4q">
    <h2 id="h4q">4. Por quanto tempo guardamos</h2>
    <ul class="mb-0">
      <li><b>Pedidos e pagamentos:</b> pelo tempo que a lei exige para registros fiscais e de consumo.</li>
      <li><b>Conta:</b> até você excluir (em Minha conta) ou pedir para a loja.</li>
      <li><b>Artes e fotos do pedido:</b> enquanto forem úteis para o pedido; você pode pedir para apagar depois da entrega.</li>
      <li><b>Avaliações:</b> até você pedir para tirar, ou a loja remover.</li>
    </ul>
  </section>

  <section class="lj-cartao" id="direitos" aria-labelledby="h5q">
    <h2 id="h5q">5. Seus direitos e como pedir</h2>
    <p>Pela LGPD, você pode pedir a qualquer momento, sem custo:</p>
    <ul>
      <li>para confirmar se temos dados seus e ver quais são;</li>
      <li>para corrigir dados errados ou desatualizados;</li>
      <li>para apagar, bloquear ou deixar anônimos os dados desnecessários;</li>
      <li>para apagar os dados que você nos deu com o seu consentimento (como a conta e a avaliação) e para retirar esse consentimento;</li>
      <li>uma cópia dos seus dados para levar a outro fornecedor (portabilidade);</li>
      <li>para saber com quem compartilhamos e o que acontece se você não quiser dar algum dado.</li>
    </ul>
    <p class="mb-0">Peça pelo <?= $contatoTxt ?>. Para proteger você, podemos confirmar sua identidade (por exemplo, pelo número do pedido e telefone). Se achar que não foi atendida, você também pode reclamar na Autoridade Nacional de Proteção de Dados (ANPD), pelo site gov.br/anpd.</p>
  </section>

  <section class="lj-cartao" id="aparelho" aria-labelledby="h6q">
    <h2 id="h6q">6. O que fica guardado no seu aparelho</h2>
    <p class="mb-0">Para a loja funcionar, o seu navegador guarda: o pedido em andamento (carrinho), seus produtos favoritos, os números dos pedidos feitos neste aparelho e, se você marcar “manter conectada”, um cookie para não pedir a senha de novo. Não usamos cookies de propaganda nem de rastreamento. Você pode apagar tudo isso limpando os dados do site no navegador.</p>
  </section>

  <section class="lj-cartao" id="seguranca" aria-labelledby="h7q">
    <h2 id="h7q">7. Segurança</h2>
    <p class="mb-0">Só a equipe da loja, com senha, acessa os dados. As senhas são guardadas embaralhadas, os links de pagamento e comprovantes têm códigos que só você recebe, e fazemos cópias de segurança. Se acontecer algum incidente que possa trazer risco a você, avisaremos você e a ANPD, como manda a lei.</p>
  </section>

  <?php if ($extra !== ''): ?>
  <section class="lj-cartao" aria-labelledby="h8q"><h2 id="h8q">Informações adicionais</h2><p class="mb-0" style="white-space:pre-line"><?= e($extra) ?></p></section>
  <?php endif; ?>
  <p class="small text-secondary">Se esta política mudar, a data no topo da página também muda.</p>
</div>
</main>
<?php loja_rodape('privacidade'); ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
