// O COMPROVANTE DO PAGAMENTO INFORMADO, no Drive da conta de finanças da Rede (etapa 2).
//
// O sistema de pedidos (public/cron_comprovantes.php, toda noite) manda aqui, por POST JSON, o comprovante
// de cada pagamento informado e aprovado: {segredo, mes: 'AAAA-MM', nome, tipo, conteudo em base64}. O
// script guarda o arquivo na subpasta do mês, dentro da pasta dos comprovantes, e devolve o link:
// {ok: true, url}. Qualquer problema devolve {ok: false, erro}.
//
// Um arquivo de mesmo nome na subpasta não é gravado de novo: o script devolve o link dele. O nome termina
// no número do aviso, então isso cobre a resposta que se perdeu na volta e a nova tentativa da noite
// seguinte.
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
    var nome = String(j.nome || '');
    if (!nome || nome.length > 150 || /[\/\\\u0000-\u001f\u007f]/.test(nome)) return saida({ok: false, erro: 'nome'});
    var bytes = Utilities.base64Decode(String(j.conteudo || ''));
    if (!bytes.length) return saida({ok: false, erro: 'conteudo'});

    // Uma passada por vez cria a subpasta e o arquivo: duas chamadas juntas não fazem dois "2026-11", nem
    // dois arquivos de mesmo nome.
    var trava = LockService.getScriptLock();
    trava.waitLock(30000);
    try {
      var pasta = subpasta(DriveApp.getFolderById(props.getProperty('PASTA_ID')), mes);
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

// A subpasta 'AAAA-MM' dentro da pasta dos comprovantes, achada ou criada.
function subpasta(raiz, mes) {
  var achadas = raiz.getFoldersByName(mes);
  return achadas.hasNext() ? achadas.next() : raiz.createFolder(mes);
}

function saida(o) {
  return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON);
}
