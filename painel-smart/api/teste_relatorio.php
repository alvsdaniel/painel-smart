<?php
// Prova de conceito: o servidor roda sozinho o relatório #53 (contas a receber) do Hiper, como o puxar.js faz no Chrome.
// ?rel=52 roda contas a pagar. Só leitura (GET definição + PUT /relatorios/aplicar); não grava no banco nem no Hiper.
// Só admin. A resposta traz só agregados: nada de nome de pessoa, documento nem token.
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/sessao.php';
require __DIR__ . '/hiper.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') responder(405, ['erro' => 'use GET']);
$pdo = conectar(config());
try { garantir_tabelas($pdo); } catch (Throwable $e) { responder(500, ['erro' => 'não consegui preparar a tabela de usuários']); }
exigir_login($pdo, ['admin']);
set_time_limit(150);

// Relatórios testáveis: 52/53 financeiro, 89 faturamento, 71 vendas diárias, 4 vendas por produto, 93 performance de produtos.
// ?dias=N (padrão 31, máx. 400) define a janela dos relatórios de vendas; o financeiro usa o período fixo do puxar.js.
// filtro null = usa o primeiro filtro da definição (como o puxar.js). soma = coluna somada; data = coluna de data p/ min/max.
$id = (int)($_GET['rel'] ?? 53);
$dias = max(1, min(400, (int)($_GET['dias'] ?? 31)));
$hoje0 = date('Y-m-d');
$pessoa = $id === 52 ? ['fornecedor_nome', 'numero_documento_pagar', 'centro_custo'] : ['cliente_nome', 'numero_documento_receber', 'centro_lucro'];
$cfg = [
  52 => ['nome' => '/contas a pagar/i', 'filtro' => 2, 'nf' => 'Data de vencimento', 'de' => '2024-01-01', 'ate' => date('Y-m-d', strtotime('+400 days')), 'soma' => 'saldo', 'data' => 'data_vencimento', 'sit' => 'situacao_descritiva',
    'cols' => ['data_emissao', $pessoa[0], 'tipo_documento', $pessoa[1], 'valor_original', 'valor_quitado', 'saldo', 'situacao_descritiva', 'data_vencimento', 'data_hora_quitacao', $pessoa[2], 'descricao']],
  53 => ['nome' => '/contas a receber/i', 'filtro' => 2, 'nf' => 'Data de vencimento', 'de' => '2024-01-01', 'ate' => date('Y-m-d', strtotime('+400 days')), 'soma' => 'saldo', 'data' => 'data_vencimento', 'sit' => 'situacao_descritiva',
    'cols' => ['data_emissao', $pessoa[0], 'tipo_documento', $pessoa[1], 'valor_original', 'valor_quitado', 'saldo', 'situacao_descritiva', 'data_vencimento', 'data_hora_quitacao', $pessoa[2], 'descricao']],
  89 => ['nome' => '/vendas realizadas/i', 'filtro' => 1, 'nf' => 'Período', 'de' => date('Y-m-d', strtotime("-$dias days")), 'ate' => $hoje0, 'soma' => 'valor_meio_pagamento', 'data' => 'data_venda', 'sit' => null,
    'cols' => ['filial', 'data_venda', 'meio_pagamento', 'valor_meio_pagamento']],
  71 => ['nome' => '/vendas di[aá]rias/i', 'filtro' => null, 'nf' => 'Período', 'de' => date('Y-m-d', strtotime("-$dias days")), 'ate' => $hoje0, 'soma' => 'ValorTotal', 'data' => 'DataMovimento', 'sit' => null,
    'cols' => ['DataMovimento', 'Loja', 'QtdOperacoes', 'ValorTotal']],
  4 => ['nome' => '/produtos vendidos/i', 'filtro' => null, 'nf' => 'Período', 'de' => date('Y-m-d', strtotime("-$dias days")), 'ate' => $hoje0, 'soma' => 'total_vendido', 'data' => null, 'sit' => null,
    'cols' => ['codigo_produto', 'produto', 'categoria', 'quantidade_vendida', 'total_vendido', 'custo_medio']],
  93 => ['nome' => '/performance/i', 'filtro' => 118, 'nf' => 'Período', 'de' => date('Y-m-01'), 'ate' => $hoje0, 'soma' => 'EstoqueAtual', 'data' => null, 'sit' => null,
    'cols' => ['CodigoInternoProduto', 'NomeProduto', 'Filial', 'EstoqueAtual', 'PrecoCustoProduto', 'PrecoVendaAtual', 'QtdVendida3Meses', 'QtdVendida2Meses', 'QtdVendidaMesAnterior', 'QtdVendidaMesAtual', 'DataUltimaCompra']],
];
if (!isset($cfg[$id])) responder(400, ['erro' => 'rel deve ser 52, 53, 89, 71, 4 ou 93']);
$c0 = $cfg[$id];
$nomeEsperado = $c0['nome'];
$precisa = $c0['cols'];
$api = rtrim((string)(config()['hiper_api_url'] ?? 'https://api.hiper.com.br'), '/') . '/relatorios';

