<?php
// Precificador por XML de NF-e: contexto, vínculos de fornecedor, notas salvas e parâmetros de margem.
// GET  ?acao=contexto | notas | nota&id=N | historico (admin, fiscal)
// POST ?acao=vinculos | salvar                 (admin, fiscal; corpo JSON + cabeçalho X-Painel: 1)
// PUT  ?acao=parametros                        (só admin)
// O preço é calculado no navegador; aqui ficam as entradas e uma cópia dos parâmetros da hora do salvamento.
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/sessao.php';

const CLASSES = ['Produto isca', 'Intermediário', 'Demais produtos'];
const FORMAS = ['avista', '3x', '6x', '8x', '10x'];
const MAX_CORPO = 1048576;
const MAX_ITENS = 500;

$pdo = conectar(config());
try { garantir_tabelas($pdo); } catch (Throwable $e) { responder(500, ['erro' => 'não consegui preparar as tabelas']); }

$metodo = $_SERVER['REQUEST_METHOD'] ?? '';
$acao = (string)($_GET['acao'] ?? '');

$corpo = [];
if ($metodo === 'POST' || $metodo === 'PUT') {
  // Mesmo padrão de auth.php: cabeçalho personalizado + JSON impedem pedido forjado por outro site.
  if (($_SERVER['HTTP_X_PAINEL'] ?? '') !== '1' || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) responder(400, ['erro' => 'pedido inválido']);
  $bruto = (string)file_get_contents('php://input', false, null, 0, MAX_CORPO + 1);
  if (strlen($bruto) > MAX_CORPO) responder(413, ['erro' => 'corpo grande demais (máximo 1 MB)']);
  $corpo = json_decode($bruto, true);
  if (!is_array($corpo)) responder(400, ['erro' => 'corpo inválido']);
} elseif ($metodo !== 'GET') responder(405, ['erro' => 'método não permitido']);

$u = exigir_login($pdo, ['admin', 'fiscal']);

function parametros_padrao(): array {
  $m = fn(float ...$v) => array_combine(FORMAS, $v);
  return ['rbt12' => null, 'das_pgdas' => null, 'ml' => [
    'Produto isca' => $m(0.175, 0.20, 0.25, 0.30, 0.35),
    'Intermediário' => $m(0.23, 0.25, 0.28, 0.30, 0.35),
    'Demais produtos' => $m(0.25, 0.283, 0.335, 0.35, 0.37),
  ]];
}
/** Parâmetros gravados em meta, ou null se ainda não existem. */
function parametros_meta(PDO $pdo): ?array {
  $q = $pdo->prepare('SELECT valor FROM meta WHERE chave = ?'); $q->execute(['precificacao']);
  $v = $q->fetchColumn();
  $j = $v === false ? null : json_decode((string)$v, true);
  return is_array($j) ? $j : null;
}
function numero($v, float $max = 1e9): bool { return (is_int($v) || is_float($v)) && is_finite((float)$v) && $v >= 0 && $v <= $max; }
function texto_ate($v, int $max): string { return is_string($v) ? mb_substr(trim($v), 0, $max) : ''; }

if ($acao === 'contexto' && $metodo === 'GET') {
  $prod = array_map(fn($r) => ['codigo' => (int)$r['codigo'], 'produto' => $r['produto'], 'preco' => (float)$r['preco'], 'custo' => (float)$r['custo']],
    $pdo->query('SELECT codigo, produto, preco, custo FROM produtos ORDER BY codigo')->fetchAll());
  // 12 meses fechados antes do mês corrente; sem faturamento no período, null (o front avisa em vez de assumir 4%).
  $fim = new DateTimeImmutable('first day of this month', new DateTimeZone('America/Sao_Paulo'));
  $ini = $fim->modify('-12 months');
  $q = $pdo->prepare('SELECT SUM(valor) FROM faturamento WHERE data >= ? AND data < ?');
  $q->execute([$ini->format('Y-m-d'), $fim->format('Y-m-d')]);
  $soma = $q->fetchColumn();
  responder(200, ['parametros' => parametros_meta($pdo), 'produtos' => $prod, 'rbt12_sugerido' => ($soma === null || $soma === false) ? null : (float)$soma]);
}

