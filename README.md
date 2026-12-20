# Painel Smart

Painel de gestão para uma distribuidora de material hospitalar: vendas, compras e financeiro num só lugar, alimentado automaticamente pelo ERP, com precificação a partir da nota fiscal de compra e controle de entregas.

Projeto real, em produção, desenvolvido de ponta a ponta: do levantamento do problema à hospedagem.

## O que resolve

- **Análise comercial e financeira:** faturamento, ticket médio, compras, contas a pagar e a receber, com perfis de acesso (admin, financeiro, fiscal, entregador).
- **Precificador por XML de NF-e:** lê a nota de compra no navegador, calcula custo e preço de venda com proteção de margem (Simples Nacional, ICMS pago fora da nota, ST) e guarda o histórico de custo por produto.
- **Análise fiscal:** lista de ação com variação de custo entre compras e margem em risco, para saber o que remarcar.
- **Entregas:** pedidos do ERP agrupados por carro, baixa com foto pelo celular do entregador e retorno da situação ao ERP.
- **Robô de atualização:** busca os relatórios do ERP duas vezes por dia, valida os dados contra o histórico e grava por conjunto, sem derrubar o que já estava certo.

## Como foi construído

| Camada | Tecnologia |
| --- | --- |
| Front-end | HTML, CSS e JavaScript puros (módulos ES), sem build |
| Back-end | PHP 8 e MySQL em hospedagem compartilhada |
| Integração | ERP via sessão web e API própria, cron a cada minuto |
| Testes | `node:test` (precificação, entregas) e testes PHP do robô |

Decisões que valem destaque:

- **Cálculo de preço só no front:** o servidor guarda entradas e uma cópia dos parâmetros por nota, com chave única. Isso evita fórmula duplicada, histórico forjado e leitura de XML no servidor (XXE).
- **Robô como máquina de estados no banco:** retry por `proxima_em`, trava com `GET_LOCK` e orçamento de tempo por execução. Cron de hospedagem compartilhada não aguenta processo longo com `sleep`.
- **Validação por conjunto de dados:** faturamento, vendas, produtos, financeiro e cruzamento entre relatórios têm limiares próprios; um relatório ruim não segura os outros.
- **Segurança:** perfis por lista de permitidos, limite de tentativas gravado antes de checar a senha, exportação CSV com neutralização de fórmula e chave de envio com tamanho mínimo.

## Estrutura

```
painel-smart/   aplicação (front-end em index.html, API PHP em api/)
docs/           desenho de cada módulo (specs e planos)
skills/         automações usadas para puxar e enviar os relatórios
```

Instalação, cron e operação estão em [docs/instalacao-e-operacao.md](docs/instalacao-e-operacao.md).

## Testes

```bash
cd painel-smart/testes
npm ci
node --test *.test.mjs
```

## Observação

Nomes de empresa, domínios, CNPJs e dados reais foram removidos ou trocados por valores de exemplo. A fixture de NF-e é fictícia.
