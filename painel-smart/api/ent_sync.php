<?php
// Sincronização das entregas com o Hiper: traz pedidos novos dos carros, atualiza os existentes,
// reenvia baixas pendentes e limpa fotos antigas. Usada por ent_cron.php e pelo botão "Sincronizar agora".
declare(strict_types=1);
require_once __DIR__ . '/hiper.php'; // também fixa o fuso America/Sao_Paulo

const ENT_DIAS_SYNC = 30;
const ENT_DIAS_FOTO = 90;

function ent_historico(PDO $pdo, string $pedido, ?int $usuarioId, string $acao, string $detalhe = ''): void {
  $pdo->prepare('INSERT INTO ent_historico (pedido, usuario_id, em, acao, detalhe) VALUES (?, ?, NOW(), ?, ?)')
    ->execute([$pedido, $usuarioId, $acao, mb_substr($detalhe, 0, 255)]);
}

// dataDeCadastro do Hiper (com ou sem fuso) -> 'AAAA-MM-DD HH:MM:SS' no horário local; vazio/inválido vira agora.
function ent_data_local(string $s): string {
  try { return (new DateTimeImmutable($s !== '' ? $s : 'now'))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'); }
  catch (Throwable $e) { return date('Y-m-d H:i:s'); }
}

function ent_sincronizar(PDO $pdo): array {
  $r = ['novos' => 0, 'atualizados' => 0, 'baixas_reenviadas' => 0, 'erro' => null];
  $trava = $pdo->query("SELECT GET_LOCK('ent_sync', 0)")->fetchColumn();
  if ((int)$trava !== 1) { $r['erro'] = 'sincronização já em andamento'; return $r; }
  try {
    $erros = [];
    $falha = function (Throwable $e) use (&$erros) { $erros[] = mb_substr($e->getMessage(), 0, 200); };

    // idHiper do carro -> id local
    $carros = [];
    foreach ($pdo->query('SELECT id, id_hiper FROM ent_carros WHERE id_hiper IS NOT NULL') as $c) $carros[(string)$c['id_hiper']] = (int)$c['id'];

    try {
      $lista = hiper_listar_pedidos($pdo, date('Y-m-d', strtotime('-' . ENT_DIAS_SYNC . ' days')), date('Y-m-d'));
      $existentes = [];
      foreach ($pdo->query('SELECT id_hiper, carro_hiper FROM ent_pedidos') as $e) $existentes[(string)$e['id_hiper']] = $e['carro_hiper'];
      // Pedidos ainda aguardando e sem contato: tenta completar (no máx. 20 por rodada).
      $vazios = array_flip($pdo->query("SELECT id_hiper FROM ent_pedidos WHERE status = 'aguardando' AND telefone = '' AND endereco = ''")->fetchAll(PDO::FETCH_COLUMN));
      $completados = 0;
      $comp = $pdo->prepare("UPDATE ent_pedidos SET telefone = ?, endereco = ?, bairro = ?, cidade = ? WHERE id_hiper = ? AND status = 'aguardando' AND telefone = '' AND endereco = ''");
      $upd = $pdo->prepare('UPDATE ent_pedidos SET situacao_hiper = ?, carro_hiper = ?, valor = ?, cliente = ? WHERE id_hiper = ?');
      $ins = $pdo->prepare('INSERT INTO ent_pedidos (id_hiper, codigo, emissao, cliente, telefone, endereco, bairro, cidade, valor, vendedor,
        situacao_hiper, carro_hiper, carro_id, data_entrega, status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?, \'aguardando\')');

      foreach ($lista as $p) {
        $id = (string)($p['id'] ?? '');
        if ($id === '' || strlen($id) > 40) continue;
        $transp = (string)($p['idClienteTransportadora'] ?? '');
        $carroHiper = isset($carros[$transp]) ? $transp : null;
        $valor = (float)($p['valor'] ?? 0);
        $cliente = mb_substr((string)($p['nomeDoCliente'] ?? ''), 0, 160);
        $situacao = isset($p['situacao']) && is_numeric($p['situacao']) ? (int)$p['situacao'] : null;
        try {
          if (array_key_exists($id, $existentes)) {
            // Existente: só campos vindos do Hiper; carro_id/status locais ficam como estão.
            $upd->execute([$situacao, $carroHiper, $valor, $cliente, $id]);
            if (isset($vazios[$id]) && $completados < 20 && trim((string)($p['idClienteHiperOnline'] ?? '')) !== '') {
              $completados++;
              try {
                $d = hiper_contato_cliente($pdo, (string)$p['idClienteHiperOnline']);
                if (implode('', $d) !== '') $comp->execute([$d['telefone'], $d['endereco'], $d['bairro'], $d['cidade'], $id]);
              } catch (Throwable $e) { $falha($e); }
            }
            $r['atualizados']++;
            if ($carroHiper === null && $existentes[$id] !== null) ent_historico($pdo, $id, null, 'carro_removido_hiper', "transportadora $transp");
            $existentes[$id] = $carroHiper;
            continue;
          }
          if ($carroHiper === null) continue;
          // Novo: busca o contato uma vez; se falhar, grava com contato vazio (completado depois) e avisa no retorno.
          $d = ['telefone' => '', 'endereco' => '', 'bairro' => '', 'cidade' => ''];
          try { $d = hiper_contato_cliente($pdo, (string)($p['idClienteHiperOnline'] ?? '')); } catch (Throwable $e) { $falha($e); }
          $cad = ent_data_local((string)($p['dataDeCadastro'] ?? ''));
          $data = substr($cad, 0, 10);
          $ins->execute([$id, mb_substr((string)($p['codigo'] ?? ''), 0, 20), $cad, $cliente,
            mb_substr($d['telefone'], 0, 40), mb_substr($d['endereco'], 0, 255), mb_substr($d['bairro'], 0, 100), mb_substr($d['cidade'], 0, 100),
            $valor, mb_substr((string)($p['nomeDoVendedor'] ?? ''), 0, 100), $situacao, $carroHiper, $carros[$carroHiper], $data]);
          ent_historico($pdo, $id, null, 'importado', 'novo pedido do Hiper');
          $existentes[$id] = $carroHiper;
          $r['novos']++;
        } catch (Throwable $e) { $falha($e); }
      }
    } catch (Throwable $e) { $falha($e); }

    // Reenvio de baixas que não chegaram ao Hiper (POST real: só aqui, para quem já foi marcado entregue no painel).
    try {
      $q = $pdo->query("SELECT id_hiper FROM ent_pedidos WHERE status = 'entregue' AND (baixa_hiper = 'erro' OR (baixa_hiper = 'pendente' AND atualizado_em < NOW() - INTERVAL 2 MINUTE)) LIMIT 50");
      $ok = $pdo->prepare("UPDATE ent_pedidos SET baixa_hiper = 'ok', baixa_erro = NULL WHERE id_hiper = ?");
      $ko = $pdo->prepare("UPDATE ent_pedidos SET baixa_hiper = 'erro', baixa_erro = ? WHERE id_hiper = ?");
      foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
        try {
          hiper_marcar_entregue($pdo, (string)$id);
          $ok->execute([$id]);
          ent_historico($pdo, (string)$id, null, 'baixa_hiper_ok', 'reenvio');
          $r['baixas_reenviadas']++;
        } catch (Throwable $e) {
          $ko->execute([hiper_msg_erro($e), $id]);
          $falha($e);
        }
      }
    } catch (Throwable $e) { $falha($e); }

    // Fotos com mais de 90 dias: apaga o arquivo e zera a coluna.
    try {
      $q = $pdo->prepare('SELECT id_hiper, foto FROM ent_pedidos WHERE foto IS NOT NULL AND COALESCE(entregue_em, atualizado_em) < DATE_SUB(NOW(), INTERVAL ' . ENT_DIAS_FOTO . ' DAY)');
      $q->execute();
      $zera = $pdo->prepare('UPDATE ent_pedidos SET foto = NULL WHERE id_hiper = ?');
      foreach ($q->fetchAll() as $f) {
        $arq = __DIR__ . '/fotos/' . basename((string)$f['foto']);
        if (is_file($arq) && !@unlink($arq)) continue; // não conseguiu apagar: mantém a coluna e tenta depois
        $zera->execute([$f['id_hiper']]);
      }
    } catch (Throwable $e) { $falha($e); }

    if ($erros) $r['erro'] = implode(' | ', array_slice(array_unique($erros), 0, 3));
    return $r;
  } finally {
    $pdo->query("SELECT RELEASE_LOCK('ent_sync')")->fetchColumn();
  }
}
