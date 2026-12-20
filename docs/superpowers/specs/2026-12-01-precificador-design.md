# Precificador por XML de NF-e — Painel Smart

Aprovado pelo usuário em 2026-12-01.

## Por quê
O Setor Fiscal da Smart precifica cada nota de compra numa planilha (`Precificador_Smart.xlsx`). O painel passa a fazer isso a partir do XML da NF-e, guarda o histórico e gera a tabela que o operador usa para lançar os preços no Hiper.

## Objetivos
- Importar o XML de NF-e de compra no navegador e listar os itens.
- Calcular, por item, os preços à vista, 3x, 6x, 8x e 10x pela lógica da planilha (abas Produtos + Parâmetros).
- Comparar com o preço praticado (Hiper #93) e marcar OK / ABAIXO DO ALVO / PREJUÍZO.
- Salvar a nota no histórico do painel; reabrir, imprimir e exportar CSV.
- Novo perfil **fiscal** (Setor Fiscal), que vê só a Precificação.

## Fora do escopo
- Alterar preço no Hiper (o operador lança na mão, com a tabela).
- Sistema de entregas (próximo projeto; a chave da NF-e guardada servirá a ele).
- Regime diferente do Simples (usuário confirmou: segue no Simples).

## Anti-objetivos
- Perfil fiscal enxergar faturamento ou financeiro.
- DAS caindo em 4% calado quando falta o faturamento de 12 meses.
- Mesma nota salva duas vezes.
- Histórico mudando quando as margens forem alteradas depois.

## Fórmula (da planilha, abas Produtos + Parâmetros)
- `PC` = (vProd − vDesc + vOutro + vSeg) / qCom ÷ fator de conversão do vínculo.
- `IPI%` = vIPI ÷ (vProd − vDesc) do item.
- `ICMS%` = ICMS pago em guia pela Smart (R$, digitado por nota, padrão 0 com aviso "INFORME ICMS") ÷ vNF. O vICMS destacado **não** entra (no Simples já está no vProd).
- `frete` = vFrete do item ÷ qCom (se só houver frete no total, ratear pelo valor do item). `vICMSST` do item entra no custo em R$ por unidade.
- `J` = PC × (1 + IPI% + ICMS%) + frete + ST unit.
- `DAS` normal = PGDAS se informado; senão Anexo I: (RBT12 × alíquota − parcela) / RBT12. Sem RBT12 nem PGDAS → **bloqueia** com aviso. DAS ST = DAS × (1 − %ICMS da faixa).
- `preço(forma)` = J / (1 − ML[classe][forma]) / (1 − DAS do item).
- `margem real` = (P × (1 − DAS) − J) / P; situação compara P com o preço à vista.
- Tributação ST automática por CST 10/60/70 ou CSOSN 201/202/203/500; operador pode trocar.
- Margens de parcelas usadas como estão (sem taxa de cartão à parte).

## Abordagem
Considerados: (a) módulo dentro do painel atual (PHP + MySQL), (b) sistema separado, (c) manter planilha com importador. (b) duplica login e banco; (c) não dá histórico nem perfil. Escolhido **(a)**.

## Desenho
**Segurança primeiro:** `dados.php` hoje libera tudo para perfil ≠ financeiro; trocar por lista de permitidos (`admin` tudo, `financeiro` o dele, demais 403). Só então acrescentar `fiscal` em `$PERFIS` (`auth.php`).

**Banco** (`api/schema.sql`):
- `meta` chave `precificacao`: JSON com RBT12, DAS PGDAS opcional, matriz ML 3 classes × 5 formas.
- `prec_vinculos` (PK fornecedor_cnpj + cod_forn): codigo_hiper, fator, classe, tributacao_override, atualizado_por/em.
- `prec_notas` (chave CHAR(44) UNIQUE): número, série, emitente, emissão, vNF, icms_fora_rs, `parametros` JSON (cópia), criado_por/em.
- `prec_itens`: nota_id, n_item, cod_forn, descricao, ncm, cfop, cst, qtd, pc_unit, ipi_pct, st_unit, frete_unit, codigo_hiper, classe, tributacao.

**API** `api/precificacao.php` (padrão de `sessao.php`):
| Rota | Perfis | Faz |
|---|---|---|
| GET `contexto` | admin, fiscal | parâmetros + código/nome/preço/custo de `produtos` |
| POST `vinculos` | admin, fiscal | vínculos existentes do fornecedor |
| POST `salvar` | admin, fiscal | nota + itens + vínculos em transação; chave repetida = 409 |
| GET `notas`, `nota&id=` | admin, fiscal | histórico |
| PUT `parametros` | admin | edita RBT12, PGDAS, margens |

Servidor valida tudo (chave 44 dígitos, números finitos ≥ 0, ML < 1, classe na lista, limites de itens e corpo). O preço é calculado só no navegador (função pura testada); o servidor guarda entradas + cópia dos parâmetros.

**Tela** (`index.html`): aba `precificacao`. Fluxo: importar XML (DOMParser) → conferir cabeçalho (soma dos itens × vNF) → tabela de itens (vínculo com sugestão por nome e confirmação, classe lembrada, fator, ST, PC/IPI/frete, 5 preços, praticado, custo Hiper ao lado como alerta de unidade, margem, situação) → campo ICMS em guia → Salvar. Histórico com Imprimir (CSS de impressão) e Exportar CSV (neutralizando = + - @). Textos do XML só via textContent. RBT12 sugerido a partir da tabela `faturamento`.

**Teste:** função de preço comparada com a linha de exemplo da planilha e com o DAS por faixa.

## Deixado ao implementador
Layout exato da tela, nomes internos, mensagens de erro, CSRF seguindo o padrão de `auth.php`.
