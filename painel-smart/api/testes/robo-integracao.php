<?php
// Integração do robô: PRECISA DE MySQL descartável (usa GET_LOCK, transações e as tabelas de schema.sql).
// Rodar: PAINEL_CONFIG=/caminho/config-teste.php php testes/robo-integracao.php
// O config de teste aponta para um banco VAZIO e DESCARTÁVEL cujo nome contenha "test" (o script apaga as tabelas de dados e se recusa a rodar em outro nome).
// Sem Hiper de verdade: o relatório é injetado (deps['rodar']) com fixtures e o relógio é controlado (deps['agora']).
// Sai com 0 se tudo passou, 1 se algo falhou, 2 se não deu para rodar (sem pdo_mysql ou sem config de teste).
declare(strict_types=1);
require_once __DIR__ . '/../robo_lib.php';

$GLOBALS['ri_total'] = 0; $GLOBALS['ri_falhas'] = 0; $GLOBALS['ri_cenario'] = '';
function ri_ok($cond, string $nome): void {
  $GLOBALS['ri_total']++;
  if (!$cond) { $GLOBALS['ri_falhas']++; echo "  FALHOU [{$GLOBALS['ri_cenario']}]: $nome\n"; }
}
function ri_igual($esperado, $obtido, string $nome): void {
  ri_ok($esperado === $obtido, $nome . ($esperado === $obtido ? '' : ' (esperado ' . json_encode($esperado) . ', veio ' . json_encode($obtido) . ')'));
}

// ---------- infraestrutura ----------

function ri_t(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('America/Sao_Paulo')); }
function ri_dias(string $de, string $ate): array { $o = []; for ($d = $de; $d <= $ate; $d = robo_soma_dias($d, 1)) $o[] = $d; return $o; }
function ri_val(PDO $pdo, string $sql, array $p = []) { $q = $pdo->prepare($sql); $q->execute($p); return $q->fetchColumn(); }

function ri_limpar(PDO $pdo): void {
  foreach (['robo_etapas', 'robo_execucoes', 'meta', 'faturamento', 'vendas_diarias', 'produtos', 'vendas_produtos', 'financeiro_titulos'] as $t) $pdo->exec("DELETE FROM $t");
}

/** Linhas do "Hiper": 62 dias x 2 lojas x 2 meios no #89 (R$ 400/dia); #71 bate com o #89 (2 x R$ 200/dia). $f multiplica os valores. */
function ri_fixture(int $id, string $de, string $ate, array $cols, float $f = 1.0): array {
  $base = array_fill_keys($cols, null);
  $rows = [];
  switch ($id) {
    case 89:
      foreach (ri_dias($de, $ate) as $d) foreach (['Loja A', 'Loja B'] as $l) foreach (['Pix', 'Cartao'] as $m)
        $rows[] = ['filial' => $l, 'data_venda' => $d, 'meio_pagamento' => $m, 'valor_meio_pagamento' => 100 * $f, 'valor' => 999] + $base;
      break;
    case 71:
      foreach (ri_dias($de, $ate) as $d) foreach (['Loja A', 'Loja B'] as $l) $rows[] = ['DataMovimento' => $d, 'Loja' => $l, 'QtdOperacoes' => 5, 'ValorTotal' => 200 * $f] + $base;
      break;
    case 93:
      for ($i = 1; $i <= 120; $i++) $rows[] = ['CodigoInternoProduto' => $i, 'NomeProduto' => "Produto $i", 'Filial' => 'Loja A', 'EstoqueAtual' => 5, 'PrecoCustoProduto' => 10, 'PrecoVendaAtual' => 20,
        'QtdVendida3Meses' => 1, 'QtdVendida2Meses' => 1, 'QtdVendidaMesAnterior' => 1, 'QtdVendidaMesAtual' => 1, 'DataUltimaCompra' => '2026-11-01'] + $base;
      break;
    case 4:
      for ($i = 1; $i <= 60; $i++) $rows[] = ['codigo_produto' => $i, 'produto' => "Produto $i", 'categoria' => 'Cat', 'quantidade_vendida' => 2, 'total_vendido' => 100 * $f, 'custo_medio' => 10] + $base;
      break;
    case 52: case 53:
      for ($i = 0; $i < 60; $i++) $rows[] = ['data_emissao' => '2026-01-01', 'tipo_documento' => 'NF', 'valor_original' => 100, 'valor_quitado' => 0, 'saldo' => 100 * $f, 'situacao_descritiva' => 'Aberto',
        'data_vencimento' => robo_soma_dias('2026-01-01', $i * 5), 'data_hora_quitacao' => null, 'descricao' => 'x', 'fornecedor_nome' => 'Fornecedor', 'cliente_nome' => 'Cliente',
        'numero_documento_pagar' => (string)$i, 'numero_documento_receber' => (string)$i, 'centro_custo' => 'CC', 'centro_lucro' => 'CL'] + $base;
      break;
  }
  return array_map(fn($r) => array_intersect_key($r, $base), $rows);
}

