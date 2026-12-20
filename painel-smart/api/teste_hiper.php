<?php
// Prova do cliente do Hiper (hiper.php), só leitura. Só admin.
// Nunca devolve token, senha nem cookies; do cliente, só os NOMES dos campos preenchidos e o nome nos 5 primeiros pedidos; não grava log.
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/sessao.php';
require __DIR__ . '/hiper.php';

$pdo = conectar(config());
exigir_login($pdo, ['admin']);

$saida = [];
try {
  $t = microtime(true);
  $pedidos = hiper_listar_pedidos($pdo, date('Y-m-d', strtotime('-7 days')), date('Y-m-d'));
  $saida['listar_ms'] = (int)round((microtime(true) - $t) * 1000);
  $saida['total_pedidos'] = count($pedidos);
  $um = fn(array $p, array $ks) => array_values(array_filter(array_map(fn($k) => $p[$k] ?? null, $ks), fn($v) => $v !== null))[0] ?? null;
  $saida['pedidos'] = array_map(fn($p) => [
    'codigo' => $um($p, ['codigo']), 'data' => $um($p, ['dataDeCadastro']), 'situacao' => $um($p, ['situacao']),
    'cliente' => $um($p, ['nomeDoCliente']), 'transportadora' => $um($p, ['nomeTransportadora']),
  ], array_slice($pedidos, 0, 5));
  $saida['campos_do_pedido'] = $pedidos ? array_keys($pedidos[0]) : [];

  $comCliente = array_values(array_filter($pedidos, fn($p) => !empty($p['idClienteHiperOnline'])));
  if ($comCliente) {
    $contato = hiper_contato_cliente($pdo, (string)$comCliente[0]['idClienteHiperOnline']);
    $saida['contato_preenchido'] = array_map(fn($v) => $v !== '', $contato);
  }
} catch (Throwable $e) {
  $saida['erro'] = $e->getMessage();
}
responder(200, $saida);
