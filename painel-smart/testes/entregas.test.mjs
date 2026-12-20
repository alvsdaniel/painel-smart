import { test } from 'node:test';
import assert from 'node:assert/strict';
import { agruparPorCarro, rotuloStatus, podeEntregador } from '../entregas.mjs';

const carros = [{ id: 1, nome: 'Saveiro Branca' }, { id: 2, nome: 'Doblô' }];

test('agruparPorCarro: 2 na Saveiro, 1 sem carro', () => {
  const g = agruparPorCarro([{ id_hiper: 'a', carro_id: 1 }, { id_hiper: 'b', carro_id: '1' }, { id_hiper: 'c', carro_id: null }], carros);
  assert.equal(g.find(x => x.carro?.id === 1).qtd, 2);
  const sem = g.find(x => !x.carro);
  assert.equal(sem.qtd, 1);
  assert.equal(sem.pedidos[0].id_hiper, 'c');
});
test('agruparPorCarro: sem pedidos sem carro, não cria grupo "Sem carro"', () => {
  assert.equal(agruparPorCarro([{ carro_id: 2 }], carros).filter(x => !x.carro).length, 0);
});
test('podeEntregador', () => {
  const escala = [{ data: '2026-12-03', carro_id: 1, usuario_id: 7 }];
  const p = { carro_id: 1, data_entrega: '2026-12-03' };
  assert.equal(podeEntregador(p, escala, 7, '2026-12-03'), true);
  assert.equal(podeEntregador(p, escala, 8, '2026-12-03'), false); // carro de outro motorista
  assert.equal(podeEntregador(p, escala, 7, '2026-12-04'), false); // outro dia
  assert.equal(podeEntregador({ ...p, carro_id: 2 }, escala, 7, '2026-12-03'), false);
  assert.equal(podeEntregador({ ...p, data_entrega: '2026-12-02' }, escala, 7, '2026-12-03'), false);
});
test('rotuloStatus', () => {
  assert.equal(rotuloStatus('nao_entregue'), 'Não entregue');
  assert.equal(rotuloStatus('em_rota'), 'Em rota');
  assert.equal(rotuloStatus('xyz'), 'xyz');
});