/** Contexto de um cenário: relógio, fatores, falhas injetadas e contagem de chamadas por relatório:etapa. */
function ri_ctx(string $agora): stdClass {
  $c = new stdClass(); $c->t = ri_t($agora); $c->fator = []; $c->vazio = []; $c->falha = null; $c->hook = null; $c->chamadas = [];
  return $c;
}
function ri_deps(stdClass $c, array $extra = []): array {
  return $extra + ['agora' => fn() => $c->t, 'config' => ['robo_ativo' => true],
    'rodar' => function (PDO $pdo, int $id, string $de, string $ate, array $cols) use ($c): array {
      $k = "$id:$de"; $c->chamadas[$k] = ($c->chamadas[$k] ?? 0) + 1;
      if ($c->hook) ($c->hook)($pdo, $k, $c->chamadas[$k]);
      if ($c->falha && ($e = ($c->falha)($id, $de, $c->chamadas[$k]))) throw $e;
      if (isset($c->vazio[$id])) return [];
      return ri_fixture($id, $de, $ate, $cols, $c->fator[$id] ?? 1.0);
    }];
}
/** Chama o tick até a execução fechar, avançando o relógio até proxima_em (ou +1 min). Devolve o último resultado e a lista de ações. */
function ri_ate_fechar(PDO $pdo, stdClass $c, array $extra = [], int $max = 40): array {
  $acoes = [];
  for ($i = 0; $i < $max; $i++) {
    $r = robo_tick($pdo, ri_deps($c, $extra)); $acoes[] = $r['acao'];
    if ($r['acao'] === 'fechada') return [$r, $acoes];
    $c->t = isset($r['proxima_em']) ? ri_t($r['proxima_em']) : $c->t->modify('+1 minute');
  }
  return [['acao' => 'nao_fechou'], $acoes];
}
function ri_exec(PDO $pdo, ?string $slot = null): array {
  $q = $slot === null ? $pdo->query('SELECT * FROM robo_execucoes ORDER BY id DESC LIMIT 1') : $pdo->prepare('SELECT * FROM robo_execucoes WHERE slot = ?');
  if ($slot !== null) $q->execute([$slot]);
  $r = $q->fetch();
  if ($r) $r['det'] = json_decode((string)$r['detalhe'], true);
  return $r ?: [];
}
function ri_estados(array $ex): array { return array_map(fn($c) => $c['estado'], $ex['det']['conjuntos']); }
function ri_soma_fat(PDO $pdo): float { return (float)ri_val($pdo, 'SELECT COALESCE(SUM(valor), 0) FROM faturamento'); }
/** Uma execução completa e boa no dia anterior: dá ao banco uma régua ("antes") realista. */
function ri_semear(PDO $pdo): void {
  $c = ri_ctx('2026-12-05 07:01:00');
  [$r] = ri_ate_fechar($pdo, $c);
  ri_igual('ok', $r['status'] ?? null, 'semente: execucao de ontem fecha ok');
}

// ---------- cenários ----------

function ri_cen_completa(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $c = ri_ctx('2026-12-06 00:01:00');
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual(['fechada', 'ok'], [$r['acao'], $r['status'] ?? null], 'execucao completa fecha ok num tick');
  $ex = ri_exec($pdo);
  ri_igual('2026-12-06 00:00', $ex['slot'], 'slot do horario');
  ri_igual(0, (int)$ex['tentativas'], 'sem tentativas');
  ri_igual(array_fill_keys(ROBO_CONJUNTOS, 'gravado'), ri_estados($ex), 'seis conjuntos gravados');
  ri_igual(248, (int)ri_val($pdo, 'SELECT COUNT(*) FROM faturamento'), 'faturamento: 62 dias x 4 linhas');
  ri_igual(24800.0, ri_soma_fat($pdo), 'faturamento soma valor_meio_pagamento (nao a coluna valor)');
  ri_igual(124, (int)ri_val($pdo, 'SELECT COUNT(*) FROM vendas_diarias'), 'vendas diarias');
  ri_igual(120, (int)ri_val($pdo, 'SELECT COUNT(*) FROM produtos'), 'produtos');
  ri_igual(180, (int)ri_val($pdo, 'SELECT COUNT(*) FROM vendas_produtos'), 'vendas por produto: 3 meses x 60');
  ri_igual([60, 60], [(int)ri_val($pdo, "SELECT COUNT(*) FROM financeiro_titulos WHERE tipo = 'pagar'"), (int)ri_val($pdo, "SELECT COUNT(*) FROM financeiro_titulos WHERE tipo = 'receber'")], 'financeiro pagar/receber');
  foreach (ROBO_CONJUNTOS as $k) ri_igual('2026-12-06T00:01', robo_meta($pdo, "atualizado_$k"), "meta atualizado_$k");
  ri_igual('2026-12-06T00:01', robo_meta($pdo, 'atualizado_em'), 'meta atualizado_em (faturamento passou)');
  ri_igual(0, (int)ri_val($pdo, 'SELECT COUNT(*) FROM robo_etapas WHERE payload IS NOT NULL'), 'payloads zerados ao fechar');
  ri_ok(!str_contains((string)$ex['detalhe'], 'Fornecedor') && !str_contains((string)$ex['detalhe'], 'Cliente'), 'detalhe nao guarda nome de pessoa');
  ri_igual('nada', robo_tick($pdo, ri_deps($c))['acao'], 'slot usado: o proximo tick nao repete');
  $c->t = ri_t('2026-12-06 07:00:30');
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual('ok', $r['status'] ?? null, '07:00 roda de novo');
  ri_igual([248, 120], [(int)ri_val($pdo, 'SELECT COUNT(*) FROM faturamento'), (int)ri_val($pdo, 'SELECT COUNT(*) FROM produtos')], 'regravar e idempotente (janela trocada, nao duplicada)');
}

