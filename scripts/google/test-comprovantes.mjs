// Teste do comprovantes.gs fora do Google: o Drive, as propriedades, a trava e a resposta são de mentira,
// e o script roda como está no arquivo. Prova o caminho das pastas e as recusas; o Google de verdade só
// se prova com a sonda na implantação (ver o fim deste arquivo) e com o primeiro envio da noite.
//
// Rodar: node scripts/google/test-comprovantes.mjs
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const fonte = readFileSync(new URL('./comprovantes.gs', import.meta.url), 'utf8');
const SEGREDO = 'S'.repeat(40);

function iterador(lista) { let i = 0; return { hasNext: () => i < lista.length, next: () => lista[i++] }; }

// Como no Drive, a busca por nome também acha o que está na lixeira.
let arquivos_criados = 0;
function pasta(nome, caminho) {
  const p = {
    nome, caminho, pastas: [], arquivos: [], lixeira: false,
    getName: () => nome,
    isTrashed: () => p.lixeira,
    getFoldersByName: n => iterador(p.pastas.filter(x => x.nome === n)),
    createFolder: n => { const f = pasta(n, caminho + '/' + n); p.pastas.push(f); return f; },
    getFilesByName: n => iterador(p.arquivos.filter(x => x.nome === n)),
    createFile: blob => {
      const url = 'https://drive.google.com/file/d/' + (++arquivos_criados) + encodeURIComponent(caminho + '/' + blob.nome) + '/view';
      const a = { nome: blob.nome, tipo: blob.tipo, bytes: blob.bytes, lixeira: false, getUrl: () => url };
      a.isTrashed = () => a.lixeira;
      p.arquivos.push(a);
      return a;
    },
  };
  return p;
}

// O que tem na pasta dos comprovantes, para o detalhe da falha.
function arvore(p) {
  const marca = x => x.nome + (x.lixeira ? ' (lixeira)' : '');
  return [...p.pastas.map(f => ({ [marca(f)]: arvore(f) })), ...p.arquivos.map(marca)];
}

function ambiente() {
  const raiz = pasta('raiz', '');
  const trava = { presa: 0, waitLock() { this.presa++; }, releaseLock() { this.presa--; } };
  const ctx = vm.createContext({
    PropertiesService: { getScriptProperties: () => ({ getProperty: k => ({ SEGREDO, PASTA_ID: 'id-da-pasta' })[k] ?? null }) },
    LockService: { getScriptLock: () => trava },
    DriveApp: { getFolderById: id => { if (id !== 'id-da-pasta') throw new Error('pasta errada'); return raiz; } },
    Utilities: { base64Decode: s => [...Buffer.from(s, 'base64')], newBlob: (bytes, tipo, nome) => ({ bytes, tipo, nome }) },
    ContentService: { MimeType: { JSON: 'json' }, createTextOutput: s => ({ setMimeType: () => s }) },
  });
  vm.runInContext(fonte, ctx);
  return { raiz, trava, post: corpo => JSON.parse(ctx.doPost({ postData: { contents: JSON.stringify(corpo) } })) };
}

const conteudo = Buffer.from('png de mentira').toString('base64');
const bom = (o = {}) => ({ segredo: SEGREDO, nucleo: 'Santa', mes: '2026-12', tipo: 'image/png', conteudo,
                           nome: '2026-12-03 - Santa - Fulano - R$ 80,00 - aviso 1.png', ...o });

let falhas = 0, total = 0;
function verifica(descricao, ok, detalhe) {
  total++;
  if (ok) { console.log('  ok    ' + descricao); return; }
  falhas++;
  console.log('  FALHA ' + descricao + (detalhe === undefined ? '' : ': ' + JSON.stringify(detalhe)));
}

