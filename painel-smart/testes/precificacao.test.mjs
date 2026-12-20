import { test } from 'node:test';
import assert from 'node:assert/strict';
import { PARAMETROS_PADRAO, dasEfetivo, custoTotal, precos, margemReal, situacao } from '../precificacao.mjs';

const perto = (a, b) => assert.ok(Math.abs(a - b) < 1e-6, `${a} != ${b}`);
const ml = PARAMETROS_PADRAO.ml;

test('dasEfetivo sem dados -> erro', () => {
  assert.ok(dasEfetivo({ rbt12: null, das_pgdas: null }).erro);
});
test('dasEfetivo faixa 500000', () => {
  const d = dasEfetivo({ rbt12: 500000 });
  perto(d.normal, 0.06728);
  perto(d.st, 0.06728 * (1 - 0.335));
});
test('dasEfetivo faixa 1 e das_pgdas', () => {
  perto(dasEfetivo({ rbt12: 100000 }).normal, 0.04);
  perto(dasEfetivo({ das_pgdas: 0.05 }).normal, 0.05);
});
test('dasEfetivo faixa 6 (ST sem desconto de ICMS)', () => {
  const d = dasEfetivo({ rbt12: 4000000 });
  perto(d.st, d.normal);
});
test('custoTotal', () => {
  perto(custoTotal({ pc: 20, ipi_pct: 0, icms_pct: 0.17, frete_unit: 0, st_unit: 0 }), 23.4);
});
test('precos Normal e ST', () => {
  const das = { normal: 0.04, st: 0.0264 };
  perto(precos(23.4, 'Demais produtos', 'Normal', das, ml).avista, 32.5);
  perto(precos(23.4, 'Demais produtos', 'ST', das, ml).avista, 31.2 / 0.9736);
});
test('margemReal e situacao', () => {
  perto(margemReal(35, 23.4, 0.04), 0.2914285714);
  assert.equal(margemReal(null, 23.4, 0.04), null);
  assert.equal(situacao(35, 23.4, 32.5, 0.04), 'OK');
  assert.equal(situacao(30, 23.4, 32.5, 0.04), 'ABAIXO DO ALVO');
  assert.equal(situacao(20, 23.4, 32.5, 0.04), 'PREJUÍZO');
  assert.equal(situacao(null, 23.4, 32.5, 0.04), 'SEM PREÇO');
  assert.equal(situacao(0, 23.4, 32.5, 0.04), 'SEM PREÇO');
});

test('precos com ML ou DAS invalido -> null', () => {
  const das = { normal: 0.04, st: 0.03 };
  const mlRuim = { 'Demais produtos': { ...ml['Demais produtos'], avista: 1, '3x': -0.1 } };
  const p = precos(23.4, 'Demais produtos', 'Normal', das, mlRuim);
  assert.equal(p.avista, null);
  assert.equal(p['3x'], null);
  assert.ok(p['6x'] > 0);
  assert.equal(precos(23.4, 'Demais produtos', 'Normal', { normal: 1, st: 1 }, ml).avista, null);
});
test('situacao com J/precoAvista invalidos -> SEM PRECO', () => {
  assert.equal(situacao(35, NaN, 32.5, 0.04), 'SEM PREÇO');
  assert.equal(situacao(35, 23.4, NaN, 0.04), 'SEM PREÇO');
  assert.equal(situacao(35, 0, 32.5, 0.04), 'SEM PREÇO');
});
test('dasEfetivo valida entradas', () => {
  assert.ok(dasEfetivo({ das_pgdas: 6 }).erro.startsWith('DAS do PGDAS'));
  assert.ok(dasEfetivo({ das_pgdas: -0.1 }).erro);
  assert.ok(dasEfetivo({ rbt12: -1 }).erro);
  assert.ok(dasEfetivo({ rbt12: NaN }).erro);
  assert.equal(dasEfetivo({ rbt12: 4800001 }).erro, 'acima do limite do Simples');
  assert.ok(!dasEfetivo({ rbt12: 4800000 }).erro);
});
test('dasEfetivo na fronteira da faixa 1', () => {
  perto(dasEfetivo({ rbt12: 180000 }).normal, 0.04);
  perto(dasEfetivo({ rbt12: 180000.01 }).normal, 0.04);
});
test('custoTotal trata undefined como 0', () => {
  perto(custoTotal({ pc: 20, icms_pct: 0.17 }), 23.4);
});

// ---- lerNFe ----
import { readFileSync } from 'node:fs';
import { DOMParser } from '@xmldom/xmldom';
import { lerNFe } from '../precificacao.mjs';
const xml = readFileSync(new URL('./fixtures/nfe-exemplo.xml', import.meta.url), 'utf8');
const parse = (t) => new DOMParser().parseFromString(t, 'application/xml');

