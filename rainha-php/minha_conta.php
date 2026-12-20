<?php
// CONTA DO CLIENTE (opcional): entrar, criar conta, meus dados, meus pedidos. Quem não quer conta continua comprando sem login.
define('PUBLICA', 1);
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/loja.php';
require __DIR__ . '/includes/contas.php';

$loja = 'Rainha dos Personalizados'; $ligadas = false;
try { $loja = config_wa($pdo)['loja']; $ligadas = contas_ligadas($pdo); } catch (Throwable) {}
$destinos = ['loja' => 'loja.php', 'acompanhar' => 'acompanhar.php', 'conta' => 'minha_conta.php'];
$voltar = $destinos[(string)($_POST['voltar'] ?? $_GET['voltar'] ?? 'conta')] ?? 'minha_conta.php';
$vq = array_search($voltar, ['loja' => 'loja.php', 'acompanhar' => 'acompanhar.php'], true) ?: '';   // 'loja' | 'acompanhar' | ''

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ajax = post('ajax') === '1';
    $resp = function (bool $ok, string $msg, array $mais = [], string $ir = '') use ($ajax, $voltar, $vq) {
        if ($ajax) { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode(['ok' => $ok, 'msg' => $msg] + $mais, JSON_UNESCAPED_UNICODE); exit; }
        $_SESSION['conta_msg'] = [$msg, $ok ? 'success' : 'danger'];
        go($ok ? ($ir !== '' ? $ir : $voltar) : 'minha_conta.php' . ($vq !== '' ? '?voltar=' . $vq : ''));
    };
    if (!$ligadas) $resp(false, 'As contas de cliente estão desligadas no momento. Você pode comprar normalmente, sem conta.');
    $acao = post('acao');
    $eu = conta_atual($pdo);
    $nome = preg_replace('/\s+/u', ' ', post('nome')); $tel = post('telefone'); $email = mb_strtolower(post('email')); $end = trim(mb_substr(post('endereco'), 0, 400));

    if ($acao === 'entrar') {
        $r = conta_login($pdo, post('ident'), (string)($_POST['senha'] ?? ''));
        if (!$r['ok']) $resp(false, $r['msg']);
        conta_entrar($pdo, $r['id'], post('lembrar') === '1');
        $c = conta_atual($pdo);
        $resp(true, 'Bem-vinda, ' . explode(' ', trim((string)$c['nome']))[0] . '!', ['conta' => conta_publica($c)]);
    } elseif ($acao === 'criar') {
        if (post('empresa') !== '') $resp(false, 'Não foi possível criar a conta.');
        if (loja_limite_estourou($pdo, 'contacriar', 6, 60)) $resp(false, 'Muitas contas criadas em pouco tempo. Aguarde um pouco ou fale com a loja.');
        $senha = (string)($_POST['senha'] ?? '');
        if ($m = conta_validar($nome, $tel, $email, $end, $senha)) $resp(false, $m);
        if (post('aceite') !== '1') $resp(false, 'Para criar a conta, leia e aceite a Política de privacidade.');
        $r = conta_criar($pdo, $nome, $tel, $email, $end, $senha);
        if (!$r['ok']) $resp(false, $r['msg']);
        loja_limite_marcar($pdo, 'contacriar');
        conta_entrar($pdo, $r['id'], post('lembrar') === '1');
        $resp(true, 'Conta criada! Da próxima vez seus dados já vêm preenchidos.', ['conta' => conta_publica(conta_atual($pdo))]);
    } elseif ($acao === 'sair') {
        conta_sair($pdo);
        $resp(true, 'Você saiu da sua conta.', [], 'minha_conta.php');
    }
    if (!$eu) $resp(false, 'Entre na sua conta para continuar.');
    if ($acao === 'salvar') {
        if ($m = conta_validar($nome, $tel, $email, $end, null)) $resp(false, $m);
        $d = $pdo->prepare('SELECT id FROM loja_contas WHERE (email = ? OR tel_chave = ?) AND id <> ? LIMIT 1'); $d->execute([$email, conta_tel_chave($tel), $eu['id']]);
        if ($d->fetch()) $resp(false, 'Esse e-mail ou telefone já é de outra conta.');
        $pdo->prepare('UPDATE loja_contas SET nome=?, telefone=?, tel_chave=?, email=?, endereco=? WHERE id=?')->execute([$nome, mb_substr($tel, 0, 30), conta_tel_chave($tel), $email, $end !== '' ? $end : null, $eu['id']]);
        $resp(true, 'Seus dados foram salvos.', ['conta' => conta_publica(conta_atual($pdo))], 'minha_conta.php');
    } elseif ($acao === 'senha') {
        $q = $pdo->prepare('SELECT senha FROM loja_contas WHERE id = ?'); $q->execute([$eu['id']]);
        $nova = (string)($_POST['nova'] ?? '');
        if (loja_limite_estourou($pdo, 'contalogin', 10, 15)) $resp(false, 'Muitas tentativas seguidas. Aguarde 15 minutos.');
        if (!password_verify((string)($_POST['atual'] ?? ''), (string)$q->fetchColumn())) { loja_limite_marcar($pdo, 'contalogin'); $resp(false, 'A senha atual está incorreta.'); }
        if (strlen($nova) < CONTA_SENHA_MIN || strlen($nova) > 72) $resp(false, 'A nova senha precisa ter de ' . CONTA_SENHA_MIN . ' a 72 caracteres.');
        $pdo->prepare('UPDATE loja_contas SET senha = ? WHERE id = ?')->execute([password_hash($nova, PASSWORD_DEFAULT), $eu['id']]);
        $pdo->prepare('DELETE FROM loja_conta_lembrar WHERE conta_id = ?')->execute([$eu['id']]);   // sai dos outros aparelhos
        conta_cookie('', time() - 3600); unset($_COOKIE[CONTA_COOKIE]);
        $resp(true, 'Senha alterada. Nos outros aparelhos você precisará entrar de novo.', [], 'minha_conta.php');
    } elseif ($acao === 'excluir') {
        $q = $pdo->prepare('SELECT senha FROM loja_contas WHERE id = ?'); $q->execute([$eu['id']]);
        if (!password_verify((string)($_POST['senha'] ?? ''), (string)$q->fetchColumn())) $resp(false, 'Senha incorreta. A conta não foi excluída.');
        $pdo->prepare('UPDATE pedidos SET conta_id = NULL WHERE conta_id = ?')->execute([$eu['id']]);   // os pedidos continuam existindo
        $pdo->prepare('DELETE FROM loja_contas WHERE id = ?')->execute([$eu['id']]);
        conta_sair($pdo);
        $resp(true, 'Sua conta foi excluída. Seus pedidos continuam com a loja.', [], 'minha_conta.php');
    }
    $resp(false, 'Ação inválida.');
}