console.log('comprovantes.gs: as pastas');
{
  const { raiz, trava, post } = ambiente();
  const r1 = post(bom());
  const santa = raiz.pastas.find(p => p.nome === 'Santa');
  const dez = santa && santa.pastas.find(p => p.nome === '2026-12');
  verifica('o arquivo vai para a pasta do núcleo e, dentro dela, para a do mês',
    r1.ok === true && raiz.pastas.length === 1 && raiz.arquivos.length === 0 && !!dez && santa.pastas.length === 1
    && santa.arquivos.length === 0 && dez.arquivos.length === 1 && r1.url === dez.arquivos[0].getUrl(), { r1, pasta: arvore(raiz) });

  const r2 = post(bom({ nome: '2026-12-04 - Santa - Beltrano - R$ 50,00 - aviso 2.png' }));
  verifica('outro do mesmo núcleo e mês: as mesmas pastas, nenhuma nova',
    r2.ok === true && raiz.pastas.length === 1 && santa?.pastas.length === 1 && dez?.arquivos.length === 2, arvore(raiz));

  const r3 = post(bom({ mes: '2027-01', nome: '2027-01-02 - Santa - Sicrano - R$ 60,00 - aviso 3.png' }));
  verifica('outro mês: outra pasta dentro da do mesmo núcleo',
    r3.ok === true && raiz.pastas.length === 1 && santa?.pastas.map(p => p.nome).join() === '2026-12,2027-01', arvore(raiz));

  const r4 = post(bom({ nucleo: 'Grajaú', nome: '2026-12-03 - Grajaú - Fulano - R$ 80,00 - aviso 4.png' }));
  const grajau = raiz.pastas.find(p => p.nome === 'Grajaú');
  verifica('outro núcleo: outra pasta na pasta dos comprovantes, com o seu mês dentro',
    r4.ok === true && raiz.pastas.length === 2 && !!grajau && grajau.pastas.length === 1 && grajau.pastas[0].nome === '2026-12'
    && grajau.pastas[0].arquivos.length === 1, arvore(raiz));

  const r5 = post(bom());
  verifica('arquivo de mesmo nome na pasta do mês: devolve o link dele e não grava de novo',
    r5.ok === true && r5.url === r1.url && dez?.arquivos.length === 2, { r5, pasta: arvore(raiz) });

  verifica('a trava foi solta depois de cada envio', trava.presa === 0, trava.presa);
}

console.log('comprovantes.gs: o núcleo recusado');
{
  const { raiz, trava, post } = ambiente();
  for (const [caso, nucleo] of [['ausente', undefined], ['vazio', ''], ['com barra', 'a/b'], ['com barra invertida', 'a\\b'],
                                ['com caractere de controle', 'a\u0001b'], ['acima de 100 caracteres', 'n'.repeat(101)]]) {
    const r = post(bom({ nucleo }));
    verifica('núcleo ' + caso + ': recusado com erro "nucleo"', r.ok === false && r.erro === 'nucleo', r);
  }
  verifica('nenhum recusado criou pasta ou arquivo', raiz.pastas.length === 0 && raiz.arquivos.length === 0, arvore(raiz));
  const r = post(bom({ nucleo: 'n'.repeat(100) }));
  verifica('núcleo de 100 caracteres passa', r.ok === true && raiz.pastas.length === 1 && raiz.pastas[0]?.nome.length === 100, r);
  verifica('a trava foi solta', trava.presa === 0, trava.presa);
}

console.log('comprovantes.gs: o que já valia');
{
  const { raiz, post } = ambiente();
  verifica('segredo errado', post(bom({ segredo: 'x'.repeat(40) })).erro === 'segredo');
  verifica('tipo fora da lista', post(bom({ tipo: 'x' })).erro === 'tipo');
  verifica('mês inválido', post(bom({ mes: '2026-1' })).erro === 'mes');
  verifica('nome com barra', post(bom({ nome: 'a/b.png' })).erro === 'nome');
  verifica('nome acima de 150 caracteres', post(bom({ nome: 'n'.repeat(151) })).erro === 'nome');
  verifica('conteúdo vazio', post(bom({ conteudo: '' })).erro === 'conteudo');
  verifica('nada foi gravado', raiz.pastas.length === 0 && raiz.arquivos.length === 0, arvore(raiz));
}

