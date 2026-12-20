<?php
// Robô de atualização: máquina de estados no MySQL. robo_tick() é chamado a cada minuto por robo_cron.php.
// Cada chamada trabalha no máximo ~110 s, salva o progresso e sai; o próximo tick continua. Nunca dorme (backoff = proxima_em).
// Sem HTTP: grava com ingest_aplicar() direto. Desenho: docs/superpowers/specs/2026-12-06-robo-atualizacao-design.md
declare(strict_types=1);
require_once __DIR__ . '/robo_regras.php';
require_once __DIR__ . '/ingest_lib.php';

function robo_agora_padrao(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')); }
function robo_dt(DateTimeInterface $a): string { return $a->format('Y-m-d H:i:s'); }
function robo_json($v): string { return (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR); }

function robo_garantir_tabelas(PDO $pdo): void {
  $pdo->exec("CREATE TABLE IF NOT EXISTS robo_execucoes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, slot VARCHAR(24) NOT NULL, iniciado_em DATETIME NOT NULL, batimento_em DATETIME NOT NULL,
    fim_em DATETIME NULL, status VARCHAR(12) NOT NULL, tentativas TINYINT NOT NULL DEFAULT 0, proxima_em DATETIME NULL, duracao_s INT NOT NULL DEFAULT 0,
    erro VARCHAR(255) NULL, detalhe MEDIUMTEXT NULL, UNIQUE KEY uq_robo_slot (slot)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS robo_etapas (
    execucao_id INT UNSIGNED NOT NULL, etapa VARCHAR(24) NOT NULL, estado VARCHAR(10) NOT NULL, linhas INT NOT NULL DEFAULT 0, ms INT NOT NULL DEFAULT 0,
    payload MEDIUMBLOB NULL, PRIMARY KEY (execucao_id, etapa)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function robo_meta(PDO $pdo, string $chave): ?string {
  $q = $pdo->prepare('SELECT valor FROM meta WHERE chave = ?');
  $q->execute([$chave]);
  $v = $q->fetchColumn();
  return $v === false ? null : (string)$v;
}
function robo_meta_gravar(PDO $pdo, string $chave, string $valor): void {
  $pdo->prepare('INSERT INTO meta (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute([$chave, $valor]);
}

// ---------- registro da execução ----------

function robo_det_novo(DateTimeImmutable $agora): array {
  $hoje = $agora->format('Y-m-d');
  $e = robo_etapas($hoje);
  $conj = [];
  foreach (ROBO_CONJUNTOS as $c) $conj[$c] = ['estado' => 'nao_executado', 'linhas_novas' => null, 'linhas_antes' => null, 'soma_nova' => null, 'soma_antes' => null, 'ms' => 0, 'motivo' => null, 'mantido' => true];
  return [
    'janela' => ['hoje' => $hoje, 'faturamento' => [$e['fat_1']['de'], $e['fat_2']['ate']], 'vendas_diarias' => [$e['vd']['de'], $e['vd']['ate']], 'produtos' => [$e['prod']['de'], $e['prod']['ate']],
      'vendas_produtos' => [$e['vp_2']['mes'], $e['vp_0']['mes']], 'financeiro' => [$e['fin_pagar']['de'], $e['fin_pagar']['ate']]],
    'conjuntos' => $conj, 'falhas' => [], 'avisos' => [], 'pausado' => null,
  ];
}

function robo_atualizar(PDO $pdo, int $id, array $campos): void {
  $ok = ['status', 'tentativas', 'proxima_em', 'batimento_em', 'fim_em', 'duracao_s', 'erro', 'detalhe'];
  $sets = []; $vals = [];
  foreach ($campos as $k => $v) {
    if (!in_array($k, $ok, true)) throw new InvalidArgumentException("campo $k");
    $sets[] = "$k = ?"; $vals[] = $v;
  }
  $vals[] = $id;
  $pdo->prepare('UPDATE robo_execucoes SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
}

function robo_estados(PDO $pdo, int $id): array {
  $q = $pdo->prepare('SELECT etapa, estado FROM robo_etapas WHERE execucao_id = ?');
  $q->execute([$id]);
  return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}

function robo_retencao(PDO $pdo, DateTimeImmutable $agora): void {
  $corte = robo_dt($agora->modify('-' . ROBO_RETENCAO_DIAS . ' days'));
  $pdo->prepare('DELETE e FROM robo_etapas e JOIN robo_execucoes x ON x.id = e.execucao_id WHERE x.iniciado_em < ?')->execute([$corte]);
  $pdo->prepare('DELETE FROM robo_execucoes WHERE iniciado_em < ?')->execute([$corte]);
  // payload só serve enquanto a execução está viva
  $pdo->exec("UPDATE robo_etapas e JOIN robo_execucoes x ON x.id = e.execucao_id SET e.payload = NULL WHERE e.payload IS NOT NULL AND x.status IN ('ok','parcial','falhou','simulada')");
}

// ---------- tick ----------

/**
 * @param array $deps agora: callable(): DateTimeImmutable | rodar: callable(PDO,int $rel,string $de,string $ate,array $cols): array (padrão rel_rodar) |
 *                    orcamento_s: int | simular: bool | config: array (padrão config()) | apos_ingest: callable(PDO) só para teste de rollback
 * @return array ['acao' => inativo|pausado|ocupado|nada|espera|continua|aguardando|fechada, ...]
 */
function robo_tick(PDO &$pdo, array $deps = []): array {
  $simular = !empty($deps['simular']);
  $deps['config'] ??= config();
  if (!$simular) {
    if (empty($deps['config']['robo_ativo'])) return ['acao' => 'inativo'];
    if (robo_meta($pdo, 'robo_pausado') !== null) return ['acao' => 'pausado'];
  }
  if ((int)$pdo->query("SELECT GET_LOCK('robo', 0)")->fetchColumn() !== 1) return ['acao' => 'ocupado'];
  try {
    return robo_tick_travado($pdo, $deps, $simular);
  } catch (RoboPerdeuTrava $e) { // a conexão caiu e outro processo pegou a trava: ele assume, saímos em silêncio
    return ['acao' => 'ocupado'];
  } finally {
    // a conexão pode ter morrido; falhar aqui não pode mascarar o erro original (a trava morre junto com a conexão, de qualquer jeito)
    try { $pdo->query("SELECT RELEASE_LOCK('robo')")->fetchAll(); } catch (Throwable $e) { /* sem efeito */ }
  }
}

/** Trava perdida numa reconexão e já em mãos de outro processo. */
class RoboPerdeuTrava extends Exception {}

/**
 * Garante conexão viva antes de gravar depois de uma espera longa pelo Hiper (a Hostinger derruba conexão MySQL parada: "server has gone away").
 * Se caiu, reconecta e REPEGA o GET_LOCK (a trava morre junto com a conexão); sem a trava, lança RoboPerdeuTrava.
 * $pdo é por referência: quem chamou passa a usar a conexão nova. deps['reconectar'] (callable que devolve PDO) existe para teste.
 */
function robo_pdo_vivo(PDO &$pdo, array $deps): void {
  try { $pdo->query('SELECT 1')->fetchAll(); return; }
  catch (PDOException $e) { if (!robo_conexao_morta($e)) throw $e; }
  $novo = ($deps['reconectar'] ?? fn() => conectar(config()))();
  if ((int)$novo->query("SELECT GET_LOCK('robo', 0)")->fetchColumn() !== 1) throw new RoboPerdeuTrava();
  $pdo = $novo;
}

function robo_tick_travado(PDO &$pdo, array $deps, bool $simular): array {
  $t0 = microtime(true);
  $agora = ($deps['agora'] ?? 'robo_agora_padrao')();
  $ags = robo_dt($agora);
  robo_retencao($pdo, $agora);
  // Simulação que morreu no meio (a trava está conosco, então ninguém a roda agora).
  $pdo->prepare("UPDATE robo_execucoes SET status = 'falhou', fim_em = ?, erro = 'simulacao interrompida' WHERE slot LIKE 'sim-%' AND status = 'rodando'")->execute([$ags]);

  if ($simular) {
    $det = robo_det_novo($agora);
    $id = robo_criar($pdo, 'sim-' . $agora->getTimestamp(), $agora, $det);
    if ($id === 0) return ['acao' => 'ocupado'];
    $ex = ['id' => $id, 'tentativas' => 0, 'duracao_s' => 0];
  } else {
    $ex = $pdo->query("SELECT * FROM robo_execucoes WHERE status IN ('rodando','aguardando') AND slot NOT LIKE 'sim-%' ORDER BY id LIMIT 1")->fetch() ?: null;
    if ($ex) {
      if ($ex['status'] === 'aguardando' && $ex['proxima_em'] !== null && $ex['proxima_em'] > $ags) return ['acao' => 'espera', 'execucao' => (int)$ex['id']];
      $det = json_decode((string)$ex['detalhe'], true);
      if (!is_array($det) || !isset($det['janela']['hoje'])) $det = robo_det_novo($agora);
      // 'rodando' sem trava e sem marca de continuação (proxima_em) = o processo anterior morreu: conta 1 tentativa
      if ($ex['status'] === 'rodando' && $ex['proxima_em'] === null) {
        $ex['tentativas'] = (int)$ex['tentativas'] + 1;
        $det['falhas'][] = ['n' => count($det['falhas']) + 1, 'etapa' => null, 'classe' => 'processo_morto', 'msg' => 'processo interrompido', 'espera_s' => 0, 'em' => $ags];
        if ((int)$ex['tentativas'] >= ROBO_MAX_TENTATIVAS) return robo_encerrar($pdo, $deps, $ex, $det, $agora, false, $t0);
      }
    } else {
      $q = $pdo->prepare('SELECT slot FROM robo_execucoes WHERE iniciado_em >= ?');
      $q->execute([robo_dt($agora->modify('-3 days'))]);
      $slot = robo_slot_devido($agora, $q->fetchAll(PDO::FETCH_COLUMN), $deps['config']['robo_horarios'] ?? ROBO_HORARIOS);
      if ($slot === null) return ['acao' => 'nada'];
      $det = robo_det_novo($agora);
      $id = robo_criar($pdo, $slot, $agora, $det);
      if ($id === 0) return ['acao' => 'ocupado'];
      $ex = ['id' => $id, 'tentativas' => 0, 'duracao_s' => 0];
    }
  }
  robo_atualizar($pdo, (int)$ex['id'], ['status' => 'rodando', 'proxima_em' => null, 'batimento_em' => $ags, 'tentativas' => (int)$ex['tentativas'], 'detalhe' => robo_json($det)]);
  return robo_processar($pdo, $deps, $ex, $det, $agora, $simular, $t0);
}

/** Cria a execução; devolve o id, ou 0 se o slot já existe (outra instância chegou primeiro). */
function robo_criar(PDO $pdo, string $slot, DateTimeImmutable $agora, array $det, string $status = 'rodando'): int {
  try {
    $pdo->prepare('INSERT INTO robo_execucoes (slot, iniciado_em, batimento_em, status, detalhe) VALUES (?, ?, ?, ?, ?)')->execute([$slot, robo_dt($agora), robo_dt($agora), $status, robo_json($det)]);
  } catch (PDOException $e) {
    if ((string)$e->getCode() === '23000') return 0; // UNIQUE(slot)
    throw $e;
  }
  return (int)$pdo->lastInsertId();
}

function robo_processar(PDO &$pdo, array $deps, array $ex, array $det, DateTimeImmutable $agora, bool $simular, float $t0): array {
  $id = (int)$ex['id']; $tent = (int)$ex['tentativas']; $dur0 = (int)$ex['duracao_s'];
  $ags = robo_dt($agora);
  $etapas = robo_etapas($det['janela']['hoje']);
  $orc = $simular ? PHP_INT_MAX : (int)($deps['orcamento_s'] ?? ROBO_ORCAMENTO_S);
  $rodar = $deps['rodar'] ?? 'rel_rodar';
  $feitas = robo_estados($pdo, $id);
  $conjRej = [];
  foreach ($feitas as $n => $s) if ($s === 'rejeitada' && isset($etapas[$n])) $conjRej[$etapas[$n]['conj']] = true;
  $dur = fn() => $dur0 + (int)round(microtime(true) - $t0);
  $salvar = function (array $campos) use (&$pdo, $deps, $id, &$det, $dur, $ags): void {
    robo_pdo_vivo($pdo, $deps);
    robo_atualizar($pdo, $id, $campos + ['batimento_em' => $ags, 'duracao_s' => $dur(), 'detalhe' => robo_json($det)]);
  };
  $rodouAlguma = false;

  foreach ($etapas as $nome => $e) {
    if (isset($feitas[$nome]) || isset($conjRej[$e['conj']])) continue;
    if ($rodouAlguma && microtime(true) - $t0 >= $orc) { // estourou o orçamento: continua no próximo tick, sem contar tentativa
      $salvar(['status' => 'rodando', 'proxima_em' => $ags]);
      return ['acao' => 'continua', 'execucao' => $id];
    }
    $rodouAlguma = true;
    $te = microtime(true);
    try {
      robo_rodar_etapa($pdo, $deps, $rodar, $id, $nome, $e);
      $feitas[$nome] = 'ok';
      $salvar(['status' => 'rodando']);
    } catch (Throwable $x) {
      if ($x instanceof RoboPerdeuTrava) throw $x;
      robo_pdo_vivo($pdo, $deps); // a espera pelo Hiper pode ter derrubado a conexão
      $cl = robo_classificar($x);
      $falha = ['n' => count($det['falhas']) + 1, 'etapa' => $nome, 'classe' => $cl['classe'], 'msg' => $cl['msg'], 'espera_s' => 0, 'em' => $ags];
      if ($cl['classe'] === 'relatorio_permanente') { // rejeita só este conjunto e segue
        robo_gravar_etapa($pdo, $id, $nome, 'rejeitada', 0, (int)round((microtime(true) - $te) * 1000), null);
        $feitas[$nome] = 'rejeitada'; $conjRej[$e['conj']] = true;
        $det['conjuntos'][$e['conj']]['motivo'] = $cl['msg'];
        $det['falhas'][] = $falha;
        $salvar(['status' => 'rodando']);
        continue;
      }
      if ($cl['classe'] === 'login_permanente') { // não adianta tentar de novo: pausa o robô e não grava nada
        $det['falhas'][] = $falha;
        if (!$simular) { $det['pausado'] = $cl['msg']; robo_meta_gravar($pdo, 'robo_pausado', substr($agora->format('Y-m-d H:i') . ' ' . $cl['msg'], 0, 250)); }
        return robo_fechar($pdo, $id, $det, $simular ? 'simulada' : 'falhou', $cl['msg'], $tent, $dur(), $agora);
      }
      if ($simular) { // simulação não repete: mostra o primeiro erro e para
        $det['falhas'][] = $falha;
        return robo_fechar($pdo, $id, $det, 'simulada', $cl['msg'], $tent, $dur(), $agora);
      }
      $tent++;
      if ($cl['classe'] === 'login_ambiguo') { // evita martelar o login do Hiper (conta bloqueada)
        $amb = 1;
        foreach ($det['falhas'] as $f) if ($f['classe'] === 'login_ambiguo') $amb++;
        if ($amb >= ROBO_MAX_LOGINS_AMBIGUOS) { $tent = max($tent, ROBO_MAX_TENTATIVAS); $det['avisos'][] = 'login do Hiper falhou sem motivo claro ' . ROBO_MAX_LOGINS_AMBIGUOS . ' vezes: encerrado'; }
      }
      if ($tent >= ROBO_MAX_TENTATIVAS) { // última falha: encerra com o que existir
        $det['falhas'][] = $falha;
        $ex['tentativas'] = $tent;
        return robo_encerrar($pdo, $deps, ['duracao_s' => $dur()] + $ex, $det, $agora, false, microtime(true));
      }
      $falha['espera_s'] = robo_espera($tent) * 60;
      $det['falhas'][] = $falha;
      $quando = robo_dt($agora->modify("+{$falha['espera_s']} seconds"));
      $salvar(['status' => 'aguardando', 'tentativas' => $tent, 'proxima_em' => $quando, 'erro' => substr($cl['msg'], 0, 255)]);
      return ['acao' => 'aguardando', 'execucao' => $id, 'proxima_em' => $quando];
    }
  }
  $ex['tentativas'] = $tent;
  return robo_encerrar($pdo, $deps, ['duracao_s' => $dur()] + $ex, $det, $agora, $simular, microtime(true));
}

function robo_gravar_etapa(PDO $pdo, int $id, string $nome, string $estado, int $linhas, int $ms, ?string $payload): void {
  $pdo->prepare('INSERT INTO robo_etapas (execucao_id, etapa, estado, linhas, ms, payload) VALUES (?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE estado = VALUES(estado), linhas = VALUES(linhas), ms = VALUES(ms), payload = VALUES(payload)')->execute([$id, $nome, $estado, $linhas, $ms, $payload]);
}

/** Uma etapa: relatório -> 6A (forma) -> agrega -> grava o payload tratado. Qualquer problema vira exceção. */
function robo_rodar_etapa(PDO &$pdo, array $deps, callable $rodar, int $id, string $nome, array $e): void {
  $t = microtime(true);
  $rows = $rodar($pdo, $e['rel'], $e['de'], $e['ate'], $e['cols']);
  robo_pdo_vivo($pdo, $deps); // o relatório levou segundos a minutos com a conexão parada
  robo_validar_forma($rows, $e['cols'], $e['data'], $e['de'], $e['ate'], !empty($e['vazio_ok']));
  $r = ($e['agrega'])($rows, $e);
  // linha fora da janela (até 1% passa na 6A) fica de fora, para não derrubar a gravação inteira
  if ($e['data'] !== null) $r['linhas'] = array_values(array_filter($r['linhas'], fn($l) => $l['data'] >= $e['de'] && $l['data'] <= $e['ate']));
  if (isset($e['mes'])) $r['mes'] = $e['mes'];
  robo_gravar_etapa($pdo, $id, $nome, 'ok', count($r['linhas']), (int)round((microtime(true) - $t) * 1000), gzcompress(robo_json($r)));
}

// ---------- fase de commit ----------

/** Valida e grava por conjunto, numa transação só, com o que existir (execução completa ou encerrada por falhas). */
function robo_encerrar(PDO &$pdo, array $deps, array $ex, array $det, DateTimeImmutable $agora, bool $simular, float $t0): array {
  robo_pdo_vivo($pdo, $deps);
  $id = (int)$ex['id']; $tent = (int)$ex['tentativas']; $ags = robo_dt($agora);
  $dur = fn() => (int)$ex['duracao_s'] + (int)round(microtime(true) - $t0);
  try {
    [$det, $gravados] = robo_commitar($pdo, $deps, $id, $det, $agora, $simular);
  } catch (Throwable $x) { // ROLLBACK já feito: o banco ficou como estava
    $tent++;
    $msg = $x instanceof IngestErro ? $x->getMessage() : ($x instanceof PDOException ? 'erro de banco ' . $x->getCode() : robo_classificar($x)['msg']);
    $espera = ($tent >= ROBO_MAX_TENTATIVAS || $simular) ? 0 : robo_espera($tent) * 60;
    $det['falhas'][] = ['n' => count($det['falhas']) + 1, 'etapa' => 'gravacao', 'classe' => 'passageira', 'msg' => $msg, 'espera_s' => $espera, 'em' => $ags];
    if ($espera === 0) return robo_fechar($pdo, $id, $det, $simular ? 'simulada' : 'falhou', 'falha ao gravar; nada foi alterado (' . $msg . ')', $tent, $dur(), $agora);
    $quando = robo_dt($agora->modify("+$espera seconds"));
    robo_atualizar($pdo, $id, ['status' => 'aguardando', 'tentativas' => $tent, 'proxima_em' => $quando, 'erro' => substr($msg, 0, 255), 'batimento_em' => $ags, 'duracao_s' => $dur(), 'detalhe' => robo_json($det)]);
    return ['acao' => 'aguardando', 'execucao' => $id, 'proxima_em' => $quando];
  }
  $status = $simular ? 'simulada' : ($gravados === count(ROBO_CONJUNTOS) ? 'ok' : ($gravados > 0 ? 'parcial' : 'falhou'));
  return robo_fechar($pdo, $id, $det, $status, null, $tent, $dur(), $agora);
}

function robo_fechar(PDO $pdo, int $id, array $det, string $status, ?string $erro, int $tent, int $dur, DateTimeImmutable $agora): array {
  $nao = [];
  foreach ($det['conjuntos'] as $nome => $c) {
    $mantido = !in_array($c['estado'], ['gravado', 'aprovado'], true);
    $det['conjuntos'][$nome]['mantido'] = $mantido;
    if ($mantido) $nao[] = $nome;
  }
  if ($erro === null && $nao) {
    $erro = count($nao) . ' conjunto(s) nao gravado(s): ' . implode(', ', $nao);
    $ult = end($det['falhas']);
    if ($ult) $erro .= ' (' . $ult['msg'] . ')';
  }
  robo_atualizar($pdo, $id, ['status' => $status, 'fim_em' => robo_dt($agora), 'batimento_em' => robo_dt($agora), 'proxima_em' => null, 'tentativas' => $tent, 'duracao_s' => $dur,
    'erro' => $erro === null ? null : substr($erro, 0, 255), 'detalhe' => robo_json($det)]);
  $pdo->prepare('UPDATE robo_etapas SET payload = NULL WHERE execucao_id = ?')->execute([$id]);
  return ['acao' => 'fechada', 'execucao' => $id, 'status' => $status, 'erro' => $erro];
}

/** Lê do banco o que existe hoje na mesma janela (para a validação 6B). */
function robo_resumo_antes(PDO $pdo, string $conj, array $novo, array $defs, string $ontem): array {
  $um = function (string $sql, array $p) use ($pdo): array { $q = $pdo->prepare($sql); $q->execute($p); $r = $q->fetch(PDO::FETCH_NUM); return ['linhas' => (int)$r[0], 'soma' => (float)$r[1], 'max_data' => $r[2] ?? null, 'dias' => (int)($r[3] ?? 0)]; };
  $datado = function (string $tabela, string $de) use ($um, $ontem, $defs): array {
    $a = $um("SELECT COUNT(*), COALESCE(SUM(valor), 0), MAX(data), COUNT(DISTINCT data) FROM $tabela WHERE data BETWEEN ? AND ?", [$de, $ontem]);
    $a['defasado'] = robo_banco_defasado($a, $ontem, ROBO_DIAS_JANELA - 1);
    return $a;
  };
  switch ($conj) {
    case 'faturamento': return $datado('faturamento', $defs['fat_1']['de']);
    case 'vendas_diarias': return $datado('vendas_diarias', $defs['vd']['de']);
    case 'produtos': return ['linhas' => $um('SELECT COUNT(*), 0 FROM produtos', [])['linhas']];
    case 'vendas_produtos':
      $m = [];
      foreach (array_keys($novo['meses']) as $mes) {
        $a = $um('SELECT COUNT(*), COALESCE(SUM(receita), 0) FROM vendas_produtos WHERE mes = ?', [$mes]);
        $m[$mes] = ['linhas' => $a['linhas'], 'receita' => $a['soma'], 'soma' => $a['soma']];
      }
      return ['meses' => $m];
    default: return ['linhas' => $um('SELECT COUNT(*), 0 FROM financeiro_titulos WHERE tipo = ?', [substr($conj, 11)])['linhas']]; // financeiro_pagar -> pagar
  }
}

function robo_totais(string $conj, array $r): array {
  if ($conj === 'vendas_produtos') return [array_sum(array_column($r['meses'], 'linhas')), round(array_sum(array_column($r['meses'], 'receita')), 2)];
  return [(int)$r['linhas'], isset($r['soma']) ? (float)$r['soma'] : null];
}

/** @return array{0:array,1:int} [detalhe atualizado, conjuntos gravados]. Lança exceção (com ROLLBACK feito) se algo der errado na gravação. */
function robo_commitar(PDO $pdo, array $deps, int $id, array $det, DateTimeImmutable $agora, bool $simular): array {
  $hoje = $det['janela']['hoje']; $ontem = robo_soma_dias($hoje, -1);
  $defs = robo_etapas($hoje);
  $est = robo_estados($pdo, $id);
  $q = $pdo->prepare("SELECT etapa, ms, payload FROM robo_etapas WHERE execucao_id = ? AND estado = 'ok'");
  $q->execute([$id]);
  $payloads = [];
  foreach ($q->fetchAll() as $r) {
    $j = $r['payload'] === null ? false : @gzuncompress((string)$r['payload']);
    if ($j === false) throw new RuntimeException('payload ausente');
    $payloads[$r['etapa']] = json_decode($j, true) + ['ms' => (int)$r['ms']];
  }
  $set = function (string $conj, array $campos) use (&$det): void { $det['conjuntos'][$conj] = $campos + $det['conjuntos'][$conj]; };

  $pdo->beginTransaction();
  try {
    $apr = [];
    foreach (ROBO_CONJUNTOS as $conj) {
      $nomes = array_keys(array_filter($defs, fn($e) => $e['conj'] === $conj));
      $rej = (bool)array_filter($nomes, fn($n) => ($est[$n] ?? '') === 'rejeitada');
      if ($rej || array_filter($nomes, fn($n) => ($est[$n] ?? '') !== 'ok')) {
        $set($conj, ['estado' => $rej ? 'rejeitado' : 'nao_executado', 'motivo' => $det['conjuntos'][$conj]['motivo'] ?? ($rej ? 'relatorio rejeitado' : 'etapas nao concluidas')]);
        continue;
      }
      $porEtapa = array_intersect_key($payloads, array_flip($nomes));
      $novo = robo_resumo_novo($conj, $porEtapa, $hoje);
      $antes = robo_resumo_antes($pdo, $conj, $novo, $defs, $ontem);
      if (isset($antes['max_data'])) $novo = robo_resumo_novo($conj, $porEtapa, $hoje, $antes['max_data']); // compara so o trecho que o banco tem
      if (!empty($antes['defasado']) && !empty($antes['linhas'])) $det['avisos'][] = "banco defasado em $conj (ultimo dia {$antes['max_data']}): regra de alta pulada";
      [$ln, $sn] = robo_totais($conj, $novo);
      [$la, $sa] = robo_totais($conj, $antes);
      $set($conj, ['linhas_novas' => $ln, 'soma_nova' => $sn, 'linhas_antes' => $la, 'soma_antes' => $sa, 'ms' => array_sum(array_column($porEtapa, 'ms'))]);
      $v = robo_validar($conj, $novo, $antes);
      if (!$v['ok']) { $set($conj, ['estado' => 'rejeitado', 'motivo' => $v['motivo']]); continue; }
      $det['avisos'] = array_merge($det['avisos'], $v['avisos']);
      $apr[$conj] = ['novo' => $novo, 'linhas' => array_merge(...array_values(array_column($porEtapa, 'linhas')))];
    }
    // cruzamento #89 x #71 (até ontem): divergência grande derruba os dois, pois um deles está errado
    if (isset($apr['faturamento'], $apr['vendas_diarias'])) {
      $x = robo_cruzar((float)$apr['faturamento']['novo']['soma'], (float)$apr['vendas_diarias']['novo']['soma']);
      if ($x === 'rejeita') {
        foreach (['faturamento', 'vendas_diarias'] as $c) {
          $set($c, ['estado' => 'rejeitado', 'motivo' => 'faturamento (#89) e vendas diarias (#71) divergem mais de ' . (int)(ROBO_CRUZ_REJEITA * 100) . '%']);
          unset($apr[$c]);
        }
      } elseif ($x === 'aviso') {
        $det['avisos'][] = 'faturamento (#89) e vendas diarias (#71) divergem entre ' . (int)(ROBO_CRUZ_AVISO * 100) . '% e ' . (int)(ROBO_CRUZ_REJEITA * 100) . '%';
      }
    }
    $d = []; $janelas = [];
    foreach ($apr as $conj => $a) {
      switch ($conj) {
        case 'faturamento': $d['faturamento'] = $a['linhas']; $janelas['faturamento'] = $det['janela']['faturamento']; break;
        case 'vendas_diarias': $d['vendas_diarias'] = $a['linhas']; $janelas['vendas_diarias'] = $det['janela']['vendas_diarias']; break;
        case 'produtos': $d['produtos'] = $a['linhas']; break;
        case 'vendas_produtos': $d['vendas_produtos'] = $a['linhas']; $janelas['vendas_produtos'] = $det['janela']['vendas_produtos']; break;
        default: $d['financeiro'] = array_merge($d['financeiro'] ?? [], $a['linhas']);
      }
    }
    if ($d) ingest_aplicar($pdo, $d, $janelas);
    if (isset($deps['apos_ingest'])) ($deps['apos_ingest'])($pdo);
    if (!$simular) {
      $quando = $agora->format('Y-m-d\TH:i');
      foreach (array_keys($apr) as $conj) robo_meta_gravar($pdo, "atualizado_$conj", $quando);
      if (isset($apr['faturamento'])) robo_meta_gravar($pdo, 'atualizado_em', $quando);
    }
    foreach (array_keys($apr) as $conj) $set($conj, ['estado' => $simular ? 'aprovado' : 'gravado', 'motivo' => null]);
    if ($simular) $pdo->rollBack(); else $pdo->commit();
  } catch (Throwable $x) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $x;
  }
  return [$det, count($apr)];
}

// ---------- status e ações manuais (dados.php e robo.php) ----------

function robo_status(PDO $pdo, array $cfg, ?DateTimeImmutable $agora = null): array {
  $agora ??= robo_agora_padrao();
  $f = fn(?string $s) => $s === null ? null : str_replace(' ', 'T', substr($s, 0, 16));
  $r = ['ativo' => !empty($cfg['robo_ativo']), 'pausado' => null, 'ultima_execucao' => null, 'ultimo_ok_em' => null,
    'proxima_programada' => robo_proximo_horario($agora, $cfg['robo_horarios'] ?? ROBO_HORARIOS), 'atualizado_por_conjunto' => array_fill_keys(ROBO_CONJUNTOS, null)];
  try {
    $r['pausado'] = robo_meta($pdo, 'robo_pausado');
    $u = $pdo->query("SELECT status, fim_em, erro FROM robo_execucoes WHERE fim_em IS NOT NULL AND slot NOT LIKE 'sim-%' ORDER BY id DESC LIMIT 1")->fetch();
    if ($u) $r['ultima_execucao'] = ['status' => $u['status'], 'fim_em' => $f($u['fim_em']), 'erro' => $u['erro']];
    $ok = $pdo->query("SELECT fim_em FROM robo_execucoes WHERE status = 'ok' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $r['ultimo_ok_em'] = $ok === false ? null : $f((string)$ok);
    foreach (ROBO_CONJUNTOS as $c) $r['atualizado_por_conjunto'][$c] = robo_meta($pdo, "atualizado_$c");
  } catch (Throwable $e) { /* tabelas do robô ainda não criadas: devolve só o que não depende do banco */ }
  return $r;
}

/** Enfileira uma execução manual (o próximo tick a processa). @return array{0:int,1:array} [http, corpo] */
function robo_rodar_manual(PDO $pdo, array $cfg, DateTimeImmutable $agora): array {
  if (empty($cfg['robo_ativo'])) return [409, ['erro' => 'o robo esta desligado no config.php (robo_ativo)']];
  if (robo_meta($pdo, 'robo_pausado') !== null) return [409, ['erro' => 'o robo esta pausado: corrija o motivo e use retomar']];
  if ((int)$pdo->query("SELECT COUNT(*) FROM robo_execucoes WHERE status IN ('rodando','aguardando') AND slot NOT LIKE 'sim-%'")->fetchColumn() > 0) return [409, ['erro' => 'ja ha uma execucao em andamento']];
  // 'aguardando' sem proxima_em: o próximo tick pega (e não confunde com processo morto, que é 'rodando')
  $id = robo_criar($pdo, 'manual-' . $agora->getTimestamp(), $agora, robo_det_novo($agora), 'aguardando');
  if ($id === 0) return [409, ['erro' => 'ja ha uma execucao manual neste segundo']];
  return [200, ['ok' => true, 'execucao' => $id]];
}

function robo_retomar(PDO $pdo): void { $pdo->prepare("DELETE FROM meta WHERE chave = 'robo_pausado'")->execute(); }
