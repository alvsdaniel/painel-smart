<?php
// Regras puras do robô de atualização: sem banco, sem rede, sem relógio global. Tudo aqui é testável com php testes/robo.test.php.
// Limiares no topo: mexer neles muda o rigor da validação (desenho: docs/superpowers/specs/2026-12-06-robo-atualizacao-design.md).
declare(strict_types=1);

const ROBO_HORARIOS = ['00:00', '07:00'];
const ROBO_JANELA_SLOT_S = 6 * 3600;      // um horário perdido ainda vale por 6 h
const ROBO_ORCAMENTO_S = 110;             // tempo de trabalho por tick (o cron roda a cada minuto)
const ROBO_MAX_TENTATIVAS = 4;            // na 4ª falha passageira encerra com o que existir
const ROBO_MAX_LOGINS_AMBIGUOS = 2;       // falhas de login "sem motivo" por execução antes de desistir (evita travar a conta)
const ROBO_ESPERAS_MIN = [1, 5, 15];
const ROBO_RETENCAO_DIAS = 90;
const ROBO_DIAS_JANELA = 62;              // hoje-61 até hoje
const ROBO_FIN_DESDE = '2024-01-01';
const ROBO_FIN_DIAS_FRENTE = 400;

const ROBO_DATA_VALIDA_MIN = 0.99;        // 6A: fração de linhas com data válida e dentro da janela
const ROBO_QUEDA_MIN = 0.80;              // 6B: soma/receita nova abaixo disto do banco = rejeita
const ROBO_ALTA_MAX = 1.25;               // 6B faturamento: acima disto do banco = rejeita
const ROBO_ANTES_SOMA_MIN = 1000.0;       // 'antes' menor que isto (R$) ou ...
const ROBO_ANTES_LINHAS_MIN = 50;         // ... com menos linhas que isto: pula as checagens de queda
const ROBO_VD_DIAS_MIN = 0.40;            // vendas diárias: dias distintos / dias da janela
const ROBO_BANCO_DIAS_MIN = 0.50;         // banco com dados em menos disto dos dias da janela (até ontem) = defasado: pula a regra de alta
const ROBO_BANCO_ATRASO_DIAS = 3;         // banco cujo último dia é anterior a ontem-3 = defasado
const ROBO_CRUZ_REJEITA = 0.10;           // #89 x #71 até ontem: diferença acima disto rejeita os dois
const ROBO_CRUZ_AVISO = 0.02;             // entre isto e o de cima: só aviso
const ROBO_PROD_COD_MIN = 0.70;           // produtos: códigos novos / produtos no banco
const ROBO_PROD_BANCO_MIN = 100;          // só compara quando o banco tem pelo menos isto de produtos
const ROBO_FIN_LINHAS_MIN = 0.90;         // financeiro: linhas novas / linhas do banco
const ROBO_FIN_SEM_VENC_MAX = 0.02;       // financeiro: fração sem vencimento válido

const ROBO_CONJUNTOS = ['faturamento', 'vendas_diarias', 'produtos', 'vendas_produtos', 'financeiro_pagar', 'financeiro_receber'];

// ---------- tempo ----------

/** Horário (objeto de data) do último horário programado já passado, ou null se não houver nas últimas 48 h. */
function robo_ultimo_horario(DateTimeInterface $agora, array $horarios = ROBO_HORARIOS): ?DateTimeImmutable {
  $a = DateTimeImmutable::createFromInterface($agora);
  $base = $a->setTime(0, 0);
  $melhor = null;
  foreach ([-1, 0] as $dia) foreach ($horarios as $h) {
    [$H, $M] = array_map('intval', explode(':', $h));
    $t = $base->modify("$dia day")->setTime($H, $M);
    if ($t <= $a && ($melhor === null || $t > $melhor)) $melhor = $t;
  }
  return $melhor;
}

/** Slot ('AAAA-MM-DD HH:MM') que deve rodar agora, ou null: o último horário passado, com menos de 6 h e ainda sem registro. */
function robo_slot_devido(DateTimeInterface $agora, array $slotsExistentes, array $horarios = ROBO_HORARIOS): ?string {
  $t = robo_ultimo_horario($agora, $horarios);
  if ($t === null || $agora->getTimestamp() - $t->getTimestamp() >= ROBO_JANELA_SLOT_S) return null;
  $slot = $t->format('Y-m-d H:i');
  return in_array($slot, $slotsExistentes, true) ? null : $slot;
}