function ri_cen_falha_rede(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $c = ri_ctx('2026-12-06 00:01:00');
  $c->falha = fn($id, $de, $n) => ($id === 89 && $de === '2026-11-06' && $n === 1) ? new RuntimeException('Hiper: falha de rede') : null;
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual(['aguardando', '2026-12-06 00:02:00'], [$r['acao'], $r['proxima_em'] ?? null], 'falha de rede na etapa 2: aguardando +1 min');
  $ex = ri_exec($pdo);
  ri_igual(['aguardando', 1], [$ex['status'], (int)$ex['tentativas']], 'status aguardando, 1 tentativa');
  ri_igual(0, (int)ri_val($pdo, 'SELECT COUNT(*) FROM faturamento'), 'nada gravado ainda');
  $c->t = ri_t('2026-12-06 00:01:30');
  ri_igual('espera', robo_tick($pdo, ri_deps($c))['acao'], 'antes da hora: espera em silencio');
  $c->t = ri_t('2026-12-06 00:02:00');
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual('ok', $r['status'] ?? null, 'retoma e fecha ok');
  ri_igual([1, 2], [$c->chamadas['89:2026-10-06'], $c->chamadas['89:2026-11-06']], 'retoma so a etapa que falhou (a 1 nao repete)');
  ri_igual(1, count(ri_exec($pdo)['det']['falhas']), 'falha registrada no detalhe');
}

function ri_cen_quatro_falhas(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $c = ri_ctx('2026-12-06 00:01:00');
  $c->falha = fn($id, $de, $n) => $id === 71 ? new RuntimeException('Hiper: HTTP 503 em GET /relatorios/71/1') : null;
  $esperas = [];
  for ($i = 1; $i <= 3; $i++) { $r = robo_tick($pdo, ri_deps($c)); $esperas[] = (int)(ri_t($r['proxima_em'])->getTimestamp() - $c->t->getTimestamp()) / 60; $c->t = ri_t($r['proxima_em']); }
  ri_igual([1, 5, 15], $esperas, 'backoff 1, 5 e 15 minutos');
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual(['fechada', 'parcial'], [$r['acao'], $r['status'] ?? null], '4a falha encerra parcial com o que existir');
  $ex = ri_exec($pdo);
  ri_igual(['gravado', 'nao_executado'], [$ex['det']['conjuntos']['faturamento']['estado'], $ex['det']['conjuntos']['vendas_diarias']['estado']], 'faturamento gravado, vendas diarias nao');
  ri_igual(4, count($ex['det']['falhas']), 'quatro falhas no detalhe');
  ri_igual(24800.0, ri_soma_fat($pdo), 'faturamento foi gravado');
  ri_igual(0, (int)ri_val($pdo, 'SELECT COUNT(*) FROM vendas_diarias'), 'vendas diarias intactas');
}

