-- Tabelas do painel Smart. Rode uma vez no phpMyAdmin (hPanel > Bancos de dados) com o banco selecionado.
-- O faturamento e as vendas diárias acumulam histórico; os produtos são sempre o retrato mais recente.

CREATE TABLE IF NOT EXISTS meta (
  chave VARCHAR(40) NOT NULL PRIMARY KEY,
  valor TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS faturamento (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  data DATE NOT NULL,
  loja VARCHAR(120) NOT NULL,
  meio VARCHAR(80) NOT NULL,
  valor DECIMAL(14,2) NOT NULL,
  INDEX idx_fat_data (data)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS vendas_diarias (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  data DATE NOT NULL,
  loja VARCHAR(120) NOT NULL,
  operacoes INT NOT NULL,
  valor DECIMAL(14,2) NOT NULL,
  INDEX idx_vd_data (data)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Vendas por produto, mês a mês (relatório #4 do Hiper): lista COMPLETA do que foi vendido, com receita e custo reais.
-- Inclui produtos sem controle de estoque, que não aparecem na tabela "produtos".
CREATE TABLE IF NOT EXISTS vendas_produtos (
  mes CHAR(7) NOT NULL,
  codigo BIGINT NOT NULL,
  produto VARCHAR(255) NOT NULL,
  categoria VARCHAR(120) NOT NULL DEFAULT '',
  qtd DECIMAL(14,3) NOT NULL DEFAULT 0,
  receita DECIMAL(14,2) NOT NULL DEFAULT 0,
  custo DECIMAL(14,2) NOT NULL DEFAULT 0,
  PRIMARY KEY (mes, codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Contas a pagar e a receber (relatórios #52 e #53 do Hiper). Foto completa: cada envio troca todos os títulos do tipo.
-- Sem telefone, e-mail ou endereço dos clientes.
CREATE TABLE IF NOT EXISTS financeiro_titulos (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tipo VARCHAR(8) NOT NULL,
  pessoa VARCHAR(160) NOT NULL DEFAULT '',
  documento VARCHAR(80) NOT NULL DEFAULT '',
  tipo_doc VARCHAR(40) NOT NULL DEFAULT '',
  categoria VARCHAR(80) NOT NULL DEFAULT '',
  emissao DATE NULL,
  vencimento DATE NOT NULL,
  quitacao DATE NULL,
  original DECIMAL(14,2) NOT NULL DEFAULT 0,
  quitado DECIMAL(14,2) NOT NULL DEFAULT 0,
  saldo DECIMAL(14,2) NOT NULL DEFAULT 0,
  situacao VARCHAR(20) NOT NULL DEFAULT '',
  INDEX idx_fin_tipo (tipo, situacao, vencimento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS produtos (
  codigo BIGINT NOT NULL PRIMARY KEY,
  produto VARCHAR(255) NOT NULL,
  estoque DECIMAL(14,3) NOT NULL DEFAULT 0,
  m3 DECIMAL(14,3) NOT NULL DEFAULT 0,
  m2 DECIMAL(14,3) NOT NULL DEFAULT 0,
  m1 DECIMAL(14,3) NOT NULL DEFAULT 0,
  m0 DECIMAL(14,3) NOT NULL DEFAULT 0,
  custo DECIMAL(14,4) NOT NULL DEFAULT 0,
  preco DECIMAL(14,4) NOT NULL DEFAULT 0,
  ultima_compra DATE NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Precificador por XML de NF-e
CREATE TABLE IF NOT EXISTS prec_vinculos (
  fornecedor_cnpj CHAR(14) NOT NULL,
  cod_forn VARCHAR(60) NOT NULL,
  codigo_hiper BIGINT NULL,
  fator DECIMAL(14,4) NOT NULL DEFAULT 1,
  classe VARCHAR(20) NULL,
  tributacao_override VARCHAR(10) NULL,
  atualizado_por VARCHAR(32) NOT NULL,
  atualizado_em DATETIME NOT NULL,
  PRIMARY KEY (fornecedor_cnpj, cod_forn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS prec_notas (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  chave CHAR(44) NOT NULL,
  numero VARCHAR(9) NOT NULL,
  serie VARCHAR(3) NOT NULL DEFAULT '',
  emit_cnpj CHAR(14) NOT NULL,
  emit_nome VARCHAR(120) NOT NULL DEFAULT '',
  emissao DATE NOT NULL,
  vnf DECIMAL(14,2) NOT NULL,
  icms_fora_rs DECIMAL(14,2) NOT NULL DEFAULT 0,
  parametros TEXT NOT NULL,
  criado_por VARCHAR(32) NOT NULL,
  criado_em DATETIME NOT NULL,
  UNIQUE KEY uq_prec_chave (chave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS prec_itens (
  nota_id INT UNSIGNED NOT NULL,
  n_item SMALLINT UNSIGNED NOT NULL,
  cod_forn VARCHAR(60) NOT NULL,
  descricao VARCHAR(255) NOT NULL DEFAULT '',
  ncm VARCHAR(8) NOT NULL DEFAULT '',
  cfop VARCHAR(4) NOT NULL DEFAULT '',
  cst VARCHAR(3) NOT NULL DEFAULT '',
  qtd DECIMAL(18,4) NOT NULL,
  pc_unit DECIMAL(18,6) NOT NULL,
  ipi_pct DECIMAL(12,6) NOT NULL DEFAULT 0,
  st_unit DECIMAL(18,6) NOT NULL DEFAULT 0,
  frete_unit DECIMAL(18,6) NOT NULL DEFAULT 0,
  codigo_hiper BIGINT NULL,
  classe VARCHAR(20) NULL,
  tributacao VARCHAR(10) NOT NULL DEFAULT 'Normal',
  PRIMARY KEY (nota_id, n_item),
  CONSTRAINT fk_prec_itens_nota FOREIGN KEY (nota_id) REFERENCES prec_notas (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Entregas
CREATE TABLE IF NOT EXISTS ent_carros (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(60) NOT NULL,
  id_hiper VARCHAR(20) NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_ent_carro_hiper (id_hiper),
  UNIQUE KEY uq_ent_carro_nome (nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Semente só com a tabela vazia (no PHP, garantir_tabelas faz o mesmo).
INSERT INTO ent_carros (nome, id_hiper)
  SELECT * FROM (SELECT 'Saveiro Branca' AS nome, '10000001' AS id_hiper UNION ALL SELECT 'Doblô', '10000002' UNION ALL SELECT 'Strada', NULL) s
  WHERE NOT EXISTS (SELECT 1 FROM ent_carros);
CREATE TABLE IF NOT EXISTS ent_pedidos (
  id_hiper VARCHAR(40) NOT NULL PRIMARY KEY,
  codigo VARCHAR(20) NOT NULL DEFAULT '',
  emissao DATETIME NOT NULL,
  cliente VARCHAR(160) NOT NULL DEFAULT '',
  telefone VARCHAR(40) NOT NULL DEFAULT '',
  endereco VARCHAR(255) NOT NULL DEFAULT '',
  bairro VARCHAR(100) NOT NULL DEFAULT '',
  cidade VARCHAR(100) NOT NULL DEFAULT '',
  valor DECIMAL(12,2) NOT NULL DEFAULT 0,
  vendedor VARCHAR(100) NOT NULL DEFAULT '',
  situacao_hiper INT NULL,
  carro_hiper VARCHAR(20) NULL,
  carro_id INT UNSIGNED NULL,
  data_entrega DATE NULL,
  status ENUM('aguardando','em_rota','entregue','nao_entregue','cancelado') NOT NULL DEFAULT 'aguardando',
  recebido_por VARCHAR(120) NULL,
  motivo VARCHAR(255) NULL,
  foto VARCHAR(80) NULL,
  entregue_em DATETIME NULL,
  entregue_por INT UNSIGNED NULL,
  baixa_hiper ENUM('nao','pendente','ok','erro') NOT NULL DEFAULT 'nao',
  baixa_erro VARCHAR(255) NULL,
  atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_ent_dia (data_entrega, carro_id),
  INDEX idx_ent_baixa (baixa_hiper)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS ent_escala (
  data DATE NOT NULL,
  carro_id INT UNSIGNED NOT NULL,
  usuario_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (data, carro_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS ent_historico (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pedido VARCHAR(40) NOT NULL,
  usuario_id INT UNSIGNED NULL,
  em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  acao VARCHAR(40) NOT NULL,
  detalhe VARCHAR(255) NOT NULL DEFAULT '',
  INDEX idx_ent_hist (pedido)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Robo de atualizacao (api/robo_cron.php). Maquina de estados: uma execucao por horario (00:00/07:00) ou manual.
-- slot: 'AAAA-MM-DD HH:MM' ou 'manual-<epoch>' ou 'sim-<epoch>' (simulacao).
CREATE TABLE IF NOT EXISTS robo_execucoes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  slot VARCHAR(24) NOT NULL,
  iniciado_em DATETIME NOT NULL,
  batimento_em DATETIME NOT NULL,
  fim_em DATETIME NULL,
  status VARCHAR(12) NOT NULL, -- rodando|aguardando|ok|parcial|falhou|simulada
  tentativas TINYINT NOT NULL DEFAULT 0,
  proxima_em DATETIME NULL,
  duracao_s INT NOT NULL DEFAULT 0,
  erro VARCHAR(255) NULL,
  detalhe MEDIUMTEXT NULL,
  UNIQUE KEY uq_robo_slot (slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS robo_etapas (
  execucao_id INT UNSIGNED NOT NULL,
  etapa VARCHAR(24) NOT NULL, -- fat_1,fat_2,vd,prod,vp_0,vp_1,vp_2,fin_pagar,fin_receber
  estado VARCHAR(10) NOT NULL, -- ok|rejeitada
  linhas INT NOT NULL DEFAULT 0,
  ms INT NOT NULL DEFAULT 0,
  payload MEDIUMBLOB NULL, -- gzcompress(JSON) das linhas tratadas; zerado ao fechar a execucao
  PRIMARY KEY (execucao_id, etapa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- meta (chave/valor) usa tambem: robo_pausado (motivo; ausente = ativo) e atualizado_<conjunto>
-- (faturamento, vendas_diarias, produtos, vendas_produtos, financeiro_pagar, financeiro_receber).
