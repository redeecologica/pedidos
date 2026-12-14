<?php
// O COMPROVANTE DO PAGAMENTO INFORMADO (etapa 2). Quem pagou anexa a foto ou o PDF da transferência ao
// informar; o arquivo espera numa cópia no banco (comprovantes_temporarios) até a decisão, e à noite os
// dos avisos aprovados vão para uma pasta do Drive da conta de finanças, por um script do Google
// (scripts/google/comprovantes.gs). O link fica no tra_comprovante do pagamento.
//
// Depende do financeiro.inc.php, que quem inclui este arquivo carrega antes.
// Spec: docs/superpowers/specs/2026-11-30-pagamento-informado-design.md (seções 6 a 9).


// O TAMANHO MÁXIMO DO ARQUIVO, já decodificado. O servidor, o Google e o banco aceitam bem mais; quem
// limita é quem sobe pelo celular: a foto sai do navegador regravada em JPEG de até 1600 px, com algumas
// centenas de KB, e 2 MB cobrem o PDF de comprovante de qualquer banco.
if (!defined('LIMITE_COMPROVANTE_BYTES')) define('LIMITE_COMPROVANTE_BYTES', 2097152);


// A ETAPA 2 LIGA pelas duas constantes do settings.php, DRIVE_SCRIPT_URL e DRIVE_SCRIPT_SEGREDO. As duas
// preenchidas: a tela de quem informa pede o comprovante, e a passada da noite o leva ao Drive. Uma
// vazia, ou ausente: tudo fica como na etapa 1. Assim o código vai ao ar antes de o script existir.
//
// CONTRATO: bool. Os parâmetros existem para o teste; null lê as constantes.
function comprovantes_ligados($url = null, $segredo = null)
{
	if ($url === null)     $url     = defined('DRIVE_SCRIPT_URL')     ? DRIVE_SCRIPT_URL     : '';
	if ($segredo === null) $segredo = defined('DRIVE_SCRIPT_SEGREDO') ? DRIVE_SCRIPT_SEGREDO : '';
	if (!is_string($url) || !is_string($segredo)) return false;

	return trim($url) !== '' && trim($segredo) !== '';
}


// O TIPO DO ARQUIVO PELOS PRIMEIROS BYTES, e não pelo que o navegador declara: o declarado vem de fora e
// pode ser qualquer coisa. Só os três que um comprovante usa. SVG e HTML, que o navegador executaria
// ao abrir, nunca passam.
//
// CONTRATO: 'image/jpeg' | 'image/png' | 'application/pdf'; null para o resto.
function tipo_pelo_conteudo($bytes)
{
	if (!is_string($bytes)) return null;
	if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0)           return 'image/jpeg';
	if (strncmp($bytes, "\x89PNG\r\n\x1A\n", 8) === 0)      return 'image/png';
	if (strncmp($bytes, "%PDF-", 5) === 0)                  return 'application/pdf';

	return null;
}


// O ARQUIVO QUE CHEGA NO ENVIO de quem informa: o tipo declarado e o conteúdo em base64, como o navegador
// manda.
//
// A LEITURA É ESTRITA. base64_decode(…, true) sozinho ainda aceita espaço, quebra de linha e o '='
// faltando no fim; por isso o decodificado tem de voltar exatamente ao mesmo texto. O navegador sempre
// manda essa forma exata, e qualquer outra veio de outro lugar.
//
// O tamanho é conferido antes de decodificar, pelo comprimento do texto, para um envio grande não
// custar memória à toa; e de novo depois, já em bytes.
//
// CONTRATO: array('ok' => bool, 'erro' => string, 'tipo' => string|null, 'bytes' => string|null). Com
// 'ok' false, 'erro' é a mensagem para a tela, e 'tipo' e 'bytes' vêm null.
function comprovante_do_envio($tipo_declarado, $base64)
{
	$recusa = function ($erro) { return array('ok' => false, 'erro' => $erro, 'tipo' => null, 'bytes' => null); };

	if (!is_string($base64) || $base64 === '')
		return $recusa("Anexe o comprovante: uma foto ou o PDF da transferência.");
	if (strlen($base64) > 4 * (int)ceil(LIMITE_COMPROVANTE_BYTES / 3)) return $recusa("O arquivo passa de 2 MB.");

	$bytes = base64_decode($base64, true);
	if ($bytes === false || $bytes === '' || base64_encode($bytes) !== $base64)
		return $recusa("Mande uma foto ou o PDF do comprovante.");
	if (strlen($bytes) > LIMITE_COMPROVANTE_BYTES) return $recusa("O arquivo passa de 2 MB.");

	$tipo = tipo_pelo_conteudo($bytes);
	if ($tipo === null || $tipo_declarado !== $tipo) return $recusa("Mande uma foto ou o PDF do comprovante.");

	return array('ok' => true, 'erro' => '', 'tipo' => $tipo, 'bytes' => $bytes);
}


// A CÓPIA DO COMPROVANTE, para comprovante_ver.php. Quem informou vê a sua; quem aprova vê a de quem
// alcança: pode_lancar_pagamento() e pode_ver_conta_de() da pessoa do aviso, lida no banco. O arquivo só
// é lido depois da permissão — a primeira consulta traz o dono e se há cópia, sem o conteúdo.
//
// O tipo é conferido de novo pelo conteúdo, e é ele que vira o Content-Type: a página nunca serve um
// tipo que não seja um dos três.
//
// CONTRATO: array('tipo', 'conteudo') quando pode e há cópia; false quando não pode, quando não há cópia
// ou quando o id não serve; null quando uma consulta não roda.
function copia_para_ver($pin_id)
{
	$pin = id_informado($pin_id);
	if (!$pin) return false;

	$res = executa_sql("SELECT p.pin_usr FROM pagamentos_informados p JOIN comprovantes_temporarios c ON c.cpt_pin = p.pin_id "
	                 . "WHERE p.pin_id = " . prep_para_bd($pin));
	if (!$res) return null;
	$r = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$r) return false;

	$dono   = (int)$r['pin_usr'];
	$sessao = id_informado(isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null);
	if ($sessao === null) return false;
	if ($sessao !== $dono && !(pode_lancar_pagamento() && pode_ver_conta_de($dono))) return false;

	$res = executa_sql("SELECT cpt_tipo, cpt_conteudo FROM comprovantes_temporarios WHERE cpt_pin = " . prep_para_bd($pin));
	if (!$res) return null;
	$r = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$r) return false;                                    // a cópia saiu entre as duas consultas
	if (tipo_pelo_conteudo($r['cpt_conteudo']) !== $r['cpt_tipo']) return false;

	return array('tipo' => (string)$r['cpt_tipo'], 'conteudo' => (string)$r['cpt_conteudo']);
}


