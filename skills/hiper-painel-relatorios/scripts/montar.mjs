#!/usr/bin/env node
// Valida o arquivo baixado pelo puxar.js e grava o dados.json do painel.
// Uso: node montar.mjs --painel <pasta do painel> [--arquivo <json>] [--lojas '{"RAZAO":"Nome"}']
import { readFileSync, writeFileSync, existsSync, readdirSync, statSync, copyFileSync } from "node:fs";
import { join } from "node:path";
import { homedir } from "node:os";
import { pathToFileURL } from "node:url";

export function validar(d) {
  const erros = [];
  for (const k of ["faturamento", "vendas_diarias", "produtos"]) if (!Array.isArray(d?.[k])) erros.push(`falta a lista "${k}"`);
  if (erros.length) return erros;
  const dataOk = (s) => /^\d{4}-\d{2}-\d{2}$/.test(s);
  d.faturamento.forEach((x, i) => { if (!dataOk(x.data) || typeof x.valor !== "number") erros.push(`faturamento[${i}] inválido`); });
  d.vendas_diarias.forEach((x, i) => { if (!dataOk(x.data) || typeof x.operacoes !== "number") erros.push(`vendas_diarias[${i}] inválido`); });
  d.produtos.forEach((x, i) => { if (x.codigo == null || !x.produto) erros.push(`produtos[${i}] sem código ou nome`); });
  if (d.vendas_produtos !== undefined) { // opcional: vendas por produto mês a mês (#4); sem ela o painel usa a estimativa antiga
    if (!Array.isArray(d.vendas_produtos)) erros.push('"vendas_produtos" não é uma lista');
    else d.vendas_produtos.forEach((x, i) => { if (!/^\d{4}-\d{2}$/.test(x.mes) || x.codigo == null || typeof x.receita !== "number") erros.push(`vendas_produtos[${i}] inválido`); });
  }
  if (d.financeiro !== undefined) { // opcional: contas a pagar e a receber (#52 e #53)
    if (!Array.isArray(d.financeiro)) erros.push('"financeiro" não é uma lista');
    else d.financeiro.forEach((x, i) => { if (!["pagar", "receber"].includes(x.tipo) || !/^\d{4}-\d{2}-\d{2}$/.test(x.vencimento || "") || typeof x.saldo !== "number") erros.push(`financeiro[${i}] inválido`); });
  }
  if (!d.faturamento.length) erros.push("faturamento vazio: o relatório #89 não trouxe vendas no período");
  return erros.slice(0, 10);
}

export function renomearLojas(d, mapa) {
  const r = (l) => mapa[l] ?? l;
  return { ...d, faturamento: d.faturamento.map((x) => ({ ...x, loja: r(x.loja) })), vendas_diarias: d.vendas_diarias.map((x) => ({ ...x, loja: r(x.loja) })) };
}

export function resumo(d) {
  const datas = d.faturamento.map((x) => x.data).sort();
  const lf = new Set(d.faturamento.map((x) => x.loja)), lv = new Set(d.vendas_diarias.map((x) => x.loja));
  return {
    periodo: `${datas[0]} a ${datas[datas.length - 1]}`,
    faturamento_total: Math.round(d.faturamento.reduce((s, x) => s + x.valor, 0) * 100) / 100,
    lojas: [...lf], lojas_so_em_vendas: [...lv].filter((l) => !lf.has(l)),
    produtos: d.produtos.length, produtos_sem_custo: d.produtos.filter((p) => !p.custo).length,
  };
}

function maisRecente() {
  const dir = join(homedir(), "Downloads");
  const c = readdirSync(dir).filter((f) => /^dados-painel-.*\.(json|tmp)$/i.test(f) || /\.tmp$/i.test(f))
    .map((f) => ({ f: join(dir, f), t: statSync(join(dir, f)).mtimeMs })).sort((a, b) => b.t - a.t);
  for (const { f } of c) { try { const d = JSON.parse(readFileSync(f, "utf8")); if (d && d.faturamento) return f; } catch {} }
  return null;
}

function main(argv) {
  const arg = (n) => { const i = argv.indexOf(n); return i >= 0 ? argv[i + 1] : undefined; };
  const painel = arg("--painel");
  if (!painel || !existsSync(join(painel, "index.html"))) throw new Error("passe --painel com a pasta que tem o index.html do painel");
  const arquivo = arg("--arquivo") || maisRecente();
  if (!arquivo) throw new Error("não achei dados-painel-*.json em Downloads; passe --arquivo");
  let d = JSON.parse(readFileSync(arquivo, "utf8"));
  if (arg("--lojas")) d = renomearLojas(d, JSON.parse(arg("--lojas")));
  const erros = validar(d);
  if (erros.length) throw new Error("arquivo inválido:\n- " + erros.join("\n- "));
  const destino = join(painel, "dados.json");
  if (existsSync(destino)) copyFileSync(destino, join(painel, "dados.anterior.json"));
  writeFileSync(destino, JSON.stringify(d));
  const r = resumo(d);
  console.log(`Origem: ${arquivo}\nGravado: ${destino}\nEmpresa: ${d.empresa || "(sem nome)"}  Atualizado em: ${d.atualizado_em}`);
  console.log(`Período: ${r.periodo}  Faturamento: R$ ${r.faturamento_total.toLocaleString("pt-BR")}`);
  console.log(`Lojas: ${r.lojas.join(", ")}  Produtos: ${r.produtos} (${r.produtos_sem_custo} sem custo)`);
  if (r.lojas_so_em_vendas.length) console.log(`AVISO: lojas que só aparecem nas vendas diárias (use --lojas): ${r.lojas_so_em_vendas.join(", ")}`);
}

if (import.meta.url === pathToFileURL(process.argv[1]).href) {
  try { main(process.argv.slice(2)); } catch (e) { console.error("Erro: " + e.message); process.exit(1); }
}