/** Próximo horário programado depois de $agora (Y-m-d\TH:i). */
function robo_proximo_horario(DateTimeInterface $agora, array $horarios = ROBO_HORARIOS): string {
  $a = DateTimeImmutable::createFromInterface($agora);
  $base = $a->setTime(0, 0);
  $melhor = null;
  foreach ([0, 1] as $dia) foreach ($horarios as $h) {
    [$H, $M] = array_map('intval', explode(':', $h));
    $t = $base->modify("+$dia day")->setTime($H, $M);
    if ($t > $a && ($melhor === null || $t < $melhor)) $melhor = $t;
  }
  return $melhor->format('Y-m-d\TH:i');
}

/** Espera (minutos) depois da n-ésima falha passageira: 1, 5, 15 (e 15 daí em diante). */
function robo_espera(int $n): int {
  return ROBO_ESPERAS_MIN[max(0, min($n, count(ROBO_ESPERAS_MIN)) - 1)];
}

// ---------- classificação de erros ----------

/**
 * @return array{classe:string,msg:string} classe: passageira | login_permanente | login_ambiguo | relatorio_permanente.
 * Só RuntimeException "pura" (as do hiper.php/relatorios.php, sem segredos) leva a mensagem; PDOException e o resto viram 'erro interno'.
 */
function robo_classificar(Throwable $e): array {
  if (get_class($e) !== 'RuntimeException') return ['classe' => 'passageira', 'msg' => 'erro interno'];
  $m = substr($e->getMessage(), 0, 200);
  if (preg_match('/usuario ou senha invalidos|conta bloqueada|Hiper pediu 2FA|preencha hiper_base_url/', $m)) return ['classe' => 'login_permanente', 'msg' => $m];
  if (preg_match('/login nao concluido|resposta fora do formato/', $m)) return ['classe' => 'login_ambiguo', 'msg' => $m];
  // 4xx de relatório: o hiper.php já tentou relogar uma vez em 401/403, então chegou aqui é do relatório mesmo.
  if (preg_match('/relatorio diferente do esperado|coluna ausente|HTTP (400|401|403|404)\b/', $m)) return ['classe' => 'relatorio_permanente', 'msg' => $m];
  return ['classe' => 'passageira', 'msg' => $m];
}

/** Conexão MySQL derrubada pelo servidor (2006 server has gone away, 2013 lost connection)? */
function robo_conexao_morta(Throwable $e): bool {
  if (!$e instanceof PDOException) return false;
  $cod = (int)(($e->errorInfo ?? [])[1] ?? 0);
  return $cod === 2006 || $cod === 2013 || (bool)preg_match('/server has gone away|Lost connection/i', $e->getMessage());
}

// ---------- números e datas ----------

function robo_num($x): float {
  if (is_int($x) || is_float($x)) return (float)$x;
  if (is_numeric($x)) return (float)$x;
  return (float)str_replace(',', '.', str_replace('.', '', (string)$x));
}
function robo_data_ok($s): bool {
  if (!is_string($s) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) !== 1) return false;
  return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}
function robo_soma_dias(string $data, int $n): string {
  return (new DateTimeImmutable($data . ' 12:00:00', new DateTimeZone('UTC')))->modify(($n >= 0 ? '+' : '') . "$n day")->format('Y-m-d');
}
function robo_razao(float $a, float $b): float { return $b > 0 ? round($a / $b, 6) : INF; }

// ---------- definição das etapas ----------