// O LEITOR DO COMPROVANTE, no navegador (05/12/2026: saiu do informe do cestante para servir também ao Registrar
// do núcleo, com o mesmo código). Uso: window.leComprovante(arquivo, pronto), com pronto(erro, {tipo, conteudo}) e o
// conteúdo em base64, sem o "data:…;base64," da frente. O limite é LIMITE_COMPROVANTE_BYTES, o mesmo que
// comprovante_do_envio() confere no servidor. Impresso uma vez por página.
function script_le_comprovante()
{
	static $impresso = false;
	if ($impresso) return;
	$impresso = true;
?>
<script>
  window.leComprovante = (function () {
    var NAO_ABRE = "Não foi possível abrir esta imagem. Mande um print da tela ou o PDF do comprovante.";
    var LIMITE   = <?php echo((int)LIMITE_COMPROVANTE_BYTES); ?>;

    // O arquivo em base64, sem o "data:…;base64," da frente.
    function em_base64(blob, pronto) {
      var leitor = new FileReader();
      leitor.onload = function () {
        var s = String(leitor.result), i = s.indexOf(",");
        pronto(i >= 0 ? s.slice(i + 1) : null);
      };
      leitor.onerror = function () { pronto(null); };
      leitor.readAsDataURL(blob);
    }

    // O COMPROVANTE COMO VAI AO SERVIDOR. O PDF segue como veio, até 2 MB. A imagem é aberta e regravada
    // em JPEG, com o lado maior de até 1600 px e qualidade 0,8: a foto do celular, de vários MB, vira
    // algumas centenas de KB, e o navegador já a desenha na posição certa (a orientação da câmera).
    // O fundo branco é para o PNG transparente, que em JPEG ficaria preto. Imagem que o navegador não
    // abre (HEIC fora do iPhone, arquivo que não é imagem) pede o print ou o PDF.
    // pronto(erro, {tipo, conteudo}).
    return function (arquivo, pronto) {
      if (arquivo.type === "application/pdf" || /\.pdf$/i.test(arquivo.name)) {
        if (arquivo.size > LIMITE) { pronto("O PDF passa de 2 MB. Mande um print da tela ou um PDF menor."); return; }
        em_base64(arquivo, function (b64) {
          if (!b64) pronto("Não foi possível ler este PDF. Mande um print da tela.");   // vazio (0 byte) também
          else pronto(null, { tipo: "application/pdf", conteudo: b64 });
        });
        return;
      }
      // O canvas também pode falhar sem avisar — memória curta no celular, imagem que o navegador não deixa
      // exportar —, e a exceção deixaria o botão preso em "Enviando…": qualquer falha vira o pedido do
      // print ou do PDF.
      var url = URL.createObjectURL(arquivo), img = new Image();
      var falhou = function () { URL.revokeObjectURL(url); pronto(NAO_ABRE); };
      img.onerror = falhou;
      img.onload = function () {
        try {
          var l = img.naturalWidth, a = img.naturalHeight;
          if (!l || !a) { falhou(); return; }
          var escala = Math.min(1, 1600 / Math.max(l, a));
          var tela = document.createElement("canvas");
          tela.width = Math.max(1, Math.round(l * escala));
          tela.height = Math.max(1, Math.round(a * escala));
          var ctx = tela.getContext("2d");
          if (!ctx) { falhou(); return; }
          ctx.fillStyle = "#fff";
          ctx.fillRect(0, 0, tela.width, tela.height);
          ctx.drawImage(img, 0, 0, tela.width, tela.height);
          URL.revokeObjectURL(url);
          tela.toBlob(function (jpeg) {
            try {
              if (!jpeg) { pronto(NAO_ABRE); return; }
              if (jpeg.size > LIMITE) { pronto("A foto passa de 2 MB. Mande um print da tela ou o PDF do comprovante."); return; }
              em_base64(jpeg, function (b64) {
                if (!b64) pronto(NAO_ABRE);
                else pronto(null, { tipo: "image/jpeg", conteudo: b64 });
              });
            } catch (e) { pronto(NAO_ABRE); }
          }, "image/jpeg", 0.8);
        } catch (e) { falhou(); }
      };
      img.src = url;
    };
  })();
</script>
<?php
}

// O REGISTRO DO NÚCLEO COM COMPROVANTE (05/12/2026): quem registra o pagamento de um cestante anexa a foto ou o PDF,
// e o arquivo segue o caminho do comprovante que o cestante anexa ao informar — a cópia presa a um aviso aprovado, que
// a passada da noite leva ao Drive e transforma em link no pagamento. Aqui o aviso já nasce aprovado, de origem
// 'nucleo', decidido por quem registrou: não aparece para o cestante, e Desfazer ou apagar o pagamento o apagam
// (devolve_aviso_do_pagamento()). $anexo é o retorno ok de comprovante_do_envio(); o comprovante em texto não vem,
// porque o link do Drive entra sozinho à noite.
//
// Pagamento, aviso e cópia gravam juntos ou nada: na transação nossa, o rollback desfaz tudo; dentro da transação de
// outro, que não é nossa para desfazer, quem chama decide.
//
// CONTRATO: array('tra_id' => int, 'pin_id' => int), ou null quando algo não passa — o anexo, a sessão, o pagamento
// (registra_pagamento() confere destino, valor e dia), o aviso ou a cópia.
function registra_pagamento_com_comprovante($usr_id, $dt, $valor, $destino, $obs, $historico, $anexo)
{
	if (!is_array($anexo) || empty($anexo['ok']) || !isset($anexo['tipo'], $anexo['bytes'])
	    || !is_string($anexo['tipo']) || !is_string($anexo['bytes'])) return null;
	$usr = id_informado($usr_id);
	if (!$usr) return null;
	$decide = id_informado(isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null);
	if (!$decide) return null;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$tra = registra_pagamento($usr, $dt, $valor, $destino, '', $obs, $historico);
	$ok  = (bool)$tra;
	$pin = null;
	if ($ok)
	{
		$sql = "INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao, pin_tra, pin_usr_decisao, ";
		$sql.= "pin_dt_decisao, pin_destino, pin_origem) VALUES (" . prep_para_bd($usr) . ", ";
		$sql.= prep_para_bd(number_format(round((float)$valor, 2), 2, '.', '')) . ", " . prep_para_bd(substr((string)$dt, 0, 10)) . ", ";
		$sql.= "'aprovado', " . prep_para_bd((int)$tra) . ", " . prep_para_bd($decide) . ", NOW(), ";
		$sql.= ((is_string($destino) || is_int($destino)) && ctype_digit((string)$destino) ? prep_para_bd((int)$destino) : "NULL") . ", 'nucleo')";
		$ok  = executa_sql($sql) === true;
		$pin = $ok ? (int)id_inserido() : null;
	}
	if ($ok)
	{
		$sql = "INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES (";
		$sql.= prep_para_bd($pin) . ", " . prep_para_bd($anexo['tipo']) . ", " . prep_para_bd(strlen($anexo['bytes'])) . ", ";
		$sql.= "_binary" . prep_para_bd($anexo['bytes']) . ")";
		$ok = executa_sql($sql) === true;
	}

	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}
	return $ok ? array('tra_id' => (int)$tra, 'pin_id' => (int)$pin) : null;
}

// OS COMPROVANTES DE LANÇAMENTO QUE NÃO CHEGAM AO DRIVE (09/12/2026): cópias que falharam em duas passadas ou mais, ou
// que esperam há mais de DIAS_PARA_O_ENVIO dias — a passada que nem roda não anota falha nenhuma. Como
// envios_atrasados(), para o aviso no topo de Despesas e Caixa do Núcleo ('nucleos', com o núcleo da tela) e de
// Despesas da Rede e A Pagar Produtores ('rede'). O erro é o último anotado, da cópia mais recente que tem um.
//
// CONTRATO: array('n' => int, 'erro' => string|null); null quando a base não é 'nucleos' nem 'rede', o núcleo não é id,
// ou a consulta não roda — zero diria que nada atrasou.
function lancamentos_com_envio_atrasado($base, $nuc_id = null)
{
	if ($base !== 'nucleos' && $base !== 'rede') return null;

	$sql = "SELECT cdl_erro FROM comprovantes_de_lancamentos WHERE cdl_base = " . prep_para_bd($base) . " ";
	$sql.= "AND (cdl_tentativas >= 2 OR cdl_dt_registro < NOW() - INTERVAL " . (int)DIAS_PARA_O_ENVIO . " DAY) ";
	if ($nuc_id !== null)
	{
		$nuc = id_informado($nuc_id);
		if (!$nuc) return null;
		$sql .= "AND cdl_nuc = " . prep_para_bd($nuc) . " ";
	}
	$sql.= "ORDER BY cdl_dt_registro DESC, cdl_tra DESC";

	$res = executa_sql($sql);
	if (!$res) return null;

	$n = 0;
	$erro = null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		if ($erro === null && $r['cdl_erro'] !== null && $r['cdl_erro'] !== '') $erro = (string)$r['cdl_erro'];
		$n++;
	}

	return array('n' => $n, 'erro' => $erro);
}


