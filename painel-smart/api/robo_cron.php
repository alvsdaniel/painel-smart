<?php
// Cron da Hostinger (a cada minuto): php /caminho/api/robo_cron.php   |   php robo_cron.php --simular
// --simular faz tudo (login, relatórios, validação contra o banco real) mas dá ROLLBACK: não grava dado nem meta, só uma linha 'simulada' em robo_execucoes.
// Só trabalha se config.php tiver 'robo_ativo' => true (a simulação roda mesmo desligado).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/db.php';
require __DIR__ . '/robo_lib.php';
require __DIR__ . '/relatorios.php';

try {
  $pdo = conectar(config());
  robo_garantir_tabelas($pdo);
  $r = robo_tick($pdo, ['simular' => in_array('--simular', $argv ?? [], true)]);
  // o cron roda todo minuto: só escreve linha quando houve trabalho
  if (!in_array($r['acao'], ['inativo', 'pausado', 'ocupado', 'nada', 'espera'], true)) echo date('c') . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE) . PHP_EOL;
  exit(0);
} catch (Throwable $e) {
  // sem a mensagem: pode conter trecho de SQL ou dado. Arquivo:linha e códigos SQLSTATE/driver localizam o erro sem expor nada.
  $cod = $e instanceof PDOException && is_array($e->errorInfo ?? null) ? ' sql=' . ($e->errorInfo[0] ?? '') . '/' . ($e->errorInfo[1] ?? '') : '';
  echo date('c') . ' erro: ' . get_class($e) . ' em ' . basename($e->getFile()) . ':' . $e->getLine() . $cod . PHP_EOL;
  exit(1);
}
