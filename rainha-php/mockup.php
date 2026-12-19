<?php
require __DIR__ . '/includes/init.php';
require __DIR__ . '/includes/layout.php';

// pedidos para vincular / puxar a arte (os mais recentes primeiro)
try {
    $pedidos = $pdo->query('SELECT id, cliente_nome, descricao, (arte_arquivo IS NOT NULL AND arte_arquivo <> "") AS tem_arte FROM pedidos WHERE excluido_em IS NULL ORDER BY id DESC LIMIT 150')->fetchAll();
} catch (Throwable $x) { $pedidos = []; }
$lista = [];
foreach ($pedidos as $p) $lista[] = ['id' => (int)$p['id'], 'rotulo' => '#' . $p['id'] . ' · ' . $p['cliente_nome'] . ($p['descricao'] ? ' — ' . mb_strimwidth((string)$p['descricao'], 0, 36, '…') : ''), 'arte' => (bool)$p['tem_arte']];
$prods = [];
try { foreach ($pdo->query('SELECT id, nome FROM produtos ORDER BY nome') as $p) $prods[] = ['id' => (int)$p['id'], 'nome' => $p['nome']]; } catch (Throwable) {}
$mk = ['csrf' => csrf(), 'pedidos' => $lista, 'produtos' => $prods, 'pedidoInicial' => (int)($_GET['pedido'] ?? 0), 'abrir' => (int)($_GET['abrir'] ?? 0)];

