// O COMPROVANTE DO PAGAMENTO, no Drive da conta de finanças da Rede (etapa 2; pastas base desde a versão 3).
//
// O sistema de pedidos (public/cron_comprovantes.php, toda noite) manda aqui, por POST JSON, cada comprovante:
// {segredo, base, nucleo, mes: 'AAAA-MM', nome, tipo, conteudo em base64}. A PASTA BASE diz de quem é o pagamento:
//   (sem base) ou 'cestantes'  →  Comprovantes cestantes / <núcleo> / <AAAA-MM>   (o pagamento informado do cestante)
//   'nucleos'                  →  Comprovantes núcleos / <núcleo> / <AAAA-MM>     (lançado no caixa de um núcleo)
//   'rede'                     →  Comprovantes Rede / <AAAA-MM>                  (despesa da Rede, pagamento a produtor)
// O sistema manda só a chave; o nome da pasta é daqui (BASES), e chave desconhecida é recusada — quem tivesse o
// segredo não criaria pasta arbitrária na raiz. Na base 'rede' não há pasta de núcleo, e o núcleo é ignorado. O
// script devolve o link: {ok: true, url}. Qualquer problema devolve {ok: false, erro}.
//
// As pastas base, as dos núcleos e as dos meses o script cria sozinho, com o nome curto do núcleo como está no
// sistema. Uma pasta feita à mão só é usada se tiver exatamente esse nome — é assim que a "Comprovantes cestantes"
// de antes da versão 3 continua sendo usada.
//
// Um arquivo de mesmo nome na pasta do mês não é gravado de novo: o script devolve o link dele. O nome
// termina no número do aviso, então isso cobre a resposta que se perdeu na volta e a nova tentativa da
// noite seguinte.
//
// O que está na lixeira não conta: a busca por nome do Drive pode achar pasta e arquivo da lixeira, e o
// que fosse gravado ali sumiria quando ela se esvaziasse, com o link já guardado no sistema.
//
// A SONDA, {segredo, sonda: true}, devolve {ok: true, versao, pasta, bases} sem gravar nada: bases diz, para cada
// chave, se a pasta base já existe (fora da lixeira).
//
// O que ele nunca faz: procurar fora da pasta dos comprovantes, ler o conteúdo de um arquivo, apagar.
//
// INSTALAÇÃO (na conta de finanças da Rede)
// 1. No Drive, a pasta RAIZ dos comprovantes (hoje, "Integração Sistema Pedidos"), PRIVADA, nunca "qualquer pessoa com
//    o link". As pastas base nascem dentro dela. Abra a pasta: o id é o fim do endereço, depois de /folders/.
// 2. Em script.google.com: Novo projeto → dê um nome (ex.: "Comprovantes dos pedidos") → apague o que vier →
//    cole este arquivo inteiro → salve.
// 3. Configurações do projeto (engrenagem) → Propriedades do script → adicione:
//      SEGREDO  = 32 caracteres aleatórios ou mais; o mesmo vai no DRIVE_SCRIPT_SEGREDO do settings.php
//      PASTA_ID = o id da pasta raiz
// 4. Implantar → Nova implantação → tipo "App da Web" → Executar como: Eu; Quem pode acessar: Qualquer pessoa
//    → Implantar → autorize o acesso ao Drive → copie o "URL do app da Web".
// 5. No settings.php do servidor: DRIVE_SCRIPT_URL = esse URL, e DRIVE_SCRIPT_SEGREDO = o segredo.
//
// "Qualquer pessoa" pode chamar o endereço, mas sem o segredo o script não grava nada. O segredo e o URL
// nunca vão para o repositório. Se o segredo vazar, gere outro e troque nos dois lugares.
//
// Cada mudança neste código pede uma versão nova da implantação, senão o URL continua servindo a antiga:
// Implantar → Gerenciar implantações → lápis → Versão: Nova versão → Implantar. O URL não muda.
//
// A VIRADA DA VERSÃO 2 PARA A 3 (as duas coisas juntas, antes das 02:30, quando a passada da noite roda):
// 1. publicar esta versão como nova versão da mesma implantação;
// 2. em Propriedades do script, trocar PASTA_ID para o id da pasta raiz ("Integração Sistema Pedidos"), que contém a
//    "Comprovantes cestantes" — ela é achada pelo nome, e os comprovantes de cestante continuam caindo nela.
// Com a versão 2 e o PASTA_ID novo, o comprovante de cestante cairia fora da "Comprovantes cestantes"; com a versão 3 e
// o PASTA_ID antigo, cairia numa "Comprovantes cestantes" dentro da antiga. Por isso, juntas. Conferir com a sonda:
// versão 3, a pasta raiz, e a base cestantes existente. O sistema só manda comprovante de núcleo ou da Rede depois que
// a sonda responde a versão 3.