if ($acao === 'vinculos' && $metodo === 'POST') {
  $cnpj = $corpo['cnpj'] ?? null; $cods = $corpo['codigos'] ?? null;
  if (!is_string($cnpj) || !preg_match('/^\d{14}$/', $cnpj)) responder(422, ['erro' => 'CNPJ do fornecedor inválido']);
  if (!is_array($cods) || count($cods) > MAX_ITENS) responder(422, ['erro' => 'lista de códigos inválida']);
  foreach ($cods as $c) if (!is_string($c) || $c === '' || mb_strlen($c) > 60) responder(422, ['erro' => 'código de fornecedor inválido']);
  if (!$cods) responder(200, ['vinculos' => []]);
  $cods = array_values(array_unique($cods));
  $q = $pdo->prepare('SELECT cod_forn, codigo_hiper, fator, classe, tributacao_override FROM prec_vinculos WHERE fornecedor_cnpj = ? AND cod_forn IN (' . implode(',', array_fill(0, count($cods), '?')) . ')');
  $q->execute(array_merge([$cnpj], $cods));
  responder(200, ['vinculos' => array_map(fn($r) => ['cod_forn' => $r['cod_forn'], 'codigo_hiper' => $r['codigo_hiper'] === null ? null : (int)$r['codigo_hiper'],
    'fator' => (float)$r['fator'], 'classe' => $r['classe'], 'tributacao_override' => $r['tributacao_override']], $q->fetchAll())]);
}

