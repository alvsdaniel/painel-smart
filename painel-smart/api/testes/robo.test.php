<?php
// Testes das regras puras do robô. Rodar: php testes/robo.test.php (sai com código 1 se algo falhar). Não precisa de banco.
declare(strict_types=1);
require __DIR__ . '/../robo_regras.php';

$total = 0; $falhas = 0;
function ok($cond, string $nome): void {
  global $total, $falhas; $total++;
  if (!$cond) { $falhas++; echo "FALHOU: $nome\n"; }
}
function igual($esperado, $obtido, string $nome): void {
  ok($esperado === $obtido, $nome . ($esperado === $obtido ? '' : ' (esperado ' . json_encode($esperado) . ', veio ' . json_encode($obtido) . ')'));
}
function lanca(callable $f, string $msg): bool { try { $f(); } catch (Throwable $e) { return str_contains($e->getMessage(), $msg); } return false; }
$sp = new DateTimeZone('America/Sao_Paulo');
$t = fn(string $s) => new DateTimeImmutable($s, $sp);

// ---- robo_espera ----
igual([1, 5, 15, 15, 15], [robo_espera(1), robo_espera(2), robo_espera(3), robo_espera(4), robo_espera(9)], 'espera 1/5/15 min');
igual(1, robo_espera(0), 'espera n=0 vira 1 min');

// ---- robo_slot_devido ----
igual('2026-12-06 00:00', robo_slot_devido($t('2026-12-06 00:00:30'), []), 'slot 00:00 logo depois da meia-noite');
igual('2026-12-06 07:00', robo_slot_devido($t('2026-12-06 07:00:00'), ['2026-12-06 00:00']), 'slot 07:00 no minuto exato');
igual('2026-12-06 00:00', robo_slot_devido($t('2026-12-06 03:30:00'), []), 'entre os horarios vale o 00:00');
igual(null, robo_slot_devido($t('2026-12-06 03:30:00'), ['2026-12-06 00:00']), 'slot ja usado nao repete');
igual(null, robo_slot_devido($t('2026-12-06 06:59:00'), ['2026-12-06 00:00']), '06:59 com 00:00 usado: nada (07:00 ainda nao chegou)');
igual('2026-12-06 00:00', robo_slot_devido($t('2026-12-06 05:59:59'), []), 'atraso de ticks: 5h59 depois ainda vale');
igual(null, robo_slot_devido($t('2026-12-06 06:00:00'), []), 'exatos 6 h depois nao vale mais');
igual('2026-12-06 07:00', robo_slot_devido($t('2026-12-06 07:40:00'), ['2026-12-06 00:00']), 'tick atrasado 40 min ainda pega o 07:00');
igual(null, robo_slot_devido($t('2026-12-06 14:00:00'), []), 'depois de 6 h do ultimo horario: nada');
igual(null, robo_slot_devido($t('2026-12-06 23:59:00'), []), 'virada de dia: 07:00 de hoje com 17 h nao vale');
igual('2026-12-06 07:00', robo_slot_devido($t('2026-12-06 07:05:00'), ['2026-12-05 07:00']), 'slot de ontem usado nao bloqueia hoje');
igual('2026-12-05 23:00', robo_slot_devido($t('2026-12-06 01:00:00'), [], ['07:00', '23:00']), 'virada de dia olha o horario de ontem');
igual('2026-12-06T07:00', robo_proximo_horario($t('2026-12-06 03:00:00')), 'proximo horario no mesmo dia');
igual('2026-12-07T00:00', robo_proximo_horario($t('2026-12-06 07:00:00')), 'proximo horario vira o dia (07:00 exato ja passou)');

