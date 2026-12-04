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

  // O corpo do envio, no máximo. Na etapa 1 não há arquivo: valor, dia e observação cabem com folga.
  if (!defined('LIMITE_CORPO_INFORMAR')) define('LIMITE_CORPO_INFORMAR', 16384);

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
          $r = informa_pagamento($campo('valor'), $campo('dia'), $campo('obs'));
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

	<legend>Informar pagamento</legend>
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
	  <div class="form-group">
	    <label for="ip-obs" class="col-sm-2 control-label">Observação</label>
	    <div class="col-sm-6">
	      <input type="text" class="form-control" id="ip-obs" name="obs" maxlength="400" placeholder="opcional">
	    </div>
	  </div>
	  <div class="form-group">
	    <div class="col-sm-offset-2 col-sm-8">
	      <button type="submit" class="btn btn-success" id="ip-enviar"><i class="glyphicon glyphicon-send"></i> Informar</button>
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

    // Um envio por vez: o botão fica travado enquanto grava, e um Enter ou um clique a mais não
    // faz um segundo aviso. Deu certo, a página recarrega e a mensagem vem do servidor; a trava
    // fica até lá. O valor vazio também vai: quem confere o valor é o servidor.
    function envia(dados, botao, retorno) {
      if (botao.data("gravando")) return;
      botao.data("gravando", true).prop("disabled", true);
      retorno.text("");
      $.ajax({ url: "informar_pagamento.php", type: "POST", dataType: "json",
               contentType: "application/json; charset=utf-8", data: JSON.stringify(dados) })
        .done(function (r) {
          if (r && r.ok) { location.reload(); return; }
          retorno.text(r && r.mensagem ? r.mensagem : SESSAO);
          botao.data("gravando", false).prop("disabled", false);
        })
        .fail(function (xhr) {
          // 403 e 400 trazem a mensagem em JSON; o login de uma sessão vencida, não
          var r = null;
          try { r = JSON.parse(xhr.responseText); } catch (e) {}
          retorno.text(r && r.mensagem ? r.mensagem : SESSAO);
          botao.data("gravando", false).prop("disabled", false);
        });
    }

    $("#ip-form").on("submit", function (ev) {
      ev.preventDefault();
      envia({ o_que: "informar", valor: $("#ip-valor").val(), dia: $("#ip-dia").val(), obs: $("#ip-obs").val() },
            $("#ip-enviar"), $("#ip-retorno"));
    });

    $(".ip-cancelar").on("click", function () {
      var b = $(this);
      envia({ o_que: "cancelar", pin_id: String(b.attr("data-pin")) }, b, $("#ip-lista-retorno"));
    });

    $(".data").datepicker({ format: "dd/mm/yyyy", language: "pt-BR", autoclose: true, endDate: new Date() });
  })();
</script>

<?php footer(); ?>
