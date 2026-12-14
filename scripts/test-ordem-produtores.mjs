// A ORDEM DE A PAGAR PRODUTORES NO NAVEGADOR (public/js/ordem-produtores.js): as três ordens fixas (nome de A a Z;
// falta no mês e falta acumulada, da maior para a menor), o empate pelo nome e pelo número do produtor, e a escolha
// lembrada no navegador, que não pode quebrar a tela quando o navegador não deixa guardar.
//
// Rodar: node scripts/test-ordem-produtores.mjs
import fs from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const arquivo = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'public', 'js', 'ordem-produtores.js');
if (!fs.existsSync(arquivo)) { console.log('FALHA: public/js/ordem-produtores.js não existe'); process.exit(1); }
const ctx = { window: {} };
vm.createContext(ctx);
vm.runInContext(fs.readFileSync(arquivo, 'utf8'), ctx);
const O = ctx.window.OrdemProdutores;
if (!O) { console.log('FALHA: window.OrdemProdutores não existe'); process.exit(1); }

let ok = 0, falhas = 0;
function confere(nome, obtido, esperado) {
  if (JSON.stringify(obtido) === JSON.stringify(esperado)) { ok++; return; }
  falhas++;
  console.log(`  FALHA ${nome}: obtido ${JSON.stringify(obtido)}, esperado ${JSON.stringify(esperado)}`);
}

const L = (forn, nome, mes = 0, acumulado = 0) => ({ forn, nome, mes, acumulado });
const ids = a => a.map(x => x.forn);

confere('os criterios, a ordem inicial e a chave do navegador',
  [O.CRITERIOS, O.INICIAL, O.CHAVE], [['nome', 'mes', 'acumulado'], 'acumulado', 'pedidos.aPagarProdutores.ordem']);
confere('criterio fora dos tres (texto, vazio, nulo, lista, numero) vale a inicial',
  ['nome', 'mes', 'acumulado', 'xyz', '', undefined, null, ['nome'], 5].map(c => O.criterioValido(c)),
  ['nome', 'mes', 'acumulado', 'acumulado', 'acumulado', 'acumulado', 'acumulado', 'acumulado', 'acumulado']);

confere('por nome: de A a Z, sem diferenciar maiusculas e acentos',
  ids(O.ordena([L(1, 'Zinco'), L(2, 'ervilha'), L(3, 'Água X'), L(4, 'Abd'), L(5, 'abc'), L(6, 'Ébano')], 'nome')),
  [5, 4, 3, 6, 2, 1]);

const MES = [L(1, 'Produtor C', 10), L(2, 'Produtor B', -5), L(3, 'Produtor D', 0), L(4, 'Produtor A', 10), L(5, 'Produtor E', 30)];
confere('por falta no mes: a maior primeiro, empate pelo nome, negativo no fim', ids(O.ordena(MES, 'mes')), [5, 4, 1, 3, 2]);

// a linha 4 vem com o acumulado indefinido de propósito (o L() poria 0 no lugar): número que não é número conta zero
const AC = [L(1, 'Produtor C', 0, -20), L(2, 'Produtor B', 0, 50), L(3, 'Produtor A', 0, 50),
            { forn: 4, nome: 'Produtor E', mes: 0, acumulado: undefined }, L(5, 'Produtor D', 0, 0)];
confere('por falta acumulada: a maior primeiro; o que nao e numero conta zero', ids(O.ordena(AC, 'acumulado')), [3, 2, 5, 4, 1]);
confere('criterio desconhecido, vazio ou nulo ordena pela falta acumulada',
  ['xyz', '', undefined, null].map(c => ids(O.ordena(AC, c))), [[3, 2, 5, 4, 1], [3, 2, 5, 4, 1], [3, 2, 5, 4, 1], [3, 2, 5, 4, 1]]);
confere('diferenca abaixo de meio centavo e empate, e o nome decide',
  ids(O.ordena([L(1, 'Produtor B', 0, 10.001), L(2, 'Produtor A', 0, 10.004)], 'acumulado')), [2, 1]);

const x = L(7, 'Sítio X', 5, 5), y = L(3, 'sitio x', 5, 5);
const seis = [];
for (const c of ['nome', 'mes', 'acumulado']) { seis.push(ids(O.ordena([x, y], c))); seis.push(ids(O.ordena([y, x], c))); }
confere('mesmo nome a menos de maiusculas e acentos: decide o numero do produtor, em qualquer ordem de entrada',
  seis, [[3, 7], [3, 7], [3, 7], [3, 7], [3, 7], [3, 7]]);

const copia = JSON.stringify(MES);
O.ordena(MES, 'nome');
confere('a entrada fica intacta e a lista vazia fica vazia', [JSON.stringify(MES) === copia, O.ordena([], 'nome')], [true, []]);

// O armazém do navegador (localStorage), falso: getItem devolve null quando não há a chave, e setItem grava texto.
function armazemFalso() {
  const dados = {};
  return { dados, getItem: k => (k in dados ? dados[k] : null), setItem: (k, v) => { dados[k] = String(v); } };
}
const a = armazemFalso();
confere('armazem vazio: falta acumulada', O.lembrada(a), 'acumulado');
O.lembra(a, 'nome');
confere('lembra grava o criterio, e lembrada o devolve', [a.dados[O.CHAVE], O.lembrada(a)], ['nome', 'nome']);
O.lembra(a, 'xyz');
confere('criterio invalido nao muda o que estava lembrado', [a.dados[O.CHAVE], O.lembrada(a)], ['nome', 'nome']);
const b = armazemFalso(); b.dados['pedidos.aPagarProdutores.ordem'] = 'xyz';
confere('valor estragado no armazem vira a inicial', O.lembrada(b), 'acumulado');
const ruim = { getItem() { throw new Error('bloqueado'); }, setItem() { throw new Error('bloqueado'); } };
let lancou = false;
try { O.lembra(null, 'nome'); O.lembra(ruim, 'nome'); } catch (e) { lancou = true; }
confere('armazem nulo ou que lanca erro: a inicial, e lembra nao lanca erro',
  [O.lembrada(null), O.lembrada(ruim), lancou], ['acumulado', 'acumulado', false]);

console.log(falhas ? `${falhas} de ${ok + falhas} TESTES FALHARAM` : `TODOS OS ${ok} TESTES PASSARAM`);
process.exit(falhas ? 1 : 0);
