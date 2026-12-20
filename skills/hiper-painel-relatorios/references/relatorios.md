# API de relatórios do Hiper (o que o puxar.js usa)

Base: `https://api.hiper.com.br/relatorios`. Toda chamada leva o header `Authorization: window.Authorization`
(variável global da página logada). As rotas só respondem de dentro de uma página do Hiper (CORS).

## Chamadas

- `GET /relatorios/{id}/1`: definição. Traz `nome`, `listaColunasAtivas`, `listaColunasDisponivel`, `listaFiltros`.
- `PUT /relatorios/aplicar`: roda. Corpo:
  ```json
  { "IdRelatorio": 89, "IdRelatorioVisualizacao": 1, "Nome": "<def.nome>", "TipoCondicao": 1,
    "ListaColunas": [ ...objetos de coluna da definição... ],
    "ListaFiltros": [ { "idRelatorio": 89, "idRelatorioVisualizacao": 1, "idRelatorioFiltro": 1,
      "tipoCondicaoFiltro": 19, "tipoValor": 1, "nomeFiltro": "Período", "tipoFiltro": 2,
      "valorPreDefinido": 7, "valorDatetime": "2026-8-1", "valorDataFim": "2026-8-31", "sequenciaFiltro": "1" } ] }
  ```
  Resposta: `{ "listaLinhas": [ { "listaColunas": [ { "nomeSql": "...", "tipo": 1|2|4|5, "valorInt", "valorDecimal", "valorDateTime", "valorString" } ] } ] }`.
  Tipo 1 inteiro, 2 data (`valorString` em DD/MM/AAAA), 4 decimal, 5 texto. Case as colunas pelo `nomeSql`, não pela ordem.

## Regras que já custaram erro

- `ListaColunas` precisa ser explícita (desde 01/10/2026). Vazia devolve tudo nulo.
- Filtro de período montado à mão, como acima. Usar o filtro padrão da definição dá 500 "Nullable object must have a value".
- Datas no formato `AAAA-M-D`, sem zero à esquerda.
- Data de coluna tipo 2: use `valorString` (DD/MM/AAAA). O `valorDateTime` vem em UTC (03:00Z) e pode virar o dia anterior.

## Relatórios usados

| ID | idRelatorioFiltro do período | Colunas lidas (nomeSql) | Período |
|---|---|---|---|
| 89 Vendas realizadas - Analítico | 1 | `filial`, `data_venda`, `meio_pagamento`, `valor_meio_pagamento` | últimos N dias até hoje, em blocos de 31 dias |
| 71 Vendas diárias com ticket médio | o primeiro de `def.listaFiltros` | `DataMovimento`, `Loja`, `QtdOperacoes`, `ValorTotal` | últimos N dias até hoje |
| 93 Performance de Produtos | 118 | `CodigoInternoProduto`, `NomeProduto`, `Filial`, `EstoqueAtual`, `PrecoCustoProduto`, `PrecoVendaAtual`, `QtdVendida3Meses`, `QtdVendida2Meses`, `QtdVendidaMesAnterior`, `QtdVendidaMesAtual`, `DataUltimaCompra` | dia 1 do mês até hoje (as colunas "mês atual/anterior" são relativas ao fim do período) |
| 4 Produtos vendidos | o primeiro de `def.listaFiltros` | `codigo_produto`, `produto`, `categoria`, `quantidade_vendida`, `total_vendido`, `custo_medio` | 6 meses + o atual, um mês por vez |
| 52 Contas a pagar | **2** (Data de vencimento; o 1 é emissão e o 3 quitação) | `data_emissao`, `fornecedor_nome`, `tipo_documento`, `numero_documento_pagar`, `valor_original`, `valor_quitado`, `saldo`, `situacao_descritiva`, `data_vencimento`, `data_hora_quitacao`, `centro_custo` | vencimento de 2024-01-01 até hoje + 400 dias |
| 53 Contas a receber | **2** | as mesmas, com `cliente_nome`, `numero_documento_receber` e `centro_lucro` | idem |

Os IDs vieram da conta da outra empresa (catálogo de 05/10/2026). O script confere o nome do relatório na definição antes de rodar;
se outra conta tiver numeração diferente, ele para com erro dizendo qual nome achou.


**Financeiro (#52 e #53):** `situacao_descritiva` vale `Aberto`, `Quitado` ou `Estornado`; só `Aberto` conta como dívida. `valor_quitado` do #52 vem como texto ("0,00"). O #53 traz telefone, e-mail e endereço nas colunas extras: NÃO pedimos (LGPD). O filtro de vencimento exige `nomeFiltro: "Data de vencimento"` e id 2.
**Cuidado com as baixas:** o painel só sabe o que foi baixado no Hiper. Na Smart (07/11/2026) o #52 não tem NENHUMA baixa (554 abertos, 0 quitados, alguns vencidos desde 2024) e o #53 tem a última baixa em 20/10/2025, apesar de ~R$ 35 mil de crediário vendido por mês. Logo "em aberto" e "vencido" ficam acima do real. O painel avisa quando a última baixa tem mais de 60 dias. Antes de afirmar inadimplência para o cliente, confirme com ele se os recebimentos estão sendo baixados.

**#4 (vendas por produto):** `custo_medio` e `lucro_bruto` são POR UNIDADE (custo total = `custo_medio` x `quantidade_vendida`). A soma de `total_vendido` por mês fecha com o #71.

`faturamento` soma `valor_meio_pagamento` por (data, loja, meio). **Nunca use a coluna `valor` do #89**: ela é o BRUTO, antes do desconto, e na Smart inflava o faturamento em ~6% (19/08/2026: `valor` somava 8.466,24; `valor_meio_pagamento` e `vlr_total` somavam 5.847,72, igual ao #71; a diferença de 2.618,52 era exatamente a soma de `desconto`).
Na Smart o #89 traz uma linha por venda, com os meios concatenados no texto ("Pix, Pix", "Dinheiro, Pix"). O script junta meio repetido no meio único e rotula meios diferentes como "Misto" (o relatório não divide o valor entre eles).
**Conferência obrigatória depois de puxar:** o faturamento do #89 tem que fechar com o #71 (`ValorTotal`) por mês, com diferença só de arredondamento e do dia corrente (o #71 vai até hoje e o #89 até ontem).
`produtos` soma estoque e vendas de todas as filiais por código; custo e preço vêm da primeira filial com valor.

## Problemas comuns

| Sintoma | Causa provável | O que fazer |
|---|---|---|
| `status.erro` = "sem window.Authorization" | aba não logada ou em outra página | atualizar a página logada e repetir o passo 3 |
| 401 / 403 | sessão expirou | usuário entra de novo; repetir do passo 3 |
| `Failed to fetch` | relatório grande demais ou rede | rodar de novo; para o #89, diminuir `dias` |
| 500 "Nullable object" | filtro de período inválido | conferir o `idRelatorioFiltro` na definição (`def.listaFiltros`) |
| relatório com nome diferente do esperado | numeração diferente nesta conta | procurar o ID certo no menu Relatórios (a URL mostra `Relatorios/<id>/Visualizacao/1`) e passar `ids: { faturamento: X }` |
| filtro de loja do painel mostra vendas zeradas | nome da loja diferente entre #89 e #71 | usar `--lojas` no montar.mjs |
| arquivo não aparece em Downloads | Chrome deixou `.tmp` ou pediu confirmação | montar.mjs procura `.json` e `.tmp` recentes; ou pegar `window.__painel.dados` em partes |