$eu = $ligadas ? conta_atual($pdo) : null;
$msgs = $_SESSION['conta_msg'] ?? null; unset($_SESSION['conta_msg']);
$pedidos = $eu ? conta_pedidos($pdo, (int)$eu['id']) : [];

loja_pagina_inicio('Minha conta · ' . $loja, '<meta name="robots" content="noindex">');
loja_cabecalho('conta');
?>
<main class="lj-main">
<div class="lj-pagina">
  <div class="lj-pagina-cab"><h1>Minha conta</h1><p>A conta é <b>opcional</b>: serve só para você não precisar digitar seus dados de novo a cada compra. Quem preferir pode comprar sem login.</p></div>
  <?php if ($msgs): ?><div class="alert alert-<?= e($msgs[1]) ?>" role="<?= $msgs[1] === 'danger' ? 'alert' : 'status' ?>"><?= e($msgs[0]) ?></div><?php endif; ?>

<?php if (!$ligadas): ?>
  <div class="lj-cartao text-center"><i class="bi bi-person-slash fs-1 text-secondary" aria-hidden="true"></i><p class="mt-2 mb-0">As contas de cliente estão desligadas no momento. Você pode comprar normalmente, sem conta.</p></div>

<?php elseif (!$eu): ?>
  <section class="lj-cartao">
    <ul class="nav nav-pills mb-3" role="tablist">
      <li class="nav-item" role="presentation"><button class="nav-link active" id="tEntrar" data-bs-toggle="pill" data-bs-target="#pEntrar" type="button" role="tab" aria-controls="pEntrar" aria-selected="true">Entrar</button></li>
      <li class="nav-item" role="presentation"><button class="nav-link" id="tCriar" data-bs-toggle="pill" data-bs-target="#pCriar" type="button" role="tab" aria-controls="pCriar" aria-selected="false">Criar conta</button></li>
    </ul>
    <div class="tab-content">
      <div class="tab-pane fade show active" id="pEntrar" role="tabpanel" aria-labelledby="tEntrar">
        <form method="post" autocomplete="on">
          <?= csrf_field() ?><input type="hidden" name="acao" value="entrar"><input type="hidden" name="voltar" value="<?= e($vq) ?>">
          <div class="mb-3"><label class="form-label" for="cIdent">E-mail ou telefone</label><input class="form-control form-control-lg" id="cIdent" name="ident" autocomplete="username" required></div>
          <div class="mb-3"><label class="form-label" for="cSenha">Senha</label><input class="form-control form-control-lg" id="cSenha" name="senha" type="password" autocomplete="current-password" required></div>
          <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="cLemb" name="lembrar" value="1" checked><label class="form-check-label" for="cLemb">Manter conectada neste aparelho</label></div>
          <button class="btn btn-primary btn-lg w-100">Entrar</button>
          <div class="form-text mt-2">Esqueceu a senha? Fale com a loja pelo WhatsApp: ela cria uma senha nova para você.</div>
        </form>
      </div>
      <div class="tab-pane fade" id="pCriar" role="tabpanel" aria-labelledby="tCriar">
        <form method="post" autocomplete="on">
          <?= csrf_field() ?><input type="hidden" name="acao" value="criar"><input type="hidden" name="voltar" value="<?= e($vq) ?>">
          <div class="mb-3"><label class="form-label" for="nNome">Nome completo</label><input class="form-control" id="nNome" name="nome" autocomplete="name" maxlength="120" required></div>
          <div class="mb-3"><label class="form-label" for="nTel">Telefone / WhatsApp com DDD</label><input class="form-control" id="nTel" name="telefone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="(98) 91234-5678" required></div>
          <div class="mb-3"><label class="form-label" for="nEmail">E-mail</label><input class="form-control" id="nEmail" name="email" type="email" autocomplete="email" maxlength="120" required><div class="form-text">Usado para gerar o Pix e para você entrar.</div></div>
          <div class="mb-3"><label class="form-label" for="nEnd">Endereço para entrega <span class="text-secondary fw-normal">(opcional)</span></label><textarea class="form-control" id="nEnd" name="endereco" rows="2" maxlength="400" autocomplete="street-address" placeholder="Rua, número, bairro, cidade e ponto de referência"></textarea></div>
          <div class="mb-3"><label class="form-label" for="nSenha">Crie uma senha</label><input class="form-control" id="nSenha" name="senha" type="password" minlength="<?= CONTA_SENHA_MIN ?>" maxlength="72" autocomplete="new-password" required><div class="form-text">Pelo menos <?= CONTA_SENHA_MIN ?> caracteres.</div></div>
          <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="nLemb" name="lembrar" value="1" checked><label class="form-check-label" for="nLemb">Manter conectada neste aparelho</label></div>
          <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="nAceite" name="aceite" value="1" required><label class="form-check-label" for="nAceite">Li e aceito a <a href="privacidade.php" target="_blank" rel="noopener">Política de privacidade</a></label></div>
          <div class="lj-armadilha" aria-hidden="true"><label>Não preencha este campo <input name="empresa" tabindex="-1" autocomplete="off"></label></div>
          <button class="btn btn-primary btn-lg w-100">Criar minha conta</button>
          <div class="form-text mt-2">Usamos seus dados só para pedidos e contato sobre eles. Você pode excluir a conta quando quiser. <a href="privacidade.php">Saiba mais</a>.</div>
        </form>
      </div>
    </div>
  </section>

