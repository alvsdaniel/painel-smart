<?php
// Gravação do dados.json no MySQL, usada por ingest.php (HTTP) e pelo robô (robo_lib.php).
// NÃO abre transação: quem chama faz begin/commit/rollback. Lança IngestErro(http, mensagem).
// Idempotente: faturamento e vendas diárias trocam só o intervalo de datas (o histórico antigo fica); produtos são o retrato mais recente.
declare(strict_types=1);

class IngestErro extends RuntimeException {
  public function __construct(public int $http, string $msg) { parent::__construct($msg); }
}

function ing_data_ok($s): bool { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1; }
function ing_txt($s, int $max): string { return mb_substr(trim((string)$s), 0, $max); }
function ing_num($v): float { return is_numeric($v) ? (float)$v : 0.0; }

/** Insere em lotes com instrução preparada. */
function ing_inserir(PDO $pdo, string $tabela, array $cols, array $linhas, int $lote = 400): int {
  $n = 0;
  foreach (array_chunk($linhas, $lote) as $parte) {
    $grupo = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $sql = "INSERT INTO $tabela (" . implode(',', $cols) . ') VALUES ' . implode(',', array_fill(0, count($parte), $grupo));
    $pdo->prepare($sql)->execute(array_merge(...array_map('array_values', $parte)));
    $n += count($parte);
  }
  return $n;
}

/**
 * @param array $d       dados no formato do dados.json; todas as chaves são opcionais (chave ausente ou lista vazia = não mexe naquela tabela)
 * @param array $janelas ['faturamento' => [de, ate], 'vendas_diarias' => [de, ate], 'vendas_produtos' => [mesDe, mesAte]] (AAAA-MM-DD / AAAA-MM).
 *                       Com janela, o DELETE usa a janela e linha fora dela é erro; sem janela vale o intervalo das próprias linhas.
 * @return array contagens gravadas + 'periodo' do faturamento
 */