test('lerNFe cabecalho', () => {
  const n = lerNFe(parse(xml));
  assert.equal(n.chave, '35261299999999000199550010000012341000012349');
  assert.equal(n.numero, '1234');
  assert.equal(n.serie, '1');
  assert.equal(n.emit_cnpj, '99999999000199');
  assert.equal(n.emit_nome, 'FORNECEDOR FICTICIO LTDA');
  assert.equal(n.emissao, '2026-11-20T10:30:00-03:00');
  assert.equal(n.vnf, 1000);
  assert.equal(n.sem_protocolo, false);
  assert.equal(n.itens.length, 3);
});
test('lerNFe itens: desconto, ST+IPI, outros/seguro, frete rateado', () => {
  const [a, b, c] = lerNFe(parse(xml)).itens;
  assert.equal(a.n_item, 1); assert.equal(a.cod_forn, 'A-001'); assert.equal(a.cst, '102');
  perto(a.pc_unit, 18); perto(a.ipi_pct, 0); assert.equal(a.tributacao, 'Normal');
  perto(b.pc_unit, 100); perto(b.ipi_pct, 0.1); perto(b.st_unit, 0); // CST 60: ST já embutido
  assert.equal(b.cst, '60'); assert.equal(b.tributacao, 'ST');
  perto(c.pc_unit, 53); assert.equal(c.cst, '10'); assert.equal(c.tributacao, 'ST'); perto(c.st_unit, 4);
  perto(a.st_unit, 0);
  // frete 30 rateado por (vProd - vDesc): 180, 500, 200 de 880
  perto(a.frete_unit, (30 * 180 / 880) / 10);
  perto(b.frete_unit, (30 * 500 / 880) / 5);
  perto(c.frete_unit, (30 * 200 / 880) / 4);
});
test('lerNFe sem infNFe -> erro', () => {
  assert.deepEqual(lerNFe(parse('<x/>')), { erro: 'arquivo não é uma NF-e' });
});
test('lerNFe sem protNFe avisa', () => {
  const n = lerNFe(parse(xml.replace(/<protNFe[\s\S]*<\/protNFe>/, '')));
  assert.equal(n.sem_protocolo, true);
});
test('lerNFe tpNF=0 (entrada propria) rejeitado', () => {
  assert.ok(lerNFe(parse(xml.replace('<tpNF>1</tpNF>', '<tpNF>0</tpNF>'))).erro);
});

const item = (t, n = 1) => lerNFe(parse(t)).itens[n - 1];
test('lerNFe aceita NFe solta sem nfeProc', () => {
  const t = xml.replace(/<nfeProc[^>]*>/, '').replace('</nfeProc>', '').replace(/<protNFe[\s\S]*<\/protNFe>/, '');
  const n = lerNFe(parse(t));
  assert.equal(n.itens.length, 3); assert.equal(n.sem_protocolo, true);
});
test('lerNFe sem emit/ide/total -> incompleta', () => {
  for (const re of [/<emit>[\s\S]*<\/emit>/, /<ide>[\s\S]*<\/ide>/, /<total>[\s\S]*<\/total>/])
    assert.deepEqual(lerNFe(parse(xml.replace(re, ''))), { erro: 'NF-e incompleta' });
});
test('lerNFe chave curta -> erro', () => {
  assert.deepEqual(lerNFe(parse(xml.replace('Id="NFe3526', 'Id="NFe35'))), { erro: 'chave da NF-e inválida' });
});
test('lerNFe frete por item tem prioridade sobre o total', () => {
  const t = xml.replace('<vProd>200.00</vProd><vDesc>20.00</vDesc>', '<vProd>200.00</vProd><vFrete>9.00</vFrete><vDesc>20.00</vDesc>');
  const n = lerNFe(parse(t));
  perto(n.itens[0].frete_unit, 0.9); perto(n.itens[1].frete_unit, 0);
});
test('lerNFe CSOSN 201 e 500 -> ST', () => {
  for (const c of ['201', '500'])
    assert.equal(item(xml.replace('<CSOSN>102</CSOSN>', `<CSOSN>${c}</CSOSN>`)).tributacao, 'ST');
});
test('lerNFe qCom 0 -> aviso sem Infinity', () => {
  const i = item(xml.replace('<qCom>10.0000</qCom>', '<qCom>0</qCom>'));
  assert.equal(i.aviso, 'quantidade zero');
  assert.equal(i.pc_unit, 0); assert.equal(i.frete_unit, 0); assert.equal(i.st_unit, 0);
});
test('lerNFe sem frete no total -> 0', () => {
  const i = item(xml.replace('<vFrete>30.00</vFrete>', ''));
  assert.equal(i.frete_unit, 0);
});

// ---------- Análise fiscal ----------
import { custoCompra, chaveProduto, variacoes, margemRisco, anterior } from '../precificacao.mjs';
const compra = (o) => ({ nota_id: 1, chave: 'A', numero: '1', emissao: '2026-10-01', emit_cnpj: '11', emit_nome: 'Forn', vnf: 1000, icms_fora_rs: 0,
  cod_forn: 'X', descricao: 'Luva', codigo_hiper: 7, classe: 'Demais produtos', tributacao: 'Normal', pc_unit: 10, ipi_pct: 0, st_unit: 0, frete_unit: 0, qtd: 1, ...o });

