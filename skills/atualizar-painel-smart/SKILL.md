---
name: atualizar-painel-smart
description: Atualiza o painel da Smart com um comando. Puxa do Hiper da Smart os relatórios #89 (faturamento por meio de pagamento), #71 (vendas diárias), #93 (performance de produtos), #4 (vendas por produto), #52 (contas a pagar) e #53 (contas a receber), monta o dados.json e grava no banco MySQL da Hostinger, de onde o painel lê. Use quando o usuário disser "/atualizar-painel-smart", "atualiza o painel da Smart", "puxa os dados da Smart", "manda os dados pro banco da Hostinger" ou "o painel da Smart está desatualizado".
---

# atualizar-painel-smart

Um comando: puxa do Hiper, valida e grava no banco da Hostinger. O painel (`painel-smart/index.html`) lê de `api/dados.php`.

```
Chrome logado no Hiper da Smart
   -> puxar.js (skill hiper-painel-relatorios)   #89, #71, #93
   -> montar.mjs                                  valida e gera dados.json
   -> enviar.mjs (esta skill)                     POST em api/ingest.php (chave X-Painel-Token)
   -> MySQL da Hostinger                          painel lê por api/dados.php
```

Mesmo modelo das skills da outra empresa (`hiper-compras-relatorios`): sessão do Chrome, JSON em Downloads, carregador, carga idempotente. A diferença é o destino: MySQL da Hostinger em vez de Cloudflare D1.

## Regras que não podem ser quebradas

- **Só a empresa certa.** O Hiper aberto no Chrome costuma ser o da outra empresa. Dados da outra empresa NUNCA vão para o painel da Smart. Leia o nome da conta no topo do Hiper, mostre ao usuário e só siga com a confirmação dele (passo 2 da skill `hiper-painel-relatorios`).
- **Nunca** digite senha, nunca faça login por ele, nunca copie o `window.Authorization` para arquivo, chat ou para o servidor. Só os dados agregados saem do navegador.
- **Nunca** mostre o conteúdo do `.env` desta skill. A chave `PAINEL_TOKEN` não aparece em resposta nenhuma.
- Se a sessão do Hiper cair, **pare e avise**. Não tente de novo em loop.
- O `ingest.php` só troca o intervalo de datas enviado e os produtos. Não rode com período parcial achando que apaga o resto, e não envie `dados.json` de teste ou de exemplo (o painel marca `exemplo: true`; o `enviar.mjs` recusa faturamento vazio).

## Conferências obrigatórias antes de enviar

- **Faturamento:** a soma do #89 por mês tem que fechar com o #71 (diferença só de arredondamento). Se divergir, algo está errado (já houve: a coluna `valor` do #89 é bruta).
- **Produtos:** a soma de `vendas_produtos` por mês tem que fechar com o #71.
- **Financeiro:** o painel só enxerga o que foi baixado no Hiper. Olhe a data da última baixa de cada lado (`quitacao` mais recente). Se for antiga, avise o usuário que "em aberto" e "vencido" estão acima do real.
- **Chrome:** o 3º download seguido do mesmo site fica retido até o usuário clicar em permitir. Se o arquivo não aparecer em Downloads, peça isso.

## Passo a passo

1. **Pré-checagem.** Confirme que existe `.env` nesta pasta com `PAINEL_URL` (não pode ser o `SEU-DOMINIO` do exemplo) e `PAINEL_TOKEN`. Se faltar, pare e diga o que falta (ver "Configuração inicial").
2. **Puxar do Hiper.** Siga a skill `hiper-painel-relatorios`, passos 1 a 7: abrir o Hiper da Smart, confirmar a empresa, rodar `puxar.js`, esperar `concluido`, conferir as lojas e baixar o arquivo. Lembretes herdados da outra empresa: a ferramenta JavaScript estoura em ~45 s (dispare sem esperar e consulte o status); a lista de colunas é sempre explícita; o #93 usa período do dia 1 do mês até hoje; o Chrome pode deixar o download como `.tmp`.
3. **Montar.** Passo 8 da `hiper-painel-relatorios` (`montar.mjs --painel <pasta do painel>`). Ele valida e grava o `dados.json` na pasta do painel.
4. **Simular o envio** (sempre, antes de enviar de verdade):
   ```bash
   node "C:/Users/usuario/.claude/skills/atualizar-painel-smart/scripts/enviar.mjs" --simular
   ```
   Mostre ao usuário empresa, período, faturamento, lojas e produtos. Se algo parecer da empresa errada ou estranho (período curto, faturamento zerado, loja desconhecida), pare e pergunte.
5. **Enviar.**
   ```bash
   node "C:/Users/usuario/.claude/skills/atualizar-painel-smart/scripts/enviar.mjs"
   ```
   Sucesso imprime "Gravado no banco: N linhas...". Qualquer erro HTTP é mostrado com o motivo (401 = chave diferente da do servidor; 500 = banco ou tabelas; 404/HTML = endereço errado).
6. **Relatar.** Uma mensagem curta: empresa conferida, período, faturamento total, nº de lojas e produtos, "gravado no banco da Hostinger" e qualquer aviso. Se o envio falhou, diga que o `dados.json` local está pronto e o que bloqueou.

## Configuração inicial (uma vez)

Tudo isto é do usuário (envolve senha do banco e o servidor):

1. hPanel > Bancos de dados MySQL: criar o banco e o usuário. Anotar nome, usuário e senha.
2. phpMyAdmin: com o banco selecionado, importar `painel-smart/api/schema.sql`.
3. Subir a pasta do painel (incluindo `api/`) para o site. Copiar `api/config.sample.php` para `api/config.php` no servidor e preencher banco, usuário, senha e `ingest_token`. O `ingest_token` é o mesmo valor de `PAINEL_TOKEN` do `.env` desta skill.
4. Ajustar `PAINEL_URL` no `.env` para o endereço real do `ingest.php`.
5. hPanel > Avançado > Pasta protegida por senha, na pasta do painel (o `dados.php` não pede chave, a proteção é da pasta).
6. Teste: `enviar.mjs --simular`, depois um envio real e abrir o painel.

## Arquivos

- `scripts/enviar.mjs`: valida e envia (`--simular` não envia). Só aceita `https://` (ou localhost).
- `.env`: `PAINEL_URL`, `PAINEL_TOKEN` (segredo, fora do git). `.env.example` é o modelo.
- No painel: `api/ingest.php` (recebe), `api/dados.php` (entrega), `api/db.php`, `api/schema.sql`, `api/config.sample.php`.
