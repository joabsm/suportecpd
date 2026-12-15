/* Seletores com miniaturas (Pedidos e Orçamentos): escolher cliente e escolher produtos.
   A tela de escolha abre DENTRO da janela do formulário, então não briga com o modal do Bootstrap. */
(function () {
  'use strict';
  var reais = function (v) { return Number(v).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' }); };
  var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
  var norm = function (s) { return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(); };
  var LIMITE = 80;

  function avatar(c, px) {
    px = px || 40;
    var st = 'width:' + px + 'px;height:' + px + 'px;font-size:' + Math.round(px * 0.4) + 'px';
    if (c.foto) return '<img class="av" style="' + st + '" src="arte.php?cliente=' + c.id + '&mini=1&v=' + encodeURIComponent(c.foto) + '" alt="" loading="lazy">';
    var ini = String(c.nome || '').trim().split(/\s+/).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('') || '?';
    var h = 0; for (var i = 0; i < c.nome.length; i++) h = (h * 31 + c.nome.charCodeAt(i)) % 360;
    return '<span class="av av-ini" style="' + st + ';--h:' + h + '" aria-hidden="true">' + esc(ini) + '</span>';
  }
  function miniProduto(p, px) {
    px = px || 48;
    var st = 'width:' + px + 'px;height:' + px + 'px';
    if (p && p.foto) return '<img class="pt" style="' + st + '" src="arte.php?produto=' + p.id + '&mini=1&v=' + encodeURIComponent(p.foto) + '" alt="" loading="lazy">';
    return '<span class="pt pt-vazio" style="' + st + '" aria-hidden="true"><i class="bi bi-box-seam"></i></span>';
  }

  /* cria a tela de escolha dentro do modal; devolve {el, fechar, busca, lista, rodape} */
  function abrirTela(host, titulo, placeholder, comRodape) {
    var el = document.createElement('div');
    el.className = 'sel-over'; el.setAttribute('role', 'dialog'); el.setAttribute('aria-label', titulo);
    el.innerHTML = '<div class="sel-head"><button type="button" class="btn btn-icon" data-fechar aria-label="Voltar"><i class="bi bi-arrow-left" aria-hidden="true"></i></button><b>' + esc(titulo) + '</b></div>'
      + '<div class="sel-busca"><i class="bi bi-search" aria-hidden="true"></i><input type="search" class="form-control" placeholder="' + esc(placeholder) + '" aria-label="' + esc(placeholder) + '" autocomplete="off"></div>'
      + '<div class="sel-lista"></div>' + (comRodape ? '<div class="sel-rodape"></div>' : '');
    host.appendChild(el);
    var t = { el: el, busca: el.querySelector('input'), lista: el.querySelector('.sel-lista'), rodape: el.querySelector('.sel-rodape') };
    t.fechar = function () { el.remove(); if (t.aoFechar) t.aoFechar(); };
    el.querySelector('[data-fechar]').onclick = t.fechar;
    el.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.stopPropagation(); t.fechar(); }
      else if (e.key === 'Enter' && e.target === t.busca) e.preventDefault();   // Enter não envia o formulário
    });
    setTimeout(function () { t.busca.focus(); }, 60);
    return t;
  }

  /* ---------- cliente ---------- */
  function escolherCliente(host, clientes, atual, aoEscolher) {
    var t = abrirTela(host, 'Escolher cliente', 'Buscar por nome ou telefone', false);
    function desenhar() {
      var q = norm(t.busca.value.trim()), dig = q.replace(/\D/g, '');
      var achados = clientes.filter(function (c) { return !q || norm(c.nome).indexOf(q) >= 0 || (dig && String(c.telefone || '').replace(/\D/g, '').indexOf(dig) >= 0); });
      var html = '';
      var texto = t.busca.value.trim();
      if (texto && !clientes.some(function (c) { return norm(c.nome) === q; }))
        html += '<button type="button" class="sel-linha sel-livre" data-livre><span class="av av-ini" style="width:44px;height:44px;--h:330"><i class="bi bi-person-plus"></i></span><span><b>Usar “' + esc(texto) + '”</b><small>Cliente sem cadastro: só o nome fica no pedido</small></span></button>';
      achados.slice(0, LIMITE).forEach(function (c) {
        html += '<button type="button" class="sel-linha' + (atual && norm(atual) === norm(c.nome) ? ' on' : '') + '" data-id="' + c.id + '">' + avatar(c, 44)
          + '<span><b>' + esc(c.nome) + '</b><small>' + esc(c.telefone || 'Sem telefone') + '</small></span></button>';
      });
      if (!achados.length && !texto) html += '<p class="text-secondary p-3 mb-0">Nenhum cliente cadastrado ainda.</p>';
      else if (!achados.length) html += '<p class="text-secondary small px-3 mb-0">Nenhum cliente com esse nome. Use o botão acima ou cadastre em Clientes.</p>';
      if (achados.length > LIMITE) html += '<p class="text-secondary small p-3 mb-0">Mostrando ' + LIMITE + ' de ' + achados.length + ' clientes. Digite para filtrar.</p>';
      t.lista.innerHTML = html;
    }
    t.busca.addEventListener('input', desenhar);
    t.lista.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      if (b.hasAttribute('data-livre')) aoEscolher({ nome: t.busca.value.trim().slice(0, 120), id: null, telefone: '' });
      else { var c = clientes.filter(function (x) { return String(x.id) === b.dataset.id; })[0]; if (c) aoEscolher(c); }
      t.fechar();
    });
    desenhar();
    return t;
  }

  /* ---------- produtos (pode tocar em vários e depois "Concluir") ---------- */
  function escolherProdutos(host, produtos, opc) {
    var t = abrirTela(host, 'Escolher produtos', 'Buscar produto', true);
    var tocados = 0;
    function desenhar() {
      var q = norm(t.busca.value.trim());
      var achados = produtos.filter(function (p) { return !q || norm(p.nome).indexOf(q) >= 0; });
      var html = '';
      if (opc.avulso && !q) html += '<button type="button" class="sel-prod sel-avulso" data-avulso><span class="pt pt-vazio"><i class="bi bi-pencil-square"></i></span><b>Item avulso</b><small>Não sai do estoque</small></button>';
      achados.slice(0, 200).forEach(function (p) {
        var n = opc.qtd(p.id), sem = Number(p.estoque) <= 0;
        html += '<button type="button" class="sel-prod' + (n ? ' on' : '') + '" data-id="' + p.id + '">'
          + (n ? '<span class="sel-n">' + n + '×</span>' : '') + miniProduto(p, 96)
          + '<b>' + esc(p.nome) + '</b><span class="sel-preco">' + (p.de ? '<s class="sel-de">' + reais(p.de) + '</s> ' : '') + reais(p.valor_venda) + (p.de ? ' <span class="sel-promo">promoção</span>' : '') + '</span>'
          + '<small class="' + (sem ? 'text-danger' : '') + '">' + (sem ? 'Sem estoque' : p.estoque + ' em estoque') + '</small></button>';
      });
      if (!achados.length) html += '<p class="text-secondary p-3 mb-0" style="grid-column:1/-1">Nenhum produto encontrado.</p>';
      t.lista.innerHTML = html;
      t.lista.classList.add('sel-grade');
      t.rodape.innerHTML = '<span class="small text-secondary">' + (tocados ? tocados + ' adicionado(s) neste pedido' : 'Toque no produto para adicionar') + '</span><button type="button" class="btn btn-primary" data-fim>Concluir</button>';
    }
    t.busca.addEventListener('input', desenhar);
    t.lista.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      var rol = t.lista.scrollTop;
      if (b.hasAttribute('data-avulso')) { opc.avulso(); t.fechar(); return; }
      var p = produtos.filter(function (x) { return String(x.id) === b.dataset.id; })[0];
      if (!p) return;
      opc.adicionar(p); tocados++; desenhar(); t.lista.scrollTop = rol;
    });
    t.rodape.addEventListener('click', function (e) { if (e.target.closest('[data-fim]')) t.fechar(); });
    desenhar();
    return t;
  }

  window.RainhaSel = { avatar: avatar, miniProduto: miniProduto, escolherCliente: escolherCliente, escolherProdutos: escolherProdutos, reais: reais };
})();
