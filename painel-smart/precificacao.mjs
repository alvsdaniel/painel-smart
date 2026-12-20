// Fórmula de preço da planilha da Smart (Simples Nacional Anexo I). Sem dependências.
export const CLASSES = ['Produto isca', 'Intermediário', 'Demais produtos'];
export const FORMAS = ['avista', '3x', '6x', '8x', '10x'];

const M = (...v) => Object.fromEntries(FORMAS.map((f, i) => [f, v[i]]));
export const PARAMETROS_PADRAO = {
  rbt12: null,
  das_pgdas: null,
  ml: {
    'Produto isca': M(0.175, 0.20, 0.25, 0.30, 0.35),
    'Intermediário': M(0.23, 0.25, 0.28, 0.30, 0.35),
    'Demais produtos': M(0.25, 0.283, 0.335, 0.35, 0.37),
  },
};

const FAIXAS = [0, 180000.01, 360000.01, 720000.01, 1800000.01, 3600000.01];
const ALIQ = [0.04, 0.073, 0.095, 0.107, 0.143, 0.19];
const DEDUZIR = [0, 5940, 13860, 22500, 87300, 378000];
const ICMS_DAS = [0.34, 0.34, 0.335, 0.335, 0.335, 0];

export function dasEfetivo({ rbt12, das_pgdas } = {}) {
  const tem = (v) => v != null;
  if (tem(das_pgdas) && !(das_pgdas > 0 && das_pgdas < 1)) return { erro: 'DAS do PGDAS deve ser entre 0 e 1 (ex.: 0,06)' };
  if (tem(rbt12) && !(Number.isFinite(rbt12) && rbt12 >= 0)) return { erro: 'RBT12 inválido' };
  if (rbt12 > 4800000) return { erro: 'acima do limite do Simples' };
  const ok = (v) => tem(v) && v > 0;
  if (!ok(rbt12) && !ok(das_pgdas)) return { erro: 'Informe o RBT12 ou o DAS do PGDAS' };
  let i = 0;
  if (ok(rbt12)) FAIXAS.forEach((f, k) => { if (rbt12 >= f) i = k; });
  let normal;
  if (ok(das_pgdas)) normal = das_pgdas;
  else if (rbt12 <= 180000) normal = 0.04;
  else normal = (rbt12 * ALIQ[i] - DEDUZIR[i]) / rbt12;
  // shortcut: com só das_pgdas (sem rbt12) assume faixa 1 para o %ICMS do ST
  return { normal, st: normal * (1 - ICMS_DAS[i]) };
}

export const custoTotal = ({ pc, ipi_pct, icms_pct, frete_unit, st_unit }) =>
  (pc ?? 0) * (1 + (ipi_pct ?? 0) + (icms_pct ?? 0)) + (frete_unit ?? 0) + (st_unit ?? 0);

export function precos(J, classe, tributacao, das, ml) {
  const d = tributacao === 'ST' ? das.st : das.normal;
  const v = (x) => Number.isFinite(x) && x >= 0 && x < 1;
  return Object.fromEntries(FORMAS.map((f) => {
    const m = ml[classe]?.[f];
    return [f, v(m) && v(d) ? J / (1 - m) / (1 - d) : null];
  }));
}

export const margemReal = (P, J, dasItem) =>
  P ? (P * (1 - dasItem) - J) / P : null;

const r2 = (x) => Math.round(x * 100) / 100;
export function situacao(P, J, precoAvista, dasItem) {
  const pos = (x) => Number.isFinite(x) && x > 0;
  if (!pos(P) || !pos(J) || !pos(precoAvista)) return 'SEM PREÇO';
  if (margemReal(P, J, dasItem) < 0) return 'PREJUÍZO';
  return r2(P) < r2(precoAvista) ? 'ABAIXO DO ALVO' : 'OK';
}

// Lê o XML da NF-e já parseado (DOMParser no navegador, @xmldom/xmldom nos testes).
export function lerNFe(doc) {
  const filhos = (el, nome) => Array.from(el.getElementsByTagNameNS('*', nome));
  const inf = filhos(doc, 'infNFe')[0];
  if (!inf) return { erro: 'arquivo não é uma NF-e' };
  const txt = (el, nome) => filhos(el, nome)[0]?.textContent.trim() ?? '';
  // shortcut: NF-e usa ponto decimal; valor corrompido vira 0
  const num = (el, nome) => Number(txt(el, nome)) || 0;
  const emit = filhos(inf, 'emit')[0];
  const icmsTot = filhos(inf, 'ICMSTot')[0];
  if (!emit || !icmsTot || !filhos(inf, 'ide')[0]) return { erro: 'NF-e incompleta' };
  const chave = (inf.getAttribute('Id') ?? '').replace(/^NFe/, '');
  if (!/^\d{44}$/.test(chave)) return { erro: 'chave da NF-e inválida' };
  if (txt(inf, 'tpNF') === '0') return { erro: 'NF-e de entrada própria, não é nota de compra' };

  const dets = filhos(inf, 'det');
  const base = dets.map((d) => num(d, 'vProd') - num(d, 'vDesc'));
  const baseTotal = base.reduce((s, x) => s + x, 0);
  const itemTemFrete = dets.some((d) => num(d, 'vFrete') > 0);
  const freteTotal = num(icmsTot, 'vFrete');

  const itens = dets.map((d, i) => {
    const qtd = num(d, 'qCom');
    const liquido = base[i];
    const icms = filhos(d, 'ICMS')[0];
    const cst = icms ? (txt(icms, 'CST') || txt(icms, 'CSOSN')) : '';
    const freteItem = itemTemFrete ? num(d, 'vFrete')
      : freteTotal > 0 && baseTotal > 0 ? freteTotal * liquido / baseTotal : 0;
    const base0 = {
      n_item: Number(d.getAttribute('nItem')),
      cod_forn: txt(d, 'cProd'),
      descricao: txt(d, 'xProd'),
      ncm: txt(d, 'NCM'),
      cfop: txt(d, 'CFOP'),
      cst,
      unidade: txt(d, 'uCom'),
      qtd,
      pc_unit: qtd ? (liquido + num(d, 'vOutro') + num(d, 'vSeg')) / qtd : 0,
      ipi_pct: liquido > 0 ? num(d, 'vIPI') / liquido : 0,
      st_unit: qtd ? (icms ? num(icms, 'vICMSST') : 0) / qtd : 0,
      frete_unit: qtd ? freteItem / qtd : 0,
      tributacao: ['10', '60', '70', '201', '202', '203', '500'].includes(cst) ? 'ST' : 'Normal',
    };
    // CST 60/500 não traz vICMSST (ST já pago antes, embutido no vProd): st_unit fica 0
    return qtd ? base0 : { ...base0, pc_unit: 0, frete_unit: 0, st_unit: 0, aviso: 'quantidade zero' };
  });

  return {
    chave,
    numero: txt(inf, 'nNF'),
    serie: txt(inf, 'serie'),
    emit_cnpj: txt(emit, 'CNPJ'),
    emit_nome: txt(emit, 'xNome'),
    emissao: txt(inf, 'dhEmi') || txt(inf, 'dEmi'),
    vnf: num(inf, 'vNF'),
    sem_protocolo: filhos(doc, 'protNFe').length === 0,
    itens,
  };
}