test('custoCompra soma IPI, ICMS da guia rateado, frete e ST', () => {
  perto(custoCompra(compra({ pc_unit: 20, ipi_pct: 0.1, icms_fora_rs: 170, vnf: 1000, frete_unit: 1, st_unit: 0.5 })), 20 * 1.27 + 1.5);
  perto(custoCompra(compra({ vnf: 0, icms_fora_rs: 50 })), 10);
});
test('chaveProduto usa código Hiper, senão CNPJ + código do fornecedor', () => {
  assert.equal(chaveProduto(compra({})), 'h7');
  assert.equal(chaveProduto(compra({ codigo_hiper: null })), '11|X');
});
test('variacoes: pc 10 -> 11 dá 10% e R$ 1; ordena por maior variação; ignora compra única', () => {
  const h = [
    compra({ nota_id: 1, emissao: '2026-08-01', pc_unit: 8 }),
    compra({ nota_id: 2, emissao: '2026-09-01', pc_unit: 10 }),
    compra({ nota_id: 3, emissao: '2026-10-01', pc_unit: 11 }),
    compra({ nota_id: 2, emissao: '2026-09-01', codigo_hiper: 9, pc_unit: 10 }),
    compra({ nota_id: 3, emissao: '2026-10-01', codigo_hiper: 9, pc_unit: 10.2 }),
    compra({ nota_id: 3, emissao: '2026-10-01', codigo_hiper: 5 }),
  ];
  const v = variacoes(h);
  assert.equal(v.length, 2);
  assert.equal(v[0].chave, 'h7'); perto(v[0].pct, 0.1); perto(v[0].delta, 1); perto(v[0].pctPeriodo, 11 / 8 - 1);
  assert.equal(v[0].compras, 3); assert.equal(v[0].nivel, 'forte');
  perto(v[1].pct, 0.02); assert.equal(v[1].nivel, '');
  assert.equal(variacoes([compra({ pc_unit: 10 }), compra({ nota_id: 2, emissao: '2026-11-01', pc_unit: 10.3 })])[0].nivel, 'atencao');
});
test('margemRisco: só abaixo do alvo e prejuízo, pior margem primeiro, conta sem vínculo', () => {
  const par = { 1: { rbt12: 100000, das_pgdas: null, ml: ml } }; // DAS 4%; J 10 -> à vista 10/0,75/0,96 = 13,8889
  const h = [compra({ codigo_hiper: 1 }), compra({ codigo_hiper: 2 }), compra({ codigo_hiper: 3 }), compra({ codigo_hiper: null, cod_forn: 'Y' }), compra({ codigo_hiper: 4 })];
  const prods = [{ codigo: 1, preco: 13 }, { codigo: 2, preco: 9 }, { codigo: 3, preco: 20 }];
  const r = margemRisco(h, prods, par);
  assert.equal(r.semVinculo, 1);
  assert.deepEqual(r.itens.map((x) => [x.codigo_hiper, x.sit]), [[2, 'PREJUÍZO'], [1, 'ABAIXO DO ALVO']]);
  perto(r.itens[1].alvo, 10 / 0.75 / 0.96); perto(r.itens[1].dif, 10 / 0.75 / 0.96 - 13); perto(r.itens[0].margem, (9 * 0.96 - 10) / 9);
});
test('margemRisco usa a última compra de cada produto', () => {
  const par = { 1: { rbt12: 100000, ml }, 2: { rbt12: 100000, ml } };
  const h = [compra({ nota_id: 1, emissao: '2026-01-01', pc_unit: 5 }), compra({ nota_id: 2, emissao: '2026-02-01', pc_unit: 10 })];
  perto(margemRisco(h, [{ codigo: 7, preco: 13 }], par).itens[0].J, 10);
});
test('anterior: compra anterior do mesmo produto, de outra nota e emissão menor', () => {
  const h = [compra({ chave: 'A', emissao: '2026-09-01', pc_unit: 10 }), compra({ chave: 'B', emissao: '2026-10-01', pc_unit: 11 }), compra({ chave: 'C', emissao: '2026-11-01', pc_unit: 12 })];
  assert.equal(anterior(h, 'h7', '2026-11-01T10:00:00-03:00', 'C').pc_unit, 11);
  assert.equal(anterior(h, 'h7', '2026-10-01', 'B').pc_unit, 10);
  assert.equal(anterior(h, 'h7', '2026-09-01', 'A'), null);
  assert.equal(anterior(h, 'h9', '2026-12-01', 'Z'), null);
});
test("variacoes com janela: última vs anterior usa o histórico todo; 1ª vs última só na janela", () => {
  const h = [compra({ nota_id: 1, emissao: "2026-05-16", pc_unit: 10 }), compra({ nota_id: 2, emissao: "2026-11-22", pc_unit: 11 }),
    compra({ nota_id: 1, emissao: "2026-05-16", codigo_hiper: 8 }), compra({ nota_id: 3, emissao: "2026-06-01", codigo_hiper: 8, pc_unit: 12 })];
  const v = variacoes(h, "2026-09-03");
  assert.equal(v.length, 1); assert.equal(v[0].chave, "h7"); perto(v[0].pct, 0.1); perto(v[0].pctPeriodo, 0);
});
