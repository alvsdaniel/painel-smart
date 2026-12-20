# Robô de atualização automática do Painel Smart — desenho

Desenho do arquiteto (2026-12-06), resumido, com as decisões e os limiares. Implementação em `painel-smart/api/`.

## Por quê
Hoje o painel só atualiza quando alguém roda a skill `hiper-painel-relatorios` no Chrome e envia o `dados.json` ao `ingest.php`. O robô faz isso sozinho, no servidor, às 00:00 e às 07:00 (America/Sao_Paulo), sem HTTP: chama `ingest_aplicar()` direto.

## Peças
- `robo_cron.php` (CLI, cron do hPanel a cada minuto; trava `PHP_SAPI !== 'cli'`; aceita `--simular`).
- `robo_lib.php` — `robo_tick(PDO, deps)`: máquina de estados no MySQL.
- `robo_regras.php` — funções puras (sem banco): `robo_validar`, `robo_classificar`, `robo_espera`, `robo_slot_devido`, agregações, limiares como constantes.
- `relatorios.php` — `rel_rodar(PDO, $id, $de, $ate, $cols)`: definição, confere nome, aplicar, polling assíncrono, páginas; truncamento/falha/timeout viram exceção; confere `count(linhas) == totalDeLinhas`.
- `ingest_lib.php` — `ingest_aplicar(PDO, $d, $janelas)`: não abre transação, lança `IngestErro(http, msg)`, chaves opcionais, com janela o DELETE usa a janela e linha fora dela é erro. `ingest.php` virou embrulho (auth, corpo, begin/commit, `empresa` e `atualizado_em`) e exige `ingest_token` com 32+ caracteres (senão 500 "chave de envio fraca").
- `robo.php` (admin): `GET ?acao=status`; `POST ?acao=rodar|retomar` com `X-Painel: 1`. `rodar` só insere execução `manual-<epoch>`.
- `db.php`: `config()` lê `PAINEL_CONFIG` (testes). `dados.php`: `servidor_agora` para todos; bloco `robo` só para admin.
- Tabelas `robo_execucoes` e `robo_etapas` (schema.sql); `meta` guarda `robo_pausado` (motivo; ausente = ativo) e `atualizado_<conjunto>`.

## Janelas (hoje-61 até hoje = 62 dias)
| Etapa | Relatório | Período |
|---|---|---|
| fat_1, fat_2 | #89 | 2 blocos de 31 dias; agrega por (data, loja, meio) com `valor_meio_pagamento` e `normMeio` (nunca a coluna `valor`) |
| vd | #71 | mesma janela |
| prod | #93 | dia 1 do mês até hoje (sem fallback #4+#32; 403 = conjunto rejeitado) |
| vp_0, vp_1, vp_2 | #4 | mês atual e 2 anteriores |
| fin_pagar, fin_receber | #52, #53 | 2024-01-01 até hoje+400; sem telefone/e-mail/endereço (LGPD) |

Seis conjuntos: faturamento, vendas_diarias, produtos, vendas_produtos, financeiro_pagar, financeiro_receber. Tudo-ou-nada **por conjunto**, nunca meio conjunto.

## Fluxo do tick
1. Sai se `robo_ativo` falso ou `meta.robo_pausado` existe (simulação ignora os dois).
2. `GET_LOCK('robo', 0)`; se não pegar, sai em silêncio.
3. Escolhe a execução: existente `rodando`/`aguardando` (se `proxima_em > agora`, sai; `rodando` sem marca de continuação = processo morreu: conta 1 tentativa e retoma) ou cria a do último horário (00:00/07:00) passado, sem registro e com menos de 6 h (`UNIQUE(slot)` impede duplicata). Execução final (ok/parcial/falhou) nunca reabre.
4. Roda as etapas pendentes em ordem; passou de ~110 s: grava batimento, deixa `rodando` e sai (continuação, não conta tentativa).
5. Cada etapa: `rel_rodar` → validação 6A → agrega → grava em `robo_etapas` (payload `gzcompress(JSON)`, zerado ao fechar).
6. Exceção → `robo_classificar`:
   - passageira: `tentativas++`, `proxima_em = agora + [1, 5, 15] min`, status `aguardando`; na 4ª falha encerra com o que existir.
   - login permanente (usuário/senha inválidos, conta bloqueada, 2FA, `preencha hiper_base_url`): encerra `falhou` na hora, grava `meta.robo_pausado`, sem commit.
   - login ambíguo (login não concluído, resposta fora do formato): passageira, mas no máximo 2 por execução.
   - relatório permanente (nome diferente, coluna ausente, HTTP 400/401/403/404 após relogin): rejeita só aquele conjunto e segue.
   - qualquer exceção que não seja `RuntimeException`: passageira "erro interno" (sem vazar mensagem).
