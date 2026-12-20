<?php
// Copie este arquivo para config.php (no servidor) e preencha. NUNCA suba o config.php para outro lugar.
// Os dados do banco estão no hPanel: Bancos de dados > Bancos de dados MySQL.
return [
  'db_host' => 'localhost',
  'db_name' => 'u000000000_smart',
  'db_user' => 'u000000000_smart',
  'db_pass' => 'COLE_A_SENHA_DO_BANCO_AQUI',
  // Mesma chave que está no arquivo .env da skill (PAINEL_TOKEN). Quem não tem a chave não consegue gravar.
  'ingest_token' => 'COLE_A_CHAVE_DE_ENVIO_AQUI',
  // Hiper (entregas). Prefira um usuario so de leitura. Filial e opcional.
  'hiper_base_url' => '',
  'hiper_api_url' => 'https://api.hiper.com.br',
  'hiper_usuario' => '',
  'hiper_senha' => '',
  'hiper_id_filial' => '',
  // Codigo da situacao "Entregue" no Hiper (9 = Entregue; 8 = Enviado).
  'hiper_situacao_entregue' => 9,
  // Robo de atualizacao (api/robo_cron.php, cron do hPanel a cada minuto). Comeca DESLIGADO: rode antes `php robo_cron.php --simular`.
  'robo_ativo' => false,
  'robo_horarios' => ['00:00', '07:00'],
];