/** Etapas em ordem para o dia $hoje (AAAA-MM-DD). 'data' = coluna de data checada em 6A (null = não checa). */
function robo_etapas(string $hoje): array {
  $ini = robo_soma_dias($hoje, -(ROBO_DIAS_JANELA - 1));
  $mes0 = substr($hoje, 0, 8) . '01';
  $mes1 = robo_soma_dias($mes0, -1);            // último dia do mês anterior
  $mes1ini = substr($mes1, 0, 8) . '01';
  $mes2 = robo_soma_dias($mes1ini, -1);
  $mes2ini = substr($mes2, 0, 8) . '01';
  $colsFin = fn(string $pessoa, string $doc, string $cat) => ['data_emissao', $pessoa, 'tipo_documento', $doc, 'valor_original', 'valor_quitado', 'saldo', 'situacao_descritiva', 'data_vencimento', 'data_hora_quitacao', $cat, 'descricao'];
  $fat = ['rel' => 89, 'conj' => 'faturamento', 'cols' => ['filial', 'data_venda', 'meio_pagamento', 'valor_meio_pagamento'], 'data' => 'data_venda', 'agrega' => 'robo_agregar_fat'];
  $vp = ['rel' => 4, 'conj' => 'vendas_produtos', 'cols' => ['codigo_produto', 'produto', 'categoria', 'quantidade_vendida', 'total_vendido', 'custo_medio'], 'data' => null, 'agrega' => 'robo_agregar_vp'];
  return [
    'fat_1' => $fat + ['de' => $ini, 'ate' => robo_soma_dias($ini, 30)],
    'fat_2' => $fat + ['de' => robo_soma_dias($ini, 31), 'ate' => $hoje],
    'vd' => ['rel' => 71, 'conj' => 'vendas_diarias', 'de' => $ini, 'ate' => $hoje, 'cols' => ['DataMovimento', 'Loja', 'QtdOperacoes', 'ValorTotal'], 'data' => 'DataMovimento', 'agrega' => 'robo_agregar_vd'],
    'prod' => ['rel' => 93, 'conj' => 'produtos', 'de' => $mes0, 'ate' => $hoje, 'data' => null, 'agrega' => 'robo_agregar_prod',
      'cols' => ['CodigoInternoProduto', 'NomeProduto', 'Filial', 'EstoqueAtual', 'PrecoCustoProduto', 'PrecoVendaAtual', 'QtdVendida3Meses', 'QtdVendida2Meses', 'QtdVendidaMesAnterior', 'QtdVendidaMesAtual', 'DataUltimaCompra']],
    // vp_0 pode vir vazio (dia 1 do mês, antes da primeira venda): é o único que aceita 0 linhas
    'vp_0' => $vp + ['de' => $mes0, 'ate' => $hoje, 'mes' => substr($mes0, 0, 7), 'vazio_ok' => true],
    'vp_1' => $vp + ['de' => $mes1ini, 'ate' => $mes1, 'mes' => substr($mes1ini, 0, 7)],
    'vp_2' => $vp + ['de' => $mes2ini, 'ate' => $mes2, 'mes' => substr($mes2ini, 0, 7)],
    'fin_pagar' => ['rel' => 52, 'conj' => 'financeiro_pagar', 'tipo' => 'pagar', 'de' => ROBO_FIN_DESDE, 'ate' => robo_soma_dias($hoje, ROBO_FIN_DIAS_FRENTE), 'data' => null, 'agrega' => 'robo_agregar_fin',
      'cols' => $colsFin('fornecedor_nome', 'numero_documento_pagar', 'centro_custo')],
    'fin_receber' => ['rel' => 53, 'conj' => 'financeiro_receber', 'tipo' => 'receber', 'de' => ROBO_FIN_DESDE, 'ate' => robo_soma_dias($hoje, ROBO_FIN_DIAS_FRENTE), 'data' => null, 'agrega' => 'robo_agregar_fin',
      'cols' => $colsFin('cliente_nome', 'numero_documento_receber', 'centro_lucro')],
  ];
}

// ---------- 6A: forma da etapa ----------

/** Lança RuntimeException (classificável por robo_classificar) se a resposta não tem a forma esperada. */
function robo_validar_forma(array $rows, array $cols, ?string $colData, string $de, string $ate, bool $vazioOk = false): void {
  if (!$rows) {
    if ($vazioOk) return;
    throw new RuntimeException('Hiper: relatorio sem linhas');
  }
  $tem = is_array($rows[0] ?? null) ? $rows[0] : [];
  foreach ($cols as $c) if (!array_key_exists($c, $tem)) throw new RuntimeException("Hiper: coluna ausente no relatorio ($c)");
  if ($colData !== null) {
    $boas = 0;
    foreach ($rows as $r) { $v = $r[$colData] ?? null; if (robo_data_ok($v) && $v >= $de && $v <= $ate) $boas++; }
    if (round($boas / count($rows), 6) < ROBO_DATA_VALIDA_MIN) throw new RuntimeException('Hiper: datas invalidas ou fora da janela no relatorio');
  }
}