if ($acao === 'salvar' && $metodo === 'POST') {
  $n = $corpo['nota'] ?? null; $itens = $corpo['itens'] ?? null; $icmsFora = $corpo['icms_fora_rs'] ?? 0;
  if (!is_array($n) || !is_array($itens)) responder(422, ['erro' => 'nota ou itens ausentes']);
  if (!$itens || count($itens) > MAX_ITENS) responder(422, ['erro' => 'a nota precisa ter de 1 a ' . MAX_ITENS . ' itens']);
  $chave = $n['chave'] ?? null; $cnpj = $n['emit_cnpj'] ?? null; $numero = $n['numero'] ?? null; $serie = $n['serie'] ?? '';
  if (!is_string($chave) || !preg_match('/^\d{44}$/', $chave)) responder(422, ['erro' => 'chave da NF-e deve ter 44 dígitos']);
  if (!is_string($cnpj) || !preg_match('/^\d{14}$/', $cnpj)) responder(422, ['erro' => 'CNPJ do emitente inválido']);
  if (!is_string($numero) || !preg_match('/^\d{1,9}$/', $numero) || !is_string($serie) || !preg_match('/^\d{0,3}$/', $serie)) responder(422, ['erro' => 'número ou série inválidos']);
  $em = $n['emissao'] ?? null;
  if (!is_string($em) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $em, $d) || !checkdate((int)$d[2], (int)$d[3], (int)$d[1])) responder(422, ['erro' => 'data de emissão inválida']);
  $emissao = substr($em, 0, 10);
  if (!numero($n['vnf'] ?? null) || !numero($icmsFora)) responder(422, ['erro' => 'valores da nota inválidos']);
  $emitNome = texto_ate($n['emit_nome'] ?? '', 120);

  $vistos = []; $lin = [];
  foreach ($itens as $it) {
    if (!is_array($it)) responder(422, ['erro' => 'item inválido']);
    $ni = $it['n_item'] ?? null;
    if (!is_int($ni) || $ni < 1 || $ni > 9999 || isset($vistos[$ni])) responder(422, ['erro' => 'número de item inválido ou repetido']);
    $vistos[$ni] = true;
    $cf = $it['cod_forn'] ?? null;
    if (!is_string($cf) || $cf === '' || mb_strlen($cf) > 60) responder(422, ['erro' => "item $ni: código do fornecedor inválido"]);
    foreach (['qtd', 'pc_unit', 'st_unit', 'frete_unit'] as $k) if (!numero($it[$k] ?? null)) responder(422, ['erro' => "item $ni: $k inválido"]);
    if ($it['qtd'] <= 0) responder(422, ['erro' => "quantidade inválida no item $ni"]);
    if (!numero($it['ipi_pct'] ?? null, 1000)) responder(422, ['erro' => "item $ni: ipi_pct inválido"]);
    $hiper = $it['codigo_hiper'] ?? null;
    if ($hiper !== null && (!is_int($hiper) || $hiper < 1)) responder(422, ['erro' => "item $ni: código Hiper inválido"]);
    $classe = $it['classe'] ?? null;
    if ($classe !== null && !in_array($classe, CLASSES, true)) responder(422, ['erro' => "item $ni: classe inválida"]);
    $trib = $it['tributacao'] ?? 'Normal'; $over = $it['tributacao_override'] ?? null;
    if (!in_array($trib, ['Normal', 'ST'], true) || ($over !== null && !in_array($over, ['Normal', 'ST'], true))) responder(422, ['erro' => "item $ni: tributação inválida"]);
    $fator = $it['fator'] ?? null; // ausente = não mexe no fator já gravado no vínculo
    if ($fator !== null && (!numero($fator, 1e6) || $fator <= 0)) responder(422, ['erro' => "item $ni: fator inválido"]);
    foreach (['ncm' => 8, 'cfop' => 4, 'cst' => 3] as $k => $max) {
      if (!is_string($it[$k] ?? '') || mb_strlen($it[$k] ?? '') > $max) responder(422, ['erro' => "item $ni: $k inválido"]);
    }
    $lin[] = [$ni, $cf, texto_ate($it['descricao'] ?? '', 255), $it['ncm'] ?? '', $it['cfop'] ?? '', $it['cst'] ?? '', $it['qtd'], $it['pc_unit'], $it['ipi_pct'],
      $it['st_unit'], $it['frete_unit'], $hiper, $classe, $trib, $over, $fator];
  }

  // A cópia dos parâmetros vem do servidor, nunca do corpo, para o histórico não ser forjado.
  $param = json_encode(parametros_meta($pdo) ?? parametros_padrao(), JSON_UNESCAPED_UNICODE);
  $pdo->beginTransaction();
  try {
    $q = $pdo->prepare('SELECT id FROM prec_notas WHERE chave = ?'); $q->execute([$chave]);
    $existe = $q->fetchColumn();
    if ($existe) { $pdo->rollBack(); responder(409, ['erro' => 'nota já salva', 'id' => (int)$existe]); }
    $pdo->prepare('INSERT INTO prec_notas (chave, numero, serie, emit_cnpj, emit_nome, emissao, vnf, icms_fora_rs, parametros, criado_por, criado_em) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())')
        ->execute([$chave, $numero, $serie, $cnpj, $emitNome, $emissao, $n['vnf'], $icmsFora, $param, $u['usuario']]);
    $notaId = (int)$pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO prec_itens (nota_id, n_item, cod_forn, descricao, ncm, cfop, cst, qtd, pc_unit, ipi_pct, st_unit, frete_unit, codigo_hiper, classe, tributacao) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    // null não apaga o que já estava vinculado (COALESCE).
    $vinc = $pdo->prepare('INSERT INTO prec_vinculos (fornecedor_cnpj, cod_forn, codigo_hiper, fator, classe, tributacao_override, atualizado_por, atualizado_em) VALUES (?,?,?,COALESCE(?, 1),?,?,?,NOW())
      ON DUPLICATE KEY UPDATE codigo_hiper = COALESCE(VALUES(codigo_hiper), codigo_hiper), fator = COALESCE(VALUES(fator), fator), classe = COALESCE(VALUES(classe), classe),
      tributacao_override = VALUES(tributacao_override), atualizado_por = VALUES(atualizado_por), atualizado_em = NOW()');
    foreach ($lin as [$ni, $cf, $desc, $ncm, $cfop, $cst, $qtd, $pc, $ipi, $st, $fr, $hiper, $classe, $trib, $over, $fator]) {
      $ins->execute([$notaId, $ni, $cf, $desc, $ncm, $cfop, $cst, $qtd, $pc, $ipi, $st, $fr, $hiper, $classe, $trib]);
      if ($hiper !== null || $classe !== null) $vinc->execute([$cnpj, $cf, $hiper, $fator, $classe, $over, $u['usuario']]);
    }
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) { // duas gravações simultâneas da mesma chave
      $q = $pdo->prepare('SELECT id FROM prec_notas WHERE chave = ?'); $q->execute([$chave]);
      $existe = $q->fetchColumn();
      if ($existe) responder(409, ['erro' => 'nota já salva', 'id' => (int)$existe]);
    }
    responder(500, ['erro' => 'não consegui salvar a nota']);
  }
  responder(201, ['id' => $notaId]);
}

if ($acao === 'notas' && $metodo === 'GET') {
  $l = $pdo->query('SELECT id, numero, emit_nome, emissao, vnf, criado_por, criado_em FROM prec_notas ORDER BY id DESC LIMIT 500')->fetchAll();
  responder(200, array_map(fn($r) => ['id' => (int)$r['id'], 'numero' => $r['numero'], 'emit_nome' => $r['emit_nome'], 'emissao' => $r['emissao'],
    'vnf' => (float)$r['vnf'], 'criado_por' => $r['criado_por'], 'criado_em' => $r['criado_em']], $l));
}

