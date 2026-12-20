<?php
// Cliente do Hiper (Smart). Login por cookies em /Home/Login; JWT do microsserviço de pedidos e token Basic da API antiga
// saem do HTML servido logado. Sessão em cache na tabela meta (30 min), nunca devolvida ao navegador.
// As mensagens de erro nunca levam token, senha nem cookies.
declare(strict_types=1);
date_default_timezone_set('America/Sao_Paulo'); // datas de entrega são do dia local, não UTC

const HIPER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36';
const HIPER_TTL = 1800;

// Requisição crua. $cookies é lido e atualizado com os Set-Cookie recebidos. Devolve [status, corpo]; erro de rede vira exceção.
function hiper_http(string $metodo, string $url, array $hdr = [], ?string $corpo = null, array &$cookies = []): array {
  $jar = implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies));
  if ($jar !== '') $hdr[] = "Cookie: $jar";
  $hdr[] = 'User-Agent: ' . HIPER_UA;
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_HTTPHEADER => $hdr,
    CURLOPT_HEADERFUNCTION => function ($ch, $linha) use (&$cookies) {
      if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $linha, $m)) $cookies[trim($m[1])] = trim($m[2]);
      return strlen($linha);
    }]);
  if ($corpo !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $corpo);
  $txt = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $erro = $txt === false ? curl_error($ch) : null;
  curl_close($ch);
  if ($erro !== null) throw new RuntimeException('Hiper: falha de rede');
  return [$status, $txt];
}