// A SONDA DA IMPLANTAÇÃO: segredo certo, tipo e mês bons, núcleo e conteúdo vazios. Esta versão responde
// "nucleo"; a anterior, que não conhecia a pasta do núcleo, responderia "conteudo". Nenhuma das duas grava.
console.log('comprovantes.gs: a sonda da versão');
{
  const { raiz, post } = ambiente();
  const r = post({ segredo: SEGREDO, tipo: 'image/png', mes: '2026-12', nucleo: '', nome: 'x', conteudo: '' });
  verifica('núcleo vazio é recusado antes do conteúdo, e nada é criado',
    r.ok === false && r.erro === 'nucleo' && raiz.pastas.length === 0 && raiz.arquivos.length === 0, r);
}

// O que vai para a lixeira some quando ela se esvazia: gravar lá seria perder o arquivo com o link já
// guardado no sistema e a cópia já apagada.
console.log('comprovantes.gs: a lixeira');
{
  const { raiz, post } = ambiente();
  post(bom());
  if (raiz.pastas[0]) raiz.pastas[0].lixeira = true;
  const r = post(bom({ nome: '2026-12-04 - Santa - Beltrano - R$ 50,00 - aviso 2.png' }));
  const vivas = raiz.pastas.filter(p => !p.lixeira);
  verifica('pasta do núcleo na lixeira: o script cria outra e grava nela',
    r.ok === true && raiz.pastas.length === 2 && vivas.length === 1 && vivas[0].nome === 'Santa'
    && vivas[0].pastas[0]?.arquivos.length === 1 && raiz.pastas[0].pastas[0]?.arquivos.length === 1, arvore(raiz));
  if (vivas[0]?.pastas[0]) vivas[0].pastas[0].lixeira = true;
  const r2 = post(bom({ nome: '2026-12-05 - Santa - Sicrano - R$ 60,00 - aviso 3.png' }));
  verifica('pasta do mês na lixeira: o script cria outra no mesmo núcleo e grava nela',
    r2.ok === true && vivas[0]?.pastas.length === 2 && vivas[0]?.pastas[1]?.lixeira === false
    && vivas[0]?.pastas[1]?.arquivos.length === 1, arvore(raiz));
}
{
  const { raiz, post } = ambiente();
  const r1 = post(bom());
  const dez = raiz.pastas[0]?.pastas[0];
  if (dez?.arquivos[0]) dez.arquivos[0].lixeira = true;
  const r2 = post(bom());
  verifica('arquivo de mesmo nome na lixeira: grava de novo, e o link é o do novo',
    r2.ok === true && dez?.arquivos.length === 2 && r2.url !== r1.url && dez?.arquivos[1]?.getUrl() === r2.url, { r1, r2, pasta: arvore(raiz) });
}

// A SONDA: com o segredo, responde a versão do script e o nome da pasta dos comprovantes, sem gravar nada.
// Prova o endereço, o segredo, a autorização e o PASTA_ID de uma vez, e diz qual versão está no ar.
console.log('comprovantes.gs: a sonda');
{
  const { raiz, post } = ambiente();
  const r = post({ segredo: SEGREDO, sonda: true });
  verifica('com o segredo: a versão e o nome da pasta, e nada gravado',
    r.ok === true && r.versao === 2 && r.pasta === 'raiz' && raiz.pastas.length === 0 && raiz.arquivos.length === 0, r);
  const r2 = post({ segredo: 'x'.repeat(40), sonda: true });
  verifica('sem o segredo: recusada', r2.ok === false && r2.erro === 'segredo', r2);
}

console.log(`\n${total - falhas}/${total} passaram`);
process.exit(falhas ? 1 : 0);