$GLOBALS['scripts_extra'] = '<script>window.MK=' . json_encode($mk, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>'
    . '<script src="assets/mockup-studio.js?v=' . e(is_file(__DIR__ . '/VERSION') ? trim((string)file_get_contents(__DIR__ . '/VERSION')) : '0') . '"></script>'
    . '<script src="assets/mockup-ui.js?v=' . e(is_file(__DIR__ . '/VERSION') ? trim((string)file_get_contents(__DIR__ . '/VERSION')) : '0') . '"></script>';

page_start('Mockup 3D', 'mockup');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2 mk-acoes-topo">
  <div><h1 class="h4 mb-0">Mockup 3D</h1><div class="text-muted small d-none d-sm-block">Veja a arte aplicada no produto, gire, ajuste e exporte a imagem para mostrar à cliente.</div></div>
  <div class="d-flex gap-2 flex-wrap">
    <div class="btn-group" role="group" aria-label="Seção">
      <button type="button" class="btn btn-outline-primary active" id="mkVerEstudio"><i class="bi bi-box" aria-hidden="true"></i> Estúdio</button>
      <button type="button" class="btn btn-outline-primary" id="mkVerGaleria"><i class="bi bi-images" aria-hidden="true"></i> Galeria <span class="badge text-bg-secondary" id="mkQtd" hidden></span></button>
    </div>
    <button type="button" class="btn btn-primary" id="mkSalvar"><i class="bi bi-save" aria-hidden="true"></i> Salvar<span class="d-none d-sm-inline">&nbsp;na galeria</span></button>
  </div>
</div>

<div id="mkErro" class="alert alert-warning" hidden></div>

<section id="mkEstudio" class="mk">
  <div class="mk-prods" id="mkProds" role="tablist" aria-label="Produto"></div>

  <div class="mk-main">
    <div class="mk-stage-box">
      <div class="mk-stage" id="mkStage" aria-label="Visualização 3D do produto">
        <div class="mk-load" id="mkLoad"><div class="spinner-border text-primary" role="status"></div><div class="small mt-2">Montando o estúdio…</div></div>
      </div>
      <div class="mk-tools" role="toolbar" aria-label="Ferramentas">
        <button type="button" class="mk-tg" id="mkGiro" aria-pressed="false" title="Girar sozinho"><i class="bi bi-arrow-repeat" aria-hidden="true"></i><span>Girar</span></button>
        <button type="button" class="mk-tg" id="mkEditar" aria-pressed="false" title="Arrastar para mover a arte; rolar para ampliar"><i class="bi bi-arrows-move" aria-hidden="true"></i><span>Mover arte</span></button>
      </div>
      <div class="mk-toolbar" role="toolbar" aria-label="Vistas">
        <div class="mk-views" id="mkViews">
          <button type="button" data-vista="frente">Frente</button>
          <button type="button" data-vista="esquerda">3/4 esq.</button>
          <button type="button" data-vista="direita">3/4 dir.</button>
          <button type="button" data-vista="lateral">Lateral</button>
          <button type="button" data-vista="costas">Costas</button>
          <button type="button" data-vista="topo">Topo</button>
        </div>
      </div>
      <div class="small text-muted mt-1" id="mkDica">Arraste para girar · role ou belisque para aproximar.</div>
    </div>

    <aside class="mk-panel cardx" aria-label="Ajustes">
      <ul class="nav nav-pills mk-tabs" id="mkTabs" role="tablist">
        <li class="nav-item"><button class="nav-link active" data-aba="produto" type="button"><i class="bi bi-palette" aria-hidden="true"></i> Produto</button></li>
        <li class="nav-item"><button class="nav-link" data-aba="arte" type="button"><i class="bi bi-image" aria-hidden="true"></i> Arte</button></li>
        <li class="nav-item"><button class="nav-link" data-aba="texto" type="button"><i class="bi bi-fonts" aria-hidden="true"></i> Texto</button></li>
        <li class="nav-item"><button class="nav-link" data-aba="cena" type="button"><i class="bi bi-lightbulb" aria-hidden="true"></i> Cena</button></li>
        <li class="nav-item"><button class="nav-link" data-aba="exportar" type="button"><i class="bi bi-download" aria-hidden="true"></i> Exportar</button></li>
      </ul>

      <!-- PRODUTO -->
      <div class="mk-aba" data-aba="produto">
        <label class="mk-lb" id="mkLbCorpo">Cor do produto</label>
        <div class="mk-sw" data-cores="corpo"></div>
        <label class="mk-lb mt-3" id="mkLbSec">Cor</label>
        <div class="mk-sw" data-cores="sec"></div>
        <div id="mkAcabBox" class="mt-3"><label class="mk-lb">Acabamento</label><div class="mk-seg" id="mkAcab"></div></div>
      </div>

      <!-- ARTE -->
      <div class="mk-aba" data-aba="arte" hidden>
        <div class="mk-drop" id="mkDrop" tabindex="0" role="button" aria-label="Escolher arquivo da arte">
          <i class="bi bi-cloud-arrow-up fs-3" aria-hidden="true"></i>
          <div><b>Enviar a arte</b><div class="small text-muted">Toque aqui ou arraste o arquivo. PNG com fundo transparente fica melhor.</div></div>
          <input type="file" id="mkArqArte" accept="image/png,image/jpeg,image/webp" hidden>
        </div>
        <div class="mt-2">
          <label class="mk-lb" for="mkPedArte">Ou usar a arte de um pedido</label>
          <div class="input-group"><select class="form-select" id="mkPedArte"><option value="">Escolha o pedido…</option></select><button type="button" class="btn btn-outline-primary" id="mkUsarPed">Usar</button></div>
        </div>
        <div id="mkArteCtl" class="mt-3" hidden>
          <div id="mkAreaBox" class="mb-3" hidden>
            <label class="mk-lb">Onde vai a arte</label>
            <div class="mk-seg" data-seg="arte.area"><button type="button" data-v="frente"><i class="bi bi-cup-hot" aria-hidden="true"></i> Só na frente</button><button type="button" data-v="volta"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Volta inteira</button></div>
            <div class="small text-muted mt-1" id="mkAreaDica">Volta inteira: como o papel de sublimação, a arte dá a volta na caneca e fica só um espaço em volta da alça.</div>
          </div>
          <label class="mk-lb">Como encaixar</label>
          <div class="mk-seg mb-2" data-seg="arte.ajuste"><button type="button" data-v="preencher">Preencher</button><button type="button" data-v="ajustar">Ajustar</button><button type="button" data-v="repetir">Repetir</button></div>
          <div class="mk-rg"><label for="mkEsc">Tamanho</label><input type="range" id="mkEsc" min="10" max="400" step="1" data-k="arte.escala"><output></output></div>
          <div class="mk-rg"><label for="mkAx">Horizontal</label><input type="range" id="mkAx" min="-150" max="150" step="1" data-k="arte.x"><output></output></div>
          <div class="mk-rg"><label for="mkAy">Vertical</label><input type="range" id="mkAy" min="-150" max="150" step="1" data-k="arte.y"><output></output></div>
          <div class="mk-rg"><label for="mkAr">Rotação</label><input type="range" id="mkAr" min="-180" max="180" step="1" data-k="arte.rot"><output></output></div>
          <div class="d-flex flex-wrap gap-2 mt-2">
            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="mkEsp" data-k="arte.espelhar"><label class="form-check-label" for="mkEsp">Espelhar</label></div>
            <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" id="mkCentrar"><i class="bi bi-bullseye" aria-hidden="true"></i> Centralizar</button>
            <button type="button" class="btn btn-sm btn-outline-danger" id="mkTirarArte"><i class="bi bi-trash" aria-hidden="true"></i> Tirar arte</button>
          </div>
        </div>
        <div class="mt-3" id="mkPlanBox" hidden>
          <label class="mk-lb">Área de impressão (planificada)</label>
          <canvas id="mkPlan" class="mk-plan" aria-label="Arte planificada"></canvas>
          <div class="small text-muted">O tracejado mostra a parte do produto que recebe a impressão.</div>
        </div>
      </div>

      <!-- TEXTO -->
      <div class="mk-aba" data-aba="texto" hidden>
        <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="mkTxOn" data-k="texto.ativo"><label class="form-check-label" for="mkTxOn">Adicionar texto ao produto</label></div>
        <div id="mkTxCtl">
          <label class="mk-lb" for="mkTxC">Texto</label>
          <textarea class="form-control" id="mkTxC" rows="2" maxlength="120" data-k="texto.conteudo"></textarea>
          <label class="mk-lb mt-2" for="mkTxF">Fonte</label>
          <select class="form-select" id="mkTxF" data-k="texto.fonte">
            <option value="Great Vibes">Great Vibes (cursiva)</option><option value="Nunito Sans">Nunito Sans (limpa)</option>
            <option value="Georgia">Georgia (clássica)</option><option value="Impact">Impact (forte)</option><option value="Courier New">Courier (máquina)</option>
          </select>
          <div class="row g-2 mt-1">
            <div class="col-6"><label class="mk-lb" for="mkTxCor">Cor</label><input type="color" class="form-control form-control-color w-100" id="mkTxCor" data-k="texto.cor"></div>
            <div class="col-6"><label class="mk-lb" for="mkTxCt">Contorno</label>
              <div class="d-flex gap-1"><input type="color" class="form-control form-control-color flex-grow-1" id="mkTxCt" data-k="texto.contorno" value="#ffffff"><button type="button" class="btn btn-outline-secondary btn-sm" id="mkTxSemCt" title="Sem contorno">Sem</button></div></div>
          </div>
          <div class="mk-rg mt-2"><label for="mkTxT">Tamanho</label><input type="range" id="mkTxT" min="6" max="90" step="1" data-k="texto.tam"><output></output></div>
          <div class="mk-rg"><label for="mkTxX">Horizontal</label><input type="range" id="mkTxX" min="-150" max="150" step="1" data-k="texto.x"><output></output></div>
          <div class="mk-rg"><label for="mkTxY">Vertical</label><input type="range" id="mkTxY" min="-150" max="150" step="1" data-k="texto.y"><output></output></div>
          <div class="mk-rg"><label for="mkTxR">Rotação</label><input type="range" id="mkTxR" min="-180" max="180" step="1" data-k="texto.rot"><output></output></div>
        </div>
      </div>

      <!-- CENA -->
      <div class="mk-aba" data-aba="cena" hidden>
        <label class="mk-lb">Fundo</label>
        <div class="mk-seg mb-2" data-seg="cena.fundo"><button type="button" data-v="gradiente">Degradê</button><button type="button" data-v="solido">Cor</button><button type="button" data-v="transparente">Transparente</button><button type="button" data-v="imagem">Foto</button></div>
        <div class="row g-2 mb-2" id="mkFundoCores">
          <div class="col-6"><label class="mk-lb" for="mkC1">Cor 1</label><input type="color" class="form-control form-control-color w-100" id="mkC1" data-k="cena.c1"></div>
          <div class="col-6" id="mkC2Box"><label class="mk-lb" for="mkC2">Cor 2</label><input type="color" class="form-control form-control-color w-100" id="mkC2" data-k="cena.c2"></div>
        </div>
        <div id="mkFundoFoto" hidden class="mb-2"><div class="mk-drop" id="mkEscFoto" tabindex="0" role="button" aria-label="Escolher foto do ambiente"><i class="bi bi-image fs-3" aria-hidden="true"></i><div><b>Foto do ambiente</b><div class="small text-muted">Toque aqui ou arraste a foto (mesa, estante, cozinha…).</div></div><input type="file" id="mkArqFoto" accept="image/png,image/jpeg,image/webp" hidden></div></div>
        <label class="mk-lb">Iluminação</label>
        <div class="mk-seg mb-2" data-seg="cena.luz" id="mkLuz"></div>
        <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="mkSombra" data-k="cena.sombra"><label class="form-check-label" for="mkSombra">Sombra no chão</label></div>
        <label class="mk-lb">Formato da imagem</label>
        <div class="mk-seg" data-seg="cena.prop" id="mkProp"></div>
      </div>

      <!-- EXPORTAR -->
      <div class="mk-aba" data-aba="exportar" hidden>
        <label class="mk-lb">Tamanho da imagem</label>
        <div class="mk-seg mb-2" id="mkLado"><button type="button" data-v="1080">1080</button><button type="button" data-v="2048" class="on">2048</button><button type="button" data-v="4096">4096</button></div>
        <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="mkTransp"><label class="form-check-label" for="mkTransp">PNG com fundo transparente</label></div>
        <div class="d-grid gap-2">
          <button type="button" class="btn btn-primary" id="mkBaixar"><i class="bi bi-download" aria-hidden="true"></i> Baixar imagem (PNG)</button>
          <button type="button" class="btn btn-outline-primary" id="mkCompartilhar"><i class="bi bi-share" aria-hidden="true"></i> Compartilhar / enviar à cliente</button>
          <button type="button" class="btn btn-outline-primary" id="mkVideo"><i class="bi bi-camera-video" aria-hidden="true"></i> Gravar vídeo girando 360°</button>
        </div>
        <div class="progress mt-3" id="mkProg" hidden><div class="progress-bar" style="width:0"></div></div>
        <div class="small text-muted mt-2" id="mkExpMsg">A imagem sai do mesmo jeito que você vê na tela, no formato escolhido em "Cena".</div>
      </div>
    </aside>
  </div>
</section>

<section id="mkGaleria" hidden>
  <div id="mkGalVazia" class="cardx text-center text-muted py-5" hidden><i class="bi bi-images fs-1 d-block mb-2" aria-hidden="true"></i>Nenhum mockup salvo ainda.<br>Monte um no Estúdio e toque em <b>Salvar na galeria</b>.</div>
  <div class="mk-gal" id="mkGal"></div>
</section>

<!-- Salvar -->
<div class="modal fade" id="mkModalSalvar" tabindex="-1" aria-labelledby="mkModalSalvarT" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="mkModalSalvarT">Salvar na galeria</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
    <div class="modal-body">
      <label class="form-label" for="mkNome">Nome</label>
      <input class="form-control mb-3" id="mkNome" maxlength="120" placeholder="Ex.: Caneca da Maria — formatura">
      <label class="form-label" for="mkPedido">Vincular a um pedido (opcional)</label>
      <select class="form-select" id="mkPedido"><option value="">Sem pedido</option></select>
      <div class="form-check mt-2" id="mkPedEnvBox" hidden><input class="form-check-input" type="checkbox" id="mkPedEnviar" checked><label class="form-check-label" for="mkPedEnviar">Mostrar para a cliente aprovar</label>
        <div class="form-text mt-0">O mockup entra nas artes do pedido. Desmarcado, fica como rascunho (só você vê).</div></div>
      <label class="form-label mt-3" for="mkProdFoto">Salvar também como foto de um produto (opcional)</label>
      <select class="form-select" id="mkProdFoto"><option value="">Não salvar em produto</option></select>
      <div class="d-flex flex-wrap gap-3 mt-2" id="mkProdModoBox" hidden role="radiogroup" aria-label="Tipo de foto do produto">
        <label class="form-check m-0"><input class="form-check-input" type="radio" name="mkProdModo" value="extra" checked> <span class="form-check-label">Foto extra (aparece na loja)</span></label>
        <label class="form-check m-0"><input class="form-check-input" type="radio" name="mkProdModo" value="principal"> <span class="form-check-label">Foto principal</span></label>
      </div>
      <div class="form-check mt-3" id="mkNovoBox" hidden><input class="form-check-input" type="checkbox" id="mkNovo"><label class="form-check-label" for="mkNovo">Salvar como um mockup novo (não substituir o aberto)</label></div>
      <div class="text-danger small mt-2" id="mkSalvarErro" hidden></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="button" class="btn btn-primary" id="mkConfirmaSalvar">Salvar</button></div>
  </div></div>
</div>
<!-- Excluir -->
<div class="modal fade" id="mkModalExcluir" tabindex="-1" aria-labelledby="mkModalExcluirT" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="mkModalExcluirT">Excluir mockup?</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
    <div class="modal-body">O mockup <b id="mkExcNome"></b> será apagado da galeria. Isso não pode ser desfeito.</div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="button" class="btn btn-danger" id="mkConfirmaExcluir">Excluir</button></div>
  </div></div>
</div>
<div class="toast-container position-fixed bottom-0 end-0 p-3 mk-toasts"><div class="toast align-items-center" id="mkToast" role="status" aria-live="polite"><div class="d-flex"><div class="toast-body" id="mkToastTxt"></div><button type="button" class="btn-close me-2 m-auto" data-bs-dismiss="toast" aria-label="Fechar"></button></div></div></div>
<?php page_end(); ?>
