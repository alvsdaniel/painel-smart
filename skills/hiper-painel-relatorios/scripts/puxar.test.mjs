// Roda o puxar.js com um Hiper simulado (fetch falso) e confere o dados.json gerado e o montar.mjs.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import { validar, renomearLojas, resumo } from "./montar.mjs";

const col = (nomeSql, v, tipo) => ({ nomeSql, tipo, valorString: typeof v === "string" ? v : null, valorDecimal: typeof v === "number" ? v : null, valorInt: null, valorDateTime: null });
const defs = { 89: "Vendas realizadas - Analítico", 71: "Vendas diárias com ticket médio", 93: "Performance de Produtos", 4: "Produtos vendidos", 52: "Contas a pagar", 53: "Contas a receber" };

function hiperFalso({ assinc71 = false, sem93 = false } = {}) {
  const chamadas = [];
  const fetch = async (url, init = {}) => {
    chamadas.push({ url, init });
    const resp = (o) => ({ ok: true, status: 200, text: async () => JSON.stringify(o) });
    const m = url.match(/relatorios\/(\d+)\/1$/);
    if (m && sem93 && m[1] === "93") return { ok: false, status: 403, text: async () => "" };
    if (m) return resp({ nome: defs[m[1]] || "outro", listaColunasAtivas: [], listaColunasDisponivel: [], listaFiltros: [{ idRelatorioFiltro: 9 }] });
    const g = url.match(/get-assincrono\?NumeroLinhaSkip=(\d+)&RelatorioId=(.+)$/);
    if (g) { // 2 páginas: 1 linha cada
      const skip = +g[1], linha = [col("DataMovimento", skip ? "06/10/2026" : "05/10/2026", 2), col("Loja", "Matriz", 5), col("QtdOperacoes", 1, 4), col("ValorTotal", 10, 4)];
      return resp({ success: true, data: { finalizado: true, listaLinhas: [{ listaColunas: linha }], numeroUltimaLinhaRetornada: skip + 1, totalDeLinhas: 2, ultimaPagina: skip >= 1, mensagemDeErro: null } });
    }
    const corpo = JSON.parse(init.body), id = corpo.IdRelatorio;
    if (id === 71 && assinc71) return resp({ listaLinhas: [], processamentoAssincrono: { relatorioId: "abc" } });
    // #4: custo_medio é POR UNIDADE (custo total = custo_medio x quantidade); total_vendido é a receita real
    if (id === 4) return resp({ listaLinhas: [{ listaColunas: [col("codigo_produto", "7", 5), col("produto", "Luva M", 5), col("categoria", "DESCARTAVEIS", 5), col("quantidade_vendida", 10, 4), col("total_vendido", 100, 4), col("custo_medio", 6, 4)] }] });
    if (id === 32) return resp({ listaLinhas: [{ listaColunas: [col("Codigo", "7", 5), col("Nome", "Luva M", 5), col("quantidade_estoque", 12, 4), col("PrecoDeCusto", 9, 4), col("PrecoDeVenda", 15, 4)] }] });
    // Como o Hiper real: só devolve a venda de 05/10/2026 se ela estiver dentro do período pedido
    const f = corpo.ListaFiltros[0], norm = (s) => s.split("-").map((n) => n.padStart(2, "0")).join("-");
    const dentro = norm(f.valorDatetime) <= "2026-10-05" && "2026-10-05" <= norm(f.valorDataFim);
    if ((id === 89 || id === 71) && !dentro) return resp({ listaLinhas: [] });
    const linhas = {
      // "valor" é o bruto (antes do desconto) e NÃO pode ser usado; vale valor_meio_pagamento. "PIX, PIX" vira PIX; "Dinheiro, PIX" vira Misto.
      89: [[col("filial", "SMART LTDA", 5), col("data_venda", "05/10/2026", 2), col("meio_pagamento", "PIX", 5), col("valor", 110, 4), col("valor_meio_pagamento", 100.5, 4)],
           [col("filial", "SMART LTDA", 5), col("data_venda", "05/10/2026", 2), col("meio_pagamento", "PIX, PIX", 5), col("valor", 55, 4), col("valor_meio_pagamento", 50, 4)],
           [col("filial", "SMART LTDA", 5), col("data_venda", "05/10/2026", 2), col("meio_pagamento", "Dinheiro, PIX", 5), col("valor", 25, 4), col("valor_meio_pagamento", 20, 4)]],
      71: [[col("DataMovimento", "05/10/2026", 2), col("Loja", "Matriz", 5), col("QtdOperacoes", 3, 4), col("ValorTotal", 150.5, 4)]],
      // Financeiro: valor_quitado vem como texto "0,00" nas contas a pagar; quitação vem vazia quando está aberto
      52: [[col("data_emissao", "01/09/2026", 2), col("fornecedor_nome", "MARILUX LTDA ", 5), col("tipo_documento", "BOLETO", 5), col("numero_documento_pagar", "DES-3", 5), col("valor_original", 2100.29, 4), col("valor_quitado", "0,00", 5), col("saldo", 2100.29, 4), col("situacao_descritiva", "Aberto", 5), col("data_vencimento", "03/11/2026", 2), col("data_hora_quitacao", "", 5), col("centro_custo", "Outros", 5), col("descricao", "Nota fiscal #307", 5)]],
      53: [[col("data_emissao", "27/09/2026", 2), col("cliente_nome", "Clinica Vitoria ", 5), col("tipo_documento", "CREDIÁRIO", 5), col("numero_documento_receber", "NF-1185-1-1/3", 5), col("valor_original", 337.74, 4), col("valor_quitado", 337.74, 4), col("saldo", 0, 4), col("situacao_descritiva", "Quitado", 5), col("data_vencimento", "10/10/2026", 2), col("data_hora_quitacao", "20/10/2026", 2), col("centro_lucro", "Vendas a prazo", 5), col("descricao", "NF-1185", 5)],
           [col("data_emissao", "12/10/2026", 2), col("cliente_nome", "ASSOBES", 5), col("tipo_documento", "CREDIÁRIO", 5), col("numero_documento_receber", "NFE-889-1-1/1", 5), col("valor_original", 567.5, 4), col("valor_quitado", 0, 4), col("saldo", 567.5, 4), col("situacao_descritiva", "Aberto", 5), col("data_vencimento", "22/10/2026", 2), col("data_hora_quitacao", "", 5), col("centro_lucro", "Vendas a prazo", 5), col("descricao", "NFE-889", 5)]],
      93: [[col("CodigoInternoProduto", 7, 4), col("NomeProduto", "Luva M", 5), col("Filial", "A", 5), col("EstoqueAtual", 4, 4), col("PrecoCustoProduto", 10, 4), col("PrecoVendaAtual", 16, 4), col("QtdVendida3Meses", 30, 4), col("QtdVendida2Meses", 30, 4), col("QtdVendidaMesAnterior", 30, 4), col("QtdVendidaMesAtual", 5, 4), col("DataUltimaCompra", "2026-10-01", 5)],
           [col("CodigoInternoProduto", 7, 4), col("NomeProduto", "Luva M", 5), col("Filial", "B", 5), col("EstoqueAtual", 6, 4), col("PrecoCustoProduto", 10, 4), col("PrecoVendaAtual", 16, 4), col("QtdVendida3Meses", 0, 4), col("QtdVendida2Meses", 0, 4), col("QtdVendidaMesAnterior", 0, 4), col("QtdVendidaMesAtual", 0, 4), col("DataUltimaCompra", null, 5)]],
    }[id] || [];
    return resp({ listaLinhas: linhas.map((listaColunas) => ({ listaColunas })) });
  };
  const window = { Authorization: "Bearer x" };
  const ctx = vm.createContext({ window, fetch, document: {}, URL, Blob, console, Date, JSON, Math, Map, Set, Number, String, Object });
  vm.runInContext(readFileSync(new URL("./puxar.js", import.meta.url), "utf8"), ctx);
  return { window, chamadas };
}