function ri_cen_senha(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $c = ri_ctx('2026-12-06 00:01:00');
  $c->falha = fn($id, $de, $n) => new RuntimeException('Hiper: login falhou (usuario ou senha invalidos)');
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual(['fechada', 'falhou'], [$r['acao'], $r['status'] ?? null], 'senha invalida: falhou na hora');
  ri_ok(robo_meta($pdo, 'robo_pausado') !== null && str_contains((string)robo_meta($pdo, 'robo_pausado'), 'senha'), 'meta.robo_pausado com o motivo');
  ri_igual(0, (int)ri_val($pdo, 'SELECT COUNT(*) FROM faturamento'), 'nada gravado');
  $c->t = ri_t('2026-12-06 00:30:00');
  ri_igual('pausado', robo_tick($pdo, ri_deps($c))['acao'], 'pausado: ticks seguintes saem');
  ri_igual([409], [robo_rodar_manual($pdo, ['robo_ativo' => true], $c->t)[0]], 'rodar manual recusado enquanto pausado');
  robo_retomar($pdo);
  ri_igual(null, robo_meta($pdo, 'robo_pausado'), 'retomar tira a pausa');
  ri_igual('nada', robo_tick($pdo, ri_deps($c))['acao'], 'execucao final nunca reabre: o slot continua usado');
  $c->falha = null;
  [$http] = robo_rodar_manual($pdo, ['robo_ativo' => true], $c->t);
  ri_igual(200, $http, 'rodar manual aceito depois de retomar');
  ri_igual(409, robo_rodar_manual($pdo, ['robo_ativo' => true], $c->t)[0], 'segundo rodar manual com execucao pendente: 409');
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual('ok', $r['status'] ?? null, 'a execucao manual roda e fecha ok');
  ri_ok(str_starts_with(ri_exec($pdo)['slot'], 'manual-'), 'slot manual-<epoch>');
}

function ri_cen_nome_diferente(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  ri_semear($pdo);
  $c = ri_ctx('2026-12-06 00:01:00');
  $c->falha = fn($id, $de, $n) => $id === 93 ? new RuntimeException('Hiper: relatorio diferente do esperado (#93)') : null;
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual('parcial', $r['status'] ?? null, 'relatorio com nome diferente: parcial');
  $e = ri_estados(ri_exec($pdo));
  ri_igual('rejeitado', $e['produtos'], 'so produtos rejeitado');
  ri_igual(5, count(array_filter($e, fn($s) => $s === 'gravado')), 'os outros cinco gravados');
  ri_igual(1, $c->chamadas['93:2026-12-01'], 'permanente nao repete a chamada');
  ri_igual(120, (int)ri_val($pdo, 'SELECT COUNT(*) FROM produtos'), 'produtos anteriores intactos');
  ri_igual('2026-12-05T07:01', robo_meta($pdo, 'atualizado_produtos'), 'atualizado_produtos nao mudou');
}

function ri_cen_validacao(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo); ri_semear($pdo);
  $antesFat = ri_soma_fat($pdo);

  // queda de 50% em #89 e #71
  $c = ri_ctx('2026-12-06 00:01:00'); $c->fator = [89 => 0.5, 71 => 0.5];
  $r = robo_tick($pdo, ri_deps($c));
  $e = ri_estados(ri_exec($pdo));
  ri_igual(['parcial', 'rejeitado', 'rejeitado'], [$r['status'] ?? null, $e['faturamento'], $e['vendas_diarias']], 'queda de 50%: os dois rejeitados');
  ri_igual($antesFat, ri_soma_fat($pdo), 'banco intacto apos queda');
  ri_ok(str_contains(ri_exec($pdo)['det']['conjuntos']['faturamento']['motivo'], '%'), 'motivo explica a porcentagem');

  // vazio (6A: zero linhas e falha passageira; 4 falhas e o conjunto fica como estava)
  $c = ri_ctx('2026-12-06 07:01:00'); $c->vazio = [71 => true];
  [$r] = ri_ate_fechar($pdo, $c);
  $e = ri_estados(ri_exec($pdo));
  ri_igual(['parcial', 'nao_executado'], [$r['status'] ?? null, $e['vendas_diarias']], 'vazio: nao executado');
  ri_igual(124, (int)ri_val($pdo, 'SELECT COUNT(*) FROM vendas_diarias'), 'vendas diarias intactas apos vazio');

  // truncado: rel_rodar lança; nunca grava
  $c = ri_ctx('2026-12-07 00:01:00');
  $c->falha = fn($id, $de, $n) => $id === 89 ? new RuntimeException('Hiper: relatorio truncado (10 de 20 linhas)') : null;
  [$r] = ri_ate_fechar($pdo, $c);
  $e = ri_estados(ri_exec($pdo));
  ri_igual('nao_executado', $e['faturamento'], 'truncado: faturamento nao executado');
  ri_ok(!array_key_exists('2026-12-07', array_flip($pdo->query('SELECT DISTINCT data FROM faturamento')->fetchAll(PDO::FETCH_COLUMN))), 'dia novo nao entrou no banco');

  // cruzamento #89 x #71: diverge 13% e derruba os dois
  $pdo2 = $mk(); ri_limpar($pdo2); ri_semear($pdo2);
  $c = ri_ctx('2026-12-06 00:01:00'); $c->fator = [89 => 1.15];
  robo_tick($pdo2, ri_deps($c));
  $ex = ri_exec($pdo2);
  ri_ok(str_contains((string)$ex['det']['conjuntos']['vendas_diarias']['motivo'], 'divergem') && $ex['det']['conjuntos']['faturamento']['estado'] === 'rejeitado', 'cruzamento > 10% rejeita os dois');
  ri_igual(24800.0, ri_soma_fat($pdo2), 'banco intacto apos cruzamento (so a semente de ontem)');
}

