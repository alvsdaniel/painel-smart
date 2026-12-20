#!/usr/bin/env node
// Teste de fumaça do login, rodado de fora contra o painel no ar (ou contra o servidor de teste).
// Uso: PAINEL_BASE=https://painel.exemplo.com.br ADMIN_USER=.. ADMIN_PASS=.. FIN_USER=.. FIN_PASS=.. node teste-fumaca.mjs
// NÃO suba este arquivo para o servidor. Cria um usuário fiscal temporário (excluído no fim) e, nos casos do precificador,
// notas de teste com chave aleatória (não há rota para apagá-las: remova de prec_notas à mão) e altera meta.precificacao (restaurada no fim).
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { DOMParser } from "@xmldom/xmldom";
import { lerNFe, PARAMETROS_PADRAO } from "../precificacao.mjs";

const base = (process.env.PAINEL_BASE || "").replace(/\/$/, "");
const { ADMIN_USER, ADMIN_PASS, FIN_USER, FIN_PASS } = process.env;
if (!base || !ADMIN_USER || !ADMIN_PASS || !FIN_USER || !FIN_PASS) { console.error("Defina PAINEL_BASE, ADMIN_USER, ADMIN_PASS, FIN_USER e FIN_PASS."); process.exit(2); }

/** Cliente com cookie próprio, como um navegador. */
function cliente() {
  let cookie = "";
  return async (caminho, corpo, metodo = "POST") => {
    const opc = { headers: { ...(cookie ? { Cookie: cookie } : {}) }, redirect: "manual" };
    if (corpo !== undefined) { opc.method = metodo; opc.headers["Content-Type"] = "application/json"; opc.headers["X-Painel"] = "1"; opc.body = JSON.stringify(corpo); }
    const r = await fetch(base + caminho, opc);
    const sc = r.headers.get("set-cookie"); if (sc) cookie = sc.split(";")[0];
    let j = null; try { j = await r.json(); } catch { /* sem JSON */ }
    return { status: r.status, j };
  };
}
const testes = [];
const t = (nome, fn) => testes.push([nome, fn]);

t("sem login, a API de dados recusa", async () => { assert.equal((await cliente()("/api/dados.php")).status, 401); });
t("senha errada não entra", async () => { assert.equal((await cliente()("/api/auth.php?acao=entrar", { usuario: ADMIN_USER, senha: "errada-de-proposito", perfil: "admin" })).status, 401); });
t("POST sem o cabeçalho X-Painel é recusado", async () => {
  const r = await fetch(base + "/api/auth.php?acao=entrar", { method: "POST", headers: { "Content-Type": "application/json" }, body: "{}" });
  assert.equal(r.status, 400);
});
t("arquivos internos não aparecem", async () => {
  for (const f of ["/api/config.php", "/api/sessao.php", "/api/db.php", "/dados.json"]) assert.ok([403, 404].includes((await fetch(base + f)).status), f);
});
t("admin entra, vê tudo e lista usuários", async () => {
  const c = cliente();
  assert.equal((await c("/api/auth.php?acao=entrar", { usuario: ADMIN_USER, senha: ADMIN_PASS, perfil: "admin" })).status, 200);
  const d = await c("/api/dados.php"); assert.equal(d.status, 200); assert.ok(d.j.faturamento.length > 0, "admin sem faturamento");
  assert.equal((await c("/api/auth.php?acao=usuarios")).status, 200);
});
t("financeiro só recebe títulos e não gerencia usuários", async () => {
  const c = cliente();
  assert.equal((await c("/api/auth.php?acao=entrar", { usuario: FIN_USER, senha: FIN_PASS, perfil: "financeiro" })).status, 200);
  const d = await c("/api/dados.php"); assert.equal(d.status, 200);
  assert.equal(d.j.faturamento.length, 0); assert.equal(d.j.produtos.length, 0); assert.equal(d.j.vendas_diarias.length, 0); assert.ok(d.j.financeiro.length > 0);
  assert.equal((await c("/api/auth.php?acao=usuarios")).status, 403);
});
t("fiscal (criado pelo admin) é barrado em dados.php e some depois de excluído", async () => {
  const adm = cliente(), nome = "fiscal.teste." + Date.now().toString(36).slice(-6), senha = "Fiscal-" + Math.random().toString(36).slice(2, 12);
  assert.equal((await adm("/api/auth.php?acao=entrar", { usuario: ADMIN_USER, senha: ADMIN_PASS, perfil: "admin" })).status, 200);
  assert.equal((await adm("/api/auth.php?acao=criar", { nome: "Fiscal Teste", usuario: nome, senha, perfil: "fiscal" })).status, 200);
  try {
    const c = cliente();
    assert.equal((await c("/api/auth.php?acao=entrar", { usuario: nome, senha, perfil: "fiscal" })).status, 200);
    const d = await c("/api/dados.php"); assert.equal(d.status, 403); assert.equal(d.j.erro, "sem permissão para isto");
    assert.equal((await c("/api/auth.php?acao=usuarios")).status, 403);
  } finally {
    const id = (await adm("/api/auth.php?acao=usuarios")).j.usuarios.find((u) => u.usuario === nome)?.id;
    if (id) await adm("/api/auth.php?acao=excluir", { id });
  }
});
t("perfil trocado na tela é recusado", async () => { assert.equal((await cliente()("/api/auth.php?acao=entrar", { usuario: FIN_USER, senha: FIN_PASS, perfil: "admin" })).status, 401); });
t("depois de sair, a sessão não vale mais", async () => {
  const c = cliente(); await c("/api/auth.php?acao=entrar", { usuario: ADMIN_USER, senha: ADMIN_PASS, perfil: "admin" });
  await c("/api/auth.php?acao=sair", {}); assert.equal((await c("/api/dados.php")).status, 401);
});