// O AVISO NO TOPO da tela, com o que lancamentos_com_envio_atrasado() devolveu: quantos comprovantes anexados ainda não
// foram para o Drive, e o último erro. Sem atraso, nada; consulta que não rodou diz que não deu para conferir.
function aviso_de_envio_atrasado_de_lancamentos($a)
{
	if ($a === null)
	{
		echo '<p class="text-danger hidden-print">Não foi possível conferir os envios ao Drive.</p>';
		return;
	}
	if (!is_array($a) || (int)$a['n'] <= 0) return;
	echo '<div class="alert alert-warning hidden-print">' . (int)$a['n']
	   . ' comprovante(s) anexado(s) ainda não foram para o Drive.'
	   . ((isset($a['erro']) && $a['erro'] !== null) ? ' Último erro: ' . h($a['erro']) : '') . '</div>';
}


// O ANEXO QUE CHEGA NUM FORMULÁRIO DE LANÇAMENTO (09/12/2026): a foto ou o PDF, lido no navegador e mandado em base64
// em dois campos comuns, anexo_tipo e anexo — nunca multipart. Veio anexo quando veio o tipo OU o conteúdo, inclusive
// vazio: um PDF de 0 byte chega como "anexo=", e tratá-lo como "sem anexo" gravaria o lançamento sem comprovante, como
// no Registrar de Pagamentos Cestantes. Campo que não é texto ("anexo[]=") conta como vazio. Com a etapa do Drive
// desligada não há anexo. $ligado é injetável para o teste; null pergunta a comprovantes_ligados().
//
// CONTRATO: null sem anexo; senão, o retorno de comprovante_do_envio() — 'ok' true com tipo e bytes, ou false com o
// motivo em 'erro'.
function anexo_do_post($ligado = null)
{
	if ($ligado === null) $ligado = comprovantes_ligados();
	if (!$ligado) return null;

	$campo = function ($k) { return (isset($_POST[$k]) && is_string($_POST[$k])) ? $_POST[$k] : ''; };
	$tipo = $campo('anexo_tipo');
	$b64  = $campo('anexo');
	if ($tipo === '' && $b64 === '') return null;

	return comprovante_do_envio($tipo, $b64);
}


// O CAMPO DO ANEXO NUM FORMULÁRIO DE LANÇAMENTO (09/12/2026): o botão "anexar foto ou PDF" ao lado do campo de texto do
// Comprovante, cujo id vem em $id_texto. Escolhido o arquivo, o campo de texto some e fica desativado (não vai no POST:
// com arquivo, o texto é ignorado); "tirar" o devolve. O <input type="file"> não tem name — o arquivo nunca vai em
// multipart —: no envio, o script o lê com window.leComprovante() e o manda nos dois campos escondidos. Arquivo que o
// navegador recusa (grande demais, imagem que não abre) não envia nada, e o formulário fica como estava. Só aparece com a
// etapa do Drive ligada; $ligado é injetável para o teste.
function campo_de_anexo($id_texto, $ligado = null)
{
	if ($ligado === null) $ligado = comprovantes_ligados();
	if (!$ligado) return;

	$id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$id_texto);
	echo('<div class="cda-anexo" data-texto="' . h($id) . '" style="margin-top:6px;">');
	echo('<input type="hidden" name="anexo_tipo" value="" class="cda-tipo" />');
	echo('<input type="hidden" name="anexo" value="" class="cda-conteudo" />');
	// o arquivo DENTRO do botão, sem id nem for: A Pagar Produtores tem um formulário (escondido) por produtor na mesma
	// página, e um id repetido faria o botão de um produtor abrir o arquivo do primeiro
	echo('<label class="btn btn-default btn-sm cda-anexar" title="foto ou PDF, até 2 MB; vai ao Drive à noite">'
	   . '<input type="file" class="cda-arquivo sr-only" accept="image/*,application/pdf" aria-label="anexar o comprovante: foto ou PDF" />'
	   . '<i class="glyphicon glyphicon-paperclip" aria-hidden="true"></i> <span class="cda-nome">anexar foto ou PDF</span></label> ');
	echo('<button type="button" class="btn btn-link btn-sm cda-tirar hidden">tirar</button>');
	echo(' <small class="text-danger cda-erro" role="alert"></small>');
	echo('</div>');
	script_le_comprovante();
	script_do_campo_de_anexo();
}


// O script do campo do anexo, uma vez por página. O envio do formulário espera a leitura do arquivo; lido, o formulário
// segue com form.submit() — que não dispara o evento de novo —, levando o nome do botão que enviou, quando ele tem um.
function script_do_campo_de_anexo()
{
	static $impresso = false;
	if ($impresso) return;
	$impresso = true;
?>
<script>
  (function () {
    function campo(el) { return (el && el.closest) ? el.closest(".cda-anexo") : null; }
    document.addEventListener("change", function (ev) {
      var arq = ev.target;
      if (!arq.classList || !arq.classList.contains("cda-arquivo")) return;
      var c = campo(arq); if (!c) return;
      var tem = !!(arq.files && arq.files.length);
      // o campo de texto do MESMO formulário: a página pode ter vários, com o mesmo id
      var form = c.closest("form"), id_texto = c.getAttribute("data-texto");
      var texto = form ? form.querySelector('[id="' + id_texto + '"]') : document.getElementById(id_texto);
      c.querySelector(".cda-nome").textContent = tem ? arq.files[0].name : "anexar foto ou PDF";
      c.querySelector(".cda-tirar").classList.toggle("hidden", !tem);
      c.querySelector(".cda-erro").textContent = "";
      c.querySelector(".cda-tipo").value = "";
      c.querySelector(".cda-conteudo").value = "";
      if (texto) { texto.disabled = tem; texto.style.display = tem ? "none" : ""; }
    });
    document.addEventListener("click", function (ev) {
      var b = ev.target;
      if (!b.classList || !b.classList.contains("cda-tirar")) return;
      var c = campo(b); if (!c) return;
      var arq = c.querySelector(".cda-arquivo");
      arq.value = "";
      arq.dispatchEvent(new Event("change", { bubbles: true }));
    });
    document.addEventListener("submit", function (ev) {
      var f = ev.target, c = f.querySelector ? f.querySelector(".cda-anexo") : null;
      if (!c) return;
      var arq = c.querySelector(".cda-arquivo");
      if (!arq.files || !arq.files.length || c.querySelector(".cda-conteudo").value !== "") return;
      ev.preventDefault();
      var quem = ev.submitter, botoes = f.querySelectorAll("button[type=submit], input[type=submit]");
      for (var i = 0; i < botoes.length; i++) botoes[i].disabled = true;
      window.leComprovante(arq.files[0], function (erro, a) {
        if (erro) {
          c.querySelector(".cda-erro").textContent = erro;
          for (var j = 0; j < botoes.length; j++) botoes[j].disabled = false;
          return;
        }
        c.querySelector(".cda-tipo").value = a.tipo;
        c.querySelector(".cda-conteudo").value = a.conteudo;
        if (quem && quem.name) {
          var h = document.createElement("input");
          h.type = "hidden"; h.name = quem.name; h.value = quem.value;
          f.appendChild(h);
        }
        f.submit();
      });
    }, true);
  })();
</script>
<?php
}


