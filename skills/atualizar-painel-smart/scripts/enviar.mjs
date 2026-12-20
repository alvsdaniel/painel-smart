#!/usr/bin/env node
// Envia o dados.json do painel da Smart para a API na Hostinger (api/ingest.php), que grava no MySQL.
// Uso: node enviar.mjs [--arquivo <dados.json>] [--simular]
//   --arquivo  padrão: dados.json da pasta do painel (PAINEL_PASTA no .env ou o caminho padrão abaixo)
//   --simular  valida e mostra o que seria enviado, sem enviar nada
// Configuração em ../.env (nunca vai para o git): PAINEL_URL, PAINEL_TOKEN, opcional PAINEL_PASTA.
import { readFileSync, existsSync } from "node:fs";
import { join, dirname } from "node:path";
import { homedir } from "node:os";
import { fileURLToPath, pathToFileURL } from "node:url";

const AQUI = dirname(fileURLToPath(import.meta.url));
const PASTA_PADRAO = "<pasta-do-projeto>/painel-smart";

export function lerEnv(arquivo) {
  const env = {};
  if (!existsSync(arquivo)) return env;
  for (const linha of readFileSync(arquivo, "utf8").split(/\r?\n/)) {
    const m = linha.match(/^\s*([A-Z_]+)\s*=\s*(.*?)\s*$/);
    if (m && !linha.trim().startsWith("#")) env[m[1]] = m[2].replace(/^["']|["']$/g, "");
  }
  return env;
}

/** Só HTTPS (ou localhost em teste): a chave de envio não pode trafegar aberta pela internet. */
export function urlSegura(u) {
  let x; try { x = new URL(u); } catch { return false; }
  return x.protocol === "https:" || (x.protocol === "http:" && ["localhost", "127.0.0.1"].includes(x.hostname));
}

async function main(argv) {
  const arg = (n) => { const i = argv.indexOf(n); return i >= 0 ? argv[i + 1] : undefined; };
  const env = lerEnv(join(AQUI, "..", ".env"));
  const { validar, resumo } = await import(pathToFileURL(join(homedir(), ".claude/skills/hiper-painel-relatorios/scripts/montar.mjs")).href);

  const arquivo = arg("--arquivo") || join(env.PAINEL_PASTA || PASTA_PADRAO, "dados.json");
  if (!existsSync(arquivo)) throw new Error(`não achei ${arquivo}. Rode antes o montar.mjs da skill hiper-painel-relatorios.`);
  const d = JSON.parse(readFileSync(arquivo, "utf8"));
  const erros = validar(d);
  if (erros.length) throw new Error("dados inválidos, nada foi enviado:\n- " + erros.join("\n- "));
  const r = resumo(d);
  console.log(`Arquivo: ${arquivo}\nEmpresa: ${d.empresa || "(sem nome)"}  Período: ${r.periodo}  Faturamento: R$ ${r.faturamento_total.toLocaleString("pt-BR")}`);
  console.log(`Lojas: ${r.lojas.join(", ")}  Produtos: ${r.produtos}  Vendas diárias: ${d.vendas_diarias.length}  Linhas de faturamento: ${d.faturamento.length}`);
  if (argv.includes("--simular")) { console.log("Simulação: nada foi enviado."); return; }

  if (!env.PAINEL_URL || !env.PAINEL_TOKEN) throw new Error("faltam PAINEL_URL e PAINEL_TOKEN no .env da skill (veja .env.example)");
  if (!urlSegura(env.PAINEL_URL)) throw new Error("PAINEL_URL precisa ser https://");

  const ctl = new AbortController(), t = setTimeout(() => ctl.abort(), 120000);
  let resp, texto;
  try {
    resp = await fetch(env.PAINEL_URL, { method: "POST", signal: ctl.signal, headers: { "Content-Type": "application/json", "X-Painel-Token": env.PAINEL_TOKEN }, body: JSON.stringify(d) });
    texto = await resp.text();
  } catch (e) { throw new Error("não consegui falar com a Hostinger: " + (e.name === "AbortError" ? "demorou mais de 2 min" : e.message)); }
  finally { clearTimeout(t); }

  let j; try { j = JSON.parse(texto); } catch { j = null; }
  if (!resp.ok || !j?.ok) throw new Error(`a Hostinger recusou (HTTP ${resp.status}): ${j?.erro || texto.slice(0, 200)}`);
  console.log(`Gravado no banco: ${j.faturamento} linhas de faturamento, ${j.vendas_diarias} de vendas diárias, ${j.produtos} produtos, ${j.vendas_produtos ?? 0} de vendas por produto, ${j.financeiro ?? 0} títulos financeiros. Período ${j.periodo.join(" a ")}.`);
  if (Array.isArray(d.vendas_produtos) && d.vendas_produtos.length && !j.vendas_produtos) console.log("AVISO: o servidor não gravou vendas_produtos (ingest.php antigo ou tabela ausente).");
  if (Array.isArray(d.financeiro) && d.financeiro.length && !j.financeiro) console.log("AVISO: o servidor não gravou o financeiro (ingest.php antigo ou tabela financeiro_titulos ausente).");
}

if (import.meta.url === pathToFileURL(process.argv[1]).href) {
  main(process.argv.slice(2)).catch((e) => { console.error("Erro: " + e.message); process.exit(1); });
}