/** Cria um fiscal temporário, roda fn(clienteFiscal, clienteAdmin) e exclui o fiscal no fim. */
async function comFiscal(fn) {
  const adm = cliente(), nome = "fiscal.teste." + Date.now().toString(36).slice(-6), senha = "Fiscal-" + Math.random().toString(36).slice(2, 12);
  assert.equal((await adm("/api/auth.php?acao=entrar", { usuario: ADMIN_USER, senha: ADMIN_PASS, perfil: "admin" })).status, 200);
  assert.equal((await adm("/api/auth.php?acao=criar", { nome: "Fiscal Teste", usuario: nome, senha, perfil: "fiscal" })).status, 200);
  try {
    const c = cliente();
    assert.equal((await c("/api/auth.php?acao=entrar", { usuario: nome, senha, perfil: "fiscal" })).status, 200);
    await fn(c, adm);
  } finally {
    const id = (await adm("/api/auth.php?acao=usuarios")).j.usuarios.find((u) => u.usuario === nome)?.id;
    if (id) await adm("/api/auth.php?acao=excluir", { id });
  }
}
/** Corpo de "salvar" a partir da fixture, com chave aleatória (a real só salvaria uma vez). */
function corpoSalvar() {
  const n = lerNFe(new DOMParser().parseFromString(readFileSync(new URL("./fixtures/nfe-exemplo.xml", import.meta.url), "utf8"), "text/xml"));
  assert.ok(!n.erro, n.erro);
  const chave = String(Date.now()).padStart(13, "0") + String(Math.floor(Math.random() * 1e15)).padStart(15, "0") + "0".repeat(16);
  const { itens, ...nota } = n;
  return { nota: { ...nota, chave: chave.slice(0, 44) }, itens: itens.map((i) => ({ ...i, codigo_hiper: 1, classe: "Demais produtos" })), icms_fora_rs: 0 };
}
const mlCom = (v) => Object.fromEntries(Object.entries(PARAMETROS_PADRAO.ml).map(([c, f]) => [c, Object.fromEntries(Object.keys(f).map((k) => [k, v]))]));

