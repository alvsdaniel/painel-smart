<?php
// Cron da Hostinger (a cada 10 min): php /caminho/api/ent_cron.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/db.php';
require __DIR__ . '/sessao.php';
require __DIR__ . '/ent_sync.php';

$pdo = conectar(config());
garantir_tabelas($pdo);
$r = ent_sincronizar($pdo);
echo date('c') . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit($r['erro'] === null ? 0 : 1);