$etapas = [];
// Roda $f, mede o tempo e registra a etapa (ok/http/ms). O http sai da mensagem do hiper.php ("HTTP 403 em ...").
function etapa(array &$etapas, string $nome, callable $f) {
  $t = microtime(true);
  try { $r = $f(); $e = ['etapa' => $nome, 'ok' => true, 'http' => 200]; }
  catch (Throwable $ex) {
    $m = get_class($ex) === 'RuntimeException' ? $ex->getMessage() : 'erro interno';
    $e = ['etapa' => $nome, 'ok' => false, 'http' => preg_match('/HTTP (\d+)/', $m, $x) ? (int)$x[1] : null, 'erro' => mb_substr($m, 0, 150)];
    $r = null;
  }
  $e['ms'] = (int)round((microtime(true) - $t) * 1000);
  $etapas[] = $e;
  return $r;
}
function fim(array $etapas, array $extra = []): void { responder(200, ['rel' => $GLOBALS['id'], 'etapas' => $etapas] + $extra); }

$t0 = microtime(true);
if (etapa($etapas, 'login', fn() => hiper_sessao($pdo)) === null) fim($etapas);

$def = etapa($etapas, 'definicao', fn() => hiper_chamar($pdo, 'GET', "$api/$id/1", 'basic'));
if ($def === null) fim($etapas);
if (!preg_match($nomeEsperado, (string)($def['nome'] ?? ''))) { $etapas[] = ['etapa' => 'confere_nome', 'ok' => false, 'erro' => 'relatório não é o esperado']; fim($etapas); }

// Colunas ativas + as que faltarem da lista disponível (mesma regra do puxar.js).
$ativas = $def['listaColunasAtivas'] ?? [];
$tem = array_column($ativas, 'nomeColunaSql');
$cols = $ativas;
foreach ($precisa as $n) {
  if (in_array($n, $tem, true)) continue;
  foreach ($def['listaColunasDisponivel'] ?? [] as $c) if (($c['nomeColunaSql'] ?? '') === $n) { $cols[] = $c; break; }
}

// Filtro de período igual ao do puxar.js; sem id fixo, usa o primeiro filtro da definição.
$periodo = ['idRelatorio' => $id, 'idRelatorioFiltro' => $c0['filtro'] ?? ($def['listaFiltros'][0]['idRelatorioFiltro'] ?? 1), 'idRelatorioVisualizacao' => 1, 'nomeFiltro' => $c0['nf'], 'sequenciaFiltro' => '1',
  'tipoCondicaoFiltro' => 19, 'tipoFiltro' => 2, 'tipoValor' => 1, 'valorDataFim' => $c0['ate'], 'valorDatetime' => $c0['de'],
  'valorDecimal' => null, 'valorDoIdentificadorTextual' => null, 'valorInteiro' => null, 'valorPreDefinido' => 7, 'valorTextual' => null];
$corpo = json_encode(['IdRelatorio' => $id, 'IdRelatorioVisualizacao' => 1, 'Nome' => $def['nome'], 'ListaColunas' => $cols, 'ListaFiltros' => [$periodo], 'TipoCondicao' => 1]);

$j = etapa($etapas, 'aplicar', fn() => hiper_chamar($pdo, 'PUT', "$api/aplicar", 'basic', [], $corpo));
if ($j === null) fim($etapas);