test("puxa os três relatórios e monta o dados.json no formato do painel", async () => {
  const { window, chamadas } = hiperFalso();
  const st = await window.__painelPuxar({ empresa: "Smart", dias: 40 });
  assert.equal(st.etapa, "concluido", st.erro);
  const d = window.__painel.dados;
  assert.deepEqual(validar(d), []);
  assert.equal(d.faturamento.length, 2);                       // PIX (100,5 + 50 de "PIX, PIX") e Misto (20)
  const pix = d.faturamento.find((x) => x.meio === "PIX"), misto = d.faturamento.find((x) => x.meio === "Misto");
  assert.equal(pix.valor, 150.5);                              // usa valor_meio_pagamento, não o bruto "valor" (110 + 55)
  assert.equal(misto.valor, 20);
  assert.equal(pix.data, "2026-10-05");                        // DD/MM/AAAA -> ISO
  assert.equal(d.vendas_diarias[0].operacoes, 3);
  assert.equal(d.produtos.length, 1);
  assert.equal(d.produtos[0].estoque, 10);                     // filiais somadas
  assert.equal(d.produtos[0].m1, 30);
  assert.equal(d.vendas_produtos.length, 7);                   // 6 meses fechados + o atual, 1 produto cada
  assert.equal(new Set(d.vendas_produtos.map((x) => x.mes)).size, 7);
  const vp = d.vendas_produtos[0];
  assert.deepEqual([vp.qtd, vp.receita, vp.custo, vp.categoria], [10, 100, 60, "DESCARTAVEIS"]); // custo = 10 x 6
  const pag = d.financeiro.filter((x) => x.tipo === "pagar"), rec = d.financeiro.filter((x) => x.tipo === "receber");
  assert.equal(pag.length, 1); assert.equal(rec.length, 2);
  assert.deepEqual([pag[0].pessoa, pag[0].quitado, pag[0].saldo, pag[0].vencimento, pag[0].quitacao], ["MARILUX LTDA", 0, 2100.29, "2026-11-03", null]); // "0,00" vira 0, espaço some, sem baixa = null
  const quit = rec.find((x) => x.situacao === "Quitado");
  assert.deepEqual([quit.quitado, quit.saldo, quit.quitacao, quit.categoria], [337.74, 0, "2026-10-20", "Vendas a prazo"]);
  assert.equal(JSON.stringify(d.financeiro).includes("@"), false, "sem e-mail nem contato dos clientes");
  const putsFin = chamadas.filter((c) => c.init.method === "PUT").map((c) => JSON.parse(c.init.body)).filter((p) => p.IdRelatorio === 52 || p.IdRelatorio === 53);
  for (const p of putsFin) { assert.equal(p.ListaFiltros[0].idRelatorioFiltro, 2); assert.equal(p.ListaFiltros[0].nomeFiltro, "Data de vencimento"); }
  const puts = chamadas.filter((c) => c.init.method === "PUT").map((c) => JSON.parse(c.init.body));
  assert.ok(puts.filter((p) => p.IdRelatorio === 89).length >= 2, "faturamento em blocos de 31 dias");
  for (const p of puts) assert.match(p.ListaFiltros[0].valorDatetime, /^\d{4}-\d{2}-\d{2}$/, "data AAAA-MM-DD como a tela do Hiper");
  assert.ok(chamadas.every((c) => !c.init.method || c.init.method === "PUT"), "só GET e PUT de consulta");
});

