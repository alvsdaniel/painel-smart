# Painel Smart: pacote do projeto

Painel de análise (vendas, compras, financeiro) da Smart, com dados do Hiper, MySQL na Hostinger e login com perfis.
Endereço: https://painel.exemplo.com.br/

## O que tem aqui

- `painel-smart/`: o que vai para a Hostinger (`public_html`).
  - `index.html`: a tela inteira (HTML, CSS e JavaScript), incluindo as abas Precificação e Análise fiscal (perfis admin e fiscal) e a aba Entregas (loja e perfil entregador).
  - `entregas.mjs`: lógica da aba Entregas (módulo ES, roda no navegador).
  - `precificacao.mjs`: leitura do XML de NF-e e cálculo de preço (módulo ES, roda no navegador).
  - `.htaccess`: faz a Hostinger servir `.mjs` como JavaScript (sem ele a importação de nota quebra).
  - `api/`: PHP. `auth.php` (login e usuários), `sessao.php`, `dados.php` (entrega dados conforme o perfil), `ingest.php` (recebe a carga do Hiper), `precificacao.php` (notas, parâmetros e histórico de custo: `?acao=historico`, 24 meses), `entregas.php` (pedidos, carros, fotos e baixa), `hiper.php` (login e chamadas ao Hiper), `ent_sync.php` (traz os pedidos de entrega do Hiper), `ent_cron.php` (roda o sync e reenvia baixas pendentes), `fotos/` (fotos de comprovante; precisa existir e ser gravável), `db.php`, `schema.sql`, `config.sample.php`, `.htaccess`.
  - `marca/`, `fontes/`: logos e fontes.
  - `testes/teste-fumaca.mjs`: teste do login contra o painel no ar. NÃO sobe para o servidor.
- `skills/`: as skills usadas, para copiar em `C:\Users\<você>\.claude\skills\`.
  - `hiper-painel-relatorios`: puxa os relatórios do Hiper e monta o `dados.json`.
  - `atualizar-painel-smart`: o comando `/atualizar-painel-smart` (puxa e envia para o banco).
  - `design-taste-frontend`: guia de design usado na interface.
  - `data-analyst`: método de análise de dados usado no Financeiro.

## O que NÃO está aqui (de propósito)

- `api/config.php` (senha do banco e chave de envio): só existe no servidor.
- `skills/atualizar-painel-smart/.env` (chave de envio): copie de `.env.example` e preencha.
- `dados.json`: dados reais da Smart (faturamento e nomes de clientes).

## Entregas

- Carro = transportadora do pedido no Hiper (Saveiro Branca 10000001, Doblô 10000002; a Strada ainda não tem cadastro). A loja pode trocar o carro na aba Entregas.
- Perfil `entregador`: vê só os pedidos do seu carro (com valor), marca entregue com foto. A baixa vai ao Hiper (situação 9); fica `pendente` até confirmar e o cron reenvia erro/pendente há mais de 2 min.
- `ent_cron.php` roda a cada 10 minutos. No hPanel (Cron Jobs), comando: `/usr/bin/php /home/<usuario>/domains/<dominio>/public_html/api/ent_cron.php`, agenda `*/10 * * * *`.
- Rode `schema.sql` de novo no phpMyAdmin para criar as tabelas de entregas.
- Spec e plano: `docs/superpowers/specs/2026-12-02-entregas-design.md` e `docs/superpowers/plans/2026-12-03-entregas.md`.

## Robô de atualização

- O robô puxa sozinho os relatórios do Hiper (#89, #71, #93, #4, #52, #53) e grava no banco, sem a skill manual. Roda duas vezes por dia: 00:00 e 07:00 (fuso do PHP). Janela de 62 dias de vendas; histórico mais antigo só pela atualização manual.
- Cron de 1 minuto no hPanel (Cron Jobs, "Cada minuto"): `/usr/bin/php /home/u927135608/domains/painel.exemplo.com.br/public_html/api/robo_cron.php`. O script decide sozinho se é hora de rodar.
- Liga e desliga em `config.php`: `'robo_ativo' => true`. Com `false` o cron não faz nada.
- Teste sem gravar: `php robo_cron.php --simular` roda tudo contra o Hiper e o banco reais com ROLLBACK, mesmo com o robô desligado.
- Aba Atualização (admin): mostra a última execução, a próxima e o detalhe por conjunto. Se o login no Hiper falhar (senha, conta bloqueada, 2FA), o robô pausa e só volta quando o admin clicar em Retomar. Falhas passageiras têm até 4 tentativas.
- Cada conjunto de dados é aprovado ou reprovado separadamente; o reprovado mantém o dado anterior e a execução fica parcial.
- Para reenviar arquivos ao servidor (hPanel, Gerenciador de arquivos): responda "Substituir arquivo" no diálogo, senão o envio fica pendente em silêncio. Arquivos: `api/robo_lib.php`, `robo_regras.php`, `relatorios.php`, `ingest_lib.php`, `robo_cron.php`, `robo.php`, `ingest.php` e `index.html`; rode `schema.sql` de novo para criar `robo_execucoes` e `robo_etapas`.
- A chave `ingest_token` do `config.php` precisa ter 32 caracteres ou mais; senão o ingest recusa.
- Banner de atraso no painel quando os dados têm mais de 26 h.

## Pendências

- O login está pronto, mas só foi testado localmente. Falta subir `index.html` e `api/` e rodar `testes/teste-fumaca.mjs`.
- No primeiro acesso, a tela pede a chave de envio (a do `config.php`) para criar o administrador.
- Os caminhos das skills apontam para `C:/Users/usuario/...`; ajuste se mudar de computador.
