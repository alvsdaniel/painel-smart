# Precificador por XML — Plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** aba Precificação no Painel Smart: importa XML de NF-e, calcula os 5 preços pela planilha, salva histórico, imprime e exporta CSV; perfil `fiscal`.

**Architecture:** cálculo e leitura do XML em módulo JS puro (`precificacao.mjs`) usado pela página e testado em Node; PHP só valida e guarda entradas + cópia dos parâmetros; MySQL na Hostinger.

**Tech Stack:** PHP 8 + PDO/MySQL, HTML/JS sem build, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-01-precificador-design.md`

Raiz do código: `painel-smart/`.

## Global Constraints
- Regime: Simples Nacional, Anexo I (tabela da aba Parâmetros: faixas 0 / 180000,01 / 360000,01 / 720000,01 / 1800000,01 / 3600000,01; alíquotas 0,04 / 0,073 / 0,095 / 0,107 / 0,143 / 0,19; parcela 0 / 5940 / 13860 / 22500 / 87300 / 378000; %ICMS no DAS 0,34 / 0,34 / 0,335 / 0,335 / 0,335 / 0).
- Margens padrão (classe × à vista, 3x, 6x, 8x, 10x): Produto isca 0,175 0,20 0,25 0,30 0,35 · Intermediário 0,23 0,25 0,28 0,30 0,35 · Demais produtos 0,25 0,283 0,335 0,35 0,37.
- Classe padrão de item novo: "Demais produtos".
- Sem RBT12 e sem PGDAS → cálculo bloqueado com aviso, nunca 4% calado.
- Perfis: `admin`, `financeiro`, `fiscal`. Checagem sempre por lista de permitidos.
- Texto vindo do XML só por `textContent`. CSV neutraliza `= + - @` no início.
- Commits Conventional em português, `git add <arquivo>`, sem coautoria do Claude.

## Review Focus
- XML que não é NF-e (ou NF-e de saída/cancelada) → mensagem clara, nada quebra. Teste na Task 2.
- Nota com desconto, frete só no total ou sem IPI → custo certo. Testes na Task 2.
- Mesma nota salva duas vezes → 409 e aviso "nota já salva". Teste na Task 4.
- Perfil fiscal pedindo `dados.php` → 403. Teste na Task 3.
- Item sem preço praticado / sem vínculo → situação "sem preço", não NaN. Teste na Task 1.

---

### Task 1: Fórmula de preço

**Files:**
- Create: `painel-smart/precificacao.mjs`
- Test: `painel-smart/testes/precificacao.test.mjs`

**Interfaces:**
- Produces:
  - `CLASSES = ['Produto isca','Intermediário','Demais produtos']`, `FORMAS = ['avista','3x','6x','8x','10x']`, `PARAMETROS_PADRAO = { rbt12: null, das_pgdas: null, ml: { [classe]: { [forma]: number } } }`.
  - `dasEfetivo(p) -> { normal: number, st: number } | { erro: string }`
  - `custoTotal({ pc, ipi_pct, icms_pct, frete_unit, st_unit }) -> number`
  - `precos(J, classe, tributacao: 'Normal'|'ST', das, ml) -> { avista, '3x', '6x', '8x', '10x' }`
  - `margemReal(P, J, dasItem) -> number | null`
  - `situacao(P, J, precoAvista, dasItem) -> 'OK'|'ABAIXO DO ALVO'|'PREJUÍZO'|'SEM PREÇO'`

- [ ] **Step 1: testes** (`node:test` + `assert`, comparar com tolerância 1e-6)
  - `dasEfetivo({rbt12:null,das_pgdas:null})` tem `erro`.
  - `dasEfetivo({rbt12:500000})` → normal 0.06728, st 0.06728×(1−0.335).
  - `dasEfetivo({rbt12:100000})` → normal 0.04; `dasEfetivo({das_pgdas:0.05})` → normal 0.05.
  - `custoTotal({pc:20,ipi_pct:0,icms_pct:0.17,frete_unit:0,st_unit:0})` = 23.4.
  - `precos(23.4,'Demais produtos','Normal',{normal:0.04,st:0.0264},ml).avista` = 32.5; com `'ST'` = 31.2/0.9736.
  - `margemReal(35,23.4,0.04)` = 0.2914285714; `situacao(35,23.4,32.5,0.04)` = 'OK'; `situacao(30,23.4,32.5,0.04)` = 'ABAIXO DO ALVO'; `situacao(20,23.4,32.5,0.04)` = 'PREJUÍZO'; `situacao(null,…)` = 'SEM PREÇO'.
- [ ] **Step 2:** `node --test painel-smart/testes/` → FAIL (módulo não existe).
- [ ] **Step 3:** implementar as funções acima (fórmulas do spec, seção Fórmula). ABAIXO DO ALVO compara arredondado a 2 casas, como a planilha.
- [ ] **Step 4:** `node --test painel-smart/testes/` → PASS.
- [ ] **Step 5:** commit `feat(precificacao): implementa formula de preco da planilha`.

### Task 2: Leitura do XML

**Files:**
- Modify: `painel-smart/precificacao.mjs`
- Create: `painel-smart/testes/fixtures/nfe-exemplo.xml` (NF-e fictícia com 3 itens: um com vDesc, um com IPI e CST 60 + vICMSST, um sem frete por item; frete só no total)
- Test: `painel-smart/testes/precificacao.test.mjs`

**Interfaces:**
- Produces: `lerNFe(doc: Document) -> { erro } | { chave, numero, serie, emit_cnpj, emit_nome, emissao, vnf, sem_protocolo, itens: [{ n_item, cod_forn, descricao, ncm, cfop, cst, unidade, qtd, pc_unit, ipi_pct, st_unit, frete_unit, tributacao }] }`. Recebe o documento já parseado: no navegador `new DOMParser().parseFromString(txt,'application/xml')`; no teste, `@xmldom/xmldom` como devDependency só de `testes/` (não vai ao servidor).

- [ ] **Step 1: testes** com a fixture: chave de 44 dígitos; `pc_unit` = (vProd − vDesc + vOutro + vSeg)/qCom; `ipi_pct` = vIPI/(vProd − vDesc); item CST 60 → `tributacao:'ST'` e `st_unit` = vICMSST/qCom; frete do total rateado pelo valor do item; XML sem `infNFe` → `{erro:'arquivo não é uma NF-e'}`; `tpNF` = 1 (saída do fornecedor) aceito, sem `protNFe` aceito com aviso `sem_protocolo: true`.
- [ ] **Step 2:** rodar → FAIL.
- [ ] **Step 3:** implementar `lerNFe(doc)` com `getElementsByTagNameNS('*', …)`; números via `Number`, ausente = 0. CSOSN 201/202/203/500 também → ST.
- [ ] **Step 4:** rodar → PASS.
- [ ] **Step 5:** commit `feat(precificacao): le itens e totais do xml da nfe`.

### Task 3: Perfil fiscal e fechamento do dados.php

**Files:**
- Modify: `painel-smart/api/dados.php:27` (lista de permitidos), `painel-smart/api/auth.php:15`
- Test: `painel-smart/testes/teste-fumaca.mjs` (acrescentar casos)

**Interfaces:**
- Produces: perfil `'fiscal'` válido; `dados.php` responde 403 `{erro:'sem permissão para isto'}` para `fiscal`.

- [ ] **Step 1:** em `teste-fumaca.mjs`, criar usuário `fiscal` pelo admin, logar e esperar 403 em `api/dados.php`.
- [ ] **Step 2:** rodar contra servidor local (`php -S localhost:8080 -t painel-smart` + MySQL local) → FAIL (hoje devolve tudo).
- [ ] **Step 3:** `dados.php`: `admin` segue o caminho completo, `financeiro` o atual, qualquer outro → `responder(403, …)`. `auth.php`: `$PERFIS = ['admin','financeiro','fiscal']`; o select de perfil no cadastro de usuários do `index.html` ganha "Setor Fiscal".
- [ ] **Step 4:** rodar → PASS.
- [ ] **Step 5:** commit `fix(api): restringe dados.php por lista de perfis` e `feat(auth): adiciona perfil setor fiscal`.

### Task 4: Banco e API de precificação

**Files:**
- Modify: `painel-smart/api/schema.sql`, `painel-smart/api/sessao.php` (`garantir_tabelas` cria as novas tabelas, como já faz com `usuarios`)
- Create: `painel-smart/api/precificacao.php`
- Test: `painel-smart/testes/teste-fumaca.mjs`

**Interfaces:**
- Consumes: `exigir_login($pdo, ['admin','fiscal'])`, `responder`, `conectar`, `config` (Task 3).
- Produces (JSON, `?acao=`):
  - `GET contexto` → `{ parametros, produtos: [{codigo, produto, preco, custo}], rbt12_sugerido }` (`rbt12_sugerido` = soma de `faturamento.valor` dos últimos 12 meses fechados).
  - `POST vinculos {cnpj, codigos[]}` → `{ vinculos: [{cod_forn, codigo_hiper, fator, classe, tributacao_override}] }`
  - `POST salvar {nota, itens[], icms_fora_rs}` → `201 {id}` | `409 {erro:'nota já salva', id}` | `422 {erro}`
  - `GET notas` → `[{id, numero, emit_nome, emissao, vnf, criado_por, criado_em}]`; `GET nota&id=` → nota + itens + `parametros`.
  - `PUT parametros` (só admin) → grava `meta.precificacao`.
- Tabelas e colunas exatamente como no spec (seção Banco).

- [ ] **Step 1:** testes de fumaça: fiscal salva a fixture → 201; salva de novo → 409; `PUT parametros` como fiscal → 403; `ml` = 1 → 422; chave com 43 dígitos → 422; `GET nota` devolve os `parametros` da hora do salvamento mesmo depois de um `PUT parametros`.
- [ ] **Step 2:** rodar → FAIL.
- [ ] **Step 3:** implementar. `salvar` em transação: insere nota, itens e faz upsert em `prec_vinculos` (só quando `codigo_hiper` ou `classe` vierem). Limites: corpo ≤ 1 MB, ≤ 500 itens. Validações do spec. CSRF/método no padrão de `auth.php`.
- [ ] **Step 4:** rodar → PASS.
- [ ] **Step 5:** commit `feat(api): adiciona banco e rotas de precificacao`.

### Task 5: Tela de Precificação

**Files:**
- Modify: `painel-smart/index.html` (nav linha ~566, nova `div.aba#aba-precificacao`, script)