// ---------- agregação (mesmas regras do puxar.js) ----------

/** Vários meios na mesma venda ("Pix, Pix"): repetido vira o meio único; diferentes viram "Misto". */
function robo_norm_meio($m): string {
  $p = array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$m)), fn($s) => $s !== '')));
  return count($p) === 1 ? $p[0] : ($p ? 'Misto' : 'Outros');
}

/** Faturamento (#89): soma valor_meio_pagamento (NUNCA a coluna 'valor', que é bruta) por data|loja|meio. */
function robo_agregar_fat(array $rows, array $e = []): array {
  $m = [];
  foreach ($rows as $r) {
    $d = $r['data_venda'] ?? null;
    if (!robo_data_ok($d)) continue;
    $k = $d . "\x1f" . (trim((string)($r['filial'] ?? '')) ?: 'Loja') . "\x1f" . robo_norm_meio($r['meio_pagamento'] ?? '');
    $m[$k] = ($m[$k] ?? 0.0) + robo_num($r['valor_meio_pagamento'] ?? 0);
  }
  $out = [];
  foreach ($m as $k => $v) { [$d, $loja, $meio] = explode("\x1f", $k); $out[] = ['data' => $d, 'loja' => $loja, 'meio' => $meio, 'valor' => round($v, 2)]; }
  return ['linhas' => $out, 'resumo' => ['brutas' => count($rows)]];
}

function robo_agregar_vd(array $rows, array $e = []): array {
  $out = [];
  foreach ($rows as $r) {
    if (!robo_data_ok($r['DataMovimento'] ?? null)) continue;
    $out[] = ['data' => $r['DataMovimento'], 'loja' => trim((string)($r['Loja'] ?? '')) ?: 'Loja', 'operacoes' => (int)robo_num($r['QtdOperacoes'] ?? 0), 'valor' => robo_num($r['ValorTotal'] ?? 0)];
  }
  return ['linhas' => $out, 'resumo' => ['brutas' => count($rows)]];
}

/** Produtos (#93): soma as filiais por código; fica quem vendeu nos últimos meses ou tem estoque. */
function robo_agregar_prod(array $rows, array $e = []): array {
  $p = [];
  foreach ($rows as $r) {
    $k = $r['CodigoInternoProduto'] ?? null;
    if ($k === null || $k === '' || !is_numeric($k)) continue;
    $k = (string)(int)$k;
    $x = $p[$k] ?? ['codigo' => (int)$k, 'produto' => trim((string)($r['NomeProduto'] ?? '')), 'estoque' => 0.0, 'm3' => 0.0, 'm2' => 0.0, 'm1' => 0.0, 'm0' => 0.0, 'custo' => 0.0, 'preco' => 0.0, 'ultima_compra' => null];
    if ($x['produto'] === '') $x['produto'] = trim((string)($r['NomeProduto'] ?? ''));
    $x['estoque'] += robo_num($r['EstoqueAtual'] ?? 0); $x['m3'] += robo_num($r['QtdVendida3Meses'] ?? 0); $x['m2'] += robo_num($r['QtdVendida2Meses'] ?? 0);
    $x['m1'] += robo_num($r['QtdVendidaMesAnterior'] ?? 0); $x['m0'] += robo_num($r['QtdVendidaMesAtual'] ?? 0);
    if (!$x['custo']) $x['custo'] = robo_num($r['PrecoCustoProduto'] ?? 0);
    if (!$x['preco']) $x['preco'] = robo_num($r['PrecoVendaAtual'] ?? 0);
    $uc = $r['DataUltimaCompra'] ?? null;
    if (robo_data_ok($uc) && ($x['ultima_compra'] === null || $uc > $x['ultima_compra'])) $x['ultima_compra'] = $uc;
    $p[$k] = $x;
  }
  $out = [];
  foreach ($p as $x) {
    if ($x['m3'] + $x['m2'] + $x['m1'] + $x['m0'] <= 0 && $x['estoque'] <= 0) continue;
    if ($x['produto'] === '') $x['produto'] = 'Produto ' . $x['codigo'];
    $out[] = $x;
  }
  return ['linhas' => $out, 'resumo' => ['brutas' => count($rows)]];
}