t("precificador: sem login recusa; fiscal salva (201), repete (409) e não edita parâmetros (403)", async () => {
  assert.equal((await cliente()("/api/precificacao.php?acao=contexto")).status, 401);
  await comFiscal(async (c) => {
    const ctx = await c("/api/precificacao.php?acao=contexto"); assert.equal(ctx.status, 200); assert.ok(Array.isArray(ctx.j.produtos));
    const corpo = corpoSalvar();
    const a = await c("/api/precificacao.php?acao=salvar", corpo); assert.equal(a.status, 201); assert.ok(a.j.id > 0);
    const b = await c("/api/precificacao.php?acao=salvar", corpo); assert.equal(b.status, 409); assert.equal(b.j.id, a.j.id);
    assert.equal((await c("/api/precificacao.php?acao=parametros", { rbt12: null, das_pgdas: null, ml: mlCom(0.3) }, "PUT")).status, 403);
    assert.ok((await c("/api/precificacao.php?acao=notas")).j.some((x) => x.id === a.j.id));
    const v = await c("/api/precificacao.php?acao=vinculos", { cnpj: corpo.nota.emit_cnpj, codigos: [corpo.itens[0].cod_forn] });
    assert.equal(v.status, 200); assert.equal(v.j.vinculos[0].codigo_hiper, 1);
    const h = await c("/api/precificacao.php?acao=historico"); assert.equal(h.status, 200);
    const meus = h.j.itens.filter((x) => x.nota_id === a.j.id);
    assert.equal(meus.length, corpo.itens.length); assert.equal(typeof meus[0].pc_unit, "number"); assert.ok(h.j.parametros[a.j.id].ml);
  });
  assert.equal((await cliente()("/api/precificacao.php?acao=historico")).status, 401);
});
t("precificador: PUT sem X-Painel é recusado (400)", async () => {
  const adm = cliente(); await adm("/api/auth.php?acao=entrar", { usuario: ADMIN_USER, senha: ADMIN_PASS, perfil: "admin" });
  const r = await fetch(base + "/api/precificacao.php?acao=parametros", { method: "PUT", headers: { "Content-Type": "application/json" }, body: "{}" });
  assert.equal(r.status, 400);
});
t("precificador: validações (ml = 1, chave de 43 dígitos, item repetido) dão 422", async () => {
  await comFiscal(async (c, adm) => {
    const ruim = corpoSalvar(); ruim.nota.chave = ruim.nota.chave.slice(0, 43);
    assert.equal((await c("/api/precificacao.php?acao=salvar", ruim)).status, 422);
    const dup = corpoSalvar(); dup.itens.push({ ...dup.itens[0] });
    assert.equal((await c("/api/precificacao.php?acao=salvar", dup)).status, 422);
    const neg = corpoSalvar(); neg.itens[0].qtd = -1;
    assert.equal((await c("/api/precificacao.php?acao=salvar", neg)).status, 422);
    const put = (corpo) => adm("/api/precificacao.php?acao=parametros", corpo, "PUT");
    assert.equal((await put({ rbt12: null, das_pgdas: null, ml: mlCom(1) })).status, 422);
    assert.equal((await put({ rbt12: 5000000, das_pgdas: null, ml: mlCom(0.3) })).status, 422);
    assert.equal((await put({ rbt12: null, das_pgdas: 1, ml: mlCom(0.3) })).status, 422);
    const faltando = mlCom(0.3); delete faltando["Intermediário"];
    assert.equal((await put({ rbt12: null, das_pgdas: null, ml: faltando })).status, 422);
  });
});
t("precificador: a nota guarda os parâmetros da hora do salvamento mesmo depois de um PUT", async () => {
  await comFiscal(async (c, adm) => {
    const url = "/api/precificacao.php?acao=";
    const antes = (await adm(url + "contexto")).j.parametros ?? PARAMETROS_PADRAO;
    try {
      const id = (await c(url + "salvar", corpoSalvar())).j.id; assert.ok(id > 0);
      assert.deepEqual((await c(url + "nota&id=" + id)).j.parametros, antes);
      assert.equal((await adm(url + "parametros", { rbt12: 500000, das_pgdas: null, ml: mlCom(0.111) }, "PUT")).status, 200);
      assert.equal((await adm(url + "contexto")).j.parametros.ml["Produto isca"].avista, 0.111);
      const depois = await c(url + "nota&id=" + id);
      assert.deepEqual(depois.j.parametros, antes); assert.ok(depois.j.itens.length > 0);
    } finally { await adm(url + "parametros", antes, "PUT"); }
  });
});

t("precificador: fator do vínculo é preservado quando a nota seguinte só traz a classe; qtd 0 dá 422", async () => {
  await comFiscal(async (c) => {
    const url = "/api/precificacao.php?acao=", cnpj = "99999999000199";
    const cod = "FATOR-" + Date.now().toString(36);
    const nota = (extra) => { const b = corpoSalvar(); b.nota.emit_cnpj = cnpj; b.itens = [{ ...b.itens[0], n_item: 1, cod_forn: cod, ...extra }]; return b; };
    assert.equal((await c(url + "salvar", nota({ codigo_hiper: 1, classe: "Demais produtos", fator: 10 }))).status, 201);
    const soClasse = nota({ codigo_hiper: null, classe: "Intermediário" }); delete soClasse.itens[0].fator;
    assert.equal((await c(url + "salvar", soClasse)).status, 201);
    const v = (await c(url + "vinculos", { cnpj, codigos: [cod] })).j.vinculos[0];
    assert.equal(v.fator, 10); assert.equal(v.classe, "Intermediário"); assert.equal(v.codigo_hiper, 1);
    assert.equal((await c(url + "salvar", nota({ qtd: 0 }))).status, 422);
  });
});

let falhas = 0;
for (const [nome, fn] of testes) { try { await fn(); console.log("ok   " + nome); } catch (e) { falhas++; console.log("FALHOU " + nome + "\n     " + e.message); } }
console.log(falhas ? `\n${falhas} falha(s).` : "\nTudo certo."); process.exit(falhas ? 1 : 0);