function ri_cen_banco_defasado(callable $mk): void {
  // caso real: banco parado em 07/11 e janela de 62 dias com 1 mes a mais de vendas no dado novo
  $pdo = $mk(); ri_limpar($pdo);
  $c = ri_ctx('2026-11-07 07:01:00'); [$r] = ri_ate_fechar($pdo, $c);
  ri_igual('ok', $r['status'] ?? null, 'semente em 07/11');
  $c = ri_ctx('2026-12-06 00:01:00');
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual(['fechada', 'ok'], [$r['acao'], $r['status'] ?? null], 'banco defasado: faturamento nao e rejeitado por falso positivo');
  ri_ok(count(array_filter(ri_exec($pdo)['det']['avisos'], fn($a) => str_contains($a, 'defasado'))) >= 1, 'aviso de banco defasado no detalhe');

  // defasado mas com queda de 50% no trecho: continua rejeitando
  ri_limpar($pdo); $c = ri_ctx('2026-11-07 07:01:00'); ri_ate_fechar($pdo, $c);
  $soma = ri_soma_fat($pdo);
  $c = ri_ctx('2026-12-06 00:01:00'); $c->fator = [89 => 0.5, 71 => 0.5];
  robo_tick($pdo, ri_deps($c));
  ri_igual(['rejeitado', $soma], [ri_exec($pdo)['det']['conjuntos']['faturamento']['estado'], ri_soma_fat($pdo)], 'defasado + queda de 50%: rejeita e mantem o banco');

  // banco em dia + duplicacao (dobro): rejeita pela regra de alta
  ri_limpar($pdo); ri_semear($pdo); $soma = ri_soma_fat($pdo);
  $c = ri_ctx('2026-12-06 00:01:00'); $c->fator = [89 => 2.0];
  robo_tick($pdo, ri_deps($c));
  $ex = ri_exec($pdo);
  ri_ok($ex['det']['conjuntos']['faturamento']['estado'] === 'rejeitado' && str_contains((string)$ex['det']['conjuntos']['faturamento']['motivo'], 'maximo'), 'banco em dia + dobro: rejeitado pela alta');
  ri_igual($soma, ri_soma_fat($pdo), 'banco intacto apos duplicacao');
}

function ri_cen_processo_morto(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $c = ri_ctx('2026-12-06 00:01:00');
  $r = robo_tick($pdo, ri_deps($c, ['orcamento_s' => 0]));
  ri_igual('continua', $r['acao'], 'preparo: 1 etapa e sai');
  // simula a morte do processo: a marca de continuacao some e a execucao fica 'rodando' sem trava
  $pdo->exec("UPDATE robo_execucoes SET proxima_em = NULL, status = 'rodando'");
  $c->t = ri_t('2026-12-06 00:05:00');
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual('ok', $r['status'] ?? null, 'retomada e fecha ok');
  $ex = ri_exec($pdo);
  ri_igual(1, (int)$ex['tentativas'], 'processo morto conta 1 tentativa');
  ri_igual('processo_morto', $ex['det']['falhas'][0]['classe'] ?? null, 'registrado como processo_morto');
  ri_igual(1, $c->chamadas['89:2026-10-06'], 'a etapa que ja estava salva nao roda de novo');
}