/** Vendas por produto (#4) de UM mês ($e['mes']). Custo total = custo_medio (por unidade) x quantidade. */
function robo_agregar_vp(array $rows, array $e): array {
  $m = [];
  foreach ($rows as $r) {
    $k = $r['codigo_produto'] ?? null;
    if ($k === null || $k === '' || !is_numeric($k)) continue;
    $k = (string)(int)$k; $q = robo_num($r['quantidade_vendida'] ?? 0);
    $x = $m[$k] ?? ['mes' => $e['mes'], 'codigo' => (int)$k, 'produto' => trim((string)($r['produto'] ?? '')), 'categoria' => trim((string)($r['categoria'] ?? '')), 'qtd' => 0.0, 'receita' => 0.0, 'custo' => 0.0];
    $x['qtd'] += $q; $x['receita'] += robo_num($r['total_vendido'] ?? 0); $x['custo'] += $q * robo_num($r['custo_medio'] ?? 0);
    $m[$k] = $x;
  }
  $out = [];
  foreach ($m as $x) {
    if ($x['receita'] == 0.0 && $x['qtd'] == 0.0) continue;
    $out[] = ['qtd' => round($x['qtd'], 3), 'receita' => round($x['receita'], 2), 'custo' => round($x['custo'], 2)] + $x;
  }
  return ['linhas' => $out, 'resumo' => ['brutas' => count($rows)]];
}

/** Financeiro (#52/#53): sem telefone, e-mail nem endereço (LGPD). Linha sem vencimento válido é descartada e contada. */
function robo_agregar_fin(array $rows, array $e): array {
  $semVenc = 0; $out = []; $pessoa = $e['tipo'] === 'pagar' ? 'fornecedor_nome' : 'cliente_nome';
  $doc = $e['tipo'] === 'pagar' ? 'numero_documento_pagar' : 'numero_documento_receber'; $cat = $e['tipo'] === 'pagar' ? 'centro_custo' : 'centro_lucro';
  foreach ($rows as $r) {
    if (!robo_data_ok($r['data_vencimento'] ?? null)) { $semVenc++; continue; }
    $q = $r['data_hora_quitacao'] ?? null;
    $out[] = ['tipo' => $e['tipo'], 'pessoa' => trim((string)($r[$pessoa] ?? '')), 'documento' => trim((string)($r[$doc] ?? '')), 'tipo_doc' => trim((string)($r['tipo_documento'] ?? '')),
      'categoria' => trim((string)($r[$cat] ?? '')), 'emissao' => $r['data_emissao'] ?? null, 'vencimento' => $r['data_vencimento'], 'quitacao' => $q ? substr((string)$q, 0, 10) : null,
      'original' => robo_num($r['valor_original'] ?? 0), 'quitado' => robo_num($r['valor_quitado'] ?? 0), 'saldo' => robo_num($r['saldo'] ?? 0), 'situacao' => trim((string)($r['situacao_descritiva'] ?? ''))];
  }
  return ['linhas' => $out, 'resumo' => ['brutas' => count($rows), 'sem_venc' => $semVenc]];
}

// ---------- 6B: resumo novo e validação contra o banco ----------

/**
 * Resumo do que chegou, no formato que robo_validar espera em $novo.
 * @param array $porEtapa etapa => ['linhas' => [...tratadas], 'resumo' => [...]] (só as etapas do conjunto)
 */
