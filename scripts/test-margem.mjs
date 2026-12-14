// A CONTA DA MARGEM NO NAVEGADOR (public/js/margem.js) tem de dar o mesmo número da conta do servidor
// (public/margem.inc.php): os casos de preco_sugerido_centavos são os mesmos da suíte. E a leitura do que se digita
// segue o que o servidor grava (formata_numero_para_mysql e o DECIMAL do banco): vírgula é o decimal; o ponto
// é separador, então "3.15" vai ao banco como 3.
//
// Rodar: node scripts/test-margem.mjs
import fs from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const arquivo = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'public', 'js', 'margem.js');
if (!fs.existsSync(arquivo)) { console.log('FALHA: public/js/margem.js não existe'); process.exit(1); }
const ctx = { window: {} };
vm.createContext(ctx);
vm.runInContext(fs.readFileSync(arquivo, 'utf8'), ctx);
const M = ctx.window.MargemProduto;
if (!M) { console.log('FALHA: window.MargemProduto não existe'); process.exit(1); }

let ok = 0, falhas = 0;
function confere(nome, obtido, esperado) {
  if (JSON.stringify(obtido) === JSON.stringify(esperado)) { ok++; return; }
  falhas++;
  console.log(`  FALHA ${nome}: obtido ${JSON.stringify(obtido)}, esperado ${JSON.stringify(esperado)}`);
}

// os mesmos casos de preco_sugerido_centavos na suíte
confere('sugerido 3,15 + 10%', M.sugeridoCentavos(315, 10), 347);
confere('sugerido 2,05 + 10% (2,255: metade para cima)', M.sugeridoCentavos(205, 10), 226);
confere('sugerido com margem 0', M.sugeridoCentavos(900, 0), 900);
confere('sugerido 10,00 + 9,5%', M.sugeridoCentavos(1000, 9.5), 1095);
confere('sugerido 3,33 + 12,34%', M.sugeridoCentavos(333, '12.34'), 374);
confere('sem compra, sem sugestão', M.sugeridoCentavos(0, 10), null);
confere('margem negativa', M.sugeridoCentavos(315, -1), null);
confere('margem acima de 100', M.sugeridoCentavos(315, 100.01), null);

// a leitura do que se digita, como o servidor grava
confere('3,15', M.centavosComoGravado('3,15'), 315);
confere('3.15 vai ao banco como 3', M.centavosComoGravado('3.15'), 300);
confere('1.143,50 vai ao banco como 1', M.centavosComoGravado('1.143,50'), 100);
confere('espaços em volta', M.centavosComoGravado(' 7 '), 700);
confere('3,155 arredonda para 3,16', M.centavosComoGravado('3,155'), 316);
confere('3,145 arredonda para 3,15', M.centavosComoGravado('3,145'), 315);
confere('texto não se lê', M.centavosComoGravado('abc'), null);
confere('vazio não se lê', M.centavosComoGravado(''), null);

confere('formata 3,47', M.formataCentavos(347), '3,47');
confere('formata sem separador de milhar', M.formataCentavos(114350), '1143,50');
confere('formata centavos', M.formataCentavos(5), '0,05');

confere('margem de 3,40 sobre 3,15', M.margemPercentual(340, 315), '7,9');
confere('margem de 3,47 sobre 3,15', M.margemPercentual(347, 315), '10,2');

console.log(falhas ? `${falhas} de ${ok + falhas} TESTES FALHARAM` : `TODOS OS ${ok} TESTES PASSARAM`);
process.exit(falhas ? 1 : 0);
