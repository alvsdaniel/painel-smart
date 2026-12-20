<?php
declare(strict_types=1);

function config(): array {
  $arq = getenv('PAINEL_CONFIG') ?: __DIR__ . '/config.php'; // PAINEL_CONFIG aponta para outro config nos testes
  if (!is_file($arq)) { responder(500, ['erro' => 'config.php não existe no servidor']); }
  return require $arq;
}

function responder(int $codigo, array $corpo): void {
  http_response_code($codigo);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($corpo, JSON_UNESCAPED_UNICODE);
  exit;
}

function conectar(array $c): PDO {
  try {
    return new PDO("mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4", $c['db_user'], $c['db_pass'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '-03:00'", // NOW() em horário de Brasília (sem horário de verão)
    ]);
  } catch (Throwable $e) {
    responder(500, ['erro' => 'sem conexão com o banco']); // não vaza usuário nem senha
  }
}