function robo_resumo_novo(string $conj, array $porEtapa, string $hoje, ?string $limite = null): array {
  $ontem = robo_soma_dias($hoje, -1);
  // 'soma' = até ontem; 'soma_trecho' = só até o último dia que o banco tem (comparar o MESMO intervalo de datas)
  $ate = $limite !== null && $limite < $ontem ? $limite : $ontem;
  $soma = function (array $linhas, string $ate) use ($ontem): float { $s = 0.0; foreach ($linhas as $l) if ($l['data'] <= $ate) $s += $l['valor']; return round($s, 2); };
  switch ($conj) {
    case 'faturamento':
      $todas = array_merge(...array_map(fn($x) => $x['linhas'], array_values($porEtapa)));
      return ['linhas' => count($todas), 'soma' => $soma($todas, $ontem), 'soma_trecho' => $soma($todas, $ate), 'blocos' => array_map(fn($x) => count($x['linhas']), array_values($porEtapa))];
    case 'vendas_diarias':
      $l = $porEtapa['vd']['linhas'];
      return ['linhas' => count($l), 'soma' => $soma($l, $ontem), 'soma_trecho' => $soma($l, $ate), 'dias' => count(array_unique(array_column($l, 'data'))), 'dias_janela' => ROBO_DIAS_JANELA];
    case 'produtos':
      return ['linhas' => count($porEtapa['prod']['linhas'])];
    case 'vendas_produtos':
      $mes0 = substr($hoje, 0, 7); $meses = [];
      foreach ($porEtapa as $nome => $x) {
        $mes = $x['linhas'][0]['mes'] ?? $x['mes'] ?? null;
        if ($mes === null) continue;
        $meses[$mes] = ['linhas' => count($x['linhas']), 'receita' => round(array_sum(array_column($x['linhas'], 'receita')), 2), 'fechado' => $mes !== $mes0];
      }
      return ['meses' => $meses];
    default: // financeiro_pagar | financeiro_receber
      $x = array_values($porEtapa)[0];
      return ['linhas' => count($x['linhas']), 'sem_venc' => (int)($x['resumo']['sem_venc'] ?? 0)];
  }
}

/** Banco defasado: dados em menos de 50% dos dias da janela (até ontem) ou último dia anterior a ontem-3. Sem dado nenhum também conta. */
function robo_banco_defasado(array $antes, string $ontem, int $diasJanela): bool {
  $max = $antes['max_data'] ?? null;
  if ($max === null || (int)($antes['dias'] ?? 0) === 0) return true;
  return round(((int)$antes['dias']) / max(1, $diasJanela), 6) < ROBO_BANCO_DIAS_MIN || $max < robo_soma_dias($ontem, -ROBO_BANCO_ATRASO_DIAS);
}

/** Soma/linhas do 'antes' é pequeno demais para servir de régua? */
function robo_antes_pequeno(array $antes): bool {
  return (int)($antes['linhas'] ?? 0) < ROBO_ANTES_LINHAS_MIN || (float)($antes['soma'] ?? INF) < ROBO_ANTES_SOMA_MIN;
}

/**
 * Valida um conjunto contra o que já está no banco. Tudo-ou-nada: ok=false descarta o conjunto inteiro.
 * Formatos: faturamento novo{linhas,soma,blocos[]} antes{linhas,soma}; vendas_diarias novo{linhas,soma,dias,dias_janela} antes{linhas,soma};
 * produtos novo{linhas} antes{linhas}; vendas_produtos novo{meses{mes{linhas,receita,fechado}}} antes{meses{mes{linhas,receita}}};
 * financeiro_* novo{linhas,sem_venc} antes{linhas}. 'soma' = só até ontem, na mesma janela.
 * @return array{ok:bool,motivo:?string,avisos:array}
 */
