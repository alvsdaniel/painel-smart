<?php
// Login, logout e gestão de usuários do painel. Perfis: admin (tudo), financeiro (só Financeiro e Contas a pagar), fiscal (precificação) e entregador (só Entregas).
// GET  ?acao=eu | usuarios
// POST ?acao=entrar | sair | configurar | criar | alterar | excluir   (corpo JSON + cabeçalho X-Painel: 1)
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/sessao.php';

$cfg = config();
$pdo = conectar($cfg);
try { garantir_tabelas($pdo); } catch (Throwable $e) { responder(500, ['erro' => 'não consegui preparar a tabela de usuários']); }

$metodo = $_SERVER['REQUEST_METHOD'] ?? '';
$acao = (string)($_GET['acao'] ?? '');
$PERFIS = ['admin', 'financeiro', 'fiscal', 'entregador'];

$corpo = [];
if ($metodo === 'POST') {
  // O cabeçalho personalizado e o JSON impedem que outro site faça o navegador do usuário enviar pedidos por formulário.
  if (($_SERVER['HTTP_X_PAINEL'] ?? '') !== '1' || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) responder(400, ['erro' => 'pedido inválido']);
  $corpo = json_decode((string)file_get_contents('php://input'), true);
  if (!is_array($corpo)) responder(400, ['erro' => 'corpo inválido']);
} elseif ($metodo !== 'GET') responder(405, ['erro' => 'método não permitido']);

function texto(array $c, string $k): string { return trim((string)($c[$k] ?? '')); }
function validar_novo(array $c, array $perfis, bool $senhaObrigatoria = true): array {
  $nome = texto($c, 'nome'); $usuario = strtolower(texto($c, 'usuario')); $senha = (string)($c['senha'] ?? ''); $perfil = texto($c, 'perfil');
  if (mb_strlen($nome) < 2 || mb_strlen($nome) > 80) responder(422, ['erro' => 'informe o nome (2 a 80 letras)']);
  if (!preg_match('/^[a-z0-9._-]{3,32}$/', $usuario)) responder(422, ['erro' => 'usuário: 3 a 32 letras minúsculas, números, ponto, hífen ou sublinhado']);
  if (!in_array($perfil, $perfis, true)) responder(422, ['erro' => 'perfil inválido']);
  if (($senhaObrigatoria || $senha !== '') && (strlen($senha) < 8 || strlen($senha) > 100)) responder(422, ['erro' => 'a senha precisa ter de 8 a 100 caracteres']);
  return [$nome, $usuario, $senha, $perfil];
}
function total_usuarios(PDO $pdo): int { return (int)$pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn(); }

if ($acao === 'eu' && $metodo === 'GET') {
  $u = usuario_logado($pdo);
  responder(200, ['logado' => (bool)$u, 'usuario' => $u, 'precisa_configurar' => !$u && total_usuarios($pdo) === 0]);
}

if ($acao === 'entrar' && $metodo === 'POST') {
  $usuario = strtolower(texto($corpo, 'usuario')); $senha = (string)($corpo['senha'] ?? ''); $perfil = texto($corpo, 'perfil');
  $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
  $pdo->exec("DELETE FROM login_falhas WHERE quando < (NOW() - INTERVAL 1 DAY)");
  // Bloqueio por par (IP, usuário): quem erra de fora não tranca o usuário de verdade. Tetos maiores por IP e por usuário contra ataque em massa.
  $conta = function (string $onde, array $p) use ($pdo): int { $q = $pdo->prepare("SELECT COUNT(*) FROM login_falhas WHERE $onde AND quando > (NOW() - INTERVAL 15 MINUTE)"); $q->execute($p); return (int)$q->fetchColumn(); };
  if ($conta('ip = ? AND usuario = ?', [$ip, $usuario]) >= 5 || $conta('ip = ?', [$ip]) >= 30 || $conta('usuario = ?', [$usuario]) >= 60)
    responder(429, ['erro' => 'muitas tentativas. Aguarde 15 minutos e tente de novo.']);

  $q = $pdo->prepare('SELECT id, senha_hash, perfil, ativo FROM usuarios WHERE usuario = ?'); $q->execute([$usuario]);
  $u = $q->fetch();
  // Compara sempre um hash, existindo o usuário ou não, para o tempo de resposta não revelar quem existe.
  $hash = $u ? $u['senha_hash'] : '$2y$10$usesomesillystringforsalt.0123456789abcdefghijklmnopqrstu';
  $ok = password_verify($senha, $hash) && $u && (int)$u['ativo'] === 1 && ($perfil === '' || $perfil === $u['perfil']);
  if (!$ok) {
    $pdo->prepare('INSERT INTO login_falhas (ip, usuario, quando) VALUES (?, ?, NOW())')->execute([$ip, substr($usuario, 0, 32)]);
    usleep(600000);
    responder(401, ['erro' => 'Usuário, senha ou perfil incorretos.']);
  }
  iniciar_sessao(); session_regenerate_id(true);
  $_SESSION['uid'] = (int)$u['id']; $_SESSION['ultimo'] = time(); $_SESSION['sv'] = impressao_senha($u['senha_hash']);
  $pdo->prepare('UPDATE usuarios SET ultimo_acesso = NOW() WHERE id = ?')->execute([$u['id']]);
  $pdo->prepare('DELETE FROM login_falhas WHERE usuario = ? AND ip = ?')->execute([$usuario, $ip]);
  responder(200, ['ok' => true, 'usuario' => usuario_logado($pdo)]);
}