/** Derruba a conexão como a Hostinger faz com conexão ociosa (a trava GET_LOCK morre junto). ri_matar é definido por quem roda (KILL no MySQL). */
function ri_cen_reconexao(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $c = ri_ctx('2026-12-06 00:01:00');
  $velho = spl_object_id($pdo);
  $c->hook = function (PDO $p, string $k, int $n) { if ($k === '71:2026-10-06') ($GLOBALS['ri_matar'])($p); }; // morre durante o relatorio da etapa 3
  $r = robo_tick($pdo, ri_deps($c, ['reconectar' => $mk]));
  ri_igual(['fechada', 'ok'], [$r['acao'], $r['status'] ?? null], 'conexao caiu no meio: reconecta e fecha ok');
  ri_ok(spl_object_id($pdo) !== $velho, 'o chamador passa a usar a conexao nova (por referencia)');
  ri_igual(248, (int)ri_val($pdo, 'SELECT COUNT(*) FROM faturamento'), 'dados gravados pela conexao nova');
  ri_igual(0, (int)ri_exec($pdo)['tentativas'], 'reconectar nao conta tentativa');
  $outro = $mk();
  ri_igual(1, (int)$outro->query("SELECT GET_LOCK('robo', 0)")->fetchColumn(), 'a trava foi liberada no fim');
  $outro->query("SELECT RELEASE_LOCK('robo')")->fetchAll();

  // outro processo pega a trava enquanto a conexao esta morta: sai em silencio, sem gravar mais nada
  ri_limpar($mk());
  $pdo = $mk(); $c = ri_ctx('2026-12-06 00:01:00'); $b = $mk();
  $c->hook = function (PDO $p, string $k, int $n) use ($b) { if ($k === '71:2026-10-06') { ($GLOBALS['ri_matar'])($p); $b->query("SELECT GET_LOCK('robo', 0)")->fetchAll(); } };
  $r = robo_tick($pdo, ri_deps($c, ['reconectar' => $mk]));
  ri_igual('ocupado', $r['acao'], 'sem conseguir repegar a trava: sai em silencio');
  ri_igual(0, (int)ri_val($b, 'SELECT COUNT(*) FROM faturamento'), 'nada gravado por quem perdeu a trava');
  $b->query("SELECT RELEASE_LOCK('robo')")->fetchAll();
}

function ri_cen_dois_processos(callable $mk): void {
  $a = $mk(); $b = $mk(); ri_limpar($a);
  $c = ri_ctx('2026-12-06 00:01:00');
  ri_igual(1, (int)$a->query("SELECT GET_LOCK('robo', 0)")->fetchColumn(), 'A pega a trava');
  ri_igual('ocupado', robo_tick($b, ri_deps($c))['acao'], 'B sai em silencio');
  ri_igual(0, (int)ri_val($b, 'SELECT COUNT(*) FROM robo_execucoes'), 'B nao criou execucao');
  $a->query("SELECT RELEASE_LOCK('robo')")->fetchAll();
  ri_igual('ok', robo_tick($b, ri_deps($c))['status'] ?? null, 'liberada a trava, B roda');
  // corrida pelo mesmo slot: UNIQUE(slot) impede a duplicata
  $x = robo_criar($a, '2026-12-06 07:00', ri_t('2026-12-06 07:00:00'), robo_det_novo(ri_t('2026-12-06 07:00:00')));
  $y = robo_criar($b, '2026-12-06 07:00', ri_t('2026-12-06 07:00:01'), robo_det_novo(ri_t('2026-12-06 07:00:01')));
  ri_ok($x > 0 && $y === 0, 'segundo INSERT do mesmo slot devolve 0');
}

function ri_cen_orcamento(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $c = ri_ctx('2026-12-06 00:01:00');
  $acoes = []; $res = null;
  for ($i = 0; $i < 12 && ($res['acao'] ?? '') !== 'fechada'; $i++) {
    $res = robo_tick($pdo, ri_deps($c, ['orcamento_s' => 0])); $acoes[] = $res['acao'];
    if ($i === 0) { $ex = ri_exec($pdo); ri_igual(['rodando', 1, 0], [$ex['status'], (int)ri_val($pdo, 'SELECT COUNT(*) FROM robo_etapas'), (int)$ex['tentativas']], 'tick 1: rodando, 1 etapa salva, 0 tentativas'); }
  }
  ri_igual(array_merge(array_fill(0, 8, 'continua'), ['fechada']), $acoes, 'uma etapa por tick: 8 continuacoes e o 9o fecha');
  ri_igual(['ok', 0], [ri_exec($pdo)['status'], (int)ri_exec($pdo)['tentativas']], 'continuacao nao conta tentativa');
}

function ri_cen_rollback(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo); ri_semear($pdo);
  $antes = [ri_soma_fat($pdo), (int)ri_val($pdo, 'SELECT COUNT(*) FROM produtos'), robo_meta($pdo, 'atualizado_em')];
  $c = ri_ctx('2026-12-06 00:01:00');
  $r = robo_tick($pdo, ri_deps($c, ['apos_ingest' => function () { throw new RuntimeException('falha forcada depois de gravar tudo'); }]));
  ri_igual('aguardando', $r['acao'], 'excecao na gravacao: aguardando para tentar de novo');
  ri_igual($antes, [ri_soma_fat($pdo), (int)ri_val($pdo, 'SELECT COUNT(*) FROM produtos'), robo_meta($pdo, 'atualizado_em')], 'ROLLBACK total: dados e meta como antes');
  ri_igual(1, (int)ri_val($pdo, 'SELECT COUNT(*) FROM robo_etapas WHERE payload IS NOT NULL AND execucao_id = (SELECT MAX(id) FROM robo_execucoes)') > 0 ? 1 : 0, 'etapas continuam salvas para repetir so a gravacao');
  $chamadas = array_sum($c->chamadas);
  $c->t = ri_t($r['proxima_em']);
  $r = robo_tick($pdo, ri_deps($c));
  ri_igual('ok', $r['status'] ?? null, 'segunda tentativa grava');
  ri_igual($chamadas, array_sum($c->chamadas), 'sem chamar o Hiper de novo');
}

