<?php
// Relatórios do Hiper rodados pelo servidor (mesma lógica do puxar.js e do teste_relatorio.php): definição, aplicar, processamento
// assíncrono, páginas. Só leitura. Truncamento, falha e timeout viram EXCEÇÃO: o robô nunca grava dado incompleto.
// As mensagens (RuntimeException) nunca levam token, senha nem cookie; robo_classificar() decide pelo texto.
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/hiper.php';
require_once __DIR__ . '/robo_regras.php'; // robo_conexao_morta

const REL_POLL_MAX_S = 150;     // espera máxima pelo Hiper gerar um relatório grande
const REL_PAGINAS_MAX = 400;    // 100 linhas por página
const REL_PAGINAS_MAX_S = 100;  // tempo máximo buscando páginas (em série; o Chrome faz 8 em paralelo)

/** nome = regex do título esperado (flag u: acentos); filtro = id do filtro de período (null = o primeiro da definição); nf = nome do filtro. */
function rel_cfg(): array {
  return [
    89 => ['nome' => '/vendas realizadas/iu', 'filtro' => 1, 'nf' => 'Período'],
    71 => ['nome' => '/vendas di[aá]rias/iu', 'filtro' => null, 'nf' => 'Período'],
    4 => ['nome' => '/produtos vendidos/iu', 'filtro' => null, 'nf' => 'Período'],
    93 => ['nome' => '/performance/iu', 'filtro' => 118, 'nf' => 'Período'],
    52 => ['nome' => '/contas a pagar/iu', 'filtro' => 2, 'nf' => 'Data de vencimento'],
    53 => ['nome' => '/contas a receber/iu', 'filtro' => 2, 'nf' => 'Data de vencimento'],
  ];
}

/** Valor de uma célula; data (tipo 2) vira AAAA-MM-DD, como o puxar.js. */
function rel_valor(array $c) {
  if (($c['tipo'] ?? null) === 2) {
    if (preg_match('#^(\d{2})/(\d{2})/(\d{4})#', (string)($c['valorString'] ?? ''), $m)) return "$m[3]-$m[2]-$m[1]";
    return substr((string)($c['valorDateTime'] ?? ''), 0, 10) ?: null;
  }
  return $c['valorDecimal'] ?? $c['valorInt'] ?? $c['valorString'] ?? $c['valorDateTime'] ?? null;
}

function rel_linhas(array $lista): array {
  $out = [];
  foreach ($lista as $l) {
    $r = [];
    foreach ($l['listaColunas'] ?? [] as $c) $r[$c['nomeSql'] ?? '?'] = rel_valor($c);
    $out[] = $r;
  }
  return $out;
}

/**
 * Roda o relatório $id no período $de..$ate (AAAA-MM-DD) e devolve as linhas como [nomeSql => valor].
 * @param string[] $cols colunas (nomeColunaSql) que a etapa precisa; as que não estiverem ativas entram pela lista disponível
 * @throws RuntimeException relatório diferente / coluna ausente (permanentes), HTTP, truncado, falha ou timeout
 */
