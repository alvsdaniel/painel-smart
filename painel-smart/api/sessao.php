<?php
// Sessão, tabelas de usuários e checagens compartilhadas por auth.php e dados.php.
declare(strict_types=1);

function iniciar_sessao(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  session_name('smartpainel');
  session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
  ini_set('session.use_strict_mode', '1');
  ini_set('session.gc_maxlifetime', '43200');
  session_start();
  // Sem atividade por 12 horas, a sessão vale como encerrada.
  if (isset($_SESSION['ultimo']) && time() - (int)$_SESSION['ultimo'] > 43200) { $_SESSION = []; }
  $_SESSION['ultimo'] = time();
}

function garantir_tabelas(PDO $pdo): void {
  $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    usuario VARCHAR(32) NOT NULL UNIQUE,
    nome VARCHAR(80) NOT NULL,
    perfil VARCHAR(12) NOT NULL,
    senha_hash VARCHAR(255) NOT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em DATETIME NOT NULL,
    ultimo_acesso DATETIME NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS login_falhas (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    usuario VARCHAR(32) NOT NULL,
    quando DATETIME NOT NULL,
    INDEX idx_falhas (usuario, quando),
    INDEX idx_falhas_ip (ip, quando)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // Precificador: criadas junto com as de usuários (mesmo DDL de schema.sql).
  $pdo->exec("CREATE TABLE IF NOT EXISTS prec_vinculos (
      fornecedor_cnpj CHAR(14) NOT NULL,
      cod_forn VARCHAR(60) NOT NULL,
      codigo_hiper BIGINT NULL,
      fator DECIMAL(14,4) NOT NULL DEFAULT 1,
      classe VARCHAR(20) NULL,
      tributacao_override VARCHAR(10) NULL,
      atualizado_por VARCHAR(32) NOT NULL,
      atualizado_em DATETIME NOT NULL,
      PRIMARY KEY (fornecedor_cnpj, cod_forn)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS prec_notas (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS prec_itens (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // Entregas: mesmo DDL de schema.sql. Semente dos carros só se vazia.
  $pdo->exec("CREATE TABLE IF NOT EXISTS ent_carros (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(60) NOT NULL,
  id_hiper VARCHAR(20) NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_ent_carro_hiper (id_hiper),
  UNIQUE KEY uq_ent_carro_nome (nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // Semente só com a tabela vazia: carro renomeado ou excluído pela loja não volta.
  if ((int)$pdo->query('SELECT COUNT(*) FROM ent_carros')->fetchColumn() === 0) {
    $pdo->exec("INSERT INTO ent_carros (nome, id_hiper) VALUES ('Saveiro Branca', '10000001'), ('Doblô', '10000002'), ('Strada', NULL)");
  }
  $pdo->exec("CREATE TABLE IF NOT EXISTS ent_pedidos (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS ent_escala (
  data DATE NOT NULL,
  carro_id INT UNSIGNED NOT NULL,
  usuario_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (data, carro_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS ent_historico (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pedido VARCHAR(40) NOT NULL,
  usuario_id INT UNSIGNED NULL,
  em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  acao VARCHAR(40) NOT NULL,
  detalhe VARCHAR(255) NOT NULL DEFAULT '',
  INDEX idx_ent_hist (pedido)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Usuário da sessão atual (relido do banco, então desativar ou excluir vale na hora) ou null. */
function usuario_logado(PDO $pdo): ?array {
  iniciar_sessao();
  $id = (int)($_SESSION['uid'] ?? 0);
  if ($id <= 0) return null;
  $q = $pdo->prepare('SELECT id, usuario, nome, perfil, senha_hash FROM usuarios WHERE id = ? AND ativo = 1');
  $q->execute([$id]);
  $u = $q->fetch();
  // Senha trocada = sessões antigas deixam de valer (a impressão da senha gravada no login muda).
  if (!$u || !hash_equals(impressao_senha($u['senha_hash']), (string)($_SESSION['sv'] ?? ''))) { $_SESSION = []; return null; }
  unset($u['senha_hash']);
  $u['id'] = (int)$u['id'];
  return $u;
}

function impressao_senha(string $hash): string { return substr(hash('sha256', $hash), 0, 24); }

function exigir_login(PDO $pdo, ?array $perfis = null): array {
  $u = usuario_logado($pdo);
  if (!$u) responder(401, ['erro' => 'entre para continuar']);
  if ($perfis && !in_array($u['perfil'], $perfis, true)) responder(403, ['erro' => 'sem permissão para isto']);
  return $u;
}