// ---- robo_classificar (mensagens reais do hiper.php) ----
$c = fn(string $m) => robo_classificar(new RuntimeException($m))['classe'];
igual('login_permanente', $c('Hiper: login falhou (usuario ou senha invalidos)'), 'senha invalida');
igual('login_permanente', $c('Hiper: login falhou (conta bloqueada)'), 'conta bloqueada');
igual('login_permanente', $c('Hiper: login falhou (Hiper pediu 2FA)'), '2FA');
igual('login_permanente', $c('Hiper: preencha hiper_base_url, hiper_usuario e hiper_senha no config.php'), 'config incompleto');
igual('login_ambiguo', $c('Hiper: login falhou (login nao concluido)'), 'login nao concluido');
igual('login_ambiguo', $c('Hiper: login falhou (resposta fora do formato)'), 'resposta fora do formato');
igual('passageira', $c('Hiper: falha de rede'), 'rede');
igual('passageira', $c('Hiper: HTTP 500 em GET /relatorios/89/1'), 'HTTP 500');
igual('passageira', $c('Hiper: HTTP 503 em PUT /relatorios/aplicar'), 'HTTP 503');
igual('passageira', $c('Hiper: base-url ou token nao encontrados na pagina de pedidos'), 'pagina mudou');
igual('passageira', $c('Hiper: relatorio truncado (10 de 20 linhas)'), 'truncado');
igual('passageira', $c('Hiper: relatorio sem linhas'), 'sem linhas');
foreach ([400, 401, 403, 404] as $h) igual('relatorio_permanente', $c("Hiper: HTTP $h em GET /relatorios/93/1"), "HTTP $h");
igual('relatorio_permanente', $c('Hiper: relatorio diferente do esperado (#89)'), 'nome diferente');
igual('relatorio_permanente', $c('Hiper: coluna ausente no relatorio (data_venda)'), 'coluna ausente');
igual(['classe' => 'passageira', 'msg' => 'erro interno'], robo_classificar(new LogicException('segredo senha=123')), 'nao-RuntimeException vira erro interno sem vazar texto');
igual('erro interno', robo_classificar(new PDOException('SQLSTATE senha'))['msg'], 'PDOException nao vaza mensagem');
igual('passageira', robo_classificar(new PDOException('x'))['classe'], 'PDOException e passageira');

// ---- robo_conexao_morta ----
$pe = function (string $m, $info) { $e = new PDOException($m); $e->errorInfo = $info; return $e; };
ok(robo_conexao_morta($pe('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', ['HY000', 2006, 'MySQL server has gone away'])), 'conexao morta: 2006');
ok(robo_conexao_morta($pe('x', ['HY000', 2013, 'Lost connection to MySQL server during query'])), 'conexao morta: 2013');
ok(robo_conexao_morta($pe('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', null)), 'conexao morta: so pela mensagem');
ok(!robo_conexao_morta($pe('Duplicate entry', ['23000', 1062, 'Duplicate'])), 'duplicata nao e conexao morta');
ok(!robo_conexao_morta(new RuntimeException('MySQL server has gone away')), 'so PDOException conta');

// ---- robo_validar: faturamento ----
$antes = ['linhas' => 500, 'soma' => 100000.0];
$fat = fn(float $soma, array $blocos = [300, 300], int $linhas = 600) => ['linhas' => $linhas, 'soma' => $soma, 'blocos' => $blocos];
ok(!robo_validar('faturamento', $fat(79900.0), $antes)['ok'], 'fat 79,9% rejeita');
ok(robo_validar('faturamento', $fat(80000.0), $antes)['ok'], 'fat 80% passa');
ok(robo_validar('faturamento', $fat(125000.0), $antes)['ok'], 'fat 125% passa');
ok(!robo_validar('faturamento', $fat(125100.0), $antes)['ok'], 'fat 125,1% rejeita');
ok(!robo_validar('faturamento', $fat(100000.0, [300, 300], 0), $antes)['ok'], 'fat vazio rejeita');
ok(!robo_validar('faturamento', $fat(100000.0, [600, 0]), $antes)['ok'], 'fat com bloco vazio rejeita');
ok(str_contains(robo_validar('faturamento', $fat(50000.0), $antes)['motivo'], '50%'), 'motivo cita a porcentagem');
ok(robo_validar('faturamento', $fat(10.0), ['linhas' => 500, 'soma' => 900.0])['ok'], 'antes com soma < R$1000: pula a queda');
ok(robo_validar('faturamento', $fat(10.0), ['linhas' => 49, 'soma' => 90000.0])['ok'], 'antes com < 50 linhas: pula a queda');
ok(robo_validar('faturamento', $fat(10.0), ['linhas' => 0, 'soma' => 0.0])['ok'], 'banco vazio: so o minimo absoluto');
ok(!robo_validar('faturamento', $fat(0.0, [300, 300], 0), ['linhas' => 0, 'soma' => 0.0])['ok'], 'banco vazio e novo vazio: rejeita (minimo absoluto)');
ok(!robo_validar('faturamento', $fat(10.0, [10, 0]), ['linhas' => 0, 'soma' => 0.0])['ok'], 'antes pequeno ainda rejeita bloco vazio');

