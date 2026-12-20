// Roda DENTRO da aba logada do Hiper (javascript_tool). Só consulta: GET da definição e PUT /relatorios/aplicar.
// Define window.__painelPuxar(opcoes) e window.__painelBaixar(). O token fica na página; nunca é copiado.
(() => {
  const BASE = "https://api.hiper.com.br/relatorios";
  const ESPERADO = { faturamento: [89, /vendas realizadas/i], vendas: [71, /vendas di[aá]rias/i], produtos: [93, /performance/i], vendasProduto: [4, /produtos vendidos/i],
    contasPagar: [52, /contas a pagar/i], contasReceber: [53, /contas a receber/i] };
  // Contas a pagar (#52) e a receber (#53) filtram por "Data de vencimento" (filtro 2); o filtro 1 é a emissão.
  const FILTRO_PERIODO = { 89: 1, 93: 118, 52: 2, 53: 2 };
  const FILTRO_NOME = { 52: "Data de vencimento", 53: "Data de vencimento" };

  const st = (o) => Object.assign(window.__painel.status, o);
  const pad = (n) => String(n).padStart(2, "0");
  const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  const espera = (ms) => new Promise((r) => setTimeout(r, ms));
  const somaDias = (s, n) => { const d = new Date(s + "T12:00:00"); d.setDate(d.getDate() + n); return iso(d); };
  const brParaIso = (s) => { const m = String(s || "").match(/^(\d{2})\/(\d{2})\/(\d{4})/); return m ? `${m[3]}-${m[2]}-${m[1]}` : null; };
  const valor = (c) => c.tipo === 2 ? (brParaIso(c.valorString) || String(c.valorDateTime || "").slice(0, 10) || null)
    : (c.valorDecimal ?? c.valorInt ?? c.valorString ?? c.valorDateTime ?? null);
  const num = (x) => (typeof x === "number" ? x : Number(String(x ?? "").replace(/\./g, "").replace(",", ".")) || 0);

  async function chamar(url, init = {}) {
    if (!window.Authorization) throw new Error("sem window.Authorization: a aba não está logada no Hiper");
    const r = await fetch(url, { ...init, headers: { Authorization: window.Authorization, Accept: "application/json, text/plain, */*", ...(init.headers || {}) } });
    if (r.status === 401 || r.status === 403) throw new Error(`Hiper recusou a sessão (${r.status}): entrar de novo`);
    const t = await r.text();
    if (!r.ok) throw new Error(`Hiper ${r.status} em ${url.replace(BASE, "")}: ${t.slice(0, 200)}`);
    return JSON.parse(t);
  }

  async function definicao(chave, id) {
    const def = await chamar(`${BASE}/${id}/1`);
    if (!ESPERADO[chave][1].test(def.nome || "")) throw new Error(`relatório #${id} é "${def.nome}", não o esperado para ${chave}; passe ids: { ${chave}: <id certo> }`);
    return def;
  }

  // Colunas ativas + as que faltarem da lista disponível (procura pelo nomeColunaSql).
  function colunas(def, precisa) {
    const ativas = def.listaColunasAtivas || [], disp = def.listaColunasDisponivel || [];
    const tem = new Set(ativas.map((c) => c.nomeColunaSql));
    return [...ativas, ...precisa.filter((n) => !tem.has(n)).map((n) => disp.find((c) => c.nomeColunaSql === n)).filter(Boolean)];
  }

  const linhas = (lista) => (lista || []).map((l) => Object.fromEntries(l.listaColunas.map((c) => [c.nomeSql, valor(c)])));

  // Relatório grande vira processamento em segundo plano: o PUT devolve processamentoAssincrono.relatorioId.
  // O resultado sai em GET /relatorios/get-assincrono, 100 linhas por página (descoberto em 31/10/2026 pela tela do Hiper).
  async function assincrono(relatorioId, rotulo) {
    const url = (skip) => `${BASE}/get-assincrono?NumeroLinhaSkip=${skip}&RelatorioId=${relatorioId}`;
    let d, t0 = Date.now();
    for (;;) {
      d = (await chamar(url(0))).data || {};
      if (d.mensagemDeErro) throw new Error(`Hiper falhou ao gerar ${rotulo}: ${d.mensagemDeErro}`);
      if (d.finalizado) break;
      if (Date.now() - t0 > 6 * 60 * 1000) throw new Error(`${rotulo} não terminou em 6 minutos no Hiper`);
      st({ detalhe: `${rotulo}: aguardando o Hiper processar` }); await espera(3000);
    }
    // Com o total conhecido, pede as páginas restantes em paralelo (8 por vez) em vez de uma a uma.
    const porPagina = (d.listaLinhas || []).length, paginas = [d.listaLinhas || []];
    if (!d.ultimaPagina && porPagina) {
      const skips = []; for (let s = d.numeroUltimaLinhaRetornada; s < d.totalDeLinhas; s += porPagina) skips.push(s);
      for (let i = 0; i < skips.length; i += 8) {
        st({ detalhe: `${rotulo}: página ${i + 1} de ${skips.length + 1}` });
        const lote = await Promise.all(skips.slice(i, i + 8).map(async (s) => ((await chamar(url(s))).data || {}).listaLinhas || []));
        paginas.push(...lote);
      }
    }
    return paginas.flat();
  }

  // Roda tarefas com no máximo n ao mesmo tempo (o Hiper aguenta alguns pedidos em paralelo).
  async function emParalelo(tarefas, n) {
    const res = new Array(tarefas.length); let i = 0;
    await Promise.all(Array.from({ length: Math.min(n, tarefas.length) }, async () => { while (i < tarefas.length) { const k = i++; res[k] = await tarefas[k](); } }));
    return res;
  }

  async function rodar(def, id, de, ate, precisa, rotulo) {
    // Mesmo formato que a tela do Hiper envia (datas AAAA-MM-DD com zero à esquerda).
    const periodo = { idRelatorio: id, idRelatorioFiltro: FILTRO_PERIODO[id] ?? (def.listaFiltros?.[0] || {}).idRelatorioFiltro ?? 1, idRelatorioVisualizacao: 1,
      nomeFiltro: FILTRO_NOME[id] ?? "Período", sequenciaFiltro: "1", tipoCondicaoFiltro: 19, tipoFiltro: 2, tipoValor: 1,
      valorDataFim: ate, valorDatetime: de, valorDecimal: null, valorDoIdentificadorTextual: null, valorInteiro: null, valorPreDefinido: 7, valorTextual: null };
    const j = await chamar(`${BASE}/aplicar`, { method: "PUT", headers: { "Content-Type": "application/json;charset=UTF-8" },
      body: JSON.stringify({ IdRelatorio: id, IdRelatorioVisualizacao: 1, Nome: def.nome, ListaColunas: colunas(def, precisa), ListaFiltros: [periodo], TipoCondicao: 1 }) });
    if (j.processamentoAssincrono && j.processamentoAssincrono.relatorioId) return linhas(await assincrono(j.processamentoAssincrono.relatorioId, rotulo || def.nome));
    return linhas(j.listaLinhas);
  }

  // Produtos pelo #93; se o perfil não tiver acesso (403), monta com #4 (vendas mês a mês) + #32 (estoque, custo e preço).
  async function produtosPor93(id, hoje) {
    const d93 = await definicao("produtos", id), prod = new Map();
    const campos = ["CodigoInternoProduto", "NomeProduto", "Filial", "EstoqueAtual", "PrecoCustoProduto", "PrecoVendaAtual", "QtdVendida3Meses", "QtdVendida2Meses", "QtdVendidaMesAnterior", "QtdVendidaMesAtual", "DataUltimaCompra"];
    for (const r of await rodar(d93, id, hoje.slice(0, 8) + "01", hoje, campos, "produtos")) {
      const k = r.CodigoInternoProduto; if (k == null) continue;
      const p = prod.get(k) || { codigo: k, produto: r.NomeProduto, estoque: 0, m3: 0, m2: 0, m1: 0, m0: 0, custo: 0, preco: 0, ultima_compra: null };
      p.estoque += num(r.EstoqueAtual); p.m3 += num(r.QtdVendida3Meses); p.m2 += num(r.QtdVendida2Meses); p.m1 += num(r.QtdVendidaMesAnterior); p.m0 += num(r.QtdVendidaMesAtual);
      if (!p.custo) p.custo = num(r.PrecoCustoProduto); if (!p.preco) p.preco = num(r.PrecoVendaAtual);
      if (r.DataUltimaCompra && (!p.ultima_compra || r.DataUltimaCompra > p.ultima_compra)) p.ultima_compra = r.DataUltimaCompra;
      prod.set(k, p);
    }
    return { fonte: "#93", lista: [...prod.values()] };
  }
  async function produtosPor4e32(hoje) {
    const d4 = await chamar(`${BASE}/4/1`), d32 = await chamar(`${BASE}/32/1`), prod = new Map();
    const pega = (k, nome) => prod.get(k) || prod.set(k, { codigo: k, produto: nome, estoque: 0, m3: 0, m2: 0, m1: 0, m0: 0, custo: 0, preco: 0, ultima_compra: null }).get(k);
    const [a, m] = hoje.split("-").map(Number);
    const meses = [["m3", 3], ["m2", 2], ["m1", 1], ["m0", 0]].map(([campo, volta]) => [campo, new Date(a, m - 1 - volta, 1), volta ? new Date(a, m - volta, 0) : new Date(hoje + "T12:00:00")]);
    st({ etapa: "produtos: vendas dos 4 meses e estoque (em paralelo)" });
    // Os 4 meses do #4 e o #32 saem ao mesmo tempo
    const [vendasMes, estoque] = await Promise.all([
      emParalelo(meses.map(([, ini, fim]) => () => rodar(d4, 4, iso(ini), iso(fim), ["codigo_produto", "produto", "quantidade_vendida"], `vendas por produto ${iso(ini).slice(0, 7)}`)), 4),
      rodar(d32, 32, hoje.slice(0, 8) + "01", hoje, ["Codigo", "Nome", "quantidade_estoque", "PrecoDeCusto", "PrecoDeVenda", "custo_atual_produto", "venda_atual_produto"], "estoque"),
    ]);
    meses.forEach(([campo], i) => {
      for (const r of vendasMes[i]) { if (r.codigo_produto != null) pega(String(r.codigo_produto), r.produto)[campo] += num(r.quantidade_vendida); }
    });
    for (const r of estoque) {
      if (r.Codigo == null) continue;
      const p = pega(String(r.Codigo), r.Nome);
      p.estoque += num(r.quantidade_estoque);
      p.custo = p.custo || num(r.custo_atual_produto) || num(r.PrecoDeCusto);
      p.preco = p.preco || num(r.venda_atual_produto) || num(r.PrecoDeVenda);
    }
    return { fonte: "#4 + #32", lista: [...prod.values()] };
  }

  window.__painelPuxar = async (op = {}) => {
    const dias = op.dias || 180, ids = { faturamento: 89, vendas: 71, produtos: 93, vendasProduto: 4, pagar: 52, receber: 53, ...(op.ids || {}) };
    window.__painel = { status: { etapa: "iniciando", inicio: new Date().toISOString() }, dados: null, resumo: null };
    try {
      const hoje = iso(new Date()), ini = somaDias(hoje, -dias);

      // #89 em blocos de 31 dias, 3 blocos ao mesmo tempo (relatório analítico é grande). Vai até HOJE, como o #71:
      // antes parava em ontem e o dia mais recente sumia do painel (06/11/2026: R$ 4.876 só no #71).
      const d89 = await definicao("faturamento", ids.faturamento), fat = new Map(), blocos = [];
      for (let a = ini; a <= hoje; a = somaDias(a, 31)) blocos.push([a, somaDias(a, 30) < hoje ? somaDias(a, 30) : hoje]);
      let prontos = 0;
      const partes = await emParalelo(blocos.map(([a, b]) => async () => {
        const r = await rodar(d89, ids.faturamento, a, b, ["filial", "data_venda", "meio_pagamento", "valor_meio_pagamento"], `faturamento ${a}`);
        st({ etapa: `faturamento: ${++prontos} de ${blocos.length} blocos` }); return r;
      }), 3);
      // Valor = valor_meio_pagamento (o que o cliente pagou, já com desconto). A coluna "valor" é o BRUTO, antes do desconto,
      // e inflava o faturamento em ~6% na Smart (conferido contra o #71 em 19/08/2026: 5.847,72 contra 8.466,24).
      // O Hiper junta vários meios da mesma venda numa linha só ("Pix, Pix"): repetido vira o meio único; meios diferentes viram "Misto".
      const normMeio = (m) => { const p = [...new Set(String(m || "").split(",").map((s) => s.trim()).filter(Boolean))]; return p.length === 1 ? p[0] : p.length ? "Misto" : "Outros"; };
      for (const r of partes.flat()) {
        if (!r.data_venda) continue;
        const k = `${r.data_venda}|${r.filial || "Loja"}|${normMeio(r.meio_pagamento)}`;
        fat.set(k, (fat.get(k) || 0) + num(r.valor_meio_pagamento));
      }
      const faturamento = [...fat].map(([k, v]) => { const [data, loja, meio] = k.split("|"); return { data, loja, meio, valor: Math.round(v * 100) / 100 }; });

      st({ etapa: "vendas diárias" });
      const d71 = await definicao("vendas", ids.vendas);
      const vendas_diarias = (await rodar(d71, ids.vendas, ini, hoje, ["DataMovimento", "Loja", "QtdOperacoes", "ValorTotal"], "vendas diárias"))
        .filter((r) => r.DataMovimento).map((r) => ({ data: r.DataMovimento, loja: r.Loja || "Loja", operacoes: num(r.QtdOperacoes), valor: num(r.ValorTotal) }));

      st({ etapa: "produtos" });
      let P;
      try { P = await produtosPor93(ids.produtos, hoje); }
      catch (e) { if (!/\(403\)/.test(e.message)) throw e; st({ aviso: "sem acesso ao #93 neste perfil; usando #4 + #32" }); P = await produtosPor4e32(hoje); }
      // Só o que vendeu nos últimos meses ou tem estoque interessa para necessidade de compra
      const produtos = P.lista.filter((p) => p.m3 + p.m2 + p.m1 + p.m0 > 0 || p.estoque > 0);

      // Vendas por produto, mês a mês, pelo #4: é a lista COMPLETA do que foi vendido, com receita e custo reais.
      // O #93 e o estoque (#5) só listam produtos com controle de estoque; na Smart ~111 produtos (22% das vendas de
      // mai a out/2026, ex.: sabão Limpemax 5L) vendem sem aparecer lá. Por isso o ranking de produtos vem daqui.
      // No #4, custo_medio e lucro_bruto são POR UNIDADE: o custo total é custo_medio x quantidade.
      st({ etapa: "vendas por produto (6 meses + atual)" });
      const d4v = await definicao("vendasProduto", ids.vendasProduto);
      const [ya, ym] = hoje.split("-").map(Number);
      const mesesV = Array.from({ length: 7 }, (_, i) => { const n = 6 - i; const a = new Date(ya, ym - 1 - n, 1), b = n ? new Date(ya, ym - n, 0) : new Date(hoje + "T12:00:00"); return [iso(a).slice(0, 7), iso(a), iso(b)]; });
      const vp = new Map();
      await emParalelo(mesesV.map(([mes, a, b]) => async () => {
        for (const r of await rodar(d4v, ids.vendasProduto, a, b, ["codigo_produto", "produto", "categoria", "quantidade_vendida", "total_vendido", "custo_medio"], `vendas por produto ${mes}`)) {
          if (r.codigo_produto == null) continue;
          const k = `${mes}|${r.codigo_produto}`, q = num(r.quantidade_vendida);
          const x = vp.get(k) || { mes, codigo: r.codigo_produto, produto: r.produto, categoria: r.categoria || "", qtd: 0, receita: 0, custo: 0 };
          x.qtd += q; x.receita += num(r.total_vendido); x.custo += q * num(r.custo_medio); vp.set(k, x);
        }
      }), 3);
      const vendas_produtos = [...vp.values()].filter((x) => x.receita !== 0 || x.qtd !== 0)
        .map((x) => ({ ...x, qtd: Math.round(x.qtd * 1000) / 1000, receita: Math.round(x.receita * 100) / 100, custo: Math.round(x.custo * 100) / 100 }));

      // Financeiro: todos os títulos (abertos, quitados e estornados) com vencimento de 2024 até hoje + 400 dias.
      // É uma foto: o servidor troca tudo a cada envio. Não levamos telefone, e-mail nem endereço dos clientes (LGPD).
      // Na Smart o #52 vem SEM nenhuma baixa (554 abertos, 0 quitados em 06/11/2026): contas a pagar vencidas há anos
      // provavelmente já foram pagas fora do Hiper. O painel avisa isso; o #53 (a receber) tem baixas normais.
      st({ etapa: "financeiro (contas a pagar e a receber)" });
      const desdeFin = op.financeiroDesde || "2024-01-01", ateFin = somaDias(hoje, 400), financeiro = [];
      for (const [tipo, chaveDef, idRel, campoPessoa, campoDoc, campoCat] of [
        ["pagar", "contasPagar", ids.pagar, "fornecedor_nome", "numero_documento_pagar", "centro_custo"],
        ["receber", "contasReceber", ids.receber, "cliente_nome", "numero_documento_receber", "centro_lucro"]]) {
        const defFin = await definicao(chaveDef, idRel);
        const precisa = ["data_emissao", campoPessoa, "tipo_documento", campoDoc, "valor_original", "valor_quitado", "saldo", "situacao_descritiva", "data_vencimento", "data_hora_quitacao", campoCat, "descricao"];
        for (const r of await rodar(defFin, idRel, desdeFin, ateFin, precisa, `contas a ${tipo}`)) {
          if (!r.data_vencimento) continue;
          financeiro.push({ tipo, pessoa: String(r[campoPessoa] || "").trim(), documento: String(r[campoDoc] || "").trim(), tipo_doc: String(r.tipo_documento || "").trim(),
            categoria: String(r[campoCat] || "").trim(), emissao: r.data_emissao || null, vencimento: r.data_vencimento, quitacao: r.data_hora_quitacao ? String(r.data_hora_quitacao).slice(0, 10) : null,
            original: num(r.valor_original), quitado: num(r.valor_quitado), saldo: num(r.saldo), situacao: String(r.situacao_descritiva || "").trim() });
        }
      }

      const agora = new Date();
      window.__painel.dados = { empresa: op.empresa || "", atualizado_em: `${iso(agora)}T${pad(agora.getHours())}:${pad(agora.getMinutes())}`, faturamento, vendas_diarias, produtos, vendas_produtos, financeiro };
      const datas = faturamento.map((x) => x.data).sort();
      window.__painel.resumo = {
        periodo: [datas[0], datas[datas.length - 1]], faturamento_total: Math.round(faturamento.reduce((s, x) => s + x.valor, 0) * 100) / 100,
        lojas_faturamento: [...new Set(faturamento.map((x) => x.loja))], lojas_vendas: [...new Set(vendas_diarias.map((x) => x.loja))],
        meios: [...new Set(faturamento.map((x) => x.meio))], fonte_produtos: P.fonte, linhas: { faturamento: faturamento.length, vendas_diarias: vendas_diarias.length, produtos: produtos.length, vendas_produtos: vendas_produtos.length, financeiro: financeiro.length },
      };
      st({ etapa: "concluido", fim: new Date().toISOString() });
    } catch (e) {
      st({ etapa: "erro", erro: e.message });
    }
    return window.__painel.status;
  };

  window.__painelBaixar = () => {
    const d = window.__painel && window.__painel.dados; if (!d) return "nada para baixar: rode __painelPuxar antes";
    const a = document.createElement("a");
    a.href = URL.createObjectURL(new Blob([JSON.stringify(d)], { type: "application/json" }));
    a.download = `dados-painel-${d.atualizado_em.slice(0, 10)}.json`;
    document.body.appendChild(a); a.click(); a.remove();
    return a.download;
  };
  return "puxar.js carregado";
})();