// O COMPROVANTE DE UM LANÇAMENTO DO NÚCLEO OU DA REDE (09/12/2026): quem registra um pagamento no Caixa do Núcleo, em
// Despesas da Rede ou em A Pagar Produtores anexa a foto ou o PDF. A cópia espera em comprovantes_de_lancamentos, presa
// ao lançamento — a FK a apaga junto com ele —, até a passada da noite levá-la ao Drive, para a pasta base do núcleo
// ('nucleos', com o núcleo do caixa) ou da Rede ('rede'). Diferente do comprovante do cestante, aqui não há aviso: o
// lançamento é o dono da cópia. Spec: docs/superpowers/specs/2026-12-09-comprovante-nucleo-e-rede-design.md.
//
// Grava a cópia DENTRO da transação de quem chama (lanca_com_comprovante(), abaixo). Na base 'rede' o núcleo é ignorado.
//
// CONTRATO: true quando gravou; false quando o lançamento não é id, a base não é 'nucleos' nem 'rede', 'nucleos' vem
// sem núcleo válido, o anexo não é o retorno ok de comprovante_do_envio(), ou a gravação falha.
function guarda_comprovante_do_lancamento($tra_id, $base, $nuc_id, $anexo)
{
	$tra = id_informado($tra_id);
	if (!$tra) return false;
	if ($base !== 'nucleos' && $base !== 'rede') return false;
	$nuc = ($base === 'nucleos') ? id_informado($nuc_id) : null;
	if ($base === 'nucleos' && !$nuc) return false;
	if (!is_array($anexo) || empty($anexo['ok']) || !isset($anexo['tipo'], $anexo['bytes'])
	    || !is_string($anexo['tipo']) || !is_string($anexo['bytes'])) return false;

	$sql = "INSERT INTO comprovantes_de_lancamentos (cdl_tra, cdl_base, cdl_nuc, cdl_tipo, cdl_bytes, cdl_conteudo) VALUES (";
	$sql.= prep_para_bd($tra) . ", " . prep_para_bd($base) . ", " . ($nuc ? prep_para_bd($nuc) : "NULL") . ", ";
	$sql.= prep_para_bd($anexo['tipo']) . ", " . prep_para_bd(strlen($anexo['bytes'])) . ", ";
	$sql.= "_binary" . prep_para_bd($anexo['bytes']) . ")";

	return executa_sql($sql) === true;
}


// LANÇA E GUARDA A CÓPIA JUNTOS, OU NADA (09/12/2026). $lanca é quem lança — lanca_movimento_nucleo(),
// lanca_despesa_da_rede() ou lanca_pagamento_a_produtor_da_rede(), numa função sem argumentos — e devolve o tra_id ou
// null. Na transação nossa, o rollback desfaz tudo. Dentro da transação de outro (quem já abriu uma, ou a suíte), um
// SAVEPOINT faz o mesmo papel: o que $lanca gravou sai junto com a cópia, sem desfazer o que o outro fez antes. As
// funções que lançam entram na transação aberta aqui, porque leem $financeiro_em_transacao.
//
// CONTRATO: o tra_id, ou null quando o lançamento ou a cópia não passaram — e então nada ficou gravado.
function lanca_com_comprovante($lanca, $base, $nuc_id, $anexo)
{
	if (!is_callable($lanca)) return null;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }
	else if (executa_sql("SAVEPOINT lanca_com_comprovante") !== true) return null;

	$tra = id_informado(call_user_func($lanca));
	$ok  = $tra && guarda_comprovante_do_lancamento($tra, $base, $nuc_id, $anexo);

	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}
	else
	{
		if ($ok) $ok = executa_sql("RELEASE SAVEPOINT lanca_com_comprovante") === true;
		if (!$ok) executa_sql("ROLLBACK TO SAVEPOINT lanca_com_comprovante");
	}

	return $ok ? $tra : null;
}


// Em quantos dias um comprovante aprovado já devia estar no Drive, mesmo sem nenhuma falha anotada.
if (!defined('DIAS_PARA_O_ENVIO')) define('DIAS_PARA_O_ENVIO', 2);


// OS COMPROVANTES QUE NÃO CHEGAM AO DRIVE: avisos aprovados que ainda têm a cópia e já falharam em duas
// passadas da noite ou mais, ou que esperam há mais de DIAS_PARA_O_ENVIO dias. O segundo caso é a
// passada que nem roda — o cron saiu do painel, o banco caiu às 02:30, o e-mail do MAILTO volta —, e
// então nenhuma falha chega a ser anotada. É o aviso no topo do bloco de aprovação: a cópia espera no
// banco, e quem aprova fica sabendo antes que alguém sinta falta do arquivo. O escopo é o do bloco
// (avisos_aguardando()): o núcleo de hoje de quem pagou, ou uma pessoa só; sem os dois, todos os núcleos,
// para a Rede antes de escolher um. O erro é o último anotado, do aviso aprovado mais recente que tem um.
//
// CONTRATO: array('n' => int, 'erro' => string|null); null quando a entrada não é id ou a consulta não
// roda.
function envios_atrasados($nuc_id, $usr_id = null)
{
	$sql = "SELECT p.pin_drive_erro FROM pagamentos_informados p JOIN usuarios u ON u.usr_id = p.pin_usr ";
	$sql.= "WHERE p.pin_situacao = 'aprovado' ";
	$sql.= "AND (p.pin_drive_tentativas >= 2 OR p.pin_dt_decisao < NOW() - INTERVAL " . (int)DIAS_PARA_O_ENVIO . " DAY) ";
	$sql.= "AND EXISTS(SELECT 1 FROM comprovantes_temporarios c WHERE c.cpt_pin = p.pin_id) ";
	if ($usr_id !== null)
	{
		$usr = id_informado($usr_id);
		if (!$usr) return null;
		$sql .= "AND p.pin_usr = " . prep_para_bd($usr) . " ";
	}
	else if ($nuc_id !== null)
	{
		$nuc = id_informado($nuc_id);
		if (!$nuc) return null;
		$sql .= "AND u.usr_nuc = " . prep_para_bd($nuc) . " ";
	}
	$sql.= "ORDER BY p.pin_dt_decisao DESC, p.pin_id DESC";

	$res = executa_sql($sql);
	if (!$res) return null;

	$n = 0;
	$erro = null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		if ($erro === null && $r['pin_drive_erro'] !== null && $r['pin_drive_erro'] !== '') $erro = (string)$r['pin_drive_erro'];
		$n++;
	}

	return array('n' => $n, 'erro' => $erro);
}


// ============================================================================
// A PASSADA DA NOITE: os comprovantes dos avisos aprovados vão para o Drive (cron_comprovantes.php).
// ============================================================================

// Quantos por passada, e quantas falhas seguidas a encerram. Cada envio leva alguns segundos, e 50 cabem
// com folga entre 02:30 e 03:00. Três falhas seguidas querem dizer o Google fora do ar ou o script mal
// configurado: insistir só seguraria o cron por até 50 prazos de 60 s, e o resto fica para a noite
// seguinte.
if (!defined('COMPROVANTES_POR_PASSADA'))   define('COMPROVANTES_POR_PASSADA', 50);
if (!defined('FALHAS_SEGUIDAS_PARA_PARAR')) define('FALHAS_SEGUIDAS_PARA_PARAR', 3);


// O NOME DO ARQUIVO NO DRIVE e as pastas onde ele fica: a do núcleo do cestante e, dentro dela, a do mês
// do pagamento. 'AAAA-MM-DD - <núcleo> - <nome> - R$ 80,00 - id <pin>.<ext>', em '<núcleo>/AAAA-MM'. O número
// é o do aviso, e se chama "id" no nome (05/12/2026): "aviso" ficava pouco intuitivo no Drive. Ele faz o nome
// único, e é por ele que o script reconhece um arquivo que já recebeu — a resposta que se perdeu na volta, a
// nova tentativa da noite seguinte. O núcleo segue no nome do arquivo: baixado, ele ainda diz de onde veio.
//
// O script recusa nome e pasta com '/', '\' ou caractere de controle, o nome acima de 150 caracteres e a
// pasta acima de 100: as barras viram '-', o controle vira espaço, e o que passa do limite do nome sai do
// nome da pessoa, nunca do fim, que tem o valor e o número do aviso. A pasta tem o seu teto antes do corte
// que faz o núcleo caber no nome: esse corte depende do valor e do aviso, e daria pastas diferentes a um
// núcleo só.
//
// CONTRATO: array('nucleo' => a pasta do núcleo, 'mes' => 'AAAA-MM', 'nome' => string). $a traz 'dt'
// (Y-m-d), 'nucleo', 'cestante', 'valor', 'pin_id' e 'tipo'.
function nome_do_comprovante($a)
{
	$limpa = function ($t, $se_vazio) {
		if (!is_string($t) || !mb_check_encoding($t, 'UTF-8')) $t = '';
		$t = str_replace(array('/', '\\'), '-', $t);
		$t = trim(preg_replace('/\s+/u', ' ', preg_replace('/\p{Cc}/u', ' ', $t)));
		return $t === '' ? $se_vazio : $t;
	};
	$medida   = function ($t) { return mb_strlen($t, 'UTF-8'); };
	$corta    = function ($t, $n) { return rtrim(mb_substr($t, 0, max(1, $n), 'UTF-8')); };
	$extensao = array('image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf');

	$dt       = (string)$a['dt'];
	$nucleo   = $limpa($a['nucleo'], 'sem núcleo');
	$pasta    = $corta($nucleo, 100);
	$cestante = $limpa($a['cestante'], 'sem nome');
	$fim      = ' - R$ ' . formata_moeda((float)$a['valor']) . ' - id ' . (int)$a['pin_id'] . '.'
	          . (isset($extensao[$a['tipo']]) ? $extensao[$a['tipo']] : 'bin');

	$sobra = 150 - $medida($dt . ' - ' . $nucleo . ' - ' . $fim);
	if ($sobra < 1) { $nucleo = $corta($nucleo, $medida($nucleo) + $sobra - 1); $sobra = 1; }   // núcleo de nome absurdo
	if ($medida($cestante) > $sobra) $cestante = $corta($cestante, $sobra);

	return array('nucleo' => $pasta, 'mes' => substr($dt, 0, 7), 'nome' => $dt . ' - ' . $nucleo . ' - ' . $cestante . $fim);
}


