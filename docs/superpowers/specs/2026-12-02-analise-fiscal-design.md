# Análise do Setor Fiscal — desenho curto

Pedido do usuário em 2026-12-02: a partir do histórico de notas do precificador, (1) variação de custo por produto, (2) margem em risco, e (3) comparar com a nota anterior já na tela de precificação.

## Para quem
Perfis `admin` e `fiscal` (mesmos do precificador). Uso do dia a dia: saber o que encareceu e o que remarcar. (Escolha do orquestrador; o usuário não respondeu quem usa — lista de ação antes de gráfico.)

## Dados
Tudo já está em `prec_notas` + `prec_itens` (+ `produtos` para preço e custo atuais do Hiper). Itens do histórico estão na unidade do Hiper (já divididos pelo fator).

Nova rota `GET api/precificacao.php?acao=historico` (admin, fiscal): uma linha por item salvo, ordenada por emissão: `nota_id, numero, emissao, emit_cnpj, emit_nome, vnf, icms_fora_rs, cod_forn, descricao, codigo_hiper, classe, tributacao, pc_unit, ipi_pct, st_unit, frete_unit, qtd` e os `parametros` de cada nota (uma vez por nota, num mapa `parametros[nota_id]`). Limite: últimos 24 meses de emissão.

Chave do produto: `codigo_hiper` quando houver; senão `emit_cnpj + cod_forn`.

## (1) Variação de custo
Custo unitário de uma compra = `custoTotal({pc, ipi_pct, icms_pct = icms_fora_rs/vnf, frete_unit, st_unit})` (função já existente).
Por produto: última compra vs compra anterior → Δ% e R$; também 1ª vs última no período. Tabela ordenada por maior Δ%, filtro de período (30/90/180/365 dias) e fornecedor; destaque ≥ 3% (atenção) e ≥ 8% (forte), mesmas faixas do precificador da outra empresa.

## (2) Margem em risco
Para cada produto vinculado ao Hiper: custo da última compra (J), DAS e margens dos `parametros` da nota mais recente → preço-alvo à vista; preço praticado = `produtos.preco`. `situacao()` existente → lista só ABAIXO DO ALVO e PREJUÍZO, ordenada por pior margem, com preço atual, alvo à vista, margem real e diferença em R$. Itens sem vínculo não entram (contador "N sem vínculo").

## (3) Comparar com a nota anterior (tela do precificador)
Ao importar/abrir nota, para cada item achar a compra anterior do mesmo produto (emissão menor que a da nota atual, outra chave) e mostrar coluna "Custo anterior → atual" com Δ%. Usa os mesmos dados da rota `historico` (carregada junto com o contexto).

## Tela
Nova aba `analise` ("Análise fiscal", ícone `ph ph-chart-line-up`) para admin e fiscal, com os dois painéis (1) e (2) e exportar CSV de cada um (mesma neutralização de `= + - @`). Visual e componentes do painel (menus `criarMenu`, `.painel`, `.tabela`).

## Fora
Gráficos, peso dos impostos, fornecedores, ritmo do setor (sugestões 3–5, ficam para depois).

## Cálculo
Funções puras novas em `precificacao.mjs` com teste: `custoCompra(item, nota)`, `variacoes(historico)`, `margemRisco(historico, produtos, parametrosPorNota)`, `anterior(historico, chaveProduto, emissao, chaveNota)`.
