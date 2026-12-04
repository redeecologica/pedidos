<?php
  require  "common.inc.php";
  // require_once e __DIR__ pelo mesmo motivo do conta_cestante.php:7: o menu.inc.php também
  // carrega o módulo.
  require_once(__DIR__ . "/financeiro.inc.php");
  // O comprovante (etapa 2): informa_pagamento() pergunta a ele se a etapa está ligada.
  require_once(__DIR__ . "/comprovante.inc.php");

  // INFORMAR PAGAMENTO: quem pagou diz quanto e em que dia, e quem cuida das finanças do núcleo
  // confere e aprova em Pagamentos Cestantes. O aviso não mexe no saldo; a aprovação, sim.
  // A entrada é o botão "Informar pagamento" em Saldo (o extrato da própria pessoa), e não um item do menu.
  // Spec: docs/superpowers/specs/2026-11-30-pagamento-informado-design.md

  // Primeiro a sessão: logado, não arquivado. Sessão vencida num envio desta tela devolve o login
  // (302); o JavaScript abaixo não consegue ler aquilo como resposta e diz que não deu para
  // confirmar, sem afirmar que gravou.
  verifica_seguranca();

  $usr_sessao = (int)$_SESSION['usr.id'];

  // O corpo do envio, no máximo: o comprovante de até 2 MB vira 2,8 MB em base64, e o resto cabe na sobra.
  // O servidor aceita bem mais; o teto é este.
  if (!defined('LIMITE_CORPO_INFORMAR')) define('LIMITE_CORPO_INFORMAR', 3145728);

  // A resposta do envio sai ANTES de top(): uma linha de HTML antes do JSON e o navegador não
  // conseguiria ler a resposta.
  function responde_informar($status, $dados)
  {
      http_response_code($status);
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store');
      echo json_encode($dados, JSON_INVALID_UTF8_SUBSTITUTE);
      exit();
  }

  // GRAVA SÓ POR POST JSON DO PRÓPRIO SITE. É a primeira tela que grava aberta a todo cestante, e o
  // sistema ainda não tem proteção contra CSRF: um formulário de outro site não manda
  // application/json sem a licença do CORS, e o navegador diz de onde veio no Origin (sem ele, no
  // Referer). O que não passa responde 403 e não grava nada. Multipart nem chega aqui: a regra do
  // .htaccess o recusa antes do PHP.
  $e_post = (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST');
  if ($e_post)
  {
      $recusado = array('ok' => false, 'mensagem' => "Envio recusado.");

      $tipo = isset($_SERVER['CONTENT_TYPE']) ? (string)$_SERVER['CONTENT_TYPE'] : '';
      if (stripos($tipo, 'application/json') !== 0
          || !origem_do_proprio_site(isset($_SERVER['HTTP_ORIGIN'])  ? $_SERVER['HTTP_ORIGIN']  : '',
                                     isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '',
                                     isset($_SERVER['HTTP_HOST'])    ? $_SERVER['HTTP_HOST']    : ''))
          responde_informar(403, $recusado);

      // um byte a mais que o limite, para saber que passou dele sem ler o corpo inteiro
      $corpo = file_get_contents('php://input', false, null, 0, LIMITE_CORPO_INFORMAR + 1);
      if (!is_string($corpo) || strlen($corpo) > LIMITE_CORPO_INFORMAR) responde_informar(400, $recusado);
      if (!(json_decode($corpo) instanceof stdClass)) responde_informar(400, $recusado);   // só objeto JSON
      $j = json_decode($corpo, true);
      $campo = function ($k) use ($j) { return isset($j[$k]) ? $j[$k] : null; };

      // quem informa e quem cancela é a pessoa da sessão: as funções não leem pessoa do envio
      if ($campo('o_que') === 'informar')
      {
          // O comprovante chega como {tipo, conteudo}, e só é lido quando vem. Se a etapa 2 o exige,
          // quem decide é informa_pagamento(); com ela desligada, o que chegar é ignorado.
          $anexo = $campo('comprovante');
          $lido  = null;
          if ($anexo !== null)
              $lido = is_array($anexo)
                  ? comprovante_do_envio(isset($anexo['tipo']) ? $anexo['tipo'] : null, isset($anexo['conteudo']) ? $anexo['conteudo'] : null)
                  : comprovante_do_envio(null, null);
          $r = informa_pagamento($campo('valor'), $campo('dia'), $campo('obs'), null, null, $lido);
          if ($r['ok']) adiciona_mensagem_status(MSG_TIPO_SUCESSO, $r['mensagem']);
          responde_informar(200, array('ok' => (bool)$r['ok'], 'mensagem' => $r['mensagem']));
      }

      if ($campo('o_que') === 'cancelar')
      {
          $ok  = cancela_aviso($campo('pin_id'));
          $msg = $ok ? "Aviso cancelado." : "Não foi possível cancelar. O aviso pode já ter sido conferido.";
          if ($ok) adiciona_mensagem_status(MSG_TIPO_SUCESSO, $msg);
          responde_informar(200, array('ok' => $ok, 'mensagem' => $msg));
      }

      responde_informar(400, $recusado);
  }

  // A TELA: o formulário para quem pode informar, e "Seus avisos de pagamento" para quem tem aviso — essa pessoa
  // continua vendo a lista e o Cancelar mesmo com o formulário fechado. Quem não tem nenhum dos
  // dois não tem o que fazer aqui. Lista que não carregou não conta como "nenhum aviso": a tela
  // abre e diz que não carregou.
  $pode   = pode_informar_pagamento();
  $avisos = avisos_do_cestante($usr_sessao);
  $anexa  = $pode && comprovantes_ligados();   // a etapa 2: o campo de arquivo
  if (!$pode && is_array($avisos) && count($avisos) === 0)
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
  }

  top();