// ---- banco defasado: compara so o trecho que o banco tem; pula a alta, mantem a queda ----
$def = $antes + ['defasado' => true];
ok(robo_validar('faturamento', ['linhas' => 600, 'soma' => 168402.95, 'soma_trecho' => 107000.0, 'blocos' => [300, 300]], ['linhas' => 84, 'soma' => 107356.07, 'defasado' => true, 'max_data' => '2026-11-07', 'dias' => 33])['ok'], 'banco defasado: caso real da Hostinger passa (trecho ~100%)');
ok(!robo_validar('faturamento', ['linhas' => 600, 'soma' => 168402.95, 'soma_trecho' => 107356.07 * 1.569, 'blocos' => [300, 300]], ['linhas' => 84, 'soma' => 107356.07])['ok'], 'banco em dia: 156,9% (duplicacao) rejeita');
ok(robo_validar('faturamento', ['linhas' => 600, 'soma' => 300000.0, 'soma_trecho' => 300000.0, 'blocos' => [300, 300]], $def)['ok'], 'banco defasado: alta nao rejeita');
ok(!robo_validar('faturamento', ['linhas' => 600, 'soma' => 100000.0, 'soma_trecho' => 79000.0, 'blocos' => [300, 300]], $def)['ok'], 'banco defasado: queda continua rejeitando');
ok(!robo_validar('faturamento', ['linhas' => 0, 'soma' => 0.0, 'soma_trecho' => 0.0, 'blocos' => [0]], $def)['ok'], 'banco defasado: minimo absoluto continua');
ok(!robo_validar('vendas_diarias', ['linhas' => 100, 'soma' => 100000.0, 'soma_trecho' => 70000.0, 'dias' => 62, 'dias_janela' => 62], $def)['ok'], 'vd defasado: queda no trecho rejeita');
igual([false, true, true, true, true], [robo_banco_defasado(['max_data' => '2026-12-02', 'dias' => 40], '2026-12-05', 61), robo_banco_defasado(['max_data' => '2026-12-01', 'dias' => 40], '2026-12-05', 61),
  robo_banco_defasado(['max_data' => '2026-12-05', 'dias' => 30], '2026-12-05', 61), robo_banco_defasado(['max_data' => null, 'dias' => 0], '2026-12-05', 61), robo_banco_defasado(['max_data' => '2026-11-07', 'dias' => 33], '2026-12-05', 61)], 'definicao de banco defasado (ontem-3, <50% dos dias, vazio)');
$rn = robo_resumo_novo('faturamento', ['fat_1' => ['linhas' => [['data' => '2026-11-07', 'valor' => 10.0], ['data' => '2026-11-20', 'valor' => 5.0]], 'resumo' => []]], '2026-12-06', '2026-11-10');
igual([15.0, 10.0], [$rn['soma'], $rn['soma_trecho']], 'resumo novo: soma ate ontem e soma_trecho ate o ultimo dia do banco');