function ri_cen_simulacao(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo); ri_semear($pdo);
  $antes = [ri_soma_fat($pdo), robo_meta($pdo, 'atualizado_em'), (int)ri_val($pdo, 'SELECT COUNT(*) FROM meta')];
  $c = ri_ctx('2026-12-06 00:01:00');
  $r = robo_tick($pdo, ri_deps($c, ['simular' => true, 'config' => ['robo_ativo' => false]]));
  ri_igual(['fechada', 'simulada'], [$r['acao'], $r['status'] ?? null], 'simulacao roda mesmo com robo desligado');
  ri_igual($antes, [ri_soma_fat($pdo), robo_meta($pdo, 'atualizado_em'), (int)ri_val($pdo, 'SELECT COUNT(*) FROM meta')], 'sem escrever dados nem meta');
  $ex = ri_exec($pdo);
  ri_ok(str_starts_with($ex['slot'], 'sim-') && $ex['status'] === 'simulada', 'so uma linha simulada em robo_execucoes');
  ri_igual(array_fill_keys(ROBO_CONJUNTOS, 'aprovado'), ri_estados($ex), 'conjuntos aprovados na simulacao');
  ri_igual('inativo', robo_tick($pdo, ri_deps($c, ['config' => ['robo_ativo' => false]]))['acao'], 'robo desligado: tick real nao faz nada');
}

function ri_cen_retencao(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $velho = ri_t('2026-08-01 07:00:00');
  $id = robo_criar($pdo, '2026-08-01 07:00', $velho, robo_det_novo($velho));
  robo_gravar_etapa($pdo, $id, 'fat_1', 'ok', 1, 1, 'x');
  $c = ri_ctx('2026-12-06 00:01:00');
  robo_tick($pdo, ri_deps($c));
  ri_igual([0, 0], [(int)ri_val($pdo, 'SELECT COUNT(*) FROM robo_execucoes WHERE slot = ?', ['2026-08-01 07:00']), (int)ri_val($pdo, 'SELECT COUNT(*) FROM robo_etapas WHERE execucao_id = ?', [$id])], 'execucao de mais de 90 dias apagada com as etapas');
}

function ri_cen_ingest(callable $mk): void {
  $pdo = $mk(); ri_limpar($pdo);
  $fat = fn(string $d, float $v) => ['data' => $d, 'loja' => 'L', 'meio' => 'Pix', 'valor' => $v];
  $pdo->exec("INSERT INTO faturamento (data, loja, meio, valor) VALUES ('2026-01-01', 'L', 'Pix', 1), ('2026-02-01', 'L', 'Pix', 2), ('2026-03-01', 'L', 'Pix', 3)");
  // sem janela: troca so o intervalo das proprias linhas (comportamento antigo)
  $pdo->beginTransaction();
  $r = ingest_aplicar($pdo, ['faturamento' => [$fat('2026-02-01', 20), $fat('2026-02-02', 21)]]);
  $pdo->commit();
  ri_igual([2, ['2026-02-01', '2026-02-02']], [$r['faturamento'], $r['periodo']], 'sem janela: conta e periodo');
  ri_igual([1.0, 20.0, 21.0, 3.0], array_map('floatval', $pdo->query('SELECT valor FROM faturamento ORDER BY data')->fetchAll(PDO::FETCH_COLUMN)), 'sem janela: historico fora do intervalo fica');
  // com janela: o DELETE usa a janela (apaga 03-01 mesmo sem linha nova nele)
  $pdo->beginTransaction();
  ingest_aplicar($pdo, ['faturamento' => [$fat('2026-02-05', 5)]], ['faturamento' => ['2026-02-01', '2026-03-31']]);
  $pdo->commit();
  ri_igual([1.0, 5.0], array_map('floatval', $pdo->query('SELECT valor FROM faturamento ORDER BY data')->fetchAll(PDO::FETCH_COLUMN)), 'com janela: apaga a janela inteira');
  // linha fora da janela: erro 400 e, com rollback do chamador, nada muda
  $pdo->beginTransaction();
  $http = null;
  try { ingest_aplicar($pdo, ['faturamento' => [$fat('2026-04-01', 9)]], ['faturamento' => ['2026-02-01', '2026-03-31']]); } catch (IngestErro $e) { $http = $e->http; }
  $pdo->rollBack();
  ri_igual(400, $http, 'linha fora da janela: IngestErro 400');
  ri_igual(2, (int)ri_val($pdo, 'SELECT COUNT(*) FROM faturamento'), 'e o rollback preserva o banco');
  // chaves opcionais: so produtos
  $pdo->beginTransaction();
  $r = ingest_aplicar($pdo, ['produtos' => [['codigo' => 1, 'produto' => 'P', 'estoque' => 1]]]);
  $pdo->commit();
  ri_igual([0, 1], [$r['faturamento'], $r['produtos']], 'chaves opcionais');
  ri_igual(2, (int)ri_val($pdo, 'SELECT COUNT(*) FROM faturamento'), 'faturamento ausente nao apaga nada');
  ri_ok(!robo_meta($pdo, 'atualizado_em'), 'a lib nao escreve atualizado_em');
}

