<?php
// Painel do robô de atualização (só admin).
// GET  ?acao=status   -> estado do robô e as últimas execuções
// POST ?acao=rodar    -> enfileira uma execução manual (o cron a pega no minuto seguinte)
// POST ?acao=retomar  -> tira a pausa (depois de corrigir a senha do Hiper, por exemplo)
// POST exige o cabeçalho X-Painel: 1 (como auth.php), para outro site não conseguir disparar por formulário.
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/sessao.php';
require __DIR__ . '/robo_lib.php';

$cfg = config();
$pdo = conectar($cfg);
try { garantir_tabelas($pdo); robo_garantir_tabelas($pdo); } catch (Throwable $e) { responder(500, ['erro' => 'não consegui preparar as tabelas']); }
exigir_login($pdo, ['admin']);

$metodo = $_SERVER['REQUEST_METHOD'] ?? '';
$acao = (string)($_GET['acao'] ?? '');
if ($metodo === 'POST' && ($_SERVER['HTTP_X_PAINEL'] ?? '') !== '1') responder(400, ['erro' => 'pedido inválido']);

if ($acao === 'status' && $metodo === 'GET') {
  $ult = $pdo->query("SELECT id, slot, iniciado_em, fim_em, status, tentativas, proxima_em, duracao_s, erro FROM robo_execucoes WHERE slot NOT LIKE 'sim-%' ORDER BY id DESC LIMIT 10")->fetchAll();
  $det = $pdo->query("SELECT detalhe FROM robo_execucoes WHERE slot NOT LIKE 'sim-%' ORDER BY id DESC LIMIT 1")->fetchColumn();
  responder(200, ['robo' => robo_status($pdo, $cfg), 'execucoes' => $ult, 'ultimo_detalhe' => $det ? json_decode((string)$det, true) : null]);
}
if ($acao === 'rodar' && $metodo === 'POST') { [$http, $corpo] = robo_rodar_manual($pdo, $cfg, robo_agora_padrao()); responder($http, $corpo); }
if ($acao === 'retomar' && $metodo === 'POST') { robo_retomar($pdo); responder(200, ['ok' => true]); }
responder(404, ['erro' => 'ação inexistente']);