var TIPOS = ['image/jpeg', 'image/png', 'application/pdf'];

// As pastas base, pela chave que o sistema manda. Sem chave, vale 'cestantes' — o que o sistema sempre mandou.
var BASES = {cestantes: 'Comprovantes cestantes', nucleos: 'Comprovantes núcleos', rede: 'Comprovantes Rede'};

// Sobe a cada mudança neste código: a sonda devolve, para conferir de fora qual versão está no ar.
var VERSAO = 3;

function doPost(e) {
  try {
    var j = JSON.parse((e && e.postData) ? e.postData.contents : '');
    var props = PropertiesService.getScriptProperties();
    var segredo = props.getProperty('SEGREDO');
    if (!j || typeof j !== 'object' || !segredo || segredo.length < 32 || j.segredo !== segredo) {
      return saida({ok: false, erro: 'segredo'});
    }
    // A SONDA: {segredo, sonda: true} responde a versão e o nome da pasta dos comprovantes, sem gravar
    // nada. Prova o endereço, o segredo, a autorização e o PASTA_ID de uma vez.
    if (j.sonda === true) {
      var raiz_s = DriveApp.getFolderById(props.getProperty('PASTA_ID'));
      var bases = {};
      for (var k in BASES) if (Object.prototype.hasOwnProperty.call(BASES, k)) bases[k] = existe(raiz_s, BASES[k]);
      return saida({ok: true, versao: VERSAO, pasta: raiz_s.getName(), bases: bases});
    }
    var base = (j.base === undefined || j.base === null || j.base === '') ? 'cestantes' : String(j.base);
    if (!Object.prototype.hasOwnProperty.call(BASES, base)) return saida({ok: false, erro: 'base'});
    if (TIPOS.indexOf(j.tipo) < 0) return saida({ok: false, erro: 'tipo'});
    var mes = String(j.mes || '');
    if (!/^\d{4}-\d{2}$/.test(mes)) return saida({ok: false, erro: 'mes'});
    // Antes do conteúdo: núcleo vazio responde "nucleo" sem decodificar nada (a versão 1, sem a pasta do
    // núcleo, responderia "conteudo"). Na base 'rede' não há pasta de núcleo, e o núcleo é ignorado.
    var nucleo = '';
    if (base !== 'rede') {
      nucleo = String(j.nucleo || '');
      if (!nucleo || nucleo.length > 100 || /[\/\\\u0000-\u001f\u007f]/.test(nucleo)) return saida({ok: false, erro: 'nucleo'});
    }
    var nome = String(j.nome || '');
    if (!nome || nome.length > 150 || /[\/\\\u0000-\u001f\u007f]/.test(nome)) return saida({ok: false, erro: 'nome'});
    var bytes = Utilities.base64Decode(String(j.conteudo || ''));
    if (!bytes.length) return saida({ok: false, erro: 'conteudo'});

    // Uma chamada por vez cria as pastas e o arquivo: duas juntas não fazem duas pastas do mesmo núcleo,
    // dois "2026-11" no mesmo núcleo, nem dois arquivos de mesmo nome.
    var trava = LockService.getScriptLock();
    trava.waitLock(30000);
    try {
      var raiz = DriveApp.getFolderById(props.getProperty('PASTA_ID'));
      var pasta = subpasta(raiz, BASES[base]);
      if (base !== 'rede') pasta = subpasta(pasta, nucleo);
      pasta = subpasta(pasta, mes);
      var iguais = pasta.getFilesByName(nome);
      while (iguais.hasNext()) {
        var igual = iguais.next();
        if (!igual.isTrashed()) return saida({ok: true, url: igual.getUrl()});
      }
      var arquivo = pasta.createFile(Utilities.newBlob(bytes, j.tipo, nome));
      return saida({ok: true, url: arquivo.getUrl()});
    } finally {
      trava.releaseLock();
    }
  } catch (err) {
    return saida({ok: false, erro: String(err).slice(0, 200)});
  }
}

// A pasta de nome dado dentro de outra, achada ou criada: a base na raiz, a do núcleo na base, a do mês na do
// núcleo (ou na base, na Rede).
function subpasta(pai, nome) {
  var achadas = pai.getFoldersByName(nome);
  while (achadas.hasNext()) {
    var achada = achadas.next();
    if (!achada.isTrashed()) return achada;
  }
  return pai.createFolder(nome);
}

// Se a pasta de nome dado existe dentro de outra, fora da lixeira — para a sonda, que não cria nada.
function existe(pai, nome) {
  var achadas = pai.getFoldersByName(nome);
  while (achadas.hasNext()) if (!achadas.next().isTrashed()) return true;
  return false;
}

function saida(o) {
  return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON);
}