// OS COMPROVANTES DESTA PASSADA: avisos aprovados, com cópia, ainda sem link, e decididos há mais de
// MINUTOS_PARA_DESFAZER minutos — o Desfazer já passou, e o arquivo não vai para o Drive, de onde o script
// não apaga nada, com um pagamento que ainda pode sumir. Do mais antigo para o mais novo.
//
// O dia e o valor são os do PAGAMENTO, que é o que fica no tra_comprovante; o núcleo e o nome são os de
// hoje. O nome é o completo: o arquivo vive no Drive, longe da tela onde o nome curto basta.
//
// CONTRATO: lista de array('pin_id', 'tipo', 'bytes', 'dt', 'valor', 'nucleo', 'cestante'), sem o
// arquivo; null quando a consulta não roda.
function comprovantes_a_enviar($limite = COMPROVANTES_POR_PASSADA)
{
	$sql = "SELECT p.pin_id, c.cpt_tipo, c.cpt_bytes, COALESCE(DATE(t.tra_dt), p.pin_dt) AS dt, ";
	$sql.= "COALESCE((SELECT ABS(l.lan_valor) FROM lancamentos l JOIN contas co ON co.con_id = l.lan_con ";
	$sql.= "AND co.con_tipo = 'cestante' WHERE l.lan_tra = p.pin_tra LIMIT 1), p.pin_valor) AS valor, ";
	$sql.= "u.usr_nome_completo, u.usr_nome_curto, n.nuc_nome_curto ";
	$sql.= "FROM pagamentos_informados p JOIN comprovantes_temporarios c ON c.cpt_pin = p.pin_id ";
	$sql.= "JOIN usuarios u ON u.usr_id = p.pin_usr LEFT JOIN nucleos n ON n.nuc_id = u.usr_nuc ";
	$sql.= "LEFT JOIN transacoes t ON t.tra_id = p.pin_tra ";
	$sql.= "WHERE p.pin_situacao = 'aprovado' AND p.pin_drive IS NULL ";
	$sql.= "AND p.pin_dt_decisao < NOW() - INTERVAL " . (int)MINUTOS_PARA_DESFAZER . " MINUTE ";
	$sql.= "ORDER BY p.pin_dt_decisao, p.pin_id LIMIT " . max(0, (int)$limite);

	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$lista[] = array(
			'pin_id'   => (int)$r['pin_id'],
			'tipo'     => (string)$r['cpt_tipo'],
			'bytes'    => (int)$r['cpt_bytes'],
			'dt'       => (string)$r['dt'],
			'valor'    => (float)$r['valor'],
			'nucleo'   => $r['nuc_nome_curto'],
			'cestante' => ($r['usr_nome_completo'] !== null && trim($r['usr_nome_completo']) !== '')
			              ? $r['usr_nome_completo'] : $r['usr_nome_curto'],
		);

	return $lista;
}


// OS COMPROVANTES DE LANÇAMENTO DESTA PASSADA (09/12/2026): as cópias anexadas a lançamentos do núcleo ou da Rede,
// registradas há mais de MINUTOS_PARA_DESFAZER minutos, da mais antiga para a mais nova. Sem o arquivo, como
// comprovantes_a_enviar(); traz o que o nome do arquivo precisa (nome_do_comprovante_do_lancamento()).
//
// O valor é o de uma perna (as duas têm o mesmo); o produtor, o da perna de produtor; a conta, o nome da conta da Rede de
// onde o dinheiro saiu, que não é a principal (conta_da_rede(), quem arca com o custo). O núcleo é o de cdl_nuc, com o
// nome curto de hoje.
//
// CONTRATO: lista de array('tra_id', 'base', 'nucleo', 'tipo', 'bytes', 'dt' (Y-m-d), 'valor', 'tra_tipo', 'categoria',
// 'favorecido', 'historico', 'produtor', 'conta'); null quando a consulta não roda.
function comprovantes_de_lancamentos_a_enviar($limite = COMPROVANTES_POR_PASSADA)
{
	$principal = conta_da_rede();
	if (!$principal) return null;

	$sql = "SELECT c.cdl_tra, c.cdl_base, c.cdl_tipo, c.cdl_bytes, DATE(t.tra_dt) AS dt, t.tra_tipo, t.tra_categoria, ";
	$sql.= "t.tra_favorecido, t.tra_historico, n.nuc_nome_curto, ";
	$sql.= "(SELECT MAX(ABS(l.lan_valor)) FROM lancamentos l WHERE l.lan_tra = t.tra_id) AS valor, ";
	$sql.= "(SELECT f.forn_nome_curto FROM lancamentos l JOIN contas co ON co.con_id = l.lan_con AND co.con_tipo = 'produtor' ";
	$sql.= "JOIN fornecedores f ON f.forn_id = co.con_forn WHERE l.lan_tra = t.tra_id LIMIT 1) AS produtor, ";
	$sql.= "(SELECT co.con_nome FROM lancamentos l JOIN contas co ON co.con_id = l.lan_con AND co.con_tipo = 'rede' ";
	$sql.= "AND co.con_id <> " . (int)$principal . " WHERE l.lan_tra = t.tra_id LIMIT 1) AS conta ";
	$sql.= "FROM comprovantes_de_lancamentos c JOIN transacoes t ON t.tra_id = c.cdl_tra ";
	$sql.= "LEFT JOIN nucleos n ON n.nuc_id = c.cdl_nuc ";
	$sql.= "WHERE c.cdl_dt_registro < NOW() - INTERVAL " . (int)MINUTOS_PARA_DESFAZER . " MINUTE ";
	$sql.= "ORDER BY c.cdl_dt_registro, c.cdl_tra LIMIT " . max(0, (int)$limite);

	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$lista[] = array(
			'tra_id'     => (int)$r['cdl_tra'],
			'base'       => (string)$r['cdl_base'],
			'nucleo'     => $r['nuc_nome_curto'],
			'tipo'       => (string)$r['cdl_tipo'],
			'bytes'      => (int)$r['cdl_bytes'],
			'dt'         => (string)$r['dt'],
			'valor'      => (float)$r['valor'],
			'tra_tipo'   => (string)$r['tra_tipo'],
			'categoria'  => $r['tra_categoria'],
			'favorecido' => $r['tra_favorecido'],
			'historico'  => $r['tra_historico'],
			'produtor'   => $r['produtor'],
			'conta'      => $r['conta'],
		);

	return $lista;
}