function robo_validar(string $conj, array $novo, array $antes): array {
  $rej = fn(string $m) => ['ok' => false, 'motivo' => $m, 'avisos' => []];
  $pct = fn(float $r) => round($r * 100, 1) . '%';
  $pequeno = robo_antes_pequeno($antes);
  switch ($conj) {
    case 'faturamento':
      if ((int)$novo['linhas'] === 0) return $rej('faturamento sem linhas');
      foreach ($novo['blocos'] ?? [] as $i => $n) if ((int)$n === 0) return $rej('bloco ' . ($i + 1) . ' do faturamento sem linhas');
      if (!$pequeno) {
        $r = robo_razao((float)($novo['soma_trecho'] ?? $novo['soma']), (float)$antes['soma']); // mesmo intervalo de datas que o banco tem
        if ($r < ROBO_QUEDA_MIN) return $rej('soma do faturamento em ' . $pct($r) . ' do banco (minimo ' . $pct(ROBO_QUEDA_MIN) . ')');
        if ($r > ROBO_ALTA_MAX && empty($antes['defasado'])) return $rej('soma do faturamento em ' . $pct($r) . ' do banco (maximo ' . $pct(ROBO_ALTA_MAX) . ')');
      }
      return ['ok' => true, 'motivo' => null, 'avisos' => []];
    case 'vendas_diarias':
      if ((int)$novo['linhas'] === 0) return $rej('vendas diarias sem linhas');
      $dj = max(1, (int)$novo['dias_janela']);
      if (round($novo['dias'] / $dj, 6) < ROBO_VD_DIAS_MIN) return $rej("vendas diarias com {$novo['dias']} de $dj dias");
      if (!$pequeno) {
        $r = robo_razao((float)($novo['soma_trecho'] ?? $novo['soma']), (float)$antes['soma']);
        if ($r < ROBO_QUEDA_MIN) return $rej('soma das vendas diarias em ' . $pct($r) . ' do banco (minimo ' . $pct(ROBO_QUEDA_MIN) . ')');
      }
      return ['ok' => true, 'motivo' => null, 'avisos' => []];
    case 'produtos':
      if ((int)$novo['linhas'] === 0) return $rej('produtos sem linhas');
      if ((int)($antes['linhas'] ?? 0) >= ROBO_PROD_BANCO_MIN) {
        $r = robo_razao((float)$novo['linhas'], (float)$antes['linhas']);
        if ($r < ROBO_PROD_COD_MIN) return $rej('produtos com ' . $pct($r) . ' dos codigos do banco (minimo ' . $pct(ROBO_PROD_COD_MIN) . ')');
      }
      return ['ok' => true, 'motivo' => null, 'avisos' => []];
    case 'vendas_produtos':
      if (empty($novo['meses'])) return $rej('vendas por produto sem meses');
      foreach ($novo['meses'] as $mes => $m) {
        if (!empty($m['fechado']) && (int)$m['linhas'] === 0) return $rej("mes $mes fechado sem linhas");
        $a = $antes['meses'][$mes] ?? null;
        if ($a === null || (int)$a['linhas'] === 0 || robo_antes_pequeno($a)) continue; // mes corrente sem banco, ou banco pequeno
        $r = robo_razao((float)$m['receita'], (float)$a['receita']);
        if ($r < ROBO_QUEDA_MIN) return $rej("receita de $mes em " . $pct($r) . ' do banco (minimo ' . $pct(ROBO_QUEDA_MIN) . ')');
      }
      return ['ok' => true, 'motivo' => null, 'avisos' => []];
    case 'financeiro_pagar':
    case 'financeiro_receber':
      $total = (int)$novo['linhas'] + (int)($novo['sem_venc'] ?? 0);
      if ((int)$novo['linhas'] === 0) return $rej('financeiro sem linhas');
      if (round(($novo['sem_venc'] ?? 0) / $total, 6) > ROBO_FIN_SEM_VENC_MAX) return $rej('financeiro com ' . $pct(($novo['sem_venc'] ?? 0) / $total) . ' das linhas sem vencimento valido');
      if (!$pequeno) {
        $r = robo_razao((float)$novo['linhas'], (float)$antes['linhas']);
        if ($r < ROBO_FIN_LINHAS_MIN) return $rej('financeiro com ' . $pct($r) . ' das linhas do banco (minimo ' . $pct(ROBO_FIN_LINHAS_MIN) . ')');
      }
      return ['ok' => true, 'motivo' => null, 'avisos' => []];
  }
  throw new InvalidArgumentException("conjunto desconhecido: $conj");
}

/** Cruzamento #89 x #71 (somas até ontem): 'rejeita' acima de 10%, 'aviso' de 2% a 10%, senão 'ok'. */
function robo_cruzar(float $fat, float $vd): string {
  if ($fat <= 0 || $vd <= 0) return 'ok'; // sem régua; as outras checagens já cobrem vazio
  $d = round(abs($fat - $vd) / max($fat, $vd), 6);
  return $d > ROBO_CRUZ_REJEITA ? 'rejeita' : ($d >= ROBO_CRUZ_AVISO ? 'aviso' : 'ok');
}
