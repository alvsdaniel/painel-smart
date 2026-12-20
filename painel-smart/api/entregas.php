<?php
// API das entregas. Todas as rotas exigem login (admin ou entregador); as marcadas (A) só admin.
// GET  ?acao=dia&data=AAAA-MM-DD (A) | meus | foto&id= | carros (A)
// POST ?acao=sincronizar (A) | atribuir (A) | escala (A) | reagendar (A) | cancelar (A) | reenviar_baixa (A) | carros (A)
//      saiu | entregue | nao_entregue                (entregador do carro no dia, ou admin; corpo JSON + cabeçalho X-Painel: 1)
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/sessao.php';
require __DIR__ . '/ent_sync.php'; // traz hiper.php, que fixa America/Sao_Paulo

const MAX_FOTO = 1572864; // 1,5 MB já decodificada
const MAX_CORPO = 2400000; // base64 da foto (~2 MB) + campos
const MAX_LOTE = 200;

$pdo = conectar(config());
try { garantir_tabelas($pdo); } catch (Throwable $e) { responder(500, ['erro' => 'não consegui preparar as tabelas']); }

$metodo = $_SERVER['REQUEST_METHOD'] ?? '';
$acao = (string)($_GET['acao'] ?? '');

$corpo = [];
if ($metodo === 'POST') {
  // Mesmo padrão de auth.php: cabeçalho personalizado + JSON impedem pedido forjado por outro site.
  if (($_SERVER['HTTP_X_PAINEL'] ?? '') !== '1' || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) responder(400, ['erro' => 'pedido inválido']);
  $bruto = (string)file_get_contents('php://input', false, null, 0, MAX_CORPO + 1);
  if (strlen($bruto) > MAX_CORPO) responder(413, ['erro' => 'corpo grande demais']);
  $corpo = json_decode($bruto, true);
  if (!is_array($corpo)) responder(400, ['erro' => 'corpo inválido']);
} elseif ($metodo !== 'GET') responder(405, ['erro' => 'método não permitido']);

$u = exigir_login($pdo, ['admin', 'entregador']);
session_write_close(); // a chamada lenta ao Hiper não segura a sessão do usuário
$ehAdmin = $u['perfil'] === 'admin';
$hoje = date('Y-m-d');

