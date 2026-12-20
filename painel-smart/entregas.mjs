// Regras puras da tela de entregas. Sem dependências.
const ROTULOS = { aguardando: 'Aguardando', em_rota: 'Em rota', entregue: 'Entregue', nao_entregue: 'Não entregue', cancelado: 'Cancelado' };
export const rotuloStatus = (s) => ROTULOS[s] ?? String(s);

// Um grupo por carro (mesmo vazio) e, se houver, "Sem carro" (carro: null) no fim.
export function agruparPorCarro(pedidos, carros) {
  const grupos = carros.map(carro => ({ carro, pedidos: pedidos.filter(p => p.carro_id != null && Number(p.carro_id) === Number(carro.id)) }));
  const ids = new Set(carros.map(c => Number(c.id)));
  const sem = pedidos.filter(p => p.carro_id == null || !ids.has(Number(p.carro_id)));
  if (sem.length) grupos.push({ carro: null, pedidos: sem });
  return grupos.map(g => ({ ...g, qtd: g.pedidos.length }));
}

// Entregador só mexe em pedido do dia, do carro que a escala de hoje lhe deu. hoje = 'AAAA-MM-DD'.
export const podeEntregador = (pedido, escala, usuarioId, hoje) =>
  String(pedido.data_entrega).slice(0, 10) === hoje && pedido.carro_id != null &&
  escala.some(e => String(e.data).slice(0, 10) === hoje && Number(e.carro_id) === Number(pedido.carro_id) && Number(e.usuario_id) === Number(usuarioId));
