<?php
// Entrega ao painel os dados no mesmo formato do dados.json. Só leitura.
// Exige login (sessão criada por auth.php). Perfil financeiro recebe só os títulos.
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/sessao.php';
require __DIR__ . '/robo_lib.php';

// Títulos financeiros e metadados, iguais para os dois perfis.
function titulos(PDO $pdo): array {
  return array_map(fn($r) => ['tipo' => $r['tipo'], 'pessoa' => $r['pessoa'], 'documento' => $r['documento'], 'tipo_doc' => $r['tipo_doc'], 'categoria' => $r['categoria'],
    'emissao' => $r['emissao'], 'vencimento' => $r['vencimento'], 'quitacao' => $r['quitacao'],
    'original' => (float)$r['original'], 'quitado' => (float)$r['quitado'], 'saldo' => (float)$r['saldo'], 'situacao' => $r['situacao']],
    $pdo->query('SELECT tipo, pessoa, documento, tipo_doc, categoria, emissao, vencimento, quitacao, original, quitado, saldo, situacao FROM financeiro_titulos ORDER BY vencimento')->fetchAll());
}
function metadados(PDO $pdo): array {
  $m = [];
  foreach ($pdo->query('SELECT chave, valor FROM meta')->fetchAll() as $r) $m[$r['chave']] = $r['valor'];
  return $m;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') responder(405, ['erro' => 'use GET']);
$pdo = conectar(config());
try { garantir_tabelas($pdo); } catch (Throwable $e) { responder(500, ['erro' => 'não consegui preparar a tabela de usuários']); }
$u = exigir_login($pdo, ['admin', 'financeiro']); // lista de permitidos: login + perfil; qualquer outro (ex.: fiscal) leva 403
$agora = robo_agora_padrao(); // hora do servidor em Brasília: o painel compara com atualizado_em para avisar dado velho

// Perfil financeiro: o servidor só envia os títulos; vendas, estoque e faturamento nem saem do banco.
if ($u['perfil'] === 'financeiro') {
  try {
    $meta = metadados($pdo); $fin = titulos($pdo);
  } catch (Throwable $e) { responder(500, ['erro' => 'banco sem dados ou sem as tabelas (rode schema.sql)']); }
  responder(200, ['empresa' => $meta['empresa'] ?? 'Smart', 'atualizado_em' => $meta['atualizado_em'] ?? null,
    'faturamento' => [], 'vendas_diarias' => [], 'produtos' => [], 'vendas_produtos' => [], 'financeiro' => $fin, 'perfil' => 'financeiro',
    'servidor_agora' => $agora->format('Y-m-d\TH:i')]);
}

// Caminho completo (faturamento, vendas, estoque): só admin, mesmo que a lista de perfis acima mude um dia.
if ($u['perfil'] !== 'admin') responder(403, ['erro' => 'sem permissão para isto']);

try {
  $desde = date('Y-m-d', strtotime('-400 days'));
  $q = $pdo->prepare('SELECT data, loja, meio, valor FROM faturamento WHERE data >= ? ORDER BY data');
  $q->execute([$desde]);
  $fat = array_map(fn($r) => ['data' => $r['data'], 'loja' => $r['loja'], 'meio' => $r['meio'], 'valor' => (float)$r['valor']], $q->fetchAll());

  $q = $pdo->prepare('SELECT data, loja, operacoes, valor FROM vendas_diarias WHERE data >= ? ORDER BY data');
  $q->execute([$desde]);
  $vd = array_map(fn($r) => ['data' => $r['data'], 'loja' => $r['loja'], 'operacoes' => (int)$r['operacoes'], 'valor' => (float)$r['valor']], $q->fetchAll());

  $pr = array_map(fn($r) => [
    'codigo' => (int)$r['codigo'], 'produto' => $r['produto'], 'estoque' => (float)$r['estoque'],
    'm3' => (float)$r['m3'], 'm2' => (float)$r['m2'], 'm1' => (float)$r['m1'], 'm0' => (float)$r['m0'],
    'custo' => (float)$r['custo'], 'preco' => (float)$r['preco'], 'ultima_compra' => $r['ultima_compra'],
  ], $pdo->query('SELECT * FROM produtos ORDER BY codigo')->fetchAll());

  // vendas por produto: tabela criada depois das outras; se ainda não existir, o painel cai na estimativa antiga
  $vprod = [];
  try {
    $q = $pdo->prepare('SELECT mes, codigo, produto, categoria, qtd, receita, custo FROM vendas_produtos WHERE mes >= ? ORDER BY mes, codigo');
    $q->execute([date('Y-m', strtotime('-14 months'))]);
    $vprod = array_map(fn($r) => ['mes' => $r['mes'], 'codigo' => (int)$r['codigo'], 'produto' => $r['produto'], 'categoria' => $r['categoria'],
      'qtd' => (float)$r['qtd'], 'receita' => (float)$r['receita'], 'custo' => (float)$r['custo']], $q->fetchAll());
  } catch (Throwable $e) { $vprod = []; }

  // financeiro: tabela criada depois das outras; se ainda não existir, o painel mostra a aba vazia
  $fin = [];
  try {
    $fin = titulos($pdo);
  } catch (Throwable $e) { $fin = []; }

  $meta = metadados($pdo);
} catch (Throwable $e) {
  responder(500, ['erro' => 'banco sem dados ou sem as tabelas (rode schema.sql)']);
}

if (!$fat) responder(404, ['erro' => 'banco ainda vazio']); // o painel cai nos dados de exemplo

responder(200, [
  'empresa' => $meta['empresa'] ?? 'Smart',
  'atualizado_em' => $meta['atualizado_em'] ?? null,
  'faturamento' => $fat, 'vendas_diarias' => $vd, 'produtos' => $pr, 'vendas_produtos' => $vprod, 'financeiro' => $fin, 'perfil' => 'admin',
  'servidor_agora' => $agora->format('Y-m-d\TH:i'),
  'robo' => robo_status($pdo, config(), $agora), // só admin: o perfil financeiro nunca chega aqui
]);