7. Fase de commit em UMA transação: por conjunto com todas as etapas ok, lê o "antes" do banco na mesma janela, `robo_validar`; reprovou = conjunto rejeitado e dado anterior intacto; passou = `ingest_aplicar` com janela; grava `meta.atualizado_<conjunto>` (e `meta.atualizado_em` só se o faturamento passou); COMMIT. Exceção = ROLLBACK total (tenta de novo com backoff, sem refazer as etapas).
8. Fecha: `ok` se os 6 gravaram, `parcial` se ao menos 1 gravou, `falhou` se nenhum; limpa payloads.

`--simular` faz tudo (login, relatórios, validação contra o banco real) mas dá ROLLBACK, não escreve meta e grava só uma linha `simulada` em `robo_execucoes`.

Retenção: o cron apaga execuções com mais de 90 dias e os payloads das encerradas.

## Validação
**6A (por etapa):** 0 linhas = falha passageira (exceto vp_0, que pode vir vazio no dia 1); ≥ 99% das linhas com data válida e dentro da janela; colunas necessárias presentes (senão permanente); `count == totalDeLinhas`.

**6B (por conjunto, contra o banco).** "Antes" pequeno (soma < R$ 1.000 ou < 50 linhas) pula a checagem de queda, mas mantém o mínimo absoluto.

| Conjunto | Rejeita se |
|---|---|
| faturamento | 0 linhas; bloco com 0 linhas; soma < 80% ou > 125% da soma do banco até ontem na mesma janela |
| vendas_diarias | 0 linhas; dias distintos < 40% dos dias da janela; soma < 80% do banco até ontem |
| cruzamento #89 x #71 (até ontem) | diferença > 10% rejeita os dois; entre 2% e 10% só aviso |
| produtos | 0 linhas; códigos < 70% do que há na tabela `produtos` (quando o banco tem ≥ 100) |
| vendas_produtos | por mês: receita < 80% do banco (exceto mês corrente sem banco); 0 linhas em mês fechado |
| financeiro_* | linhas < 90% do banco; > 2% das linhas sem vencimento válido |

Limiares são constantes no topo de `robo_regras.php`.

## Registro (`robo_execucoes.detalhe`, JSON)
`{janela, conjuntos:{<nome>:{estado: gravado|rejeitado|nao_executado (aprovado na simulação), linhas_novas, linhas_antes, soma_nova, soma_antes, ms, motivo, mantido}}, falhas:[{n, etapa, classe, msg, espera_s, em}], avisos:[], pausado}`.
Nunca guarda senha, cookie, JWT, nome de pessoa ou documento.

## Ajustes feitos na implementação (diferem do texto original)
- `slot` é `VARCHAR(24)`: `manual-<epoch>` tem 17 caracteres e não cabia em 16.
- Continuação por orçamento de tempo deixa `status='rodando'` com `proxima_em = agora` (marca); `rodando` com `proxima_em` nulo é o que identifica processo morto.
- Simulação usa o slot `sim-<epoch>` e não bloqueia nem consome os horários reais.

## Como ligar
1. Rodar `schema.sql` (ou deixar o cron criar as tabelas do robô).
2. `config.php`: `ingest_token` com 32+ caracteres; dados do Hiper preenchidos; `robo_ativo` continua `false`.
3. `php robo_cron.php --simular` e conferir `robo.php?acao=status`.
4. Só então `robo_ativo => true` e o cron a cada minuto.