<?php else: $pri = explode(' ', trim((string)$eu['nome']))[0]; $ini = mb_strtoupper(mb_substr($pri, 0, 1)); ?>
  <section class="lj-cartao lj-saudacao" aria-label="Sua conta">
    <div class="lj-avatar" aria-hidden="true"><?= e($ini) ?></div>
    <div class="lj-saudacao-txt"><h2>Olá, <?= e($pri) ?>!</h2><p><?= e($eu['email']) ?> · <?= e($eu['telefone']) ?></p></div>
    <div class="d-flex flex-wrap gap-2 ms-md-auto">
      <a class="btn btn-primary" href="loja.php"><i class="bi bi-bag-heart" aria-hidden="true"></i> Fazer um pedido</a>
      <?php if ($voltar !== 'minha_conta.php'): ?><a class="btn btn-outline-primary" href="<?= e($voltar) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar</a><?php endif; ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="acao" value="sair"><button class="btn btn-outline-secondary"><i class="bi bi-box-arrow-right" aria-hidden="true"></i> Sair</button></form>
    </div>
  </section>

  <section class="lj-cartao" aria-labelledby="hPed">
    <h2 id="hPed"><i class="bi bi-receipt" aria-hidden="true"></i> Meus pedidos</h2>
    <?php if (!$pedidos): ?><p class="lj-sub mb-0">Você ainda não tem pedidos nesta conta. Os próximos pedidos feitos com a conta aparecem aqui.</p>
    <?php else: ?>
    <div class="lj-filtros" id="filtros" role="group" aria-label="Filtrar pedidos">
      <button class="lj-chip ativo" type="button" data-filtro="todos">Todos</button><button class="lj-chip" type="button" data-filtro="andamento">Em andamento</button><button class="lj-chip" type="button" data-filtro="entregues">Entregues</button><button class="lj-chip" type="button" data-filtro="falta">Falta pagar</button>
    </div>
    <div id="listaPedidos">
      <?php foreach ($pedidos as $p):
          $saldo = round((float)$p['valor'] - (float)$p['pago'], 2); $canc = $p['status'] === 'Cancelado'; $passoP = LOJA_STATUS_PASSO[$p['status']] ?? 0;
          $grupos = trim(($canc ? '' : ($p['status'] === 'Entregue' ? 'entregues' : 'andamento')) . ($p['valor'] > 0 && $saldo > 0.009 && !$canc ? ' falta' : '')); ?>
        <article class="lj-pedido-card" data-grupos="<?= e($grupos) ?>">
          <div class="lj-pedido-topo"><h3>Pedido nº <?= (int)$p['id'] ?></h3><span class="lj-selo-status <?= LOJA_ST_CLASSE[$p['status']] ?? 'st-recebido' ?>"><?= e($p['status'] === 'Novo' ? 'Recebido' : $p['status']) ?></span></div>
          <p class="lj-pedido-meta"><?= dt(substr((string)$p['criado_em'], 0, 10)) ?> · <b><?= $p['valor'] > 0 ? brl($p['valor']) : 'valor a combinar' ?></b></p>
          <?php if (!$canc): ?>
          <div class="lj-progresso" aria-hidden="true"><?php for ($k = 0; $k < 5; $k++): ?><span class="<?= $k <= $passoP ? 'feito' : '' ?>"></span><?php endfor; ?></div>
          <div class="lj-progresso-rotulos" aria-hidden="true"><span>Recebido</span><span>Produção</span><span>Pronto</span><span>A caminho</span><span>Entregue</span></div>
          <?php endif; ?>
          <div class="lj-pedido-acoes">
            <?php if ($canc): ?><span class="lj-pago-ok" style="color:var(--suave)">Pedido cancelado</span>
            <?php elseif ($p['valor'] > 0 && $saldo > 0.009): ?><span class="lj-falta">Falta pagar <?= brl($saldo) ?></span>
            <?php elseif ($p['valor'] > 0): ?><span class="lj-pago-ok"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Pago</span><?php endif; ?>
            <span class="espaco"></span>
            <a class="btn btn-outline-primary btn-sm" href="acompanhar.php?n=<?= (int)$p['id'] ?>">Acompanhar</a>
          </div>
        </article>
      <?php endforeach; ?>
      <div class="lj-lista-vazia" id="filtroVazio" hidden>Nenhum pedido nesse filtro.</div>
    </div>
    <?php endif; ?>
  </section>

  <section class="lj-cartao" aria-labelledby="hDados">
    <h2 id="hDados"><i class="bi bi-person-vcard" aria-hidden="true"></i> Meus dados</h2>
    <p class="lj-sub mb-3">Estes dados vêm preenchidos quando você faz um pedido.</p>
    <form method="post" autocomplete="on">
      <?= csrf_field() ?><input type="hidden" name="acao" value="salvar">
      <div class="mb-3"><label class="form-label" for="dNome">Nome completo</label><input class="form-control" id="dNome" name="nome" value="<?= e($eu['nome']) ?>" maxlength="120" required></div>
      <div class="row g-3 mb-3">
        <div class="col-12 col-sm-6"><label class="form-label" for="dTel">Telefone / WhatsApp</label><input class="form-control" id="dTel" name="telefone" type="tel" value="<?= e($eu['telefone']) ?>" maxlength="20" required></div>
        <div class="col-12 col-sm-6"><label class="form-label" for="dEmail">E-mail</label><input class="form-control" id="dEmail" name="email" type="email" value="<?= e($eu['email']) ?>" maxlength="120" required></div>
      </div>
      <div class="mb-3"><label class="form-label" for="dEnd">Endereço para entrega</label><textarea class="form-control" id="dEnd" name="endereco" rows="3" maxlength="400" placeholder="Rua, número, bairro, cidade e ponto de referência"><?= e($eu['endereco']) ?></textarea></div>
      <button class="btn btn-primary">Salvar meus dados</button>
    </form>
  </section>

  <section class="lj-cartao" aria-label="Alterar a senha">
    <button type="button" class="lj-recolhivel" id="btnSenha" aria-expanded="false" aria-controls="boxSenha"><i class="bi bi-key" aria-hidden="true"></i> Alterar a senha <i class="bi bi-chevron-down seta" aria-hidden="true"></i></button>
    <div id="boxSenha" hidden>
      <form method="post" class="mt-3" autocomplete="off">
        <?= csrf_field() ?><input type="hidden" name="acao" value="senha">
        <div class="mb-3"><label class="form-label" for="sAtual">Senha atual</label><input class="form-control" id="sAtual" name="atual" type="password" autocomplete="current-password" required></div>
        <div class="mb-3"><label class="form-label" for="sNova">Nova senha</label><input class="form-control" id="sNova" name="nova" type="password" minlength="<?= CONTA_SENHA_MIN ?>" maxlength="72" autocomplete="new-password" required></div>
        <button class="btn btn-outline-primary">Alterar senha</button>
      </form>
    </div>
  </section>

  <section class="lj-cartao lj-zona-perigo" aria-labelledby="hExcluir">
    <h2 id="hExcluir"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Excluir minha conta</h2>
    <p class="lj-sub">Apaga seus dados salvos (nome, telefone, e-mail, endereço e senha). Os pedidos já feitos continuam registrados na loja.</p>
    <button type="button" class="btn btn-outline-danger mt-3" id="btnExcluir" aria-expanded="false" aria-controls="boxExcluir">Excluir minha conta</button>
    <form method="post" class="lj-confirmar-exclusao" id="boxExcluir" autocomplete="off" hidden>
      <?= csrf_field() ?><input type="hidden" name="acao" value="excluir">
      <b>Tem certeza?</b> Seus dados salvos serão apagados. Digite sua senha para confirmar.
      <div class="my-3"><label class="form-label" for="xSenha">Sua senha</label><input class="form-control" id="xSenha" name="senha" type="password" autocomplete="current-password" required></div>
      <div class="d-flex flex-wrap gap-2"><button class="btn btn-danger" data-segurar="Segure para excluir a conta" data-segurar-feito="Excluindo…">Sim, excluir minha conta</button><button type="button" class="btn btn-outline-secondary" id="btnExcluirNao">Voltar</button></div>
    </form>
  </section>