test("relatório em segundo plano: espera e lê todas as páginas do get-assincrono", async () => {
  const { window } = hiperFalso({ assinc71: true });
  const st = await window.__painelPuxar({ dias: 40 });
  assert.equal(st.etapa, "concluido", st.erro);
  assert.equal(JSON.stringify(window.__painel.dados.vendas_diarias.map((x) => x.data)), JSON.stringify(["2026-10-05", "2026-10-06"]));
});

test("sem acesso ao #93 (403) monta produtos com #4 + #32", async () => {
  const { window } = hiperFalso({ sem93: true });
  const st = await window.__painelPuxar({ dias: 40 });
  assert.equal(st.etapa, "concluido", st.erro);
  const [p] = window.__painel.dados.produtos;
  assert.equal(window.__painel.resumo.fonte_produtos, "#4 + #32");
  assert.deepEqual([p.m3, p.m2, p.m1, p.m0, p.estoque, p.custo, p.preco], [10, 10, 10, 10, 12, 9, 15]);
});

test("para com erro claro quando o relatório não é o esperado", async () => {
  const { window } = hiperFalso();
  const st = await window.__painelPuxar({ ids: { faturamento: 71 } });
  assert.equal(st.etapa, "erro");
  assert.match(st.erro, /não o esperado para faturamento/);
});

test("sem sessão logada avisa em vez de quebrar", async () => {
  const { window } = hiperFalso();
  window.Authorization = undefined;
  const st = await window.__painelPuxar({});
  assert.match(st.erro, /sem window.Authorization/);
});

test("montar: renomeia lojas e aponta loja que só existe nas vendas", () => {
  const d = { faturamento: [{ data: "2026-10-05", loja: "SMART LTDA", meio: "PIX", valor: 10 }], vendas_diarias: [{ data: "2026-10-05", loja: "Matriz", operacoes: 1, valor: 10 }], produtos: [] };
  assert.deepEqual(resumo(d).lojas_so_em_vendas, ["Matriz"]);
  assert.deepEqual(resumo(renomearLojas(d, { "SMART LTDA": "Matriz" })).lojas_so_em_vendas, []);
  assert.ok(validar({ faturamento: [], vendas_diarias: [], produtos: [] }).some((e) => /vazio/.test(e)));
});