// ---- vendas_diarias ----
$vd = fn(float $soma, int $dias = 62, int $linhas = 120) => ['linhas' => $linhas, 'soma' => $soma, 'dias' => $dias, 'dias_janela' => 62];
ok(!robo_validar('vendas_diarias', $vd(100000.0, 62, 0), $antes)['ok'], 'vd vazio rejeita');
ok(!robo_validar('vendas_diarias', $vd(100000.0, 24), $antes)['ok'], 'vd 24 de 62 dias (38,7%) rejeita');
ok(robo_validar('vendas_diarias', $vd(100000.0, 25), $antes)['ok'], 'vd 25 de 62 dias (40,3%) passa');
ok(!robo_validar('vendas_diarias', $vd(79900.0), $antes)['ok'], 'vd 79,9% rejeita');
ok(robo_validar('vendas_diarias', $vd(80000.0), $antes)['ok'], 'vd 80% passa');
ok(robo_validar('vendas_diarias', $vd(500000.0), $antes)['ok'], 'vd muito acima nao rejeita (so fat tem teto)');
ok(robo_validar('vendas_diarias', $vd(1.0), ['linhas' => 10, 'soma' => 50000.0])['ok'], 'vd antes pequeno pula queda');
ok(!robo_validar('vendas_diarias', $vd(1.0, 10), ['linhas' => 10, 'soma' => 50000.0])['ok'], 'vd antes pequeno ainda exige 40% dos dias');

// ---- cruzamento ----
igual('ok', robo_cruzar(100000.0, 101000.0), 'cruzar diferenca ~1% ok');
igual('aviso', robo_cruzar(100000.0, 103000.0), 'cruzar ~3% aviso');
igual('aviso', robo_cruzar(100000.0, 110000.0), 'cruzar 9,1% aviso');
igual('rejeita', robo_cruzar(100000.0, 120000.0), 'cruzar 16,7% rejeita');
igual('rejeita', robo_cruzar(100000.0, 111200.0), 'cruzar 10,07% rejeita');
igual('ok', robo_cruzar(0.0, 100.0), 'cruzar sem regua ok');

// ---- produtos ----
ok(!robo_validar('produtos', ['linhas' => 0], ['linhas' => 1000])['ok'], 'produtos vazio rejeita');
ok(!robo_validar('produtos', ['linhas' => 699], ['linhas' => 1000])['ok'], 'produtos 69,9% rejeita');
ok(robo_validar('produtos', ['linhas' => 700], ['linhas' => 1000])['ok'], 'produtos 70% passa');
ok(robo_validar('produtos', ['linhas' => 10], ['linhas' => 99])['ok'], 'banco < 100 produtos: nao compara');
ok(!robo_validar('produtos', ['linhas' => 0], ['linhas' => 0])['ok'], 'produtos vazio rejeita mesmo sem banco');

// ---- vendas_produtos ----
$vpn = fn(array $m) => ['meses' => $m];
$mes = fn(int $l, float $r, bool $f = true) => ['linhas' => $l, 'receita' => $r, 'fechado' => $f];
$vpa = ['meses' => ['2026-10' => ['linhas' => 800, 'receita' => 200000.0], '2026-11' => ['linhas' => 800, 'receita' => 210000.0]]];
ok(robo_validar('vendas_produtos', $vpn(['2026-10' => $mes(800, 160000.0), '2026-11' => $mes(800, 210000.0), '2026-12' => $mes(30, 5000.0, false)]), $vpa)['ok'], 'vp 80% passa; mes corrente sem banco passa');
ok(!robo_validar('vendas_produtos', $vpn(['2026-10' => $mes(800, 159900.0)]), $vpa)['ok'], 'vp 79,95% rejeita');
ok(!robo_validar('vendas_produtos', $vpn(['2026-10' => $mes(0, 0.0)]), $vpa)['ok'], 'vp mes fechado sem linhas rejeita');
ok(robo_validar('vendas_produtos', $vpn(['2026-12' => $mes(0, 0.0, false)]), $vpa)['ok'], 'vp mes corrente vazio e permitido');
ok(!robo_validar('vendas_produtos', $vpn([]), $vpa)['ok'], 'vp sem meses rejeita');
ok(robo_validar('vendas_produtos', $vpn(['2026-10' => $mes(10, 5.0)]), ['meses' => ['2026-10' => ['linhas' => 10, 'receita' => 90000.0]]])['ok'], 'vp banco do mes pequeno: pula queda');