function ingest_aplicar(PDO $pdo, array $d, array $janelas = []): array {
  $lista = function (string $k, int $max) use ($d): array {
    if (!isset($d[$k]) || !is_array($d[$k])) return []; // ausente ou não-lista: ignora (o ingest.php já exige as três principais)
    if (count($d[$k]) > $max) throw new IngestErro(413, $k === 'produtos' || $k === 'faturamento' || $k === 'vendas_diarias' ? 'volume acima do limite' : "$k acima do limite");
    return $d[$k];
  };
  $dentro = function (string $k, string $v, int $i) use ($janelas): void {
    if (isset($janelas[$k]) && ($v < $janelas[$k][0] || $v > $janelas[$k][1])) throw new IngestErro(400, "{$k}[$i] fora da janela");
  };

  $fat = [];
  foreach ($lista('faturamento', 300000) as $i => $x) {
    if (!ing_data_ok($x['data'] ?? null)) throw new IngestErro(400, "faturamento[$i] com data inválida");
    $dentro('faturamento', $x['data'], $i);
    $fat[] = [$x['data'], ing_txt($x['loja'] ?? '', 120), ing_txt($x['meio'] ?? '', 80), ing_num($x['valor'] ?? 0)];
  }
  $vd = [];
  foreach ($lista('vendas_diarias', 100000) as $i => $x) {
    if (!ing_data_ok($x['data'] ?? null)) throw new IngestErro(400, "vendas_diarias[$i] com data inválida");
    $dentro('vendas_diarias', $x['data'], $i);
    $vd[] = [$x['data'], ing_txt($x['loja'] ?? '', 120), (int)ing_num($x['operacoes'] ?? 0), ing_num($x['valor'] ?? 0)];
  }
  $prod = []; $vistos = [];
  foreach ($lista('produtos', 60000) as $i => $x) {
    if (!isset($x['codigo']) || !is_numeric($x['codigo']) || trim((string)($x['produto'] ?? '')) === '') throw new IngestErro(400, "produtos[$i] sem código ou nome");
    $cod = (int)$x['codigo'];
    if (isset($vistos[$cod])) continue; // o relatório pode repetir; vale o primeiro
    $vistos[$cod] = true;
    $uc = ing_data_ok($x['ultima_compra'] ?? null) ? $x['ultima_compra'] : null;
    $prod[] = [$cod, ing_txt($x['produto'], 255), ing_num($x['estoque'] ?? 0), ing_num($x['m3'] ?? 0), ing_num($x['m2'] ?? 0), ing_num($x['m1'] ?? 0), ing_num($x['m0'] ?? 0), ing_num($x['custo'] ?? 0), ing_num($x['preco'] ?? 0), $uc];
  }

  // Vendas por produto mês a mês (é o que alimenta o ranking). Troca só os meses enviados (ou a janela, se houver).
  $vp = [];
  foreach ($lista('vendas_produtos', 150000) as $i => $x) {
    $mes = $x['mes'] ?? null;
    if (!is_string($mes) || preg_match('/^\d{4}-\d{2}$/', $mes) !== 1 || !isset($x['codigo']) || !is_numeric($x['codigo'])) throw new IngestErro(400, "vendas_produtos[$i] inválido");
    $dentro('vendas_produtos', $mes, $i);
    $vp[$mes . '|' . (int)$x['codigo']] = [$mes, (int)$x['codigo'], ing_txt($x['produto'] ?? '', 255), ing_txt($x['categoria'] ?? '', 120), ing_num($x['qtd'] ?? 0), ing_num($x['receita'] ?? 0), ing_num($x['custo'] ?? 0)];
  }
  $vp = array_values($vp);

  // Financeiro (contas a pagar e a receber): foto completa; troca todos os títulos dos tipos enviados.
  $fin = []; $tiposFin = [];
  foreach ($lista('financeiro', 50000) as $i => $x) {
    $tipo = $x['tipo'] ?? null;
    if (!in_array($tipo, ['pagar', 'receber'], true) || !ing_data_ok($x['vencimento'] ?? null)) throw new IngestErro(400, "financeiro[$i] inválido");
    $tiposFin[$tipo] = true;
    $fin[] = [$tipo, ing_txt($x['pessoa'] ?? '', 160), ing_txt($x['documento'] ?? '', 80), ing_txt($x['tipo_doc'] ?? '', 40), ing_txt($x['categoria'] ?? '', 80),
      ing_data_ok($x['emissao'] ?? null) ? $x['emissao'] : null, $x['vencimento'], ing_data_ok($x['quitacao'] ?? null) ? $x['quitacao'] : null,
      ing_num($x['original'] ?? 0), ing_num($x['quitado'] ?? 0), ing_num($x['saldo'] ?? 0), ing_txt($x['situacao'] ?? '', 20)];
  }

  $r = ['faturamento' => 0, 'vendas_diarias' => 0, 'produtos' => 0, 'vendas_produtos' => 0, 'financeiro' => 0, 'periodo' => null];

  if ($fat) {
    $datas = array_column($fat, 0); sort($datas);
    [$de, $ate] = $janelas['faturamento'] ?? [$datas[0], $datas[count($datas) - 1]];
    $pdo->prepare('DELETE FROM faturamento WHERE data BETWEEN ? AND ?')->execute([$de, $ate]);
    $r['faturamento'] = ing_inserir($pdo, 'faturamento', ['data', 'loja', 'meio', 'valor'], $fat);
    $r['periodo'] = [$datas[0], $datas[count($datas) - 1]];
  }
  if ($vd) {
    $dv = array_column($vd, 0); sort($dv);
    [$de, $ate] = $janelas['vendas_diarias'] ?? [$dv[0], $dv[count($dv) - 1]];
    $pdo->prepare('DELETE FROM vendas_diarias WHERE data BETWEEN ? AND ?')->execute([$de, $ate]);
    $r['vendas_diarias'] = ing_inserir($pdo, 'vendas_diarias', ['data', 'loja', 'operacoes', 'valor'], $vd);
  }
  if ($prod) { // lista vazia não apaga o que já existe
    $pdo->exec('DELETE FROM produtos');
    $r['produtos'] = ing_inserir($pdo, 'produtos', ['codigo', 'produto', 'estoque', 'm3', 'm2', 'm1', 'm0', 'custo', 'preco', 'ultima_compra'], $prod);
  }
  if ($vp) {
    if (isset($janelas['vendas_produtos'])) {
      $pdo->prepare('DELETE FROM vendas_produtos WHERE mes BETWEEN ? AND ?')->execute($janelas['vendas_produtos']);
    } else {
      $meses = array_values(array_unique(array_column($vp, 0)));
      $pdo->prepare('DELETE FROM vendas_produtos WHERE mes IN (' . implode(',', array_fill(0, count($meses), '?')) . ')')->execute($meses);
    }
    $r['vendas_produtos'] = ing_inserir($pdo, 'vendas_produtos', ['mes', 'codigo', 'produto', 'categoria', 'qtd', 'receita', 'custo'], $vp);
  }
  if ($fin) { // lista vazia não apaga o que já existe
    $tipos = array_keys($tiposFin);
    $pdo->prepare('DELETE FROM financeiro_titulos WHERE tipo IN (' . implode(',', array_fill(0, count($tipos), '?')) . ')')->execute($tipos);
    $r['financeiro'] = ing_inserir($pdo, 'financeiro_titulos', ['tipo', 'pessoa', 'documento', 'tipo_doc', 'categoria', 'emissao', 'vencimento', 'quitacao', 'original', 'quitado', 'saldo', 'situacao'], $fin, 300);
  }
  return $r;
}