function rel_rodar(PDO $pdo, int $id, string $de, string $ate, array $cols): array {
  $cfg = rel_cfg()[$id] ?? throw new InvalidArgumentException("relatorio $id fora da lista");
  $api = rtrim((string)(config()['hiper_api_url'] ?? 'https://api.hiper.com.br'), '/') . '/relatorios';

  // A sessão do Hiper vive no MySQL (meta). Num relatório de minutos a conexão pode ser derrubada pelo servidor: aqui só esta função
  // reconecta (cópia local, sem trava). A conexão do robô é conferida por robo_pdo_vivo() quando a função volta.
  $pdoH = $pdo;
  $chamar = function (string $metodo, string $url, string $auth, array $query = [], ?string $corpo = null) use (&$pdoH): array {
    try { return hiper_chamar($pdoH, $metodo, $url, $auth, $query, $corpo); }
    catch (PDOException $e) {
      if (!robo_conexao_morta($e)) throw $e;
      $pdoH = conectar(config());
      return hiper_chamar($pdoH, $metodo, $url, $auth, $query, $corpo);
    }
  };

  $def = $chamar('GET', "$api/$id/1", 'basic');
  if (!preg_match($cfg['nome'], (string)($def['nome'] ?? ''))) throw new RuntimeException("Hiper: relatorio diferente do esperado (#$id)");

  // Colunas ativas + as que faltarem da lista disponível (mesma regra do puxar.js); faltando nas duas, o relatório mudou.
  $ativas = $def['listaColunasAtivas'] ?? [];
  $tem = array_column($ativas, 'nomeColunaSql');
  $lista = $ativas;
  foreach ($cols as $n) {
    if (in_array($n, $tem, true)) continue;
    $achou = false;
    foreach ($def['listaColunasDisponivel'] ?? [] as $c) if (($c['nomeColunaSql'] ?? '') === $n) { $lista[] = $c; $achou = true; break; }
    if (!$achou) throw new RuntimeException("Hiper: coluna ausente no relatorio ($n)");
  }

  $periodo = ['idRelatorio' => $id, 'idRelatorioFiltro' => $cfg['filtro'] ?? ($def['listaFiltros'][0]['idRelatorioFiltro'] ?? 1), 'idRelatorioVisualizacao' => 1, 'nomeFiltro' => $cfg['nf'],
    'sequenciaFiltro' => '1', 'tipoCondicaoFiltro' => 19, 'tipoFiltro' => 2, 'tipoValor' => 1, 'valorDataFim' => $ate, 'valorDatetime' => $de,
    'valorDecimal' => null, 'valorDoIdentificadorTextual' => null, 'valorInteiro' => null, 'valorPreDefinido' => 7, 'valorTextual' => null];
  $corpo = json_encode(['IdRelatorio' => $id, 'IdRelatorioVisualizacao' => 1, 'Nome' => $def['nome'], 'ListaColunas' => $lista, 'ListaFiltros' => [$periodo], 'TipoCondicao' => 1]);
  $j = $chamar('PUT', "$api/aplicar", 'basic', [], $corpo);

  $assinc = $j['processamentoAssincrono']['relatorioId'] ?? null;
  if (!$assinc) return rel_linhas($j['listaLinhas'] ?? []);

  // Relatório grande: processa em segundo plano; o resultado sai de get-assincrono, 100 linhas por página.
  $url = fn(int $skip) => "$api/get-assincrono?NumeroLinhaSkip=$skip&RelatorioId=" . urlencode((string)$assinc);
  $t = microtime(true);
  while (true) {
    $d = $chamar('GET', $url(0), 'basic')['data'] ?? [];
    if (!empty($d['mensagemDeErro'])) throw new RuntimeException('Hiper: falha ao gerar o relatorio');
    if (!empty($d['finalizado'])) break;
    if (microtime(true) - $t > REL_POLL_MAX_S) throw new RuntimeException('Hiper: relatorio nao terminou no tempo');
    sleep(3);
  }
  $linhas = $d['listaLinhas'] ?? [];
  $por = count($linhas);
  $total = (int)($d['totalDeLinhas'] ?? 0);
  if (empty($d['ultimaPagina']) && $por) {
    $t = microtime(true); $n = 0;
    for ($s = (int)($d['numeroUltimaLinhaRetornada'] ?? $por); $s < $total; $s += $por) {
      if (++$n > REL_PAGINAS_MAX || microtime(true) - $t > REL_PAGINAS_MAX_S) throw new RuntimeException('Hiper: relatorio truncado (paginas cortadas por limite)');
      array_push($linhas, ...($chamar('GET', $url($s), 'basic')['data']['listaLinhas'] ?? []));
    }
  }
  if ($total > 0 && count($linhas) !== $total) throw new RuntimeException('Hiper: relatorio truncado (' . count($linhas) . " de $total linhas)");
  return rel_linhas($linhas);
}