// ---- financeiro ----
ok(!robo_validar('financeiro_pagar', ['linhas' => 0, 'sem_venc' => 0], ['linhas' => 500])['ok'], 'fin vazio rejeita');
ok(!robo_validar('financeiro_pagar', ['linhas' => 449, 'sem_venc' => 0], ['linhas' => 500])['ok'], 'fin 89,8% das linhas rejeita');
ok(robo_validar('financeiro_receber', ['linhas' => 450, 'sem_venc' => 0], ['linhas' => 500])['ok'], 'fin 90% passa');
ok(!robo_validar('financeiro_receber', ['linhas' => 970, 'sem_venc' => 31], ['linhas' => 500])['ok'], 'fin 3,1% sem vencimento rejeita');
ok(robo_validar('financeiro_receber', ['linhas' => 980, 'sem_venc' => 20], ['linhas' => 500])['ok'], 'fin 2% sem vencimento passa');
ok(robo_validar('financeiro_pagar', ['linhas' => 10, 'sem_venc' => 0], ['linhas' => 40])['ok'], 'fin banco < 50 linhas: pula queda');
ok(lanca(fn() => robo_validar('xyz', [], []), 'conjunto desconhecido'), 'conjunto desconhecido lanca');

// ---- robo_validar_forma (6A) ----
$linhaFat = fn(string $d) => ['filial' => 'Loja', 'data_venda' => $d, 'meio_pagamento' => 'Pix', 'valor_meio_pagamento' => 10];
$cols = ['filial', 'data_venda', 'meio_pagamento', 'valor_meio_pagamento'];
ok(lanca(fn() => robo_validar_forma([], $cols, 'data_venda', '2026-10-01', '2026-10-31'), 'sem linhas'), '6A zero linhas lanca');
robo_validar_forma([], $cols, 'data_venda', '2026-10-01', '2026-10-31', true); ok(true, '6A zero linhas com vazio_ok passa');
ok(lanca(fn() => robo_validar_forma([['filial' => 'x']], $cols, null, 'a', 'b'), 'coluna ausente'), '6A coluna ausente lanca');
$cem = array_map(fn($i) => $linhaFat('2026-10-15'), range(1, 100));
robo_validar_forma($cem, $cols, 'data_venda', '2026-10-01', '2026-10-31'); ok(true, '6A 100% validas passa');
$noventaNove = array_merge(array_slice($cem, 0, 99), [$linhaFat('2026-09-30')]);
robo_validar_forma($noventaNove, $cols, 'data_venda', '2026-10-01', '2026-10-31'); ok(true, '6A 99% passa');
$noventaOito = array_merge(array_slice($cem, 0, 98), [$linhaFat('2026-09-30'), $linhaFat('lixo')]);
ok(lanca(fn() => robo_validar_forma($noventaOito, $cols, 'data_venda', '2026-10-01', '2026-10-31'), 'datas invalidas'), '6A 98% rejeita');
ok(lanca(fn() => robo_validar_forma([$linhaFat('2026-02-31')], $cols, 'data_venda', '2026-01-01', '2026-12-31'), 'datas invalidas'), '6A data impossivel rejeita');

// ---- janelas das etapas ----
$e = robo_etapas('2026-12-06');
igual(['fat_1', 'fat_2', 'vd', 'prod', 'vp_0', 'vp_1', 'vp_2', 'fin_pagar', 'fin_receber'], array_keys($e), 'ordem das etapas');
igual(['2026-10-06', '2026-11-05'], [$e['fat_1']['de'], $e['fat_1']['ate']], 'fat_1: 31 dias');
igual(['2026-11-06', '2026-12-06'], [$e['fat_2']['de'], $e['fat_2']['ate']], 'fat_2: 31 dias ate hoje');
igual(['2026-10-06', '2026-12-06'], [$e['vd']['de'], $e['vd']['ate']], 'vd: 62 dias');
igual(['2026-12-01', '2026-12-06'], [$e['prod']['de'], $e['prod']['ate']], 'produtos: dia 1 ate hoje');
igual([['2026-12-01', '2026-12-06', '2026-12'], ['2026-11-01', '2026-11-30', '2026-11'], ['2026-10-01', '2026-10-31', '2026-10']],
  [[$e['vp_0']['de'], $e['vp_0']['ate'], $e['vp_0']['mes']], [$e['vp_1']['de'], $e['vp_1']['ate'], $e['vp_1']['mes']], [$e['vp_2']['de'], $e['vp_2']['ate'], $e['vp_2']['mes']]], 'vp: 3 meses');
