<?php
// Recebe o dados.json montado pela skill e grava no MySQL. Só aceita POST com a chave de envio.
// A gravação em si está em ingest_lib.php (também usada pelo robô); aqui ficam autenticação, corpo e transação.
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/ingest_lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responder(405, ['erro' => 'use POST']);

$c = config();
// Chave curta é chute fácil: o servidor se recusa a trabalhar até a chave ter pelo menos 32 caracteres.
if (strlen((string)($c['ingest_token'] ?? '')) < 32) responder(500, ['erro' => 'chave de envio fraca']);
// Cabeçalho próprio: alguns servidores Apache escondem o Authorization do PHP.
$recebida = (string)($_SERVER['HTTP_X_PAINEL_TOKEN'] ?? '');
if (!hash_equals((string)$c['ingest_token'], $recebida)) responder(401, ['erro' => 'chave inválida']);

if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 40 * 1024 * 1024) responder(413, ['erro' => 'corpo acima de 40 MB']);
$d = json_decode((string)file_get_contents('php://input', false, null, 0, 40 * 1024 * 1024), true);
if (!is_array($d)) responder(400, ['erro' => 'corpo não é JSON']);
foreach (['faturamento', 'vendas_diarias', 'produtos'] as $k) {
  if (!isset($d[$k]) || !is_array($d[$k])) responder(400, ['erro' => "falta a lista $k"]);
}
if (count($d['faturamento']) === 0) responder(400, ['erro' => 'faturamento vazio: nada foi gravado']);

$pdo = conectar($c);
try {
  $pdo->beginTransaction();
  $r = ingest_aplicar($pdo, $d); // sem janela: comportamento de sempre (intervalo das próprias linhas)

  $meta = $pdo->prepare('INSERT INTO meta (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)');
  $meta->execute(['empresa', ing_txt($d['empresa'] ?? 'Smart', 120)]);
  // Usa a hora da puxada no Hiper (horário local de quem rodou); sem ela, hora de Fortaleza (o servidor está em UTC).
  $quando = (isset($d['atualizado_em']) && is_string($d['atualizado_em']) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $d['atualizado_em']) === 1)
    ? $d['atualizado_em'] : (new DateTime('now', new DateTimeZone('America/Fortaleza')))->format('Y-m-d\TH:i');
  $meta->execute(['atualizado_em', $quando]);

  $pdo->commit();
} catch (IngestErro $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  responder($e->http, ['erro' => $e->getMessage()]);
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  responder(500, ['erro' => 'falha ao gravar; nada foi alterado']);
}

responder(200, ['ok' => true, 'faturamento' => $r['faturamento'], 'vendas_diarias' => $r['vendas_diarias'], 'produtos' => $r['produtos'], 'vendas_produtos' => $r['vendas_produtos'],
  'financeiro' => $r['financeiro'], 'periodo' => $r['periodo']]);
