---
name: hiper-painel-relatorios
description: Puxa os relatórios do Hiper (faturamento #89, vendas diárias #71 e performance de produtos #93) pela sessão já logada no Chrome e gera o dados.json que alimenta o painel de vendas e compras (painel da Smart Distribuidora ou de outro cliente que use o Hiper). Use sempre que o usuário pedir para atualizar o painel, puxar os dados do Hiper para o dashboard, "atualizar os números do painel da Smart", gerar o dados.json, ou trocar os dados de exemplo pelos reais, mesmo que ele não diga "relatório" nem "skill".
---

# Puxar relatórios do Hiper para o painel

O painel (`index.html`) lê um `dados.json` ao lado dele. Esta skill gera esse arquivo a partir de três relatórios do Hiper:

| Relatório | Vira no painel |
|---|---|
| #89 Vendas realizadas (analítico) | `faturamento`: valor por dia, loja e meio de pagamento |
| #71 Vendas diárias com ticket médio | `vendas_diarias`: número de vendas e valor por dia e loja |
| #93 Performance de produtos | `produtos`: estoque, custo, preço e vendas de 3 meses (necessidade de compra) |

Pasta padrão do painel da Smart: `<pasta-do-projeto>/painel-smart`.

## Por que é assim

O Hiper não tem login por API para relatórios. A única forma é usar a sessão de alguém logado no navegador: o script roda **dentro** da aba do Hiper e usa o `window.Authorization` da própria página. Por isso:

- Só use a conta da empresa dona do painel, com o aval dela. A sessão aberta no Chrome do usuário costuma ser da **outra empresa**: dados da outra empresa não podem ir para o painel da Smart. Confira a empresa antes de puxar (passo 2).
- Nunca digite senha, nunca copie o token para fora da página, nunca salve o token em arquivo ou no chat.
- Só consulta. `GET /relatorios/{id}/1` (definição) e `PUT /relatorios/aplicar` (roda o relatório) não alteram nada no Hiper.

## Passo a passo

1. **Abrir o Hiper certo.** Use o Claude in Chrome (o navegador do usuário, onde está a sessão). Pergunte o endereço do Hiper da empresa se não souber (ex.: `https://<conta>.hiper.com.br`). Se a página pedir login, peça ao usuário para entrar; não digite credenciais.
2. **Confirmar a empresa.** Leia o nome da loja/conta no topo da página e mostre ao usuário. Siga só depois que ele confirmar que é a empresa do painel.
3. **Carregar o script.** Leia `scripts/puxar.js` e execute o conteúdo inteiro com `javascript_tool` na aba do Hiper. Ele só define `window.__painelPuxar` (não roda nada ainda).
4. **Disparar sem esperar.** A ferramenta de JavaScript corta em ~45 s e o #93 leva 1 a 2 minutos, então dispare e consulte depois:
   ```js
   window.__painelPuxar({ empresa: "Smart Distribuidora", dias: 180 }); "iniciado"
   ```
   `dias` é quanto histórico de faturamento e vendas puxar. 180 cobre o maior período do painel (90 dias) mais a comparação com o período anterior.
5. **Acompanhar.** A cada 15 a 20 s, rode `JSON.stringify(window.__painel.status)`. Ele mostra a etapa, o progresso e, no fim, `concluido` ou `erro`. Em erro, leia `window.__painel.status.erro` e veja "Problemas comuns" em `references/relatorios.md`.
6. **Conferir as lojas.** Com `concluido`, rode `JSON.stringify(window.__painel.resumo)`. Ele lista os nomes de loja de cada relatório. O #89 pode trazer a razão social e o #71 o nome curto da loja: se forem diferentes, monte o mapeamento (passo 8) para o filtro de loja do painel funcionar. Mostre o resumo ao usuário.
7. **Baixar.** Rode `window.__painelBaixar()`. O arquivo `dados-painel-AAAA-MM-DD.json` vai para a pasta Downloads (o Chrome às vezes deixa como `.tmp`; o passo 8 acha mesmo assim).
8. **Montar no painel.** No terminal:
   ```bash
   node "C:/Users/usuario/.claude/skills/hiper-painel-relatorios/scripts/montar.mjs" --painel "<pasta-do-projeto>/painel-smart"
   ```
   Opções: `--arquivo <caminho>` (se não quiser o mais recente de Downloads) e `--lojas '{"RAZAO SOCIAL LTDA":"Matriz"}'` (renomeia lojas). O script valida, guarda o `dados.json` anterior como `dados.anterior.json` e imprime totais, período e lojas.
9. **Relatar.** Diga ao usuário o período carregado, o faturamento total, número de produtos, lojas e a data de atualização. Lembre que o painel só muda quando esta skill rodar de novo.

## O que entregar

Uma mensagem curta com: empresa conferida, período de dados (de/até), faturamento total do período, nº de lojas e produtos, caminho do `dados.json` gravado, e qualquer aviso (loja sem mapeamento, relatório vazio, produto sem custo).

## Arquivos

- `scripts/puxar.js`: roda dentro da aba do Hiper; puxa os 3 relatórios, agrega e prepara o download.
- `scripts/montar.mjs`: valida o arquivo baixado e grava o `dados.json` do painel.
- `scripts/montar.test.mjs`, `scripts/puxar.test.mjs`: testes (`node --test` na pasta `scripts`).
- `references/relatorios.md`: formato da API de relatórios, filtros, colunas usadas e problemas comuns. Leia quando der erro ou quando for incluir um relatório novo.