?>
<?php if (pode_ver_o_proprio_saldo()) { ?>
	<p class="hidden-print">
	  <a class="btn btn-default btn-sm" href="conta_cestante.php"><i class="glyphicon glyphicon-arrow-left"></i> voltar para Saldo</a>
	</p>
<?php } ?>

	<legend>Informar pagamento <span class="label label-primary">novo</span></legend>
<?php // O selo de novo fica no título; a frase do teste, que convida a usar, só aparece com o formulário.
      if ($pode) { ?>
	<p class="text-info"><?php echo(h(frase_do_teste_do_informar(nomes_dos_nucleos_com_saldo_aberto()))); ?></p>
<?php } ?>
	<p>Fez uma transferência para pagar a sua cesta? Informe aqui. Quem cuida das finanças do seu núcleo confere e registra; o saldo só muda depois disso.</p>

	<noscript>
	  <div class="alert alert-warning">Esta página precisa de JavaScript para enviar e cancelar avisos.</div>
	</noscript>

<?php if ($pode) { ?>
	<form id="ip-form" class="form-horizontal" autocomplete="off" style="margin-top:15px;">
	  <div class="form-group">
	    <label for="ip-valor" class="col-sm-2 control-label">Valor</label>
	    <div class="col-sm-3">
	      <div class="input-group">
	        <span class="input-group-addon">R$</span>
	        <input type="text" class="form-control" id="ip-valor" name="valor" inputmode="decimal" placeholder="0,00" maxlength="15">
	      </div>
	    </div>
	  </div>
	  <div class="form-group">
	    <label for="ip-dia" class="col-sm-2 control-label">Dia</label>
	    <div class="col-sm-3">
	      <input type="text" class="form-control data" id="ip-dia" name="dia" value="<?php echo(h(date('d/m/Y'))); ?>" maxlength="10">
	    </div>
	  </div>
<?php   if ($anexa) { ?>
	  <div class="form-group">
	    <label for="ip-arquivo" class="col-sm-2 control-label">Comprovante</label>
	    <div class="col-sm-6">
	      <input type="file" id="ip-arquivo" accept="image/*,application/pdf" style="padding-top:7px;">
	      <span class="help-block" style="margin-bottom:0;">foto ou PDF</span>
	    </div>
	  </div>
<?php   } ?>
	  <div class="form-group">
	    <label for="ip-obs" class="col-sm-2 control-label">Observação</label>
	    <div class="col-sm-6">
	      <input type="text" class="form-control" id="ip-obs" name="obs" maxlength="400" placeholder="opcional">
	    </div>
	  </div>
	  <div class="form-group">
	    <div class="col-sm-offset-2 col-sm-8">
	      <button type="submit" class="btn btn-success" id="ip-enviar" data-enviando="Enviando…"><i class="glyphicon glyphicon-send"></i> Informar</button>
	      <p id="ip-retorno" class="text-danger" aria-live="polite" style="margin-top:8px;"></p>
	    </div>
	  </div>
	</form>
<?php } ?>

	<h4 style="margin-top:25px;">Seus avisos de pagamento</h4>
	<p id="ip-lista-retorno" class="text-danger" aria-live="polite"></p>
<?php if ($avisos === null) { ?>
	<div class="alert alert-danger">Não foi possível carregar a lista dos seus avisos de pagamento. Tente de novo daqui a alguns minutos.</div>
<?php } else if (count($avisos) === 0) { ?>
	<p class="text-muted">Nenhum aviso ainda.</p>
<?php } else { ?>
	<table class="table table-condensed">
	  <tbody>
<?php   foreach ($avisos as $aviso) { ?>
	    <tr>
	      <td style="white-space:nowrap;"><?php echo(h(date('d/m', strtotime($aviso['dt'])))); ?></td>
	      <td class="text-right" style="white-space:nowrap;">R$ <?php echo(h(formata_moeda($aviso['valor']))); ?></td>
	      <td>
	        <?php echo(h(linha_do_aviso_do_cestante($aviso))); ?>
<?php     if ($aviso['obs'] !== null && $aviso['obs'] !== '') { ?>
	        <br><small class="text-muted">"<?php echo(h($aviso['obs'])); ?>"</small>
<?php     } ?>
	      </td>
	      <td class="text-right">
<?php     // A cópia, enquanto existe — do aviso até o envio da noite —, abre em aba nova; depois do envio
          // fica o link do Drive, que abre só para quem tem a pasta: para quem pagou, "comprovante guardado".
          if ($aviso['tem_copia']) { ?>
	        <a href="comprovante_ver.php?pin=<?php echo((int)$aviso['pin_id']); ?>" target="_blank" rel="noopener">ver comprovante</a>
<?php     } else if ($aviso['drive'] !== null) { ?>
	        <small class="text-muted">comprovante guardado</small>
<?php     } ?>
<?php     if ($aviso['situacao'] === 'aguardando') { ?>
	        <button type="button" class="btn btn-default btn-xs ip-cancelar" data-pin="<?php echo((int)$aviso['pin_id']); ?>">cancelar</button>
<?php     } ?>
	      </td>
	    </tr>
<?php   } ?>
	  </tbody>
	</table>
<?php } ?>