<?php endif; ?>
  <p class="text-center"><a class="lj-voltar" href="loja.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar para a loja</a></p>
</div>
</main>
<?php loja_rodape('conta'); ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(() => {
  const $ = id => document.getElementById(id);
  const alterna = (btn, box, mostrar) => { box.hidden = !mostrar; btn.setAttribute('aria-expanded', String(mostrar)); };
  if ($('btnSenha')) $('btnSenha').onclick = () => alterna($('btnSenha'), $('boxSenha'), $('boxSenha').hidden);
  if ($('btnExcluir')) { $('btnExcluir').onclick = () => { alterna($('btnExcluir'), $('boxExcluir'), true); $('xSenha').focus(); }; $('btnExcluirNao').onclick = () => alterna($('btnExcluir'), $('boxExcluir'), false); }
  if ($('filtros')) $('filtros').addEventListener('click', ev => {
    const b = ev.target.closest('[data-filtro]'); if (!b) return; let n = 0;
    $('filtros').querySelectorAll('.lj-chip').forEach(x => x.classList.toggle('ativo', x === b));
    document.querySelectorAll('.lj-pedido-card').forEach(c => { const ok = b.dataset.filtro === 'todos' || (c.dataset.grupos || '').split(' ').includes(b.dataset.filtro); c.hidden = !ok; if (ok) n++; });
    $('filtroVazio').hidden = n > 0;
  });
})();
</script>
</body>
</html>
