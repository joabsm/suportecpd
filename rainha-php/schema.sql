-- Estrutura do banco. Importe DENTRO de um banco já criado (no phpMyAdmin: escolha o banco e use Importar).
-- Local:  mysql -u root -p -e "CREATE DATABASE rainha_personalizados CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
--         mysql -u root -p rainha_personalizados < schema.sql

CREATE TABLE usuarios (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(80) NOT NULL,
  usuario VARCHAR(40) NOT NULL UNIQUE,
  senha_hash VARCHAR(255) NOT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE login_lembrar (
  seletor CHAR(16) PRIMARY KEY,
  usuario_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expira DATETIME NOT NULL,
  INDEX (usuario_id),
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE login_falhas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (ip)
) ENGINE=InnoDB;

CREATE TABLE configuracoes (
  chave VARCHAR(40) PRIMARY KEY,
  valor TEXT NULL
) ENGINE=InnoDB;

CREATE TABLE clientes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NOT NULL,
  telefone VARCHAR(30) NULL,
  endereco TEXT NULL,
  data_nascimento DATE NULL,
  foto VARCHAR(80) NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE fornecedores (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NOT NULL,
  telefone VARCHAR(30) NULL,
  observacoes TEXT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE produtos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NOT NULL,
  estoque INT NOT NULL DEFAULT 0,
  valor_custo DECIMAL(10,2) NOT NULL DEFAULT 0,
  valor_venda DECIMAL(10,2) NOT NULL DEFAULT 0,
  descricao VARCHAR(200) NULL,
  preco_promo DECIMAL(10,2) NULL,    -- preço promocional na loja online
  promo_ate DATE NULL,               -- última data da promoção (vazio = sem fim)
  detalhes TEXT NULL,                -- texto longo mostrado na loja online (tamanho, material, prazo...)
  categoria VARCHAR(40) NULL,        -- filtro da loja online (Canecas, Copos e garrafas...)
  foto VARCHAR(80) NULL,
  foto_credito VARCHAR(255) NULL,   -- crédito do autor quando a foto veio da internet (CC BY)
  no_catalogo TINYINT(1) NOT NULL DEFAULT 1,
  fornecedor_id INT NULL,
  codigo_barras VARCHAR(30) NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_produtos_codigo (codigo_barras),
  FOREIGN KEY (fornecedor_id) REFERENCES fornecedores(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE vendas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cliente_id INT NULL,
  data_venda DATE NOT NULL,
  forma_pagamento VARCHAR(30) NOT NULL,
  total DECIMAL(10,2) NOT NULL DEFAULT 0,
  custo_total DECIMAL(10,2) NOT NULL DEFAULT 0,
  pedido_id INT NULL,             -- venda gerada pela entrega de um pedido (não entra de novo no Fluxo: o dinheiro veio pelos pagamentos)
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (data_venda),
  KEY idx_venda_pedido (pedido_id),
  FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE venda_itens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  venda_id INT NOT NULL,
  produto_id INT NULL,
  produto_nome VARCHAR(120) NOT NULL,
  quantidade INT NOT NULL,
  valor_unit DECIMAL(10,2) NOT NULL,
  custo_unit DECIMAL(10,2) NOT NULL,
  FOREIGN KEY (venda_id) REFERENCES vendas(id) ON DELETE CASCADE,
  FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE loja_contas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NOT NULL,
  telefone VARCHAR(30) NOT NULL,
  tel_chave VARCHAR(15) NOT NULL,                 -- só os dígitos do telefone (sem o 55) para entrar e não repetir
  email VARCHAR(120) NOT NULL,
  endereco TEXT NULL,                             -- endereço padrão para delivery
  senha VARCHAR(255) NOT NULL,                    -- hash (password_hash); a senha nunca é guardada
  falhas INT NOT NULL DEFAULT 0,
  bloqueada_ate DATETIME NULL,
  ultimo_acesso DATETIME NULL,
  aceite_privacidade DATETIME NULL,              -- quando aceitou a política de privacidade ao criar a conta
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_conta_tel (tel_chave),
  UNIQUE KEY uk_conta_email (email)
) ENGINE=InnoDB;

CREATE TABLE loja_conta_lembrar (
  id INT AUTO_INCREMENT PRIMARY KEY,
  conta_id INT NOT NULL,
  seletor CHAR(16) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expira DATETIME NOT NULL,
  UNIQUE KEY uk_cl_seletor (seletor),
  FOREIGN KEY (conta_id) REFERENCES loja_contas(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE pedidos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cliente_id INT NULL,
  cliente_nome VARCHAR(120) NOT NULL,
  descricao TEXT NULL,
  produto_id INT NULL,            -- opcional: produto do estoque vinculado ao pedido
  quantidade INT NOT NULL DEFAULT 1,
  data_entrega DATE NULL,
  valor DECIMAL(10,2) NOT NULL DEFAULT 0,       -- total já com o desconto
  desconto DECIMAL(10,2) NOT NULL DEFAULT 0,    -- desconto dado (R$)
  custo_extra DECIMAL(10,2) NOT NULL DEFAULT 0,  -- insumos, arte etc. (entra no lucro da venda)
  status ENUM('Novo','Em produção','Pronto','Aguardando retirada','Saiu para entrega','Entregue','Cancelado') NOT NULL DEFAULT 'Novo',
  venda_id INT NULL,              -- venda gerada ao marcar como Entregue
  arte_arquivo VARCHAR(80) NULL,   -- imagem da arte (pasta uploads)
  arte_status ENUM('Sem arte','Enviada','Aprovada') NOT NULL DEFAULT 'Sem arte',
  origem VARCHAR(10) NOT NULL DEFAULT 'Painel',   -- 'Site' = pedido feito pelo cliente na loja online
  telefone_contato VARCHAR(30) NULL,               -- telefone informado no pedido do site (usado no acompanhamento)
  endereco_entrega TEXT NULL,
  entrega_tipo VARCHAR(10) NULL,                  -- 'Retirada' ou 'Delivery' (pedidos da loja online)
  arte_visao VARCHAR(12) NOT NULL DEFAULT 'foto', -- como o cliente vê a arte: 'foto' = só a imagem; caneca/copo/garrafa/termico = em 3D
  email_contato VARCHAR(120) NULL,                -- e-mail informado na loja (o Mercado Pago exige para gerar o Pix)
  pgto_forma VARCHAR(10) NULL,                    -- 'Pix' ou 'Cartao' (pagar agora, pela loja) ou 'Depois' (combinar o pagamento)
  pgto_status VARCHAR(12) NULL,                   -- situação do pagamento online mais recente: Aguardando, Em análise, Pago, Expirado, Recusado, Cancelado, Erro
  conta_id INT NULL,                              -- conta de cliente da loja (login opcional) que fez o pedido
  cancel_pedido_em DATETIME NULL,                 -- a cliente pediu o cancelamento (a Rainha ainda vai decidir)
  cancel_motivo VARCHAR(300) NULL,                -- motivo dado pela cliente
  cancel_resposta VARCHAR(300) NULL,              -- resposta da Rainha quando recusa o pedido de cancelamento
  cancelado_em DATETIME NULL,
  cancelado_por VARCHAR(10) NULL,                 -- 'Cliente' ou 'Rainha'
  excluido_em DATETIME NULL,                      -- pedido entregue excluído: some das listas, mas venda, caixa e estoque continuam
  KEY idx_pedido_excluido (excluido_em),
  KEY idx_pedido_conta (conta_id),
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE SET NULL,
  FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL,
  FOREIGN KEY (venda_id) REFERENCES vendas(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE loja_cupons (
  id INT AUTO_INCREMENT PRIMARY KEY,
  codigo VARCHAR(30) NOT NULL,
  tipo VARCHAR(8) NOT NULL DEFAULT 'percent',   -- 'percent' (%) ou 'valor' (R$)
  valor DECIMAL(10,2) NOT NULL DEFAULT 0,
  minimo DECIMAL(10,2) NOT NULL DEFAULT 0,      -- pedido mínimo para usar
  valido_ate DATE NULL,
  limite INT NULL,                              -- quantas vezes pode ser usado (vazio = sem limite)
  usos INT NOT NULL DEFAULT 0,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_cupom_codigo (codigo)
) ENGINE=InnoDB;

CREATE TABLE pedido_artes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NOT NULL,
  arquivo VARCHAR(80) NOT NULL,       -- imagem enviada pelo cliente na loja (pasta uploads)
  rotulo VARCHAR(160) NULL,            -- a que produto do pedido a arte se refere
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Acontecimentos feitos pela cliente que o painel avisa com som (cancelou, pediu cancelamento, aprovou arte)
CREATE TABLE painel_eventos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tipo VARCHAR(20) NOT NULL,          -- 'cancelado', 'cancel_pedido', 'arte'
  pedido_id INT NULL,
  titulo VARCHAR(150) NOT NULL,
  texto VARCHAR(250) NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE push_inscricoes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NOT NULL,
  endpoint_hash CHAR(64) NOT NULL,
  endpoint VARCHAR(600) NOT NULL,     -- aparelho do cliente que pediu avisos de status (notificação push)
  p256dh VARCHAR(120) NOT NULL,
  auth VARCHAR(60) NOT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_push (pedido_id, endpoint_hash),
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE pedido_pix (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NOT NULL,
  mp_order VARCHAR(40) NOT NULL,                 -- número da order no Mercado Pago (ORD...)
  valor DECIMAL(10,2) NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'Aguardando',   -- Aguardando, Pago, Expirado, Recusado, Cancelado
  qr TEXT NULL,                                  -- Pix "copia e cola"
  qr_img MEDIUMTEXT NULL,                        -- imagem do QR Code (base64)
  url VARCHAR(300) NULL,                         -- página do Mercado Pago com o Pix
  expira DATETIME NULL,
  checado DATETIME NULL,                         -- última vez que o sistema perguntou ao Mercado Pago
  pago_em DATETIME NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_pix_order (mp_order),
  KEY idx_pix_pedido (pedido_id),
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE loja_limite (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  tipo VARCHAR(12) NOT NULL,
  criado_em DATETIME NOT NULL,
  INDEX (ip, tipo)
) ENGINE=InnoDB;

CREATE TABLE pedido_itens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NOT NULL,
  produto_id INT NULL,             -- produto do estoque (sai do estoque na entrega); vazio = item avulso
  descricao VARCHAR(200) NOT NULL,
  quantidade INT NOT NULL DEFAULT 1,
  valor_unit DECIMAL(10,2) NOT NULL DEFAULT 0,
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE,
  FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE pedido_pagamentos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NOT NULL,
  valor DECIMAL(10,2) NOT NULL,
  forma VARCHAR(30) NOT NULL,
  data_pagamento DATE NOT NULL,
  mp_order VARCHAR(40) NULL,          -- Pix pelo site: código da order no Mercado Pago (aparece no comprovante)
  mp_pagamento VARCHAR(60) NULL,      -- Pix pelo site: código do pagamento no Mercado Pago
  estornado TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = dinheiro devolvido à cliente (pedido cancelado): fica só como controle, não entra nas somas
  taxa DECIMAL(10,2) NULL,             -- taxa cobrada pelo Mercado Pago (ou pela maquininha)
  taxa_estimada TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = taxa calculada pela % configurada (o valor real não veio)
  acrescimo DECIMAL(10,2) NOT NULL DEFAULT 0,   -- acréscimo pago pela cliente no cartão (repasse da taxa), além do valor do pedido
  liquido DECIMAL(10,2) NULL,          -- o que cai na conta depois da taxa
  parcelas TINYINT NULL,
  liberacao DATE NULL,                 -- quando o Mercado Pago libera o dinheiro
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pag_mp (mp_pagamento),
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Cartão pelo Mercado Pago (Checkout Pro): cada link de pagamento criado para um pedido
CREATE TABLE pedido_cartao (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NOT NULL,
  preferencia VARCHAR(80) NOT NULL,              -- id da preferência no Mercado Pago
  valor DECIMAL(10,2) NOT NULL,                  -- parte do pedido que este pagamento quita
  acrescimo DECIMAL(10,2) NOT NULL DEFAULT 0,    -- acréscimo do cartão (repasse da taxa)
  total DECIMAL(10,2) NOT NULL,                  -- valor + acréscimo (o que a cliente paga)
  url VARCHAR(400) NOT NULL,                     -- página de pagamento do Mercado Pago
  status VARCHAR(12) NOT NULL DEFAULT 'Aguardando',   -- Aguardando, Em análise, Pago, Cancelado
  detalhe VARCHAR(60) NULL,                      -- última resposta do Mercado Pago (ex.: cartão recusado)
  mp_pagamento VARCHAR(30) NULL,
  expira DATETIME NULL,
  checado DATETIME NULL,
  pago_em DATETIME NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_cartao_pref (preferencia),
  KEY idx_cartao_pedido (pedido_id),
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Pedidos cancelados ou excluídos sem entrega: ficam no fluxo de caixa só como CONTROLE (não entram nas somas)
CREATE TABLE pedido_baixas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NULL,
  cliente_nome VARCHAR(120) NOT NULL,
  descricao VARCHAR(250) NULL,
  valor DECIMAL(10,2) NOT NULL DEFAULT 0,
  pago DECIMAL(10,2) NOT NULL DEFAULT 0,
  devolvido TINYINT(1) NOT NULL DEFAULT 0,
  motivo VARCHAR(10) NOT NULL DEFAULT 'Cancelado',   -- 'Cancelado' ou 'Excluído'
  quem VARCHAR(10) NULL,
  obs VARCHAR(300) NULL,
  data DATE NOT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_baixa_pedido (pedido_id),
  KEY idx_baixa_data (data)
) ENGINE=InnoDB;

CREATE TABLE orcamentos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cliente_id INT NULL,
  cliente_nome VARCHAR(120) NOT NULL,
  validade DATE NULL,
  desconto DECIMAL(10,2) NOT NULL DEFAULT 0,
  observacoes TEXT NULL,
  status ENUM('Aberto','Aprovado','Recusado','Convertido') NOT NULL DEFAULT 'Aberto',
  pedido_id INT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE SET NULL,
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE orcamento_itens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  orcamento_id INT NOT NULL,
  produto_id INT NULL,
  descricao VARCHAR(200) NOT NULL,
  quantidade INT NOT NULL DEFAULT 1,
  valor_unit DECIMAL(10,2) NOT NULL DEFAULT 0,
  FOREIGN KEY (orcamento_id) REFERENCES orcamentos(id) ON DELETE CASCADE,
  FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE compras (
  id INT AUTO_INCREMENT PRIMARY KEY,
  fornecedor_id INT NOT NULL,
  data_compra DATE NOT NULL,
  observacoes VARCHAR(255) NULL,
  total DECIMAL(10,2) NOT NULL DEFAULT 0,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (data_compra),
  FOREIGN KEY (fornecedor_id) REFERENCES fornecedores(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE compra_itens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  compra_id INT NOT NULL,
  produto_id INT NULL,
  descricao VARCHAR(160) NOT NULL,
  quantidade INT NOT NULL,
  valor_unit DECIMAL(10,2) NOT NULL,
  estoque_ok TINYINT(1) NOT NULL DEFAULT 0,   -- 1 = esta linha deu entrada no estoque
  FOREIGN KEY (compra_id) REFERENCES compras(id) ON DELETE CASCADE,
  FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE despesas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  descricao VARCHAR(160) NOT NULL,
  categoria VARCHAR(40) NOT NULL DEFAULT 'Outros',
  valor DECIMAL(10,2) NOT NULL,
  data_despesa DATE NOT NULL,
  forma VARCHAR(30) NOT NULL DEFAULT 'Pix',
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (data_despesa)
) ENGINE=InnoDB;

INSERT INTO produtos (nome, estoque, valor_custo, valor_venda) VALUES
 ('Caneca Branca 325ml', 24, 9.00, 32.00),
 ('Copo Long Drink', 15, 7.50, 28.00),
 ('Garrafa Squeeze 500ml', 4, 14.00, 45.00);

CREATE TABLE metas (
  mes CHAR(7) PRIMARY KEY,
  valor_vendas DECIMAL(10,2) NOT NULL,
  valor_lucro DECIMAL(10,2) NULL
) ENGINE=InnoDB;

CREATE TABLE metas_periodo (
  tipo ENUM('semana','dia') NOT NULL,
  chave CHAR(10) NOT NULL,          -- semana: a segunda-feira (AAAA-MM-DD); dia: a data
  valor_vendas DECIMAL(10,2) NOT NULL,
  valor_lucro DECIMAL(10,2) NULL,
  PRIMARY KEY (tipo, chave)
) ENGINE=InnoDB;

CREATE TABLE mockups (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NOT NULL,
  produto VARCHAR(30) NOT NULL,
  pedido_id INT NULL,
  arquivo VARCHAR(80) NOT NULL,
  arte_arquivo VARCHAR(80) NULL,
  projeto MEDIUMTEXT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Artes que a Rainha envia para a cliente aprovar (um pedido pode ter várias: uma por produto, por exemplo).
-- pedidos.arte_arquivo / arte_status / arte_visao continuam como resumo: a primeira arte e a situação geral.
CREATE TABLE pedido_provas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NOT NULL,
  arquivo VARCHAR(80) NOT NULL,                 -- imagem (pasta uploads)
  rotulo VARCHAR(120) NULL,                     -- ex.: "Caneca da Ana", "Copo — lado B"
  visao VARCHAR(12) NOT NULL DEFAULT 'foto',    -- como a cliente vê: 'foto' ou o produto em 3D (caneca, copo...)
  status VARCHAR(10) NOT NULL DEFAULT 'Enviada', -- Rascunho (só a Rainha vê), Enviada (aguardando a cliente), Aprovada
  mockup_id INT NULL,                           -- quando veio do Mockup 3D
  ordem INT NOT NULL DEFAULT 0,
  aprovado_em DATETIME NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_prova_pedido (pedido_id),
  FOREIGN KEY (pedido_id) REFERENCES pedidos(id) ON DELETE CASCADE,
  FOREIGN KEY (mockup_id) REFERENCES mockups(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Fotos extras do produto (a principal continua em produtos.foto); aparecem na loja, no detalhe do produto
CREATE TABLE produto_fotos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  produto_id INT NOT NULL,
  arquivo VARCHAR(80) NOT NULL,
  ordem INT NOT NULL DEFAULT 0,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pfoto_produto (produto_id),
  FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE avaliacoes (                          -- avaliação da cliente por item de pedido entregue
  id INT AUTO_INCREMENT PRIMARY KEY,
  pedido_id INT NOT NULL,
  item_id INT NOT NULL,
  produto_id INT NULL,
  produto_nome VARCHAR(160) NOT NULL DEFAULT '',
  cliente_nome VARCHAR(120) NOT NULL DEFAULT '',
  nome_publico VARCHAR(40) NOT NULL DEFAULT '',     -- primeiro nome + inicial (o que aparece na loja)
  nota TINYINT NOT NULL,                            -- 1 a 5 corações
  texto VARCHAR(600) NOT NULL DEFAULT '',
  foto VARCHAR(60) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'Pendente',   -- Pendente, Publicada, Oculta, Privada (sem autorização para mostrar)
  resposta VARCHAR(400) NULL,
  resposta_em DATETIME NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_aval_item (item_id),
  KEY idx_aval_prod (produto_id, status),
  KEY idx_aval_status (status),
  KEY idx_aval_pedido (pedido_id)
) ENGINE=InnoDB;