// ---------- Análise fiscal: linhas da rota "historico" (itens já na unidade do Hiper) ----------
export const custoCompra = (it, nota = it) => custoTotal({
  pc: it.pc_unit, ipi_pct: it.ipi_pct, frete_unit: it.frete_unit, st_unit: it.st_unit,
  icms_pct: nota.vnf > 0 ? (nota.icms_fora_rs || 0) / nota.vnf : 0,
});
export const chaveProduto = (it) => it.codigo_hiper ? 'h' + it.codigo_hiper : it.emit_cnpj + '|' + it.cod_forn;
const dia = (s) => String(s ?? '').slice(0, 10);
const ordem = (a, b) => dia(a.emissao).localeCompare(dia(b.emissao)) || a.nota_id - b.nota_id;
function porProduto(hist) {
  const g = new Map();
  for (const it of [...hist].sort(ordem)) { const k = chaveProduto(it); if (!g.has(k)) g.set(k, []); g.get(k).push(it); }
  return g;
}
// Variação relativa sobre |base| (base negativa não inverte o sinal).
const varPct = (a, b) => b ? (a - b) / Math.abs(b) : null;
export const nivelVariacao = (p) => p >= 0.08 ? 'forte' : p >= 0.03 ? 'atencao' : '';

// desde (AAAA-MM-DD): só entra produto com última compra na janela; última vs anterior usa o histórico todo.
export function variacoes(hist, desde = "") {
  const out = [];
  for (const [chave, L] of porProduto(hist)) {
    if (L.length < 2 || dia(L.at(-1).emissao) < desde) continue;
    const u = L.at(-1), a = L.at(-2), cu = custoCompra(u), ca = custoCompra(a), c1 = custoCompra(L.find((x) => dia(x.emissao) >= desde)), pct = varPct(cu, ca);
    out.push({ chave, descricao: u.descricao, codigo_hiper: u.codigo_hiper, emit_nome: u.emit_nome, emit_cnpj: u.emit_cnpj, compras: L.length,
      ultima: { custo: cu, emissao: dia(u.emissao), numero: u.numero }, anterior: { custo: ca, emissao: dia(a.emissao), numero: a.numero },
      delta: cu - ca, pct, pctPeriodo: varPct(cu, c1), nivel: nivelVariacao(pct) });
  }
  return out.sort((x, y) => (y.pct ?? -Infinity) - (x.pct ?? -Infinity));
}

export function margemRisco(hist, produtos, parametrosPorNota) {
  const preco = new Map([...produtos].map((p) => [p.codigo, p.preco]));
  const itens = []; let semVinculo = 0;
  for (const L of porProduto(hist).values()) {
    const u = L.at(-1);
    if (!u.codigo_hiper) { semVinculo++; continue; }
    const par = parametrosPorNota[u.nota_id], das = par && par.ml ? dasEfetivo(par) : { erro: 'sem parâmetros' };
    if (das.erro) continue;
    const J = custoCompra(u), classe = u.classe || 'Demais produtos', alvo = precos(J, classe, u.tributacao, das, par.ml).avista;
    const dasItem = u.tributacao === 'ST' ? das.st : das.normal, P = preco.get(u.codigo_hiper) ?? null, sit = situacao(P, J, alvo, dasItem);
    if (sit === 'ABAIXO DO ALVO' || sit === 'PREJUÍZO')
      itens.push({ codigo_hiper: u.codigo_hiper, descricao: u.descricao, emit_nome: u.emit_nome, emissao: dia(u.emissao), J, P, alvo, margem: margemReal(P, J, dasItem), dif: alvo - P, sit });
  }
  return { itens: itens.sort((a, b) => a.margem - b.margem), semVinculo };
}

// hist já vem ordenado por emissão (rota historico). Compra do mesmo dia não compara (emissão estritamente menor).
export function anterior(hist, chave, emissao, chaveNota) {
  let r = null;
  for (const it of hist) if (chaveProduto(it) === chave && it.chave !== chaveNota && dia(it.emissao) < dia(emissao)) r = it;
  return r;
}