// O NOME DO ARQUIVO DE UM LANÇAMENTO NO DRIVE e as pastas (09/12/2026), no padrão do de cestante (nome_do_comprovante()):
//   núcleo: 'AAAA-MM-DD - <núcleo> - <o que foi> - R$ 400,00 - id <lançamento>.<ext>', em '<núcleo>/AAAA-MM'
//   Rede:   'AAAA-MM-DD - <o que foi> - <conta> - R$ 400,00 - id <lançamento>.<ext>', em 'AAAA-MM'
// "O que foi" é o rótulo (a categoria da despesa, a área da despesa da Rede ou o texto padrão do tipo) e, quando houver,
// um detalhe: o produtor, o favorecido ou a descrição que não só repete o rótulo. O número é o do lançamento: é por ele
// que o script reconhece um arquivo que já recebeu.
//
// Até 150 caracteres, o limite do script, e a pasta do núcleo até 100. Barras viram '-', controle vira espaço. O que
// passar sai do detalhe, depois do rótulo, e por último do núcleo ou da conta — nunca do fim, que tem o valor e o
// número.
//
// CONTRATO: array('base' => 'nucleos'|'rede', 'nucleo' => a pasta do núcleo, ou null na Rede, 'mes' => 'AAAA-MM',
// 'nome' => string). $l é um item de comprovantes_de_lancamentos_a_enviar().
function nome_do_comprovante_do_lancamento($l)
{
	$limpa = function ($t, $se_vazio) {
		if (!is_string($t) || !mb_check_encoding($t, 'UTF-8')) $t = '';
		$t = str_replace(array('/', '\\'), '-', $t);
		$t = trim(preg_replace('/\s+/u', ' ', preg_replace('/\p{Cc}/u', ' ', $t)));
		return $t === '' ? $se_vazio : $t;
	};
	$medida   = function ($t) { return mb_strlen($t, 'UTF-8'); };
	$corta    = function ($t, $n) { return rtrim(mb_substr($t, 0, max(1, $n), 'UTF-8')); };
	$extensao = array('image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf');

	$base = (isset($l['base']) && $l['base'] === 'rede') ? 'rede' : 'nucleos';
	$dt   = (string)$l['dt'];
	$tipo = (string)$l['tra_tipo'];
	$cat  = is_string($l['categoria']) ? $l['categoria'] : '';

	if ($tipo === 'despesa')
		{ $cats = categorias_de_despesa(); $rotulo = isset($cats[$cat]) ? $cats[$cat] : 'despesa'; }
	else if ($tipo === 'despesa_rede')
		{ $cats = categorias_de_despesa_da_rede(); $rotulo = isset($cats[$cat]) ? $cats[$cat] : 'despesa da Rede'; }
	else
		{ $rots = rotulos_padrao_do_caixa(); $rotulo = isset($rots[$tipo]) ? $rots[$tipo] : $tipo; }
	$rotulo = $limpa($rotulo, 'lançamento');

	$detalhe = '';
	foreach (array($l['produtor'], $l['favorecido']) as $d)
		if ($detalhe === '') $detalhe = $limpa($d, '');
	$hist = $limpa($l['historico'], '');
	if ($detalhe === '' && $hist !== '' && mb_strtolower($hist, 'UTF-8') !== mb_strtolower($rotulo, 'UTF-8')
	    && !historico_so_repete_o_rotulo($tipo, $hist, $rotulo)) $detalhe = $hist;

	$nucleo = $limpa($l['nucleo'], 'sem núcleo');
	$pasta  = $corta($nucleo, 100);
	$conta  = $limpa($l['conta'], '');
	$fim    = ' - R$ ' . formata_moeda((float)$l['valor']) . ' - id ' . (int)$l['tra_id'] . '.'
	        . (isset($extensao[$l['tipo']]) ? $extensao[$l['tipo']] : 'bin');

	$parte_nuc   = ($base === 'nucleos') ? ' - ' . $nucleo : '';
	$parte_conta = ($base === 'rede' && $conta !== '') ? ' - ' . $conta : '';
	$monta = function ($nuc, $oqf, $cta) use ($dt, $fim) { return $dt . $nuc . ' - ' . $oqf . $cta . $fim; };

	// 1. o detalhe, depois o rótulo
	$oqf   = $rotulo . ($detalhe !== '' ? ' - ' . $detalhe : '');
	$sobra = 150 - $medida($monta($parte_nuc, '', $parte_conta));
	if ($medida($oqf) > $sobra)
	{
		if ($detalhe !== '' && $medida($rotulo) + 4 <= $sobra) $oqf = $rotulo . ' - ' . $corta($detalhe, $sobra - $medida($rotulo) - 3);
		else $oqf = $corta($rotulo, $sobra);
	}
	// 2. núcleo ou conta de nome absurdo: o que ainda passar sai deles
	$excesso = $medida($monta($parte_nuc, $oqf, $parte_conta)) - 150;
	if ($excesso > 0 && $parte_nuc !== '')   $parte_nuc   = ' - ' . $corta($nucleo, $medida($nucleo) - $excesso);
	if ($excesso > 0 && $parte_conta !== '') $parte_conta = ' - ' . $corta($conta, $medida($conta) - $excesso);

	return array('base' => $base, 'nucleo' => ($base === 'nucleos') ? $pasta : null, 'mes' => substr($dt, 0, 7),
	             'nome' => $monta($parte_nuc, $oqf, $parte_conta));
}


// O LINK QUE O SCRIPT DEVOLVEU, se é mesmo um arquivo do Drive e cabe na coluna (varchar 300). Qualquer
// outra resposta — a página de login do Google porque a implantação mudou, uma página de erro, um link de
// outro lugar — é falha, e nunca vai para o pagamento.
function link_do_drive($resposta)
{
	if (!is_array($resposta) || !isset($resposta['ok'], $resposta['url'])) return null;
	if ($resposta['ok'] !== true || !is_string($resposta['url'])) return null;
	$url = $resposta['url'];
	if (strpos($url, 'https://drive.google.com/') !== 0 || strlen($url) > 300 || preg_match('/[\s"\'<>]/', $url)) return null;

	return $url;
}


// O QUE FICA ANOTADO quando o envio falha, até 200 caracteres (pin_drive_erro).
function erro_do_envio($resposta)
{
	if (is_array($resposta) && isset($resposta['erro']) && is_string($resposta['erro']) && trim($resposta['erro']) !== '')
		$erro = $resposta['erro'];
	else if (is_array($resposta) && isset($resposta['ok']) && $resposta['ok'] === true)
		$erro = 'o script devolveu um link fora do Drive';
	else if (is_array($resposta))
		$erro = 'o script respondeu sem ok nem erro';
	else
		$erro = 'sem resposta do script';

	return texto_informado($erro, 200);
}


// DEU CERTO: o link no aviso e no pagamento — só se o pagamento ainda não tem comprovante, e com o rastro
// de quem aprovou, porque comprovante é descrição (edita_descricao_transacao()) e não mexe em saldo — e a
// cópia sai. Numa transação: o que falhar desfaz tudo, a cópia fica e a noite seguinte tenta de novo; o
// script devolve o mesmo link para o mesmo nome. O aviso que voltou a esperar conferência (um Desfazer
// pela correção, no meio do envio) guarda o link e perde a cópia, como manda o spec (seção 5).
function grava_envio_ao_drive($pin, $url)
{
	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$res = executa_sql("SELECT pin_tra, pin_usr_decisao FROM pagamentos_informados WHERE pin_id = " . prep_para_bd($pin) . " FOR UPDATE");
	$r   = $res ? mysqli_fetch_array($res, MYSQLI_ASSOC) : null;
	$ok  = (bool)$r;
	if ($ok)
		$ok = executa_sql("UPDATE pagamentos_informados SET pin_drive = " . prep_para_bd($url) . ", pin_drive_erro = NULL "
		                . "WHERE pin_id = " . prep_para_bd($pin)) === true;
	if ($ok && $r['pin_tra'] !== null)
	{
		$quem = ($r['pin_usr_decisao'] !== null) ? prep_para_bd((int)$r['pin_usr_decisao']) : "NULL";
		$ok = executa_sql("UPDATE transacoes SET tra_comprovante = " . prep_para_bd($url) . ", tra_usr_alteracao = $quem, "
		                . "tra_dt_alteracao = NOW() WHERE tra_id = " . prep_para_bd((int)$r['pin_tra'])
		                . " AND (tra_comprovante IS NULL OR tra_comprovante = '')") === true;
	}
	if ($ok) $ok = executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin = " . prep_para_bd($pin)) === true;

	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}

	return (bool)$ok;
}