if ($acao === 'sair' && $metodo === 'POST') {
  iniciar_sessao(); $_SESSION = [];
  if (ini_get('session.use_cookies')) { $p = session_get_cookie_params(); setcookie(session_name(), '', time() - 3600, $p['path'], '', (bool)$p['secure'], true); }
  session_destroy();
  responder(200, ['ok' => true]);
}

// Primeiro acesso: só vale com a tabela vazia e exige a chave de envio (a mesma do config.php), para ninguém tomar o painel.
if ($acao === 'configurar' && $metodo === 'POST') {
  if (total_usuarios($pdo) > 0) responder(409, ['erro' => 'o painel já foi configurado']);
  $chave = (string)($corpo['chave'] ?? '');
  if (!isset($cfg['ingest_token']) || !hash_equals((string)$cfg['ingest_token'], $chave)) { usleep(800000); responder(403, ['erro' => 'chave de envio incorreta']); }
  [$nome, $usuario, $senha] = validar_novo($corpo + ['perfil' => 'admin'], $PERFIS);
  $pdo->prepare('INSERT INTO usuarios (usuario, nome, perfil, senha_hash, ativo, criado_em) VALUES (?, ?, ?, ?, 1, NOW())')
      ->execute([$usuario, $nome, 'admin', password_hash($senha, PASSWORD_DEFAULT)]);
  responder(200, ['ok' => true]);
}

// ---- Daqui para baixo, só administrador logado ----
$adm = exigir_login($pdo, ['admin']);

if ($acao === 'usuarios' && $metodo === 'GET') {
  $l = $pdo->query('SELECT id, usuario, nome, perfil, ativo, criado_em, ultimo_acesso FROM usuarios ORDER BY perfil, nome')->fetchAll();
  foreach ($l as &$r) { $r['id'] = (int)$r['id']; $r['ativo'] = (bool)$r['ativo']; }
  responder(200, ['usuarios' => $l, 'eu' => $adm['id']]);
}

if ($acao === 'criar' && $metodo === 'POST') {
  [$nome, $usuario, $senha, $perfil] = validar_novo($corpo, $PERFIS);
  $q = $pdo->prepare('SELECT 1 FROM usuarios WHERE usuario = ?'); $q->execute([$usuario]);
  if ($q->fetch()) responder(409, ['erro' => 'esse usuário já existe']);
  $pdo->prepare('INSERT INTO usuarios (usuario, nome, perfil, senha_hash, ativo, criado_em) VALUES (?, ?, ?, ?, 1, NOW())')
      ->execute([$usuario, $nome, $perfil, password_hash($senha, PASSWORD_DEFAULT)]);
  responder(200, ['ok' => true]);
}

if ($acao === 'alterar' && $metodo === 'POST') {
  $id = (int)($corpo['id'] ?? 0);
  $q = $pdo->prepare('SELECT id, nome, perfil, ativo FROM usuarios WHERE id = ?'); $q->execute([$id]);
  $alvo = $q->fetch();
  if (!$alvo) responder(404, ['erro' => 'usuário não encontrado']);
  $ehEu = $id === $adm['id'];
  $nome = array_key_exists('nome', $corpo) ? texto($corpo, 'nome') : $alvo['nome'];
  $perfil = array_key_exists('perfil', $corpo) ? texto($corpo, 'perfil') : $alvo['perfil'];
  $ativo = array_key_exists('ativo', $corpo) ? (int)(bool)$corpo['ativo'] : (int)$alvo['ativo'];
  if (mb_strlen($nome) < 2 || mb_strlen($nome) > 80) responder(422, ['erro' => 'nome inválido']);
  if (!in_array($perfil, $PERFIS, true)) responder(422, ['erro' => 'perfil inválido']);
  if ($ehEu && ($perfil !== 'admin' || $ativo !== 1)) responder(409, ['erro' => 'você não pode tirar o próprio acesso de administrador']);
  $sql = 'UPDATE usuarios SET nome = ?, perfil = ?, ativo = ?'; $par = [$nome, $perfil, $ativo];
  $senha = (string)($corpo['senha'] ?? '');
  if ($senha !== '') {
    if (strlen($senha) < 8 || strlen($senha) > 100) responder(422, ['erro' => 'a senha precisa ter de 8 a 100 caracteres']);
    $novoHash = password_hash($senha, PASSWORD_DEFAULT);
    $sql .= ', senha_hash = ?'; $par[] = $novoHash;
  }
  $par[] = $id;
  $pdo->prepare($sql . ' WHERE id = ?')->execute($par);
  if ($ehEu && isset($novoHash)) $_SESSION['sv'] = impressao_senha($novoHash); // o próprio admin continua logado; os outros caem
  responder(200, ['ok' => true]);
}

if ($acao === 'excluir' && $metodo === 'POST') {
  $id = (int)($corpo['id'] ?? 0);
  if ($id === $adm['id']) responder(409, ['erro' => 'você não pode excluir a si mesmo']);
  $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
  responder(200, ['ok' => true]);
}

responder(404, ['erro' => 'ação desconhecida']);