igual(['2024-01-01', '2028-01-10'], [$e['fin_pagar']['de'], $e['fin_pagar']['ate']], 'financeiro: 2024-01-01 ate hoje+400 (bissexto 2028)');
$e2 = robo_etapas('2027-03-01');
igual(['2027-02-01', '2027-02-28', '2027-01-01', '2027-01-31'], [$e2['vp_1']['de'], $e2['vp_1']['ate'], $e2['vp_2']['de'], $e2['vp_2']['ate']], 'vp em marco: fevereiro e janeiro');
igual(['2027-01-01', '2027-03-01'], ['2027-01-01', $e2['vp_0']['ate']], 'vp_0 no dia 1 vai ate hoje');
ok(!empty($e['vp_0']['vazio_ok']) && empty($e['vp_1']['vazio_ok']), 'so vp_0 aceita vazio');

// ---- agregação do faturamento (regra do puxar.js) ----
igual('Pix', robo_norm_meio('Pix, Pix'), 'meio repetido vira unico');
igual('Misto', robo_norm_meio('Pix, Dinheiro'), 'meios diferentes viram Misto');
igual('Outros', robo_norm_meio(''), 'meio vazio vira Outros');
$rows = [
  ['filial' => 'Loja A', 'data_venda' => '2026-12-01', 'meio_pagamento' => 'Pix, Pix', 'valor_meio_pagamento' => 100.10, 'valor' => 999],
  ['filial' => 'Loja A', 'data_venda' => '2026-12-01', 'meio_pagamento' => 'Pix', 'valor_meio_pagamento' => 50.20, 'valor' => 999],
  ['filial' => '', 'data_venda' => '2026-12-01', 'meio_pagamento' => 'Pix, Cartao', 'valor_meio_pagamento' => '1.000,50', 'valor' => 999],
  ['filial' => 'Loja A', 'data_venda' => null, 'meio_pagamento' => 'Pix', 'valor_meio_pagamento' => 7, 'valor' => 999],
];
$ag = robo_agregar_fat($rows)['linhas'];
igual(2, count($ag), 'fat agrega por data|loja|meio e descarta sem data');
igual(150.30, $ag[0]['valor'], 'fat soma valor_meio_pagamento, nunca a coluna valor');
igual(['Loja', 'Misto', 1000.5], [$ag[1]['loja'], $ag[1]['meio'], $ag[1]['valor']], 'fat: filial vazia vira Loja; numero em formato BR');