function so_admin(bool $ehAdmin): void { if (!$ehAdmin) responder(403, ['erro' => 'sem permissão para isto']); }
function data_valida($v): ?string {
  if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
  return $v;
}
function id_pedido(array $c): string {
  $id = $c['id'] ?? '';
  if (!is_string($id) && !is_int($id)) responder(422, ['erro' => 'pedido inválido']);
  $id = (string)$id;
  if ($id === '' || strlen($id) > 40) responder(422, ['erro' => 'pedido inválido']);
  return $id;
}
function pedido_ou_404(PDO $pdo, string $id): array {
  $q = $pdo->prepare('SELECT * FROM ent_pedidos WHERE id_hiper = ?'); $q->execute([$id]);
  return $q->fetch() ?: responder(404, ['erro' => 'pedido não encontrado']);
}
/** Entregador só mexe em pedido de hoje do carro que a escala de hoje lhe deu; admin mexe em qualquer um. */
function exigir_do_carro(PDO $pdo, array $u, array $p, string $hoje): void {
  if ($u['perfil'] === 'admin') return;
  $ok = false;
  if ($p['carro_id'] !== null && substr((string)$p['data_entrega'], 0, 10) === $hoje) {
    $q = $pdo->prepare('SELECT 1 FROM ent_escala WHERE data = ? AND carro_id = ? AND usuario_id = ?');
    $q->execute([$hoje, $p['carro_id'], $u['id']]);
    $ok = (bool)$q->fetchColumn();
  }
  if (!$ok) responder(403, ['erro' => 'este pedido não é de um carro seu hoje']);
}
function texto_campo(array $c, string $k, int $min, int $max, string $nome): string {
  $t = $c[$k] ?? '';
  $t = is_string($t) ? trim($t) : '';
  if (mb_strlen($t) < $min || mb_strlen($t) > $max) responder(422, ['erro' => "$nome: informe de $min a $max caracteres"]);
  return $t;
}
/** Valida e grava a foto em fotos/. Devolve o nome do arquivo ou null se não veio foto. */
function salvar_foto(array $c, string $idHiper): ?string {
  $b64 = $c['foto_base64'] ?? null;
  if ($b64 === null || $b64 === '') return null;
  if (!is_string($b64)) responder(400, ['erro' => 'foto inválida']);
  if (preg_match('#^data:image/[a-z]+;base64,#i', $b64)) $b64 = substr($b64, strpos($b64, ',') + 1);
  if (strlen($b64) > (int)(MAX_FOTO * 4 / 3) + 8) responder(413, ['erro' => 'foto maior que 1,5 MB']);
  $bin = base64_decode($b64, true);
  if ($bin === false || $bin === '') responder(400, ['erro' => 'foto inválida']);
  if (strlen($bin) > MAX_FOTO) responder(413, ['erro' => 'foto maior que 1,5 MB']);
  if (!str_starts_with($bin, "\xFF\xD8\xFF") && !str_starts_with($bin, "\x89PNG\r\n\x1A\n")) responder(400, ['erro' => 'a foto precisa ser JPEG ou PNG']);
  $dir = __DIR__ . '/fotos';
  if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) responder(500, ['erro' => 'não consegui guardar a foto']);
  $nome = preg_replace('/[^A-Za-z0-9_-]/', '', $idHiper) . '-' . time() . '-' . bin2hex(random_bytes(3)) . '.jpg';
  if (file_put_contents($dir . '/' . $nome, $bin) === false) responder(500, ['erro' => 'não consegui guardar a foto']);
  return $nome;
}
/** Manda a baixa ao Hiper e grava ok/erro. Sempre fora de transação, depois do COMMIT do pedido. */
function enviar_baixa(PDO $pdo, string $id, ?int $uid): string {
  $erro = null;
  try { hiper_marcar_entregue($pdo, $id); } catch (Throwable $e) { $erro = hiper_msg_erro($e); error_log('baixa hiper: ' . $e->getMessage()); }
  if ($erro === null) $pdo->prepare("UPDATE ent_pedidos SET baixa_hiper = 'ok', baixa_erro = NULL WHERE id_hiper = ?")->execute([$id]);
  else $pdo->prepare("UPDATE ent_pedidos SET baixa_hiper = 'erro', baixa_erro = ? WHERE id_hiper = ?")->execute([$erro, $id]);
  ent_historico($pdo, $id, $uid, $erro === null ? 'baixa_hiper_ok' : 'baixa_hiper_erro', (string)$erro);
  return $erro === null ? 'ok' : 'erro';
}
/** UPDATE condicional por status + histórico, numa transação. false = o pedido já tinha mudado (o chamador responde 409). */
function mudar_status(PDO $pdo, array $p, array $de, string $set, array $par, string $acao, ?int $uid, string $detalhe = ''): bool {
  $pdo->beginTransaction();
  try {
    $in = implode(',', array_fill(0, count($de), '?'));
    $q = $pdo->prepare("UPDATE ent_pedidos SET $set WHERE id_hiper = ? AND status IN ($in)");
    $q->execute(array_merge($par, [$p['id_hiper']], $de));
    if ($q->rowCount() !== 1) { $pdo->rollBack(); return false; }
    ent_historico($pdo, $p['id_hiper'], $uid, $acao, $detalhe);
    $pdo->commit();
    return true;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}
function conflito(): void { responder(409, ['erro' => 'o pedido mudou de situação; atualize a tela']); }
function carro_ativo_ou_422(PDO $pdo, $id): int {
  $id = (int)$id;
  $q = $pdo->prepare('SELECT 1 FROM ent_carros WHERE id = ? AND ativo = 1'); $q->execute([$id]);
  if (!$q->fetchColumn()) responder(422, ['erro' => 'carro inválido ou inativo']);
  return $id;
}

try {
  // ---------- entregador (e admin) ----------
  if ($acao === 'meus' && $metodo === 'GET') {
    $q = $pdo->prepare("SELECT p.id_hiper AS id, p.codigo, p.cliente, p.telefone, p.endereco, p.bairro, p.cidade, p.valor, p.status,
        p.carro_id, c.nome AS carro, p.recebido_por, p.motivo, (p.foto IS NOT NULL) AS tem_foto, p.entregue_em
      FROM ent_pedidos p JOIN ent_escala e ON e.data = p.data_entrega AND e.carro_id = p.carro_id
      JOIN ent_carros c ON c.id = p.carro_id
      WHERE e.usuario_id = ? AND p.data_entrega = ? AND p.status <> 'cancelado' ORDER BY p.carro_id, p.bairro, p.emissao");
    $q->execute([$u['id'], $hoje]);
    responder(200, ['data' => $hoje, 'pedidos' => $q->fetchAll()]);
  }

  if (in_array($acao, ['saiu', 'entregue', 'nao_entregue'], true) && $metodo === 'POST') {
    $id = id_pedido($corpo);
    $p = pedido_ou_404($pdo, $id);
    exigir_do_carro($pdo, $u, $p, $hoje);
    if ($acao === 'saiu') {
      mudar_status($pdo, $p, ['aguardando'], "status = 'em_rota'", [], 'saiu', $u['id']) || conflito();
      responder(200, ['ok' => true, 'status' => 'em_rota']);
    }
    if ($acao === 'nao_entregue') {
      $motivo = texto_campo($corpo, 'motivo', 3, 255, 'motivo');
      mudar_status($pdo, $p, ['aguardando', 'em_rota'], "status = 'nao_entregue', motivo = ?", [$motivo], 'nao_entregue', $u['id'], $motivo) || conflito();
      responder(200, ['ok' => true, 'status' => 'nao_entregue']);
    }
    // entregue
    $recebido = texto_campo($corpo, 'recebido_por', 2, 120, 'quem recebeu');
    $foto = salvar_foto($corpo, $id);
    try {
      $feito = mudar_status($pdo, $p, ['aguardando', 'em_rota'],
        "status = 'entregue', recebido_por = ?, foto = ?, entregue_em = NOW(), entregue_por = ?, baixa_hiper = 'pendente', baixa_erro = NULL",
        [$recebido, $foto, $u['id']], 'entregue', $u['id'], $recebido . ($foto ? ' (com foto)' : ''));
    } catch (Throwable $e) {
      if ($foto) @unlink(__DIR__ . '/fotos/' . $foto);
      throw $e;
    }
    if (!$feito) { if ($foto) @unlink(__DIR__ . '/fotos/' . $foto); conflito(); }
    $baixa = enviar_baixa($pdo, $id, $u['id']);
    responder(200, ['ok' => true, 'status' => 'entregue', 'baixa_hiper' => $baixa]);
  }

  if ($acao === 'foto' && $metodo === 'GET') {
    $id = (string)($_GET['id'] ?? '');
    $q = $pdo->prepare('SELECT * FROM ent_pedidos WHERE id_hiper = ? AND foto IS NOT NULL'); $q->execute([$id]);
    $ped = $q->fetch() ?: responder(404, ['erro' => 'foto não encontrada']);
    exigir_do_carro($pdo, $u, $ped, $hoje); // entregador só vê foto de pedido do carro dele hoje; admin vê todas
    $nome = basename((string)$ped['foto']);
    $arq = __DIR__ . '/fotos/' . $nome;
    if ($nome === '' || !is_file($arq)) responder(404, ['erro' => 'foto não encontrada']);
    $bin = (string)file_get_contents($arq);
    http_response_code(200);
    header('Content-Type: ' . (str_starts_with($bin, "\x89PNG") ? 'image/png' : 'image/jpeg'));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
  }

  // ---------- só admin ----------
  so_admin($ehAdmin);

  if ($acao === 'dia' && $metodo === 'GET') {
    $data = data_valida($_GET['data'] ?? '') ?? responder(422, ['erro' => 'data inválida (AAAA-MM-DD)']);
    $carros = $pdo->query('SELECT id, nome, id_hiper, ativo FROM ent_carros ORDER BY id')->fetchAll();
    $q = $pdo->prepare('SELECT e.carro_id, e.usuario_id, u.nome AS usuario FROM ent_escala e LEFT JOIN usuarios u ON u.id = e.usuario_id WHERE e.data = ?');
    $q->execute([$data]); $escala = $q->fetchAll();
    $q = $pdo->prepare("SELECT id_hiper AS id, codigo, emissao, cliente, telefone, endereco, bairro, cidade, valor, vendedor, carro_id, data_entrega, status,
        recebido_por, motivo, (foto IS NOT NULL) AS tem_foto, entregue_em, baixa_hiper, baixa_erro
      FROM ent_pedidos WHERE data_entrega = ? OR (data_entrega IS NULL AND status IN ('aguardando','nao_entregue')) ORDER BY emissao");
    $q->execute([$data]);
    $entregadores = $pdo->query("SELECT id, nome FROM usuarios WHERE perfil = 'entregador' AND ativo = 1 ORDER BY nome")->fetchAll();
    responder(200, ['data' => $data, 'carros' => $carros, 'escala' => $escala, 'pedidos' => $q->fetchAll(), 'entregadores' => $entregadores]);
  }

  if ($acao === 'sincronizar' && $metodo === 'POST') responder(200, ent_sincronizar($pdo));

  if ($acao === 'atribuir' && $metodo === 'POST') {
    $ids = $corpo['ids'] ?? null;
    if (!is_array($ids) || !$ids || count($ids) > MAX_LOTE) responder(422, ['erro' => 'informe de 1 a ' . MAX_LOTE . ' pedidos']);
    foreach ($ids as $i) if (!is_string($i) && !is_int($i)) responder(422, ['erro' => 'pedido inválido']);
    $ids = array_values(array_unique(array_map('strval', $ids)));
    $carro = carro_ativo_ou_422($pdo, $corpo['carro_id'] ?? 0);
    $data = data_valida($corpo['data'] ?? '') ?? responder(422, ['erro' => 'data inválida (AAAA-MM-DD)']);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $pdo->beginTransaction();
    $q = $pdo->prepare("SELECT id_hiper, status FROM ent_pedidos WHERE id_hiper IN ($in) AND status IN ('aguardando','nao_entregue') FOR UPDATE");
    $q->execute($ids); $st = $q->fetchAll(PDO::FETCH_KEY_PAIR); $ok = array_map('strval', array_keys($st));
    if (!$ok) { $pdo->rollBack(); responder(409, ['erro' => 'nenhum pedido pode ser trocado (já em rota, entregue ou cancelado)']); }
    $in2 = implode(',', array_fill(0, count($ok), '?'));
    // Pôr um "não entregue" num carro é a loja decidindo tentar de novo: volta a aguardando e limpa o motivo (motivo antes do status: o SET roda em ordem).
    $pdo->prepare("UPDATE ent_pedidos SET carro_id = ?, data_entrega = ?, motivo = IF(status = 'nao_entregue', NULL, motivo), status = IF(status = 'nao_entregue', 'aguardando', status) WHERE id_hiper IN ($in2)")->execute(array_merge([$carro, $data], $ok));
    foreach ($ok as $id) ent_historico($pdo, $id, $u['id'], 'atribuido', "carro $carro em $data" . ($st[$id] === 'nao_entregue' ? ' (nova tentativa, volta a aguardando)' : ''));
    $pdo->commit();
    responder(200, ['ok' => true, 'atualizados' => count($ok), 'ignorados' => count($ids) - count($ok)]);
  }

  if ($acao === 'escala' && $metodo === 'POST') {
    $data = data_valida($corpo['data'] ?? '') ?? responder(422, ['erro' => 'data inválida (AAAA-MM-DD)']);
    $carro = carro_ativo_ou_422($pdo, $corpo['carro_id'] ?? 0);
    $uid = (int)($corpo['usuario_id'] ?? 0);
    if ($uid === 0) { // sem motorista
      $pdo->prepare('DELETE FROM ent_escala WHERE data = ? AND carro_id = ?')->execute([$data, $carro]);
      ent_historico($pdo, "escala:$data", $u['id'], 'escala_removida', "carro $carro");
      responder(200, ['ok' => true]);
    }
    $q = $pdo->prepare("SELECT 1 FROM usuarios WHERE id = ? AND ativo = 1 AND perfil IN ('entregador','admin')"); $q->execute([$uid]);
    if (!$q->fetchColumn()) responder(422, ['erro' => 'motorista inválido']);
    $pdo->prepare('INSERT INTO ent_escala (data, carro_id, usuario_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE usuario_id = VALUES(usuario_id)')->execute([$data, $carro, $uid]);
    ent_historico($pdo, "escala:$data", $u['id'], 'escala', "carro $carro motorista $uid");
    responder(200, ['ok' => true]);
  }

  if (($acao === 'reagendar' || $acao === 'cancelar') && $metodo === 'POST') {
    $p = pedido_ou_404($pdo, id_pedido($corpo));
    if ($acao === 'cancelar') {
      mudar_status($pdo, $p, ['nao_entregue'], "status = 'cancelado'", [], 'cancelado', $u['id']) || conflito();
      responder(200, ['ok' => true, 'status' => 'cancelado']);
    }
    $data = null; // sem data = volta para "sem carro/dia" e a loja redistribui
    if (($corpo['data'] ?? '') !== '') { $data = data_valida($corpo['data']) ?? responder(422, ['erro' => 'data inválida (AAAA-MM-DD)']); if ($data < $hoje) responder(422, ['erro' => 'não dá para reagendar para data passada']); }
    mudar_status($pdo, $p, ['nao_entregue'], "status = 'aguardando', data_entrega = ?" . ($data === null ? ', carro_id = NULL' : ''), [$data], 'reagendado', $u['id'], (string)$data) || conflito();
    responder(200, ['ok' => true, 'status' => 'aguardando']);
  }

  if ($acao === 'reenviar_baixa' && $metodo === 'POST') {
    $id = id_pedido($corpo);
    // Reserva a reenvio de forma atômica: duas telas clicando juntas não mandam duas baixas.
    $q = $pdo->prepare("UPDATE ent_pedidos SET baixa_hiper = 'pendente' WHERE id_hiper = ? AND status = 'entregue' AND baixa_hiper = 'erro'");
    $q->execute([$id]);
    if ($q->rowCount() !== 1) {
      pedido_ou_404($pdo, $id);
      responder(409, ['erro' => 'só dá para reenviar baixa com erro de pedido entregue']);
    }
    ent_historico($pdo, $id, $u['id'], 'baixa_hiper_reenvio');
    responder(200, ['ok' => true, 'baixa_hiper' => enviar_baixa($pdo, $id, $u['id'])]);
  }

  if ($acao === 'carros' && $metodo === 'GET') {
    responder(200, ['carros' => $pdo->query('SELECT id, nome, id_hiper, ativo FROM ent_carros ORDER BY id')->fetchAll()]);
  }

  if ($acao === 'carros' && $metodo === 'POST') {
    $id = (int)($corpo['id'] ?? 0);
    $alvo = null;
    if ($id > 0) {
      $q = $pdo->prepare('SELECT nome, id_hiper, ativo FROM ent_carros WHERE id = ?'); $q->execute([$id]);
      $alvo = $q->fetch() ?: responder(404, ['erro' => 'carro não encontrado']);
    }
    $nome = array_key_exists('nome', $corpo) || !$alvo ? texto_campo($corpo, 'nome', 2, 60, 'nome') : $alvo['nome'];
    $idHiper = $alvo['id_hiper'];
    if (array_key_exists('id_hiper', $corpo)) {
      $idHiper = trim((string)$corpo['id_hiper']);
      if ($idHiper === '') $idHiper = null;
      elseif (!preg_match('/^\d{1,20}$/', $idHiper)) responder(422, ['erro' => 'id do Hiper: só números']);
    }
    $ativo = array_key_exists('ativo', $corpo) ? (int)(bool)$corpo['ativo'] : (int)($alvo['ativo'] ?? 1);
    try {
      if ($alvo) $pdo->prepare('UPDATE ent_carros SET nome = ?, id_hiper = ?, ativo = ? WHERE id = ?')->execute([$nome, $idHiper, $ativo, $id]);
      else { $pdo->prepare('INSERT INTO ent_carros (nome, id_hiper, ativo) VALUES (?, ?, ?)')->execute([$nome, $idHiper, $ativo]); $id = (int)$pdo->lastInsertId(); }
    } catch (PDOException $e) {
      if ($e->getCode() === '23000') responder(409, ['erro' => 'já existe carro com esse nome ou id do Hiper']);
      throw $e;
    }
    responder(200, ['ok' => true, 'id' => $id]);
  }
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  error_log('entregas.php: ' . $e->getMessage());
  responder(500, ['erro' => 'erro interno ao processar a entrega']);
}

responder(404, ['erro' => 'ação desconhecida']);
