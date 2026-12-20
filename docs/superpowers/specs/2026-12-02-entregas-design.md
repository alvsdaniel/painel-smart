# Entregas — Painel Smart — desenho

Pedido do usuário em 2026-12-02. Rascunho para aprovação.

## Por quê
A Smart entrega pedidos de venda aos clientes com três carros (Strada, Saveiro, Doblô). Hoje não há controle de quais vendas vão em cada carro nem confirmação de entrega. O painel passa a puxar do Hiper as vendas de entrega, a loja distribui nos carros e o entregador confirma pelo celular.

## Objetivos
- Puxar do Hiper da Smart os pedidos de venda com a transportadora de entrega (igual à outra empresa).
- Loja: ver vendas sem carro, colocar cada venda (ou várias) num carro para um dia, escolher o motorista do carro no dia, ver quantas entregas cada carro leva.
- Entregador (celular): ver só as vendas do seu carro no dia, endereço com botão Mapa e Ligar, marcar Saiu / Entregue (nome de quem recebeu + foto opcional) / Não entregue (motivo).
- Ao confirmar entrega, dar baixa no Hiper (situação "entregue").

## Fora do escopo (agora)
Peso/volume e limite por carro, rotas automáticas, cronograma semanal, WhatsApp ao cliente, impressão do pedido, entregas parciais, NF-e. Ficam para depois, se fizer falta.

## Anti-objetivos
- Entregador enxergar faturamento, financeiro ou precificação.
- Baixa no Hiper duplicada ou perdida em silêncio (falha fica visível e pode ser reenviada).
- Senha do Hiper no código ou no repositório.

## Abordagens
1. **Módulo no Painel Smart (PHP + MySQL) — escolhida pelo usuário.** Mesmo login e banco; o PHP faz as chamadas ao Hiper.
2. Copiar o `entregas-nl` da outra empresa (Cloudflare Worker + D1): pronto, mas outro sistema, outro login e muita função que a Smart não usa.
3. Loja digita a entrega no painel: simples, mas redigita o que já está no Hiper.

## Integração com o Hiper (referência: `outro projeto do mesmo autor`)
- Login `POST {base}/Home/Login` (JSON) → cookies; token Basic embutido no HTML de `{base}/resumo`. Sessão guardada em `meta` e refeita em 401/403.
- Lista: `GET {api}/pedido-venda/?Pagina=&RegistrosPorPagina=50&ColunaOrdenar=DataHoraGeracao&DirecaoOrdenar=DESC&IdFilialDeTrabalho=&IdClienteTransportadora=` até passar do corte (30 dias).
- Cliente: `GET {api}/cliente/{id}` (endereço, telefone).
- Baixa: `PUT {api}/pedido-venda/{id}/atualizar-situacao/9` (204).
- Credenciais, URLs, id da filial e id da transportadora ficam em `api/config.php` no servidor (o usuário preenche; fora do git). Id da transportadora pode ser descoberto pelo nome, como em `retiradaSync.ts`.
- Sincronização: botão "Sincronizar agora" + cron da Hostinger a cada 10 min chamando um script PHP de linha de comando.

## Dados (MySQL)
- `ent_carros` (id, nome, ativo) — Strada, Saveiro, Doblô cadastrados.
- `ent_pedidos` (id_hiper PK, numero, emissao, cliente, endereço, bairro, cidade, telefone, valor, vendedor, situacao_hiper, status: aguardando/em_rota/entregue/nao_entregue/cancelado, carro_id, data_entrega, recebido_por, motivo, foto, entregue_em, entregue_por, baixa_hiper: pendente/ok/erro + erro_msg).
- `ent_escala` (data, carro_id, usuario_id) — motorista do carro no dia.
- `ent_historico` (pedido, quem, quando, o quê).
- Novo perfil `entregador` em `$PERFIS`; `dados.php` e `precificacao.php` já usam lista de permitidos, então ele não vê nada além das entregas.

## Telas
- Aba **Entregas** (admin): seletor de dia; colunas por carro com contagem e motorista; bloco "Sem carro" com seleção múltipla → "Colocar no carro ▾"; filtro por status; histórico; reenviar baixa com erro.
- Tela do **entregador** (celular, mesmo index.html, perfil entregador): lista do carro dele no dia; Mapa (Google Maps pelo endereço), Ligar, Saiu, Entregue (nome + foto), Não entregue (motivo).
- Foto: redimensionada no navegador, guardada em pasta fora do público ou servida só para logados.

## Decisões do usuário (2026-12-03) — valem sobre o resto do texto
- **Carro = transportadora no Hiper.** SAVEIRO BRANCA (id 10000001, CNPJ 00.000.000/0001-00) e DOBLÔ (id 10000002, CNPJ 00.000.000/0001-00); Strada ainda não cadastrada. O vendedor escolhe o carro no pedido; o painel puxa os pedidos cuja `idClienteTransportadora` é um carro cadastrado em `ent_carros` (com o id do Hiper) e já os agrupa por carro. A loja pode trocar o carro no painel (só no painel).
- Hoje nenhum pedido tem transportadora: depende dos vendedores passarem a marcar.
- Entregador **vê o valor** da venda (pode cobrar na entrega).
- Entrega que falhou: **a loja decide** (fica "Não entregue" até a loja reagendar ou cancelar).
- Um entregador **pode dirigir mais de um carro no dia** (`ent_escala` com chave data+carro, sem unicidade por usuário).
- Fotos guardadas **90 dias** (limpeza no cron).