// A CONEXÃO AGUENTA A PASSADA (09/12/2026): o MySQL da produção derruba a conexão parada há mais de 15 s (wait_timeout
// global, medido em 09/12), e a passada fica parada durante cada envio ao Google — um PDF de 2 MB pode passar disso. Sem
// a conexão, o link do arquivo que acabou de chegar ao Drive não é gravado (common.inc.php desliga as exceções do mysqli:
// as consultas só devolvem falso), e os itens seguintes falham até as três falhas seguidas. Só nesta conexão, e só para
// cima: um limite que já é maior fica como está.
//
// CONTRATO: true quando o SET rodou; false quando não — e a passada segue como antes.
function conexao_aguenta_a_passada()
{
	return executa_sql("SET SESSION wait_timeout = GREATEST(@@session.wait_timeout, 600)") === true;
}


// A PASSADA. Cada aviso tem a sua transação: o que já foi fica gravado, e uma queda no meio deixa o resto
// para a noite seguinte. $envia é quem fala com o Google — envia_ao_drive(), ou o transporte falso do
// teste —, e recebe array('nucleo', 'mes', 'nome', 'tipo', 'conteudo' em base64).
//
// Na falha, a cópia fica, a tentativa soma 1 e o erro fica anotado: é o que o bloco de aprovação mostra
// a partir da segunda (envios_atrasados()), e o que o cron escreve no STDERR.
//
// OS COMPROVANTES DE LANÇAMENTO (09/12/2026) vão DEPOIS dos de cestante, com o que sobrou do limite, e as três falhas
// seguidas contam para as duas listas. Antes deles, uma pergunta à sonda do script: só com a versão 3 ou mais, que
// conhece as pastas base, eles vão. Sem a confirmação, esperam a noite seguinte ('lancamentos_adiados'), e um script
// antigo não os põe na pasta dos cestantes. O de cestante não muda: vai sem base, e as duas versões o guardam no mesmo
// lugar.
//
// A LISTA DE LANÇAMENTOS QUE NÃO CARREGA não segura os de cestante, que já estão no ar: eles vão, e a passada diz que a
// lista falhou ('lancamentos_falhou'), para o cron avisar.
//
// CONTRATO: array('enviados' => int, 'falhas' => lista de array('pin_id', 'erro') ou array('tra_id', 'erro'), 'parou' =>
// bool — três falhas seguidas encerraram a passada antes do fim —, 'lancamentos_adiados' => bool — havia comprovante de
// lançamento e a sonda não confirmou a versão 3 —, 'lancamentos_falhou' => bool — a lista dos lançamentos não carregou);
// null quando a lista dos cestantes não carrega, e aí nada vai.
function processa_comprovantes($limite = COMPROVANTES_POR_PASSADA, $envia = null)
{
	conexao_aguenta_a_passada();   // antes de tudo: a espera pelo Google não derruba a conexão

	$lista = comprovantes_a_enviar($limite);
	if ($lista === null) return null;
	$lancamentos = comprovantes_de_lancamentos_a_enviar(max(0, (int)$limite - count($lista)));
	$lanc_falhou = ($lancamentos === null);
	if ($lanc_falhou) $lancamentos = array();
	if ($envia === null) $envia = 'envia_ao_drive';

	$enviados = 0;
	$falhas   = array();
	$seguidas = 0;
	$parou    = false;
	foreach ($lista as $a)
	{
		if ($seguidas >= FALHAS_SEGUIDAS_PARA_PARAR) { $parou = true; break; }

		$nome = nome_do_comprovante($a);
		$res  = executa_sql("SELECT cpt_conteudo FROM comprovantes_temporarios WHERE cpt_pin = " . prep_para_bd($a['pin_id']));
		$r    = $res ? mysqli_fetch_array($res, MYSQLI_NUM) : null;
		$resposta = $r
			? call_user_func($envia, array('nucleo' => $nome['nucleo'], 'mes' => $nome['mes'], 'nome' => $nome['nome'],
			                               'tipo' => $a['tipo'], 'conteudo' => base64_encode($r[0])))
			: array('ok' => false, 'erro' => 'a cópia não foi lida do banco');
		unset($r);

		$url = link_do_drive($resposta);
		if ($url !== null && grava_envio_ao_drive($a['pin_id'], $url)) { $enviados++; $seguidas = 0; continue; }

		$erro = ($url !== null) ? 'o arquivo foi ao Drive, mas o link não foi gravado' : erro_do_envio($resposta);
		executa_sql("UPDATE pagamentos_informados SET pin_drive_tentativas = LEAST(pin_drive_tentativas + 1, 255), "
		          . "pin_drive_erro = " . prep_para_bd($erro) . " WHERE pin_id = " . prep_para_bd($a['pin_id']));
		$falhas[] = array('pin_id' => $a['pin_id'], 'erro' => $erro);
		$seguidas++;
	}

	$adiados = false;
	if ($lancamentos && !$parou)
	{
		if ($seguidas >= FALHAS_SEGUIDAS_PARA_PARAR) $parou = true;
		else
		{
			$sonda = call_user_func($envia, array('sonda' => true));
			if (!is_array($sonda) || empty($sonda['ok']) || !isset($sonda['versao']) || (int)$sonda['versao'] < 3) $adiados = true;
		}
	}
	if ($lancamentos && !$parou && !$adiados)
		foreach ($lancamentos as $l)
		{
			if ($seguidas >= FALHAS_SEGUIDAS_PARA_PARAR) { $parou = true; break; }

			$res = executa_sql("SELECT cdl_conteudo FROM comprovantes_de_lancamentos WHERE cdl_tra = " . prep_para_bd($l['tra_id']));
			$r   = $res ? mysqli_fetch_array($res, MYSQLI_NUM) : null;
			if ($res && !$r) continue;   // o lançamento saiu depois da lista, e a FK levou a cópia: nada a fazer

			$n = nome_do_comprovante_do_lancamento($l);
			$envio = array('base' => $n['base']);
			if ($n['base'] === 'nucleos') $envio['nucleo'] = $n['nucleo'];
			$envio += array('mes' => $n['mes'], 'nome' => $n['nome'], 'tipo' => $l['tipo']);
			$resposta = $r ? call_user_func($envia, $envio + array('conteudo' => base64_encode($r[0])))
			               : array('ok' => false, 'erro' => 'a cópia não foi lida do banco');
			unset($r);

			$url = link_do_drive($resposta);
			if ($url !== null)
			{
				$g = grava_envio_do_lancamento($l['tra_id'], $url);
				if ($g['ok']) { $enviados++; $seguidas = 0; continue; }
				$erro = ($g['erro'] !== null) ? $g['erro'] : 'o arquivo foi ao Drive, mas o link não foi gravado';
			}
			else $erro = erro_do_envio($resposta);

			executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_tentativas = LEAST(cdl_tentativas + 1, 255), "
			          . "cdl_erro = " . prep_para_bd(mb_substr($erro, 0, 200, 'UTF-8')) . " WHERE cdl_tra = " . prep_para_bd($l['tra_id']));
			$falhas[] = array('tra_id' => $l['tra_id'], 'erro' => $erro);
			$seguidas++;
		}

	return array('enviados' => $enviados, 'falhas' => $falhas, 'parou' => $parou, 'lancamentos_adiados' => $adiados,
	             'lancamentos_falhou' => $lanc_falhou);
}