// ---- agregação de produtos / vp / financeiro ----
$p = robo_agregar_prod([
  ['CodigoInternoProduto' => 7, 'NomeProduto' => 'Cama', 'EstoqueAtual' => 2, 'PrecoCustoProduto' => 10, 'PrecoVendaAtual' => 20, 'QtdVendida3Meses' => 1, 'QtdVendida2Meses' => 0, 'QtdVendidaMesAnterior' => 0, 'QtdVendidaMesAtual' => 3, 'DataUltimaCompra' => '2026-11-01'],
  ['CodigoInternoProduto' => 7, 'NomeProduto' => 'Cama', 'EstoqueAtual' => 3, 'PrecoCustoProduto' => 11, 'PrecoVendaAtual' => 21, 'QtdVendida3Meses' => 0, 'QtdVendida2Meses' => 0, 'QtdVendidaMesAnterior' => 0, 'QtdVendidaMesAtual' => 0, 'DataUltimaCompra' => '2026-11-20'],
  ['CodigoInternoProduto' => 8, 'NomeProduto' => 'Parado', 'EstoqueAtual' => 0, 'PrecoCustoProduto' => 1, 'PrecoVendaAtual' => 2, 'QtdVendida3Meses' => 0, 'QtdVendida2Meses' => 0, 'QtdVendidaMesAnterior' => 0, 'QtdVendidaMesAtual' => 0, 'DataUltimaCompra' => null],
])['linhas'];
igual(1, count($p), 'produtos: sem venda e sem estoque fica de fora');
igual([5.0, 3.0, 10.0, '2026-11-20'], [$p[0]['estoque'], $p[0]['m0'], $p[0]['custo'], $p[0]['ultima_compra']], 'produtos: soma filiais, primeiro custo, ultima compra mais nova');
$vpR = robo_agregar_vp([
  ['codigo_produto' => 5, 'produto' => 'X', 'categoria' => 'C', 'quantidade_vendida' => 2, 'total_vendido' => 100, 'custo_medio' => 10],
  ['codigo_produto' => 5, 'produto' => 'X', 'categoria' => 'C', 'quantidade_vendida' => 3, 'total_vendido' => 150, 'custo_medio' => 20],
  ['codigo_produto' => 6, 'produto' => 'Y', 'categoria' => '', 'quantidade_vendida' => 0, 'total_vendido' => 0, 'custo_medio' => 5],
], ['mes' => '2026-11'])['linhas'];
igual(1, count($vpR), 'vp: zerado fica de fora');
igual([5.0, 250.0, 80.0, '2026-11'], [$vpR[0]['qtd'], $vpR[0]['receita'], $vpR[0]['custo'], $vpR[0]['mes']], 'vp: custo = custo_medio x quantidade');
$f = robo_agregar_fin([
  ['data_vencimento' => '2026-12-10', 'cliente_nome' => ' Fulano ', 'numero_documento_receber' => '12', 'tipo_documento' => 'NF', 'centro_lucro' => 'Loja', 'valor_original' => 10, 'valor_quitado' => 0, 'saldo' => 10, 'situacao_descritiva' => 'Aberto', 'data_hora_quitacao' => '2026-12-01 10:00:00', 'data_emissao' => '2026-12-01'],
  ['data_vencimento' => null, 'cliente_nome' => 'Sem venc'],
], ['tipo' => 'receber']);
igual([1, 1, 'Fulano', '2026-12-01'], [count($f['linhas']), $f['resumo']['sem_venc'], $f['linhas'][0]['pessoa'], $f['linhas'][0]['quitacao']], 'fin: descarta e conta sem vencimento; quitacao so a data');
ok(!array_key_exists('telefone', $f['linhas'][0]) && !array_key_exists('endereco', $f['linhas'][0]), 'fin: sem telefone nem endereco (LGPD)');

// ---- resumo novo ----
$fa = ['fat_1' => ['linhas' => [['data' => '2026-12-05', 'valor' => 10.0], ['data' => '2026-12-06', 'valor' => 99.0]], 'resumo' => []], 'fat_2' => ['linhas' => [['data' => '2026-12-04', 'valor' => 5.0]], 'resumo' => []]];
igual(['linhas' => 3, 'soma' => 15.0, 'soma_trecho' => 15.0, 'blocos' => [2, 1]], robo_resumo_novo('faturamento', $fa, '2026-12-06'), 'resumo fat: soma so ate ontem');
$rv = robo_resumo_novo('vendas_produtos', ['vp_0' => ['linhas' => [], 'resumo' => [], 'mes' => '2026-12'], 'vp_1' => ['linhas' => [['mes' => '2026-11', 'receita' => 5.0]], 'resumo' => []]], '2026-12-06');
igual([['linhas' => 0, 'receita' => 0.0, 'fechado' => false], ['linhas' => 1, 'receita' => 5.0, 'fechado' => true]], array_values($rv['meses']), 'resumo vp: mes corrente aberto, anterior fechado');

echo ($falhas === 0 ? "OK" : "FALHAS: $falhas") . " - $total verificacoes\n";
exit($falhas === 0 ? 0 : 1);
