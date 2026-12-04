// O COMPROVANTE DO PAGAMENTO INFORMADO, no Drive da conta de finanças da Rede (etapa 2).
//
// O sistema de pedidos (public/cron_comprovantes.php, toda noite) manda aqui, por POST JSON, o comprovante
// de cada pagamento informado e aprovado: {segredo, nucleo, mes: 'AAAA-MM', nome, tipo, conteudo em
// base64}. O script guarda o arquivo em <núcleo>/<AAAA-MM>, dentro da pasta dos comprovantes — a pasta do
// núcleo do cestante e, dentro dela, a do mês do pagamento —, e devolve o link: {ok: true, url}. Qualquer
// problema devolve {ok: false, erro}.
//
// As pastas dos núcleos e dos meses o script cria sozinho, com o nome curto do núcleo como está no
// sistema. Uma pasta feita à mão só é usada se tiver exatamente esse nome.
//
// Um arquivo de mesmo nome na pasta do mês não é gravado de novo: o script devolve o link dele. O nome
// termina no número do aviso, então isso cobre a resposta que se perdeu na volta e a nova tentativa da
// noite seguinte.
//
// O que ele nunca faz: procurar fora da pasta dos comprovantes, ler o conteúdo de um arquivo, apagar.
//
// INSTALAÇÃO (na conta de finanças da Rede)
// 1. No Drive, crie a pasta dos comprovantes e deixe-a PRIVADA, nunca "qualquer pessoa com o link". Abra a
//    pasta: o id é o fim do endereço, depois de /folders/.
// 2. Em script.google.com: Novo projeto → dê um nome (ex.: "Comprovantes dos pedidos") → apague o que vier →
//    cole este arquivo inteiro → salve.
// 3. Configurações do projeto (engrenagem) → Propriedades do script → adicione:
//      SEGREDO  = 32 caracteres aleatórios ou mais; o mesmo vai no DRIVE_SCRIPT_SEGREDO do settings.php
//      PASTA_ID = o id da pasta dos comprovantes
// 4. Implantar → Nova implantação → tipo "App da Web" → Executar como: Eu; Quem pode acessar: Qualquer pessoa
//    → Implantar → autorize o acesso ao Drive → copie o "URL do app da Web".
// 5. No settings.php do servidor: DRIVE_SCRIPT_URL = esse URL, e DRIVE_SCRIPT_SEGREDO = o segredo.
//
// "Qualquer pessoa" pode chamar o endereço, mas sem o segredo o script não grava nada. O segredo e o URL
// nunca vão para o repositório. Se o segredo vazar, gere outro e troque nos dois lugares.
//
// Cada mudança neste código pede uma versão nova da implantação, senão o URL continua servindo a antiga:
// Implantar → Gerenciar implantações → lápis → Versão: Nova versão → Implantar. O URL não muda.

var TIPOS = ['image/jpeg', 'image/png', 'application/pdf'];

function doPost(e) {
  try {
    var j = JSON.parse((e && e.postData) ? e.postData.contents : '');
    var props = PropertiesService.getScriptProperties();
    var segredo = props.getProperty('SEGREDO');
    if (!j || typeof j !== 'object' || !segredo || segredo.length < 32 || j.segredo !== segredo) {
      return saida({ok: false, erro: 'segredo'});
    }
    if (TIPOS.indexOf(j.tipo) < 0) return saida({ok: false, erro: 'tipo'});
    var mes = String(j.mes || '');
    if (!/^\d{4}-\d{2}$/.test(mes)) return saida({ok: false, erro: 'mes'});
    // Antes do conteúdo: a sonda da implantação manda o núcleo e o conteúdo vazios, e esta versão responde
    // "nucleo" — a anterior, sem a pasta do núcleo, responderia "conteudo". Nenhuma das duas grava nada.
    var nucleo = String(j.nucleo || '');
    if (!nucleo || nucleo.length > 100 || /[\/\\\u0000-\u001f\u007f]/.test(nucleo)) return saida({ok: false, erro: 'nucleo'});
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
      var pasta = subpasta(subpasta(raiz, nucleo), mes);
      var iguais = pasta.getFilesByName(nome);
      if (iguais.hasNext()) return saida({ok: true, url: iguais.next().getUrl()});
      var arquivo = pasta.createFile(Utilities.newBlob(bytes, j.tipo, nome));
      return saida({ok: true, url: arquivo.getUrl()});
    } finally {
      trava.releaseLock();
    }
  } catch (err) {
    return saida({ok: false, erro: String(err).slice(0, 200)});
  }
}

// A pasta de nome dado dentro de outra, achada ou criada: a do núcleo na pasta dos comprovantes, a do mês
// na do núcleo.
function subpasta(pai, nome) {
  var achadas = pai.getFoldersByName(nome);
  return achadas.hasNext() ? achadas.next() : pai.createFolder(nome);
}

function saida(o) {
  return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON);
}