<script>
  (function () {
    var SESSAO = "Não deu para confirmar: a sessão pode ter expirado. Recarregue a página e confira em Seus avisos de pagamento.";

    var NAO_ABRE = "Não foi possível abrir esta imagem. Mande um print da tela ou o PDF do comprovante.";
    var LIMITE   = 2 * 1024 * 1024;   // LIMITE_COMPROVANTE_BYTES, do comprovante.inc.php

    // Um envio por vez: o botão fica travado desde o clique — enquanto o arquivo é lido e enquanto
    // grava —, e um Enter ou um clique a mais não faz um segundo aviso. Deu certo, a página recarrega
    // e a mensagem vem do servidor; a trava fica até lá.
    function trava(botao) {
      if (botao.data("gravando")) return false;
      botao.data("gravando", true).prop("disabled", true);
      if (botao.attr("data-enviando")) botao.data("rotulo", botao.html()).text(botao.attr("data-enviando"));
      return true;
    }
    function solta(botao) {
      botao.data("gravando", false).prop("disabled", false);
      if (botao.data("rotulo")) botao.html(botao.data("rotulo"));
    }

    // Quem chama já travou o botão. O valor vazio também vai: quem confere o valor é o servidor.
    function envia(dados, botao, retorno) {
      $.ajax({ url: "informar_pagamento.php", type: "POST", dataType: "json",
               contentType: "application/json; charset=utf-8", data: JSON.stringify(dados) })
        .done(function (r) {
          if (r && r.ok) { location.reload(); return; }
          retorno.text(r && r.mensagem ? r.mensagem : SESSAO);
          solta(botao);
        })
        .fail(function (xhr) {
          // 403 e 400 trazem a mensagem em JSON; o login de uma sessão vencida, não
          var r = null;
          try { r = JSON.parse(xhr.responseText); } catch (e) {}
          retorno.text(r && r.mensagem ? r.mensagem : SESSAO);
          solta(botao);
        });
    }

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
    function le_comprovante(arquivo, pronto) {
      if (arquivo.type === "application/pdf" || /\.pdf$/i.test(arquivo.name)) {
        if (arquivo.size > LIMITE) { pronto("O PDF passa de 2 MB. Mande um print da tela ou um PDF menor."); return; }
        em_base64(arquivo, function (b64) {
          if (b64 === null) pronto("Não foi possível ler este PDF. Mande um print da tela.");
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
                if (b64 === null) pronto(NAO_ABRE);
                else pronto(null, { tipo: "image/jpeg", conteudo: b64 });
              });
            } catch (e) { pronto(NAO_ABRE); }
          }, "image/jpeg", 0.8);
        } catch (e) { falhou(); }
      };
      img.src = url;
    }

    $("#ip-form").on("submit", function (ev) {
      ev.preventDefault();
      var botao = $("#ip-enviar"), retorno = $("#ip-retorno");
      if (!trava(botao)) return;
      retorno.text("");
      var dados = { o_que: "informar", valor: $("#ip-valor").val(), dia: $("#ip-dia").val(), obs: $("#ip-obs").val() };
      // Sem arquivo também vai: com a etapa 2 ligada, quem diz que falta o comprovante é o servidor,
      // depois de conferir o valor e o dia, na ordem da tela.
      var campo = document.getElementById("ip-arquivo");
      var arquivo = (campo && campo.files && campo.files.length) ? campo.files[0] : null;
      if (!arquivo) { envia(dados, botao, retorno); return; }
      le_comprovante(arquivo, function (erro, anexo) {
        if (erro) { retorno.text(erro); solta(botao); return; }
        dados.comprovante = anexo;
        envia(dados, botao, retorno);
      });
    });

    $(".ip-cancelar").on("click", function () {
      var b = $(this);
      if (!trava(b)) return;
      $("#ip-lista-retorno").text("");
      envia({ o_que: "cancelar", pin_id: String(b.attr("data-pin")) }, b, $("#ip-lista-retorno"));
    });

    $(".data").datepicker({ format: "dd/mm/yyyy", language: "pt-BR", autoclose: true, endDate: new Date() });
  })();
</script>

<?php footer(); ?>