**Interfaces:**
- Consumes: Task 1 e 2 (`import` de `./precificacao.mjs` via `<script type="module">` que expõe em `window.Precificacao`), rotas da Task 4.

- [ ] **Step 1:** aba e roteamento: `fiscal` vê só `precificacao` (as outras abas `hidden`, sem chamar `dados.php`); `admin` vê todas.
- [ ] **Step 2:** importar: `<input type=file accept=".xml">` → `DOMParser` → `lerNFe` → cabeçalho (fornecedor, número, emissão, vNF, aviso se Σ itens ≠ vNF por mais de R$ 0,05) → `POST vinculos`.
- [ ] **Step 3:** tabela de itens: produto do Hiper (select com busca por nome em `contexto.produtos`; vinculado aparece preenchido), classe (select, padrão "Demais produtos"), fator, tributação, PC/IPI/frete/ST, 5 preços, preço praticado, custo Hiper ao lado do PC (destaque se diferir > 30%), margem real, situação. Campo "ICMS pago em guia (R$)" com aviso "INFORME ICMS" até ser tocado. Recalcula ao mudar qualquer campo. DAS com `erro` → faixa de aviso e preços vazios.
- [ ] **Step 4:** Salvar → `POST salvar`; 409 mostra "nota já salva" com link para abri-la.
- [ ] **Step 5:** histórico: lista (`GET notas`), abrir (`GET nota`, recalcula com os `parametros` gravados), **Imprimir** (`window.print()` com `@media print` só da tabela) e **Exportar CSV** (`;`, vírgula decimal, neutralizando `= + - @`).
- [ ] **Step 6:** parâmetros (só admin): RBT12 (sugestão do `contexto`), PGDAS opcional, matriz de margens → `PUT parametros`.
- [ ] **Step 7:** verificar no navegador com `php -S` local: importar a fixture como fiscal, salvar, reabrir, imprimir, exportar; logar como financeiro e conferir que não vê a aba.
- [ ] **Step 8:** commit `feat(painel): adiciona aba de precificacao por xml`.

### Task 6: Conferência e registro
- [ ] `qa` roda `node --test` e o teste de fumaça; `revisor` lê o diff; `seguranca` audita `precificacao.php` e a aba.
- [ ] `documentador` registra Decisões/Aprendizados do arquiteto e da implementação no cofre e atualiza o LEIA-ME (subir `precificacao.mjs`, rodar `schema.sql` de novo).