// O LINK DE UM COMPROVANTE DE LANÇAMENTO VOLTOU (09/12/2026): ele entra em tra_comprovante, só se o campo está vazio,
// carimbado por quem registrou o lançamento, e a cópia sai — numa transação, como grava_envio_ao_drive(). Na transação
// de outro, um SAVEPOINT faz o papel do rollback.
//
// O CAMPO OCUPADO não recebe o link nem o perde: a correção não troca o comprovante enquanto a cópia espera
// (lancamentos_com_comprovante_esperando()), mas, se mesmo assim houver texto ali, a volta falha com o link no erro e a
// cópia fica — a falha anotada vira aviso de atraso, e o script devolve o mesmo link na noite seguinte.
//
// CONTRATO: array('ok' => bool, 'erro' => string|null). ok com o link gravado, ou quando o lançamento não existe mais
// (excluído no meio da passada: a FK já levou a cópia, e o arquivo fica no Drive).
function grava_envio_do_lancamento($tra_id, $url)
{
	$tra = id_informado($tra_id);
	if (!$tra) return array('ok' => false, 'erro' => 'lançamento inválido');
	$falhou = array('ok' => false, 'erro' => 'o arquivo foi ao Drive, mas o link não foi gravado');

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }
	else if (executa_sql("SAVEPOINT grava_envio_do_lancamento") !== true) return $falhou;

	$res = executa_sql("SELECT tra_comprovante, tra_usr_registro FROM transacoes WHERE tra_id = " . prep_para_bd($tra) . " FOR UPDATE");
	$r   = $res ? mysqli_fetch_array($res, MYSQLI_ASSOC) : null;
	if (!$res) $saida = $falhou;
	else if (!$r) $saida = array('ok' => true, 'erro' => null);
	else if ($r['tra_comprovante'] !== null && trim($r['tra_comprovante']) !== '')
		$saida = array('ok' => false, 'erro' => mb_substr('o lançamento já tem comprovante; o arquivo está no Drive: ' . $url, 0, 200, 'UTF-8'));
	else
	{
		$ok = executa_sql("UPDATE transacoes SET tra_comprovante = " . prep_para_bd($url) . ", tra_usr_alteracao = "
		                . prep_para_bd((int)$r['tra_usr_registro']) . ", tra_dt_alteracao = NOW() WHERE tra_id = " . prep_para_bd($tra)) === true
		   && executa_sql("DELETE FROM comprovantes_de_lancamentos WHERE cdl_tra = " . prep_para_bd($tra)) === true;
		$saida = $ok ? array('ok' => true, 'erro' => null) : $falhou;
	}

	if ($nossa)
	{
		if ($saida['ok'] && !mysqli_commit($conn_link)) $saida = $falhou;
		if (!$saida['ok']) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}
	else
	{
		if ($saida['ok'] && executa_sql("RELEASE SAVEPOINT grava_envio_do_lancamento") !== true) $saida = $falhou;
		if (!$saida['ok']) executa_sql("ROLLBACK TO SAVEPOINT grava_envio_do_lancamento");
	}

	return $saida;
}


// O CORPO DO POST que o script do Google recebe: o segredo sem espaços nas pontas, a pasta do núcleo, o
// mês, o nome, o tipo e o arquivo em base64. Sem a pasta do núcleo, ela vai vazia e o script recusa: o
// arquivo nunca cai solto na pasta dos comprovantes.
//
// O COMPROVANTE DE LANÇAMENTO (09/12/2026) leva a pasta base ('nucleos' ou 'rede'), e o núcleo só na base 'nucleos'; o
// de cestante segue sem base, como antes, e as versões 2 e 3 do script o guardam no mesmo lugar. A SONDA, array('sonda'
// => true), vai só com o segredo.
//
// CONTRATO: o JSON (string); false quando não vira JSON.
function corpo_do_envio($envio, $segredo)
{
	$segredo = trim((string)$segredo);
	if (!empty($envio['sonda'])) return json_encode(array('segredo' => $segredo, 'sonda' => true));

	$corpo = array('segredo' => $segredo);
	if (isset($envio['base'])) $corpo['base'] = $envio['base'];
	if (!isset($envio['base']) || isset($envio['nucleo'])) $corpo['nucleo'] = isset($envio['nucleo']) ? $envio['nucleo'] : '';
	$corpo['mes']      = $envio['mes'];
	$corpo['nome']     = $envio['nome'];
	$corpo['tipo']     = $envio['tipo'];
	$corpo['conteudo'] = $envio['conteudo'];

	return json_encode($corpo);
}


// O ENVIO DE VERDADE ao script do Google: POST JSON com o segredo, prazo de 60 s. O Apps Script responde
// 302 para outro endereço, de onde se lê a resposta com GET — o curl faz isso sozinho ao seguir o
// redirecionamento de um POST. Só https, na ida e nos redirecionamentos.
//
// CONTRATO: a resposta do script decodificada (array); na falha de rede, de prazo ou de formato,
// array('ok' => false, 'erro' => o motivo), para o motivo chegar ao e-mail do cron e ao bloco.
function envia_ao_drive($envio, $url = null, $segredo = null)
{
	if ($url === null)     $url     = defined('DRIVE_SCRIPT_URL')     ? DRIVE_SCRIPT_URL     : '';
	if ($segredo === null) $segredo = defined('DRIVE_SCRIPT_SEGREDO') ? DRIVE_SCRIPT_SEGREDO : '';
	if (!comprovantes_ligados($url, $segredo)) return array('ok' => false, 'erro' => 'endereço ou segredo do script vazios');
	$url = trim($url);
	if (stripos($url, 'https://') !== 0)  return array('ok' => false, 'erro' => 'o endereço do script tem de ser https');
	if (!function_exists('curl_init'))   return array('ok' => false, 'erro' => 'o PHP não tem curl');

	$corpo = corpo_do_envio($envio, $segredo);
	if ($corpo === false) return array('ok' => false, 'erro' => 'o envio não virou JSON');

	$ch = curl_init($url);
	$opcoes = array(
		CURLOPT_POST           => true,
		CURLOPT_POSTFIELDS     => $corpo,
		CURLOPT_HTTPHEADER     => array('Content-Type: application/json'),
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS      => 3,
		CURLOPT_CONNECTTIMEOUT => 15,
		CURLOPT_TIMEOUT        => 60,
	);
	if (defined('CURLOPT_PROTOCOLS_STR')) { $opcoes[CURLOPT_PROTOCOLS_STR] = 'https'; $opcoes[CURLOPT_REDIR_PROTOCOLS_STR] = 'https'; }
	else                                  { $opcoes[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS; $opcoes[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS; }
	curl_setopt_array($ch, $opcoes);

	$resposta = curl_exec($ch);
	$codigo   = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$falha    = curl_errno($ch) ? 'curl ' . curl_errno($ch) . ': ' . curl_error($ch) : '';
	unset($ch);

	if (!is_string($resposta)) return array('ok' => false, 'erro' => $falha !== '' ? $falha : 'sem resposta do script');
	$j = json_decode($resposta, true);
	if (!is_array($j)) return array('ok' => false, 'erro' => 'resposta que não é JSON (HTTP ' . $codigo . ')');

	return $j;
}


// OS COMPROVANTES QUE A PASSADA DA NOITE LEVOU AO DRIVE, dos pagamentos de uma pessoa: o Saldo de quem
// pagou mostra "comprovante guardado" no lugar desses links, que abrem só para quem tem a pasta — para os
// outros, levariam à página do Google que pede acesso. O link que alguém pôs à mão continua link.
//
// CONTRATO: array(tra_id => link); null quando o id não serve ou a consulta não roda.
function comprovantes_guardados_de($usr_id)
{
	$usr = id_informado($usr_id);
	if (!$usr) return null;

	$res = executa_sql("SELECT pin_tra, pin_drive FROM pagamentos_informados WHERE pin_usr = " . prep_para_bd($usr)
	                 . " AND pin_tra IS NOT NULL AND pin_drive IS NOT NULL");
	if (!$res) return null;

	$guardados = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC)) $guardados[(int)$r['pin_tra']] = (string)$r['pin_drive'];

	return $guardados;
}