$linhas = $j['listaLinhas'] ?? [];
$assinc = $j['processamentoAssincrono']['relatorioId'] ?? null;
$aviso = null;
if ($assinc) {
  // Relatório grande: processa em segundo plano; o resultado sai de get-assincrono, 100 linhas por página.
  $url = fn(int $skip) => "$api/get-assincrono?NumeroLinhaSkip=$skip&RelatorioId=" . urlencode((string)$assinc);
  $t = microtime(true);
  $d = [];
  while (true) {
    $r = etapa($etapas, 'aguarda_processamento', fn() => hiper_chamar($pdo, 'GET', $url(0), 'basic'));
    $d = $r['data'] ?? [];
    if ($r === null || !empty($d['mensagemDeErro'])) { $aviso = 'falha ao gerar'; fim($etapas, ['aviso' => $aviso]); }
    if (!empty($d['finalizado'])) break;
    if (microtime(true) - $t > 90) fim($etapas, ['aviso' => 'não terminou em 90 s']);
    sleep(3);
  }
  $linhas = $d['listaLinhas'] ?? [];
  $por = count($linhas);
  $total = (int)($d['totalDeLinhas'] ?? 0);
  // shortcut: páginas em série (o Chrome faz 8 em paralelo); limite de 200 páginas e 100 s, subir para curl_multi se for rodar de verdade.
  if (empty($d['ultimaPagina']) && $por) {
    $t = microtime(true); $n = 0; $ok = true;
    for ($s = (int)$d['numeroUltimaLinhaRetornada']; $s < $total && $n < 200; $s += $por, $n++) {
      if (microtime(true) - $t > 100) { $aviso = 'paginas cortadas por tempo'; break; }
      try { array_push($linhas, ...((hiper_chamar($pdo, 'GET', $url($s), 'basic')['data']['listaLinhas'] ?? []))); }
      catch (Throwable $e) { $ok = false; $aviso = 'falha ao buscar página'; break; }
    }
    $etapas[] = ['etapa' => 'paginas', 'ok' => $ok, 'paginas' => $n + 1, 'ms' => (int)round((microtime(true) - $t) * 1000)];
  }
}

// Converte cada linha em [nomeSql => valor]; data (tipo 2) vira AAAA-MM-DD, como o puxar.js.
$valor = function (array $c) {
  if (($c['tipo'] ?? null) === 2) {
    if (preg_match('#^(\d{2})/(\d{2})/(\d{4})#', (string)($c['valorString'] ?? ''), $m)) return "$m[3]-$m[2]-$m[1]";
    return substr((string)($c['valorDateTime'] ?? ''), 0, 10) ?: null;
  }
  return $c['valorDecimal'] ?? $c['valorInt'] ?? $c['valorString'] ?? $c['valorDateTime'] ?? null;
};
$num = fn($x) => is_numeric($x) ? (float)$x : (float)str_replace(',', '.', str_replace('.', '', (string)$x));
$nomesCols = []; $soma = 0.0; $min = $max = null; $sit = []; $vazios = 0;
foreach ($linhas as $l) {
  $r = [];
  foreach ($l['listaColunas'] ?? [] as $c) { $r[$c['nomeSql'] ?? '?'] = $valor($c); $nomesCols[$c['nomeSql'] ?? '?'] = true; }
  $soma += $num($r[$c0['soma']] ?? 0);
  if ($c0['data']) {
    $v = $r[$c0['data']] ?? null;
    if (!$v) { $vazios++; continue; }
    if ($min === null || $v < $min) $min = $v;
    if ($max === null || $v > $max) $max = $v;
  }
  if ($c0['sit']) { $s = (string)($r[$c0['sit']] ?? ''); $sit[$s] = ($sit[$s] ?? 0) + 1; }
}

fim($etapas, ['periodo' => [$c0['de'], $c0['ate']], 'total_linhas' => count($linhas), 'linhas_sem_data' => $vazios, 'soma_' . $c0['soma'] => round($soma, 2), 'data_min' => $min, 'data_max' => $max,
  'por_situacao' => $sit, 'colunas' => array_keys($nomesCols), 'ms_total' => (int)round((microtime(true) - $t0) * 1000), 'aviso' => $aviso]);