if ($acao === 'nota' && $metodo === 'GET') {
  $id = (int)($_GET['id'] ?? 0);
  $q = $pdo->prepare('SELECT * FROM prec_notas WHERE id = ?'); $q->execute([$id]);
  $r = $q->fetch();
  if (!$r) responder(404, ['erro' => 'nota não encontrada']);
  $q = $pdo->prepare('SELECT n_item, cod_forn, descricao, ncm, cfop, cst, qtd, pc_unit, ipi_pct, st_unit, frete_unit, codigo_hiper, classe, tributacao FROM prec_itens WHERE nota_id = ? ORDER BY n_item');
  $q->execute([$id]);
  $itens = array_map(function ($i) {
    foreach (['qtd', 'pc_unit', 'ipi_pct', 'st_unit', 'frete_unit'] as $k) $i[$k] = (float)$i[$k];
    $i['n_item'] = (int)$i['n_item']; $i['codigo_hiper'] = $i['codigo_hiper'] === null ? null : (int)$i['codigo_hiper'];
    return $i;
  }, $q->fetchAll());
  responder(200, ['id' => (int)$r['id'], 'chave' => $r['chave'], 'numero' => $r['numero'], 'serie' => $r['serie'], 'emit_cnpj' => $r['emit_cnpj'], 'emit_nome' => $r['emit_nome'],
    'emissao' => $r['emissao'], 'vnf' => (float)$r['vnf'], 'icms_fora_rs' => (float)$r['icms_fora_rs'], 'criado_por' => $r['criado_por'], 'criado_em' => $r['criado_em'],
    'parametros' => json_decode((string)$r['parametros'], true), 'itens' => $itens]);
}

if ($acao === 'historico' && $metodo === 'GET') {
  // Itens salvos dos últimos 24 meses de emissão, já na unidade do Hiper; parâmetros uma vez por nota.
  $desde = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->modify('-24 months')->format('Y-m-d');
  $q = $pdo->prepare('SELECT n.id AS nota_id, n.chave, n.numero, n.emissao, n.emit_cnpj, n.emit_nome, n.vnf, n.icms_fora_rs, n.parametros,
    i.cod_forn, i.descricao, i.codigo_hiper, i.classe, i.tributacao, i.pc_unit, i.ipi_pct, i.st_unit, i.frete_unit, i.qtd
    FROM prec_notas n JOIN prec_itens i ON i.nota_id = n.id WHERE n.emissao >= ? ORDER BY n.emissao, n.id, i.n_item');
  $q->execute([$desde]);
  $itens = []; $param = [];
  foreach ($q->fetchAll() as $r) {
    $id = (int)$r['nota_id'];
    if (!array_key_exists($id, $param)) $param[$id] = json_decode((string)$r['parametros'], true);
    unset($r['parametros']);
    foreach (['vnf', 'icms_fora_rs', 'pc_unit', 'ipi_pct', 'st_unit', 'frete_unit', 'qtd'] as $k) $r[$k] = (float)$r[$k];
    $r['nota_id'] = $id; $r['codigo_hiper'] = $r['codigo_hiper'] === null ? null : (int)$r['codigo_hiper'];
    $itens[] = $r;
  }
  responder(200, ['itens' => $itens, 'parametros' => (object)$param]);
}

if ($acao === 'parametros' && $metodo === 'PUT') {
  if ($u['perfil'] !== 'admin') responder(403, ['erro' => 'sem permissão para isto']);
  $rbt = $corpo['rbt12'] ?? null; $das = $corpo['das_pgdas'] ?? null; $ml = $corpo['ml'] ?? null;
  if ($rbt !== null && !numero($rbt, 4800000)) responder(422, ['erro' => 'RBT12 deve estar entre 0 e 4.800.000']);
  if ($das !== null && (!numero($das) || $das <= 0 || $das >= 1)) responder(422, ['erro' => 'DAS PGDAS deve estar entre 0 e 1 (exclusive)']);
  if (!is_array($ml) || count($ml) !== count(CLASSES) || array_diff(array_keys($ml), CLASSES)) responder(422, ['erro' => 'ml deve ter as 3 classes']);
  $limpo = [];
  foreach (CLASSES as $c) {
    if (!is_array($ml[$c]) || count($ml[$c]) !== count(FORMAS) || array_diff(array_keys($ml[$c]), FORMAS)) responder(422, ['erro' => "ml: $c deve ter as 5 formas"]);
    foreach (FORMAS as $f) {
      $x = $ml[$c][$f];
      if (!numero($x) || $x >= 1) responder(422, ['erro' => "ml: $c / $f deve ser maior ou igual a 0 e menor que 1"]);
      $limpo[$c][$f] = $x;
    }
  }
  $json = json_encode(['rbt12' => $rbt, 'das_pgdas' => $das, 'ml' => $limpo], JSON_UNESCAPED_UNICODE);
  $pdo->prepare('INSERT INTO meta (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute(['precificacao', $json]);
  responder(200, ['ok' => true]);
}

responder(404, ['erro' => 'ação desconhecida']);
