<?php
// Estrutura do banco + migrações versionadas. Usado pelo atualizador (atualizar.php) depois de cada atualização.
// Tudo aqui é "idempotente": pode rodar quantas vezes quiser; só cria o que estiver faltando.
declare(strict_types=1);

function mg_existe(PDO $pdo, string $sql, array $p): bool { $s = $pdo->prepare($sql); $s->execute($p); return (bool)$s->fetchColumn(); }
function mg_tem_tabela(PDO $pdo, string $t): bool { return mg_existe($pdo, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]); }
function mg_tem_coluna(PDO $pdo, string $t, string $c): bool { return mg_existe($pdo, 'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c]); }
function mg_tem_indice(PDO $pdo, string $t, string $i): bool { return mg_existe($pdo, 'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$t, $i]); }
function mg_tem_fk(PDO $pdo, string $t, string $c): bool { return mg_existe($pdo, 'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL', [$t, $c]); }
function mg_rodar(PDO $pdo, array &$log, string $desc, string $sql): void {
    try { $pdo->exec($sql); $log[] = ['ok', $desc]; }
    catch (Throwable $x) { $log[] = ['erro', $desc . ' — ' . $x->getMessage()]; }
}

/** Confere todas as tabelas/colunas das versões anteriores e cria o que faltar. Devolve [[ 'ok'|'erro', mensagem ], ...] */
function migrar_banco(PDO $pdo): array {
    $log = [];
    $tabelas = [
     'usuarios' => 'CREATE TABLE usuarios (id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(80) NOT NULL, usuario VARCHAR(40) NOT NULL UNIQUE, senha_hash VARCHAR(255) NOT NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
     'login_falhas' => 'CREATE TABLE login_falhas (id INT AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(45) NOT NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (ip)) ENGINE=InnoDB',
     'despesas' => 'CREATE TABLE despesas (id INT AUTO_INCREMENT PRIMARY KEY, descricao VARCHAR(160) NOT NULL, categoria VARCHAR(40) NOT NULL DEFAULT \'Outros\', valor DECIMAL(10,2) NOT NULL, data_despesa DATE NOT NULL, forma VARCHAR(30) NOT NULL DEFAULT \'Pix\', criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (data_despesa)) ENGINE=InnoDB',
    ];
    foreach ($tabelas as $t => $sql) {
        if (mg_tem_tabela($pdo, $t)) $log[] = ['ok', "Tabela $t já existe"];
        else mg_rodar($pdo, $log, "Criada a tabela $t", $sql);
    }

    // Colunas novas dos pedidos
    if (mg_tem_coluna($pdo, 'pedidos', 'custo_extra')) $log[] = ['ok', 'pedidos.custo_extra já existe'];
    else mg_rodar($pdo, $log, 'Criada a coluna pedidos.custo_extra', 'ALTER TABLE pedidos ADD COLUMN custo_extra DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER valor');

    if (mg_tem_coluna($pdo, 'pedidos', 'venda_id')) $log[] = ['ok', 'pedidos.venda_id já existe'];
    else mg_rodar($pdo, $log, 'Criada a coluna pedidos.venda_id', 'ALTER TABLE pedidos ADD COLUMN venda_id INT NULL AFTER status');

    if (mg_tem_coluna($pdo, 'pedidos', 'venda_id') && !mg_tem_fk($pdo, 'pedidos', 'venda_id'))
        mg_rodar($pdo, $log, 'Criado o vínculo pedidos.venda_id → vendas', 'ALTER TABLE pedidos ADD CONSTRAINT fk_pedidos_venda FOREIGN KEY (venda_id) REFERENCES vendas(id) ON DELETE SET NULL');

    // Pagamentos dos pedidos (depende de pedidos)
    if (mg_tem_tabela($pdo, 'pedido_pagamentos')) $log[] = ['ok', 'Tabela pedido_pagamentos já existe'];
    else mg_rodar($pdo, $log, 'Criada a tabela pedido_pagamentos', 'CREATE TABLE pedido_pagamentos (id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NOT NULL, valor DECIMAL(10,2) NOT NULL, forma VARCHAR(30) NOT NULL, data_pagamento DATE NOT NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE) ENGINE=InnoDB');

    // Arte do pedido
    foreach ([['arte_arquivo', 'VARCHAR(80) NULL'], ['arte_status', "ENUM('Sem arte','Enviada','Aprovada') NOT NULL DEFAULT 'Sem arte'"]] as [$col, $def]) {
        if (mg_tem_coluna($pdo, 'pedidos', $col)) $log[] = ['ok', "pedidos.$col já existe"];
        else mg_rodar($pdo, $log, "Criada a coluna pedidos.$col", "ALTER TABLE pedidos ADD COLUMN $col $def");
    }
    // Orçamentos
    if (mg_tem_tabela($pdo, 'orcamentos')) $log[] = ['ok', 'Tabela orcamentos já existe'];
    else mg_rodar($pdo, $log, 'Criada a tabela orcamentos', "CREATE TABLE orcamentos (id INT AUTO_INCREMENT PRIMARY KEY, cliente_id INT NULL, cliente_nome VARCHAR(120) NOT NULL, validade DATE NULL, desconto DECIMAL(10,2) NOT NULL DEFAULT 0, observacoes TEXT NULL, status ENUM('Aberto','Aprovado','Recusado','Convertido') NOT NULL DEFAULT 'Aberto', pedido_id INT NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE SET NULL, FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE SET NULL) ENGINE=InnoDB");
    if (mg_tem_tabela($pdo, 'orcamento_itens')) $log[] = ['ok', 'Tabela orcamento_itens já existe'];
    else mg_rodar($pdo, $log, 'Criada a tabela orcamento_itens', 'CREATE TABLE orcamento_itens (id INT AUTO_INCREMENT PRIMARY KEY, orcamento_id INT NOT NULL, produto_id INT NULL, descricao VARCHAR(200) NOT NULL, quantidade INT NOT NULL DEFAULT 1, valor_unit DECIMAL(10,2) NOT NULL DEFAULT 0, FOREIGN KEY (orcamento_id) REFERENCES orcamentos(id) ON DELETE CASCADE, FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL) ENGINE=InnoDB');

    // Catálogo e mensagens
    if (mg_tem_tabela($pdo, 'configuracoes')) $log[] = ['ok', 'Tabela configuracoes já existe'];
    else mg_rodar($pdo, $log, 'Criada a tabela configuracoes', 'CREATE TABLE configuracoes (chave VARCHAR(40) PRIMARY KEY, valor TEXT NULL) ENGINE=InnoDB');
    foreach ([['descricao', 'VARCHAR(200) NULL'], ['foto', 'VARCHAR(80) NULL'], ['no_catalogo', 'TINYINT(1) NOT NULL DEFAULT 1']] as [$col, $def]) {
        if (mg_tem_coluna($pdo, 'produtos', $col)) $log[] = ['ok', "produtos.$col já existe"];
        else mg_rodar($pdo, $log, "Criada a coluna produtos.$col", "ALTER TABLE produtos ADD COLUMN $col $def");
    }

    // Novos status de pedido (Aguardando retirada e Saiu para entrega)
    $tipoStatus = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'status'")->fetchColumn();
    if (str_contains($tipoStatus, 'Aguardando retirada') && str_contains($tipoStatus, 'Saiu para entrega')) $log[] = ['ok', 'Status de pedido já atualizados'];
    else mg_rodar($pdo, $log, 'Incluídos os status Aguardando retirada e Saiu para entrega', "ALTER TABLE pedidos MODIFY status ENUM('Novo','Em produção','Pronto','Aguardando retirada','Saiu para entrega','Entregue') NOT NULL DEFAULT 'Novo'");

    // Fornecedores e compras
    if (mg_tem_tabela($pdo, 'fornecedores')) $log[] = ['ok', 'Tabela fornecedores já existe'];
    else mg_rodar($pdo, $log, 'Criada a tabela fornecedores', 'CREATE TABLE fornecedores (id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, telefone VARCHAR(30) NULL, observacoes TEXT NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    if (mg_tem_coluna($pdo, 'produtos', 'fornecedor_id')) $log[] = ['ok', 'produtos.fornecedor_id já existe'];
    else mg_rodar($pdo, $log, 'Criada a coluna produtos.fornecedor_id', 'ALTER TABLE produtos ADD COLUMN fornecedor_id INT NULL');
    if (mg_tem_coluna($pdo, 'produtos', 'fornecedor_id') && !mg_tem_fk($pdo, 'produtos', 'fornecedor_id'))
        mg_rodar($pdo, $log, 'Criado o vínculo produtos.fornecedor_id → fornecedores', 'ALTER TABLE produtos ADD CONSTRAINT fk_produtos_fornecedor FOREIGN KEY (fornecedor_id) REFERENCES fornecedores(id) ON DELETE SET NULL');
    if (mg_tem_tabela($pdo, 'compras')) $log[] = ['ok', 'Tabela compras já existe'];
    else mg_rodar($pdo, $log, 'Criada a tabela compras', 'CREATE TABLE compras (id INT AUTO_INCREMENT PRIMARY KEY, fornecedor_id INT NOT NULL, data_compra DATE NOT NULL, observacoes VARCHAR(255) NULL, total DECIMAL(10,2) NOT NULL DEFAULT 0, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (data_compra), FOREIGN KEY (fornecedor_id) REFERENCES fornecedores(id) ON DELETE RESTRICT) ENGINE=InnoDB');
    if (mg_tem_tabela($pdo, 'compra_itens')) $log[] = ['ok', 'Tabela compra_itens já existe'];
    else mg_rodar($pdo, $log, 'Criada a tabela compra_itens', 'CREATE TABLE compra_itens (id INT AUTO_INCREMENT PRIMARY KEY, compra_id INT NOT NULL, produto_id INT NULL, descricao VARCHAR(160) NOT NULL, quantidade INT NOT NULL, valor_unit DECIMAL(10,2) NOT NULL, estoque_ok TINYINT(1) NOT NULL DEFAULT 0, FOREIGN KEY (compra_id) REFERENCES compras(id) ON DELETE CASCADE, FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL) ENGINE=InnoDB');

    // Código de barras dos produtos
    if (mg_tem_coluna($pdo, 'produtos', 'codigo_barras')) $log[] = ['ok', 'produtos.codigo_barras já existe'];
    else mg_rodar($pdo, $log, 'Criada a coluna produtos.codigo_barras', 'ALTER TABLE produtos ADD COLUMN codigo_barras VARCHAR(30) NULL');
    if (mg_tem_coluna($pdo, 'produtos', 'codigo_barras')) {
        if (mg_existe($pdo, "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND INDEX_NAME = 'uk_produtos_codigo'", [])) $log[] = ['ok', 'Índice único do código de barras já existe'];
        else mg_rodar($pdo, $log, 'Criado o índice único do código de barras', 'ALTER TABLE produtos ADD UNIQUE KEY uk_produtos_codigo (codigo_barras)');
    }

    // Crédito das fotos escolhidas na internet
    if (mg_tem_coluna($pdo, 'produtos', 'foto_credito')) $log[] = ['ok', 'produtos.foto_credito já existe'];
    else mg_rodar($pdo, $log, 'Criada a coluna produtos.foto_credito', 'ALTER TABLE produtos ADD COLUMN foto_credito VARCHAR(255) NULL');

    // Vários produtos por pedido (a baixa de estoque na entrega vale para todos)
    if (mg_tem_tabela($pdo, 'pedido_itens')) $log[] = ['ok', 'Tabela pedido_itens já existe'];
    else mg_rodar($pdo, $log, 'Criada a tabela pedido_itens', 'CREATE TABLE pedido_itens (id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NOT NULL, produto_id INT NULL, descricao VARCHAR(200) NOT NULL, quantidade INT NOT NULL DEFAULT 1, valor_unit DECIMAL(10,2) NOT NULL DEFAULT 0, FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE, FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL) ENGINE=InnoDB');

    return $log;
}

/**
 * Migrações NOVAS (a partir da v1.0.0): adicione aqui, com id único e crescente. Cada uma roda uma única vez
 * e fica registrada na tabela migracoes_aplicadas. Exemplo:
 *   '2026-12-01_exemplo' => ['Cria a coluna X em clientes', function (PDO $pdo) {
 *       if (!mg_tem_coluna($pdo, 'clientes', 'x')) $pdo->exec('ALTER TABLE clientes ADD COLUMN x VARCHAR(40) NULL');
 *   }],
 */
function lista_migracoes(): array {
    return [
        '2026-12-01_metas' => ['Criada a tabela de metas de vendas', function (PDO $pdo) {
            if (!mg_tem_tabela($pdo, 'metas')) $pdo->exec('CREATE TABLE metas (mes CHAR(7) PRIMARY KEY, valor_vendas DECIMAL(10,2) NOT NULL, valor_lucro DECIMAL(10,2) NULL) ENGINE=InnoDB');
        }],
        '2026-12-02_mockups' => ['Criada a tabela da galeria de mockups', function (PDO $pdo) {
            if (!mg_tem_tabela($pdo, 'mockups')) $pdo->exec('CREATE TABLE mockups (id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, produto VARCHAR(30) NOT NULL, pedido_id INT NULL, arquivo VARCHAR(80) NOT NULL, arte_arquivo VARCHAR(80) NULL, projeto MEDIUMTEXT NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE SET NULL) ENGINE=InnoDB');
        }],
        '2026-12-08_desconto_foto_metas' => ['Desconto nos pedidos, foto dos clientes e metas semanais/diárias', function (PDO $pdo) {
            if (!mg_tem_coluna($pdo, 'pedidos', 'desconto')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN desconto DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER valor');
            if (!mg_tem_coluna($pdo, 'clientes', 'foto')) $pdo->exec('ALTER TABLE clientes ADD COLUMN foto VARCHAR(80) NULL');
            if (!mg_tem_tabela($pdo, 'metas_periodo')) $pdo->exec("CREATE TABLE metas_periodo (tipo ENUM('semana','dia') NOT NULL, chave CHAR(10) NOT NULL, valor_vendas DECIMAL(10,2) NOT NULL, valor_lucro DECIMAL(10,2) NULL, PRIMARY KEY (tipo, chave)) ENGINE=InnoDB");
        }],
        '2026-12-09_login_lembrar' => ['Criada a tabela do "manter conectado"', function (PDO $pdo) {
            if (!mg_tem_tabela($pdo, 'login_lembrar')) $pdo->exec('CREATE TABLE login_lembrar (seletor CHAR(16) PRIMARY KEY, usuario_id INT NOT NULL, token_hash CHAR(64) NOT NULL, expira DATETIME NOT NULL, INDEX (usuario_id), FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE) ENGINE=InnoDB');
        }],
        '2026-12-12_loja_online' => ['Loja online: pedidos do site, artes do cliente e limite de envios', function (PDO $pdo) {
            if (!mg_tem_coluna($pdo, 'pedidos', 'origem')) $pdo->exec("ALTER TABLE pedidos ADD COLUMN origem VARCHAR(10) NOT NULL DEFAULT 'Painel'");
            if (!mg_tem_coluna($pdo, 'pedidos', 'telefone_contato')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN telefone_contato VARCHAR(30) NULL');
            if (!mg_tem_coluna($pdo, 'pedidos', 'endereco_entrega')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN endereco_entrega TEXT NULL');
            if (!mg_tem_tabela($pdo, 'pedido_artes')) $pdo->exec('CREATE TABLE pedido_artes (id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NOT NULL, arquivo VARCHAR(80) NOT NULL, rotulo VARCHAR(160) NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE) ENGINE=InnoDB');
            if (!mg_tem_tabela($pdo, 'loja_limite')) $pdo->exec('CREATE TABLE loja_limite (id INT AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(45) NOT NULL, tipo VARCHAR(12) NOT NULL, criado_em DATETIME NOT NULL, INDEX (ip, tipo)) ENGINE=InnoDB');
        }],
        '2026-12-14_loja_entrega_promo_push' => ['Loja: entrega/frete, promoções, cupons, arte em 3D e avisos push', function (PDO $pdo) {
            if (!mg_tem_coluna($pdo, 'pedidos', 'entrega_tipo')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN entrega_tipo VARCHAR(10) NULL');
            if (!mg_tem_coluna($pdo, 'pedidos', 'arte_visao')) $pdo->exec("ALTER TABLE pedidos ADD COLUMN arte_visao VARCHAR(12) NOT NULL DEFAULT 'foto'");
            if (!mg_tem_coluna($pdo, 'produtos', 'preco_promo')) $pdo->exec('ALTER TABLE produtos ADD COLUMN preco_promo DECIMAL(10,2) NULL');
            if (!mg_tem_coluna($pdo, 'produtos', 'promo_ate')) $pdo->exec('ALTER TABLE produtos ADD COLUMN promo_ate DATE NULL');
            if (!mg_tem_tabela($pdo, 'loja_cupons')) $pdo->exec('CREATE TABLE loja_cupons (id INT AUTO_INCREMENT PRIMARY KEY, codigo VARCHAR(30) NOT NULL, tipo VARCHAR(8) NOT NULL DEFAULT \'percent\', valor DECIMAL(10,2) NOT NULL DEFAULT 0, minimo DECIMAL(10,2) NOT NULL DEFAULT 0, valido_ate DATE NULL, limite INT NULL, usos INT NOT NULL DEFAULT 0, ativo TINYINT(1) NOT NULL DEFAULT 1, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_cupom_codigo (codigo)) ENGINE=InnoDB');
            if (!mg_tem_tabela($pdo, 'push_inscricoes')) $pdo->exec('CREATE TABLE push_inscricoes (id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NOT NULL, endpoint_hash CHAR(64) NOT NULL, endpoint VARCHAR(600) NOT NULL, p256dh VARCHAR(120) NOT NULL, auth VARCHAR(60) NOT NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_push (pedido_id, endpoint_hash), FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE) ENGINE=InnoDB');
        }],
        '2026-12-13_produto_detalhes' => ['Produtos: campo "detalhes" para a loja online', function (PDO $pdo) {
            if (!mg_tem_coluna($pdo, 'produtos', 'detalhes')) $pdo->exec('ALTER TABLE produtos ADD COLUMN detalhes TEXT NULL');
        }],
        '2026-12-15_pix_mercadopago' => ['Pagamento por Pix (Mercado Pago): colunas em pedidos e tabela pedido_pix', function (PDO $pdo) {
            if (!mg_tem_coluna($pdo, 'pedidos', 'email_contato')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN email_contato VARCHAR(120) NULL');
            if (!mg_tem_coluna($pdo, 'pedidos', 'pgto_forma')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN pgto_forma VARCHAR(10) NULL');
            if (!mg_tem_coluna($pdo, 'pedidos', 'pgto_status')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN pgto_status VARCHAR(12) NULL');
            if (!mg_tem_tabela($pdo, 'pedido_pix')) $pdo->exec('CREATE TABLE pedido_pix (id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NOT NULL, mp_order VARCHAR(40) NOT NULL, valor DECIMAL(10,2) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT \'Aguardando\', qr TEXT NULL, qr_img MEDIUMTEXT NULL, url VARCHAR(300) NULL, expira DATETIME NULL, checado DATETIME NULL, pago_em DATETIME NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_pix_order (mp_order), KEY idx_pix_pedido (pedido_id), FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE) ENGINE=InnoDB');
        }],
        '2026-12-16_contas_comprovante' => ['Loja: contas de clientes (login opcional) e dados do comprovante de pagamento', function (PDO $pdo) {
            if (!mg_tem_tabela($pdo, 'loja_contas')) $pdo->exec('CREATE TABLE loja_contas (id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, telefone VARCHAR(30) NOT NULL, tel_chave VARCHAR(15) NOT NULL, email VARCHAR(120) NOT NULL, endereco TEXT NULL, senha VARCHAR(255) NOT NULL, falhas INT NOT NULL DEFAULT 0, bloqueada_ate DATETIME NULL, ultimo_acesso DATETIME NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_conta_tel (tel_chave), UNIQUE KEY uk_conta_email (email)) ENGINE=InnoDB');
            if (!mg_tem_tabela($pdo, 'loja_conta_lembrar')) $pdo->exec('CREATE TABLE loja_conta_lembrar (id INT AUTO_INCREMENT PRIMARY KEY, conta_id INT NOT NULL, seletor CHAR(16) NOT NULL, token_hash CHAR(64) NOT NULL, expira DATETIME NOT NULL, UNIQUE KEY uk_cl_seletor (seletor), FOREIGN KEY (conta_id) REFERENCES loja_contas(id) ON DELETE CASCADE) ENGINE=InnoDB');
            if (!mg_tem_coluna($pdo, 'pedidos', 'conta_id')) { $pdo->exec('ALTER TABLE pedidos ADD COLUMN conta_id INT NULL'); $pdo->exec('ALTER TABLE pedidos ADD KEY idx_pedido_conta (conta_id)'); }
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'mp_order')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN mp_order VARCHAR(40) NULL');
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'mp_pagamento')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN mp_pagamento VARCHAR(60) NULL');
        }],
        '2026-12-17_cancelamento_baixas' => ['Cancelamento de pedidos, baixas no fluxo de caixa (só controle), categoria de produtos', function (PDO $pdo) {
            $tipo = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'status'")->fetchColumn();
            if (!str_contains($tipo, 'Cancelado')) $pdo->exec("ALTER TABLE pedidos MODIFY status ENUM('Novo','Em produção','Pronto','Aguardando retirada','Saiu para entrega','Entregue','Cancelado') NOT NULL DEFAULT 'Novo'");
            if (!mg_tem_coluna($pdo, 'pedidos', 'cancel_pedido_em')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN cancel_pedido_em DATETIME NULL');
            if (!mg_tem_coluna($pdo, 'pedidos', 'cancel_motivo')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN cancel_motivo VARCHAR(300) NULL');
            if (!mg_tem_coluna($pdo, 'pedidos', 'cancel_resposta')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN cancel_resposta VARCHAR(300) NULL');
            if (!mg_tem_coluna($pdo, 'pedidos', 'cancelado_em')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN cancelado_em DATETIME NULL');
            if (!mg_tem_coluna($pdo, 'pedidos', 'cancelado_por')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN cancelado_por VARCHAR(10) NULL');
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'estornado')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN estornado TINYINT(1) NOT NULL DEFAULT 0');
            if (!mg_tem_tabela($pdo, 'pedido_baixas')) $pdo->exec("CREATE TABLE pedido_baixas (id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NULL, cliente_nome VARCHAR(120) NOT NULL, descricao VARCHAR(250) NULL, valor DECIMAL(10,2) NOT NULL DEFAULT 0, pago DECIMAL(10,2) NOT NULL DEFAULT 0, devolvido TINYINT(1) NOT NULL DEFAULT 0, motivo VARCHAR(10) NOT NULL DEFAULT 'Cancelado', quem VARCHAR(10) NULL, obs VARCHAR(300) NULL, data DATE NOT NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY idx_baixa_pedido (pedido_id), KEY idx_baixa_data (data)) ENGINE=InnoDB");
            if (!mg_tem_coluna($pdo, 'produtos', 'categoria')) $pdo->exec('ALTER TABLE produtos ADD COLUMN categoria VARCHAR(40) NULL');
        }],
        '2026-12-24_avaliacoes' => ['Avaliações das clientes (corações, comentário e foto) e configuração da política de privacidade', function (PDO $pdo) {
            if (!mg_tem_tabela($pdo, 'avaliacoes')) $pdo->exec("CREATE TABLE avaliacoes (
              id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NOT NULL, item_id INT NOT NULL, produto_id INT NULL,
              produto_nome VARCHAR(160) NOT NULL DEFAULT '', cliente_nome VARCHAR(120) NOT NULL DEFAULT '', nome_publico VARCHAR(40) NOT NULL DEFAULT '',
              nota TINYINT NOT NULL, texto VARCHAR(600) NOT NULL DEFAULT '', foto VARCHAR(60) NULL,
              status VARCHAR(12) NOT NULL DEFAULT 'Pendente', resposta VARCHAR(400) NULL, resposta_em DATETIME NULL,
              criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_aval_item (item_id), KEY idx_aval_prod (produto_id, status), KEY idx_aval_status (status), KEY idx_aval_pedido (pedido_id)
            ) ENGINE=InnoDB");
            if (mg_tem_tabela($pdo, 'loja_contas') && !mg_tem_coluna($pdo, 'loja_contas', 'aceite_privacidade')) $pdo->exec('ALTER TABLE loja_contas ADD COLUMN aceite_privacidade DATETIME NULL');
        }],
        '2026-12-23_pedido_excluido' => ['Pedido entregue pode ser excluído sem apagar a venda, o caixa e o estoque (fica guardado para ver os detalhes)', function (PDO $pdo) {
            if (!mg_tem_coluna($pdo, 'pedidos', 'excluido_em')) $pdo->exec('ALTER TABLE pedidos ADD COLUMN excluido_em DATETIME NULL, ADD KEY idx_pedido_excluido (excluido_em)');
        }],
        '2026-12-22_vendas_pedido' => ['Venda guarda de qual pedido veio (as vendas feitas à mão sempre entram no Fluxo de caixa)', function (PDO $pdo) {
            if (!mg_tem_coluna($pdo, 'vendas', 'pedido_id')) $pdo->exec('ALTER TABLE vendas ADD COLUMN pedido_id INT NULL, ADD KEY idx_venda_pedido (pedido_id)');
            // liga só quando a venda é mesmo a do pedido entregue (itens iguais); um número reaproveitado não engana
            $pdo->exec("UPDATE vendas v JOIN pedidos p ON p.venda_id = v.id SET v.pedido_id = p.id
                WHERE v.pedido_id IS NULL AND p.status = 'Entregue'
                  AND EXISTS (SELECT 1 FROM venda_itens vi WHERE vi.venda_id = v.id AND (vi.produto_nome LIKE CONCAT('Pedido #', p.id, ' %')
                       OR EXISTS (SELECT 1 FROM pedido_itens pi WHERE pi.pedido_id = p.id AND pi.descricao = vi.produto_nome)))");
            // pedido apontando para venda que não é dele (entrega desfeita sem limpar o vínculo): limpa
            $pdo->exec('UPDATE pedidos p LEFT JOIN vendas v ON v.id = p.venda_id AND v.pedido_id = p.id SET p.venda_id = NULL WHERE p.venda_id IS NOT NULL AND v.id IS NULL');
        }],
        '2026-12-21_painel_eventos' => ['Avisos com som no painel: cancelamento e arte aprovada pela cliente', function (PDO $pdo) {
            if (!mg_tem_tabela($pdo, 'painel_eventos')) $pdo->exec('CREATE TABLE painel_eventos (id INT AUTO_INCREMENT PRIMARY KEY, tipo VARCHAR(20) NOT NULL, pedido_id INT NULL, titulo VARCHAR(150) NOT NULL, texto VARCHAR(250) NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
        }],
        '2026-12-20_artes_fotos' => ['Várias artes por pedido (aprovação uma a uma) e várias fotos por produto', function (PDO $pdo) {
            if (!mg_tem_tabela($pdo, 'pedido_provas')) $pdo->exec("CREATE TABLE pedido_provas (id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NOT NULL, arquivo VARCHAR(80) NOT NULL, rotulo VARCHAR(120) NULL, visao VARCHAR(12) NOT NULL DEFAULT 'foto', status VARCHAR(10) NOT NULL DEFAULT 'Enviada', mockup_id INT NULL, ordem INT NOT NULL DEFAULT 0, aprovado_em DATETIME NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY idx_prova_pedido (pedido_id), FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE, FOREIGN KEY (mockup_id) REFERENCES mockups(id) ON DELETE SET NULL) ENGINE=InnoDB");
            // a arte única de cada pedido vira a primeira arte da lista
            $pdo->exec("INSERT INTO pedido_provas (pedido_id, arquivo, visao, status, aprovado_em, criado_em)
                SELECT p.id, p.arte_arquivo, p.arte_visao, CASE p.arte_status WHEN 'Aprovada' THEN 'Aprovada' WHEN 'Enviada' THEN 'Enviada' ELSE 'Rascunho' END,
                       IF(p.arte_status = 'Aprovada', p.criado_em, NULL), p.criado_em
                FROM pedidos p WHERE p.arte_arquivo IS NOT NULL AND p.arte_arquivo <> '' AND NOT EXISTS (SELECT 1 FROM pedido_provas x WHERE x.pedido_id = p.id)");
            if (!mg_tem_tabela($pdo, 'produto_fotos')) $pdo->exec('CREATE TABLE produto_fotos (id INT AUTO_INCREMENT PRIMARY KEY, produto_id INT NOT NULL, arquivo VARCHAR(80) NOT NULL, ordem INT NOT NULL DEFAULT 0, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY idx_pfoto_produto (produto_id), FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE) ENGINE=InnoDB');
        }],
        '2026-12-18_cartao_taxas' => ['Cartão pelo Mercado Pago (Checkout Pro) e controle de taxas dos pagamentos', function (PDO $pdo) {
            if (!mg_tem_tabela($pdo, 'pedido_cartao')) $pdo->exec("CREATE TABLE pedido_cartao (id INT AUTO_INCREMENT PRIMARY KEY, pedido_id INT NOT NULL, preferencia VARCHAR(80) NOT NULL, valor DECIMAL(10,2) NOT NULL, acrescimo DECIMAL(10,2) NOT NULL DEFAULT 0, total DECIMAL(10,2) NOT NULL, url VARCHAR(400) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'Aguardando', detalhe VARCHAR(60) NULL, mp_pagamento VARCHAR(30) NULL, expira DATETIME NULL, checado DATETIME NULL, pago_em DATETIME NULL, criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_cartao_pref (preferencia), KEY idx_cartao_pedido (pedido_id), FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE) ENGINE=InnoDB");
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'taxa')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN taxa DECIMAL(10,2) NULL');
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'taxa_estimada')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN taxa_estimada TINYINT(1) NOT NULL DEFAULT 0');
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'acrescimo')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN acrescimo DECIMAL(10,2) NOT NULL DEFAULT 0');
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'liquido')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN liquido DECIMAL(10,2) NULL');
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'parcelas')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN parcelas TINYINT NULL');
            if (!mg_tem_coluna($pdo, 'pedido_pagamentos', 'liberacao')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD COLUMN liberacao DATE NULL');
            if (!mg_tem_indice($pdo, 'pedido_pagamentos', 'idx_pag_mp')) $pdo->exec('ALTER TABLE pedido_pagamentos ADD KEY idx_pag_mp (mp_pagamento)');
        }],
    ];
}

/** Roda a conferência da estrutura + as migrações pendentes. Lança exceção se algo falhar. Devolve o relatório. */
function rodar_migracoes(PDO $pdo): array {
    $rel = [];
    $pdo->exec('CREATE TABLE IF NOT EXISTS migracoes_aplicadas (id VARCHAR(80) PRIMARY KEY, aplicada_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $base = migrar_banco($pdo);
    $erros = array_filter($base, fn($l) => $l[0] === 'erro');
    if ($erros) throw new RuntimeException('Conferência do banco: ' . implode(' | ', array_map(fn($l) => $l[1], $erros)));
    $criou = array_filter($base, fn($l) => !str_contains($l[1], 'já existe') && !str_contains($l[1], 'já atualizados'));
    foreach ($criou as $l) $rel[] = $l[1];
    $feitas = $pdo->query('SELECT id FROM migracoes_aplicadas')->fetchAll(PDO::FETCH_COLUMN);
    foreach (lista_migracoes() as $id => [$desc, $fn]) {
        if (in_array($id, $feitas, true)) continue;
        $fn($pdo);
        $pdo->prepare('INSERT INTO migracoes_aplicadas (id) VALUES (?)')->execute([$id]);
        $rel[] = $desc;
    }
    schema_marcar($pdo);
    return $rel;
}

/** Guarda em qual versão do sistema o banco foi conferido (para não repetir a conferência a cada página). */
function schema_marcar(PDO $pdo, string $valor = ''): void {
    $v = $valor !== '' ? $valor : (is_file(__DIR__ . '/../VERSION') ? trim((string)file_get_contents(__DIR__ . '/../VERSION')) : '');
    if ($v === '') return;
    try { $pdo->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute(['schema_versao', $v]); } catch (Throwable) {}
}

/**
 * Se os arquivos foram trocados à mão (FTP) e o atualizador não rodou, atualiza o banco sozinho, uma vez por versão.
 * Nunca derruba a página: se der erro, anota em configuracoes.schema_erro e segue (dá para rodar de novo em Atualizações).
 */
function schema_garantir(PDO $pdo, string $versao): void {
    $trancou = false;
    try {
        $trancou = (bool)$pdo->query("SELECT GET_LOCK('rainha_migrar', 0)")->fetchColumn();
        if (!$trancou) return;   // outra página já está atualizando
        try { rodar_migracoes($pdo); $pdo->prepare('DELETE FROM configuracoes WHERE chave = ?')->execute(['schema_erro']); }
        catch (Throwable $x) {
            schema_marcar($pdo, $versao);   // não tenta de novo a cada página
            $pdo->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute(['schema_erro', mb_substr(date('d/m/Y H:i') . ' · ' . $x->getMessage(), 0, 500)]);
        }
    } catch (Throwable) {
    } finally {
        if ($trancou) { try { $pdo->query("SELECT RELEASE_LOCK('rainha_migrar')")->fetchColumn(); } catch (Throwable) {} }
    }
}