/** ingest.php de verdade, num processo à parte, com chave curta e com chave boa (não precisa de banco: a checagem vem antes). */
function ri_cen_ingest_http(callable $mk): void {
  $tmp = sys_get_temp_dir() . '/robo-ingest-' . getmypid();
  $rodar = function (string $token, string $enviada) use ($tmp): array {
    file_put_contents("$tmp.php", "<?php return ['db_host'=>'x','db_name'=>'x','db_user'=>'x','db_pass'=>'x','ingest_token'=>" . var_export($token, true) . "];");
    file_put_contents("$tmp-run.php", '<?php $_SERVER["REQUEST_METHOD"] = "POST"; $_SERVER["HTTP_X_PAINEL_TOKEN"] = ' . var_export($enviada, true) . '; require ' . var_export(realpath(__DIR__ . '/../ingest.php'), true) . ';');
    $o = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tmp-run.php") . ' 2>&1');
    return json_decode(trim((string)$o), true) ?: ['bruto' => $o];
  };
  putenv("PAINEL_CONFIG=$tmp.php");
  ri_igual('chave de envio fraca', $rodar('curta-demais-123', 'curta-demais-123')['erro'] ?? null, 'ingest.php: chave com menos de 32 caracteres => 500 chave de envio fraca');
  $forte = str_repeat('k', 32);
  ri_igual('chave inválida', $rodar($forte, 'errada')['erro'] ?? null, 'ingest.php: chave forte mas errada => 401');
  ri_igual('corpo não é JSON', $rodar($forte, $forte)['erro'] ?? null, 'ingest.php: chave certa passa para o corpo');
  putenv('PAINEL_CONFIG'); @unlink("$tmp.php"); @unlink("$tmp-run.php");
}

// ---------- execução ----------

function ri_rodar_todos(callable $mk): int {
  foreach (get_defined_functions()['user'] as $f) {
    if (!str_starts_with($f, 'ri_cen_')) continue;
    $GLOBALS['ri_cenario'] = substr($f, 7);
    $antes = $GLOBALS['ri_falhas'];
    try { $f($mk); } catch (Throwable $e) { $GLOBALS['ri_falhas']++; echo "  EXCECAO [{$GLOBALS['ri_cenario']}]: " . get_class($e) . ': ' . $e->getMessage() . ' em linha ' . $e->getLine() . "\n"; }
    echo ($GLOBALS['ri_falhas'] === $antes ? 'ok      ' : 'FALHOU  ') . $GLOBALS['ri_cenario'] . "\n";
  }
  echo ($GLOBALS['ri_falhas'] === 0 ? 'OK' : 'FALHAS: ' . $GLOBALS['ri_falhas']) . " - {$GLOBALS['ri_total']} verificacoes\n";
  return $GLOBALS['ri_falhas'] === 0 ? 0 : 1;
}

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === __FILE__) {
  require_once __DIR__ . '/../db.php';
  if (!extension_loaded('pdo_mysql') || !getenv('PAINEL_CONFIG')) { echo "PRECISA DE MYSQL: habilite pdo_mysql e aponte PAINEL_CONFIG para o config de um banco descartavel.\n"; exit(2); }
  $cfg = config();
  if (!preg_match('/test/i', (string)$cfg['db_name'])) { echo "Recusado: o nome do banco ({$cfg['db_name']}) precisa conter 'test' (este script apaga dados).\n"; exit(2); }
  $mk = function () use ($cfg): PDO { return conectar($cfg); };
  $GLOBALS['ri_matar'] = function (PDO $v) use ($mk): void { $id = (int)$v->query('SELECT CONNECTION_ID()')->fetchColumn(); $mk()->exec("KILL $id"); usleep(300000); };
  $p = $mk();
  $p->exec((string)file_get_contents(__DIR__ . '/../schema.sql'));
  robo_garantir_tabelas($p);
  exit(ri_rodar_todos($mk));
}