## Prova de conexão — FEITA em 2026-12-02 (OK)
A Hostinger (IP IP-DA-HOSPEDAGEM) entra no Hiper da Smart. A Smart usa a tela NOVA de pedidos: login por cookies (`/Home/Login`) → GET `{base}/vendas/pedido-de-venda/listagem` → o HTML traz `localStorage.setItem("hiper-microfrontend-pedidodevenda-microservice-base-url"|"…-api-token", …)` → chamar `{ms}/v1/listagem-pedidos-de-venda/listagem?orderByDesc=true&page=&dataDeEmissaoInicial=&dataDeEmissaoFinal=` com `Authorization: Bearer <JWT>`. Resposta `{data:{list,totalPages,totalItems,done}}`; campos do pedido incluem `id, codigo, situacao (número), nomeDoCliente, idClienteHiperOnline, valor, nomeDoVendedor, idClienteTransportadora, nomeTransportadora, dataDeCadastro`. A API antiga `api.hiper.com.br/pedido-venda` dá 500 nessa conta. Falta achar o endpoint de detalhe (endereço/telefone) e o de mudar situação. Script: `api/teste_hiper.php` (só admin, só leitura).

### Endpoints de detalhe e baixa — achados em 2026-12-03 (só GET e leitura do bundle; nada alterado)
Base `{ms}` = `https://prd-ms-pedidodevenda-api.hiper.com.br`, todos com `Authorization: Bearer <JWT>`.
- **Detalhe**: `GET {ms}/v1/detalhes-pedidos-de-venda/detalhes?id=<id>` (200). Campos: `data.{pedidoDeVendaId, codigoDoPedidoDeVenda, situacao, cliente (nome), clienteId, vendedor, loja, observacao, valorFrete, valorTotalBruto, valorTotalLiquido, quantidadeDeItens, itens[], meiosDePagamento[]}`. **Não traz endereço nem telefone.**
- **Edição**: `GET {ms}/v1/pedidos-de-venda/obter-para-edicao?id=<id>` (200). Traz `data.dadosGerais.cliente.idHiperOnlineNoPedido`, `transportadoraEFrete.transportadora.*`, `validadeEInformacoesAdicionais.observacao`. **Também sem endereço.**
- **Endereço/telefone vêm do cliente, na API antiga**: `GET https://api.hiper.com.br/cliente/{idClienteHiperOnline}` com `Authorization: <valor de window.Authorization da página /resumo>` (sem "Bearer"; 200). Campos: `nome, logradouro, enderecoNumero, complemento, bairro, cep, nomeCidade, siglaUf, idCidade, fonePrincipalDdd, fonePrincipalNumero, foneSecundarioDdd, foneSecundarioNumero, email`. Telefone = ddd + número (números separados). Em aberto: como o PHP obtém esse `Authorization` da API antiga (o JWT da API nova não foi testado nela).
- **Mudar situação (baixa)** — lido no bundle `hiper-microfrontend-pedidodevenda.umd.cjs`, **NÃO chamado**: `POST {ms}/v1/atualizar-situacao-pedido-de-venda` (Bearer, JSON), corpo `{"selecao":{"modoSelecao":0,"pedidosIds":["<id>"],"filtro":null,"idsExcluidos":null},"situacao":9}`. É POST, não PUT (corrige "PUT" abaixo). `modoSelecao` 0 = Ids, 1 = Filtro.
- **Enum de situação**: 1 Orçamento, 2 Pedido de venda, 3 Faturado, 4 Pagamento aprovado, 5 Pagamento pendente, 8 Enviado, **9 Entregue**, 99 Cancelado. "Saiu para entrega" pode usar 8 (Enviado). Confirma o padrão 9 da config.
- Não validado em produção: o POST (exige alterar dado); testar com 1 pedido real na primeira baixa.

## Primeiro passo: prova de conexão
Antes de qualquer código de entregas, um PHP de teste na Hostinger faz login no Hiper da Smart, lê `/resumo` e uma página de `pedido-venda`. A outra empresa chama o Hiper de um servidor no Brasil (Durable Object); se a Hostinger for barrada, a abordagem 1 cai (volta a 3 ou um relay).

## Decisões do construtor (checagem do arquiteto)
- `api/entregas.php` com `exigir_login(['admin','entregador'])`; ações de loja exigem admin; entregador filtrado no servidor por `ent_escala` e não recebe valor/vendedor (salvo decisão do usuário).
- Sync: upsert por `id_hiper`, nunca sobrescreve status/carro/data/dados da entrega; trava `GET_LOCK('ent_sync')`; cliente buscado só para id novo e guardado.
- Baixa: grava `pendente` antes do POST (ver endpoints acima); cron reenvia pendentes/erros. Código de "entregue" vem da config (padrão 9).
- Foto: reduzida no navegador (1280px, JPEG 0.7), base64 no JSON, gravada em `api/fotos/` com `Deny from all`, servida só a logados.
- Cron: `api/ent_cron.php` só roda em CLI. Concorrência: `UPDATE … WHERE status IN (…)` e 409.
- Entregador: a tela esconde abas e não chama `dados.php` no boot; proteção real é o backend.
- CSRF: cabeçalho `X-Painel: 1` + JSON, como `auth.php`.

## Deixado ao construtor
Layout exato, nomes internos, mensagens, como guardar a foto, CSRF no padrão de `auth.php`.