function hiper_login(array $c): array {
  $base = rtrim((string)($c['hiper_base_url'] ?? ''), '/');
  if ($base === '' || empty($c['hiper_usuario']) || empty($c['hiper_senha'])) {
    throw new RuntimeException('Hiper: preencha hiper_base_url, hiper_usuario e hiper_senha no config.php');
  }
  $cookies = [];
  hiper_http('GET', "$base/Home/Login", [], null, $cookies);
  $payload = [
    'Autenticacao2FA' => false, 'EnderecoDeEmail2FA' => '', 'Codigo2FA' => '', 'Erro2FA' => '', 'TemPenalidade2FA' => false,
    'MostrarAvisoContaDigital2FA' => false, 'DataDeCorteContaDigital2FA' => '', 'ContaBloqueada' => false, 'ContaCancelada' => false,
    'ContaExpirada' => false, 'Email' => $c['hiper_usuario'], 'Password' => $c['hiper_senha'], 'RememberMe' => false, 'SucessoNoLogin' => false,
    'UrlRedirecionamento' => '', 'UsuarioInvalido' => false, 'SenhaInvalida' => false, 'Dominio' => explode('.', (string)parse_url($base, PHP_URL_HOST))[0],
    'UsuarioBloqueado' => false, 'Latitude' => 0, 'Longitude' => 0, 'UsuarioJaConectado' => false, 'IgnorarSessionId' => true,
  ];
  [, $txt] = hiper_http('POST', "$base/Home/Login", ['Content-Type: application/json', 'Accept: application/json, text/plain, */*',
    "Origin: $base", "Referer: $base/"], json_encode($payload), $cookies);
  $j = json_decode($txt, true);
  if (empty($j['SucessoNoLogin'])) {
    $motivo = !is_array($j) ? 'resposta fora do formato' : (!empty($j['Autenticacao2FA']) || !empty($j['EnderecoDeEmail2FA']) ? 'Hiper pediu 2FA'
      : (!empty($j['UsuarioInvalido']) || !empty($j['SenhaInvalida']) ? 'usuario ou senha invalidos'
      : (!empty($j['ContaBloqueada']) || !empty($j['UsuarioBloqueado']) ? 'conta bloqueada' : 'login nao concluido')));
    throw new RuntimeException("Hiper: login falhou ($motivo)");
  }

  // JWT e URL do microsserviço de pedidos vêm num <script> com localStorage.setItem(...) na listagem logada.
  [, $html] = hiper_http('GET', "$base/vendas/pedido-de-venda/listagem", [], null, $cookies);
  $ls = fn(string $k) => preg_match('/setItem\(\s*[\'"]hiper-microfrontend-pedidodevenda-' . preg_quote($k, '/') . '[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $html, $m) ? $m[1] : '';
  $ms = rtrim($ls('microservice-base-url'), '/');
  $jwt = $ls('api-token');
  // O JWT só vai para um host do Hiper por https: a página não pode redirecionar o token para fora.
  $h = parse_url($ms);
  if (($h['scheme'] ?? '') !== 'https' || !preg_match('/(^|\.)hiper\.com\.br$/i', (string)($h['host'] ?? ''))) throw new RuntimeException('Hiper: base-url do microsservico invalida');
  if ($ms === '' || $jwt === '') throw new RuntimeException('Hiper: base-url ou token nao encontrados na pagina de pedidos');

  // Token Basic da API antiga (endereço/telefone do cliente); vazio se a página mudar, e só falha quando for usado.
  [, $html] = hiper_http('GET', "$base/resumo", [], null, $cookies);
  $basic = preg_match('/Authorization["\']\s*:\s*[\'"]Basic\s+([A-Za-z0-9+\/=]+)[\'"]/', $html, $m) ? $m[1] : '';

  return ['ms' => $ms, 'jwt' => $jwt, 'basic' => $basic, 'cookies' => $cookies];
}

function hiper_sessao(PDO $pdo, bool $renovar = false): array {
  if (!$renovar) {
    $s = $pdo->prepare("SELECT valor FROM meta WHERE chave = 'hiper_sessao'");
    $s->execute();
    $c = json_decode((string)$s->fetchColumn(), true);
    if (is_array($c) && ($c['ate'] ?? 0) > time() && !empty($c['sessao']['jwt'])) return $c['sessao'];
  }
  $sessao = hiper_login(config());
  $pdo->prepare('INSERT INTO meta (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')
    ->execute(['hiper_sessao', json_encode(['ate' => time() + HIPER_TTL, 'sessao' => $sessao])]);
  return $sessao;
}

// Chamada autenticada ($auth: 'jwt' = Bearer no microsserviço, 'basic' = API antiga). Em 401/403 renova a sessão uma vez.
function hiper_chamar(PDO $pdo, string $metodo, string $caminhoOuUrl, string $auth, array $query = [], ?string $corpo = null): array {
  $c = config();
  $base = rtrim((string)($c['hiper_base_url'] ?? ''), '/');
  for ($tentativa = 0; $tentativa < 2; $tentativa++) {
    $s = hiper_sessao($pdo, $tentativa > 0);
    if ($auth === 'basic') {
      if ($s['basic'] === '') throw new RuntimeException('Hiper: token da API antiga nao encontrado em /resumo');
      $url = $caminhoOuUrl;
      $hdr = ["Authorization: Basic {$s['basic']}", 'Accept: */*', "Origin: $base", "Referer: $base/"];
    } else {
      $url = $s['ms'] . $caminhoOuUrl;
      $hdr = ["Authorization: Bearer {$s['jwt']}", 'Accept: application/json'];
    }
    if ($query) $url .= '?' . http_build_query($query);
    if ($corpo !== null) $hdr[] = 'Content-Type: application/json';
    $cookies = $s['cookies'];
    [$status, $txt] = hiper_http($metodo, $url, $hdr, $corpo, $cookies);
    if (($status === 401 || $status === 403) && $tentativa === 0) continue;
    if ($status < 200 || $status >= 300) {
      throw new RuntimeException("Hiper: HTTP $status em $metodo " . preg_replace('#/cliente/[A-Za-z0-9-]+#', '/cliente/*', (string)parse_url($url, PHP_URL_PATH)));
    }
    $j = json_decode($txt, true);
    return is_array($j) ? $j : [];
  }
  throw new RuntimeException('Hiper: sessao recusada');
}

function hiper_get(PDO $pdo, string $caminho, array $query = []): array {
  return hiper_chamar($pdo, 'GET', $caminho, 'jwt', $query);
}

// $de e $ate em AAAA-MM-DD (data de emissão). Devolve todos os pedidos, no máximo 40 páginas.
function hiper_listar_pedidos(PDO $pdo, string $de, string $ate): array {
  $todos = [];
  for ($p = 1; $p <= 40; $p++) {
    $r = hiper_get($pdo, '/v1/listagem-pedidos-de-venda/listagem', ['orderByDesc' => 'true', 'orderBy' => '', 'page' => $p,
      'dataDeEmissaoInicial' => $de, 'dataDeEmissaoFinal' => $ate]);
    $d = $r['data'] ?? [];
    $lista = array_values(array_filter($d['list'] ?? [], 'is_array'));
    array_push($todos, ...$lista);
    if (!$lista || !empty($d['done'])) break;
    $tp = (int)($d['totalPages'] ?? 0);
    if ($tp > 0 && $p >= $tp) break; // totalPages só como limite extra
  }
  return $todos;
}

// Endereço e telefone vêm do cadastro do cliente na API antiga (o detalhe do pedido não traz).
function hiper_contato_cliente(PDO $pdo, string $idCliente): array {
  if (!preg_match('/^[A-Za-z0-9-]+$/', $idCliente)) throw new RuntimeException('Hiper: id de cliente invalido');
  $c = config();
  $api = rtrim((string)($c['hiper_api_url'] ?? 'https://api.hiper.com.br'), '/');
  $r = hiper_chamar($pdo, 'GET', "$api/cliente/$idCliente", 'basic');
  $r = is_array($r['dados'] ?? null) ? $r['dados'] : $r;
  $t = fn(string $k) => trim((string)($r[$k] ?? ''));
  $fone = fn(string $p) => $t($p . 'Numero') === '' ? '' : trim($t($p . 'Ddd') . $t($p . 'Numero'));
  $rua = $t('logradouro');
  if ($rua !== '' && $t('enderecoNumero') !== '') $rua .= ', ' . $t('enderecoNumero');
  if ($rua !== '' && $t('complemento') !== '') $rua .= ' - ' . $t('complemento');
  return [
    'telefone' => $fone('fonePrincipal') ?: $fone('foneSecundario'),
    'endereco' => $rua,
    'bairro' => $t('bairro'),
    'cidade' => $t('nomeCidade') . ($t('siglaUf') !== '' && $t('nomeCidade') !== '' ? '/' . $t('siglaUf') : ''),
  ];
}

// Texto seguro para gravar/mostrar: só a RuntimeException do hiper.php (sem segredos) vai com mensagem; o resto (PDO etc.) fica genérico.
function hiper_msg_erro(Throwable $e): string {
  return get_class($e) === 'RuntimeException' ? mb_substr($e->getMessage(), 0, 200) : 'erro interno ao enviar a baixa';
}

// Muda a situação do pedido no Hiper (padrão 9 = Entregue). Lança RuntimeException se o Hiper não responder 2xx.
function hiper_marcar_entregue(PDO $pdo, string $idPedido): void {
  $situacao = (int)(config()['hiper_situacao_entregue'] ?? 9);
  hiper_chamar($pdo, 'POST', '/v1/atualizar-situacao-pedido-de-venda', 'jwt', [], json_encode([
    'selecao' => ['modoSelecao' => 0, 'pedidosIds' => [$idPedido], 'filtro' => null, 'idsExcluidos' => null],
    'situacao' => $situacao]));
}
