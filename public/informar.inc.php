<?php
// INFORMAR PAGAMENTO: o formulário de quem pagou, a lista dos avisos dele e o script que os dois usam, num lugar só.
// A tela do Saldo (conta_cestante.php) mostra o formulário num quadro recolhível; informar_pagamento.php fica como o
// endereço dos envios (POST JSON) e, para quem não vê o Saldo, como a lista dos avisos. O script fala sempre com
// informar_pagamento.php, por endereço relativo: as duas telas moram na mesma pasta.
//
// Tudo aqui escreve na página (echo); texto de fora passa por h().


// O FORMULÁRIO: valor, dia, para onde foi o dinheiro, comprovante (só com a etapa 2 ligada) e observação. O dia não
// leva a classe "data": o rodapé inicia todo input.data sem limite, e o script inicia este com o limite de hoje — sem
// isso, no Saldo, o limite pegaria também a data do ajuste.
//
// PARA ONDE FOI O DINHEIRO (05/12/2026): obrigatório e sem nada marcado — a pessoa escolhe, sempre (pedido da
// coordenação). $destinos é o de destinos_do_informe(): o caixa do núcleo dela (num bloco "Seu núcleo": o título da
// lista de quem aprova, "Núcleo deste painel", não diz nada a quem paga), as contas da Rede, a despesa da Rede (a conta
// de passagem, que aqui se chama "Paguei uma despesa da Rede" e abre "O que você pagou?") e os produtores.
// Lista que não carregou (null) diz que não carregou, e o botão fica travado: o servidor recusaria sem destino.
function formulario_de_informar($anexa, $destinos = null, $confirma = array())
{
	// $confirma: a pergunta antes de enviar, por conta (confirmacoes_de_destino(), 09/12/2026)
	if (!is_array($confirma)) $confirma = array();
	$sem_destinos = !is_array($destinos);
	// PRODUTOR EM DOIS PASSOS (05/12/2026): os ~85 produtores não entram na lista principal, que fica com o núcleo, a
	// Rede e a despesa da Rede; ela ganha "Diretamente a um produtor", e escolhê-la abre "Qual produtor?", por tipo.
	// A ORDEM DA LISTA (05/12/2026, pedido da coordenação): a conta do núcleo dele ("Na conta do seu Núcleo X"), as
	// contas da Rede, o produtor e, por último, a despesa da Rede, com um exemplo no próprio nome da opção.
	$principais = array(); $produtores = array(); $despesas = array();
	foreach ($sem_destinos ? array() : $destinos as $grupo)
	{
		if ($grupo['chave'] === 'produtores')    $produtores[] = $grupo;
		else if ($grupo['chave'] === 'passagem') $despesas[]   = $grupo;
		else                                     $principais[] = $grupo;
	}
?>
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
	      <input type="text" class="form-control" id="ip-dia" name="dia" value="<?php echo(h(date('d/m/Y'))); ?>" maxlength="10">
	    </div>
	  </div>
	  <div class="form-group">
	    <label for="ip-destino" class="col-sm-2 control-label">Para onde foi o dinheiro</label>
	    <div class="col-sm-6">
<?php   if ($sem_destinos) { ?>
	      <p class="form-control-static text-danger">Não foi possível carregar os destinos. Tente de novo daqui a alguns minutos.</p>
<?php   } else { ?>
	      <select id="ip-destino" name="destino" class="form-control" required>
	        <option value="">-- escolha --</option>
<?php     foreach ($principais as $grupo) { $do_nucleo = ($grupo['chave'] === 'nucleo_em_foco'); ?>
	        <optgroup label="<?php echo(h($do_nucleo ? 'Seu núcleo' : $grupo['titulo'])); ?>">
<?php       foreach ($grupo['contas'] as $con_id => $rotulo) { ?>
	          <option value="<?php echo((int)$con_id); ?>"<?php echo(isset($confirma[(int)$con_id]) ? ' data-confirma="' . h($confirma[(int)$con_id]) . '"' : ''); ?>><?php echo(h($do_nucleo ? 'Na conta do seu ' . $rotulo : $rotulo)); ?></option>
<?php       } ?>
	        </optgroup>
<?php     } ?>
<?php     if (count($produtores)) { ?>
	        <optgroup label="Produtores">
	          <option value="produtor" data-produtor="1">Diretamente a um produtor</option>
	        </optgroup>
<?php     } ?>
<?php     foreach ($despesas as $grupo) { ?>
	        <optgroup label="<?php echo(h($grupo['titulo'])); ?>">
<?php       foreach ($grupo['contas'] as $con_id => $rotulo) { ?>
	          <option value="<?php echo((int)$con_id); ?>" data-despesa="1">Paguei uma despesa da Rede (ex.: despesa de mutirão)</option>
<?php       } ?>
	        </optgroup>
<?php     } ?>
	      </select>
<?php   } ?>
	    </div>
	  </div>
<?php   if (count($produtores)) { ?>
	  <div class="form-group" id="ip-produtor-linha" style="display:none;">
	    <label for="ip-produtor" class="col-sm-2 control-label">Qual produtor?</label>
	    <div class="col-sm-6">
	      <select id="ip-produtor" class="form-control">
	        <option value="">-- escolha --</option>
<?php     foreach ($produtores as $grupo) { ?>
	        <optgroup label="<?php echo(h($grupo['titulo'])); ?>">
<?php       foreach ($grupo['contas'] as $con_id => $rotulo) { ?>
	          <option value="<?php echo((int)$con_id); ?>"><?php echo(h($rotulo)); ?></option>
<?php       } ?>
	        </optgroup>
<?php     } ?>
	      </select>
	    </div>
	  </div>
<?php   } ?>
	  <div class="form-group" id="ip-despesa-linha" style="display:none;">
	    <label for="ip-despesa" class="col-sm-2 control-label">O que você pagou?</label>
	    <div class="col-sm-6">
	      <input type="text" class="form-control" id="ip-despesa" name="despesa" maxlength="200" placeholder="ex.: táxi da logística">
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
	      <button type="submit" class="btn btn-success" id="ip-enviar" data-enviando="Enviando…"<?php echo($sem_destinos ? ' disabled' : ''); ?>><i class="glyphicon glyphicon-send"></i> Informar</button>
<?php     // a pergunta quando já há outro informe aguardando (14/12/2026): o script a abre, com o texto que o servidor manda ?>
	      <div id="ip-pergunta" class="alert alert-warning" aria-live="polite" style="margin:10px 0 0;" hidden>
	        <p class="ip-pergunta-texto" style="margin-bottom:8px;"></p>
	        <button type="button" class="btn btn-primary btn-sm ip-outro-sim">Sim, é outro</button>
	        <button type="button" class="btn btn-default btn-sm ip-outro-nao">Não</button>
	      </div>
	      <p id="ip-retorno" class="text-danger" aria-live="polite" style="margin-top:8px;"></p>
	    </div>
	  </div>
	</form>
<?php
	script_confirma_destino();
}


// "SEUS AVISOS DE PAGAMENTO", a lista inteira: a da página para quem não vê o Saldo. Lista que não carregou não vira
// "nenhum aviso": diz que não carregou.
function lista_de_avisos($avisos)
{
?>
	<h4 style="margin-top:25px;">Seus informes de pagamento</h4>
	<p id="ip-lista-retorno" class="text-danger" aria-live="polite"></p>
<?php if ($avisos === null) { ?>
	<div class="alert alert-danger">Não foi possível carregar a lista dos seus informes de pagamento. Tente de novo daqui a alguns minutos.</div>
<?php } else if (count($avisos) === 0) { ?>
	<p class="text-muted">Nenhum informe ainda.</p>
<?php } else { ?>
	<table class="table table-condensed">
	  <tbody>
<?php   foreach ($avisos as $aviso) { ?>
	    <tr>
	      <td style="white-space:nowrap;"><?php echo(h(date('d/m', strtotime($aviso['dt'])))); ?></td>
	      <td class="text-right" style="white-space:nowrap;">R$ <?php echo(h(formata_moeda($aviso['valor']))); ?></td>
	      <td>
	        <?php echo(h(linha_do_aviso_do_cestante($aviso))); ?>
<?php     if (!empty($aviso['destino_rotulo'])) { ?>
	        <br><small class="text-muted">para: <?php echo(h($aviso['destino_rotulo'])); ?><?php if (!empty($aviso['despesa'])) { ?> ("<?php echo(h($aviso['despesa'])); ?>")<?php } ?></small>
<?php     } ?>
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
<?php
}


// A FAIXA DO SALDO: os avisos que pedem atenção (avisos_que_pedem_atencao()), logo abaixo do saldo, que eles explicam.
// Vazia, não aparece. O AGUARDANDO vem num quadro azul com o título "Aguardando verificação" e, uma vez só, a frase de que
// ainda não entra no saldo (13/12/2026, o feedback de uma cestante: na linha pequena de antes, quem acabava de informar não
// via que o informe tinha chegado); o cancelar fica nele, e o retorno do cancelar também. Os outros seguem na faixa de
// antes, um por linha, com o estado na frase de linha_do_aviso_do_cestante() e a cor do que pede leitura: amarelo no
// recusado, azul no confirmado diferente do informado. Lista que não carregou (null) não some calada: no Saldo, quem tem
// aviso esperando não tem outro lugar onde olhar, e uma faixa vazia diria "nenhum aviso" a uma pergunta que não rodou.
function faixa_de_avisos($avisos)
{
	if ($avisos === null)
	{
		echo("\t<p class=\"text-danger hidden-print\">Não foi possível carregar os seus informes de pagamento. Tente de novo daqui a alguns minutos.</p>\n");
		return;
	}
	if (!is_array($avisos) || !count($avisos)) return;
	$aguardando = array();
	$outros     = array();
	foreach ($avisos as $aviso)
	{
		if ($aviso['situacao'] === 'aguardando') $aguardando[] = $aviso;
		else $outros[] = $aviso;
	}

	if ($aguardando)
	{
		echo("\t<div id=\"ip-aguardando\" class=\"alert alert-info hidden-print\">\n"
		   . "\t  <strong>Aguardando verificação</strong>\n");
		foreach ($aguardando as $aviso)
		{
			$linha = "<strong>R$ " . h(formata_moeda($aviso['valor'])) . "</strong> de " . h(date('d/m', strtotime($aviso['dt'])));
			if (!empty($aviso['destino_rotulo']))   // para onde foi, como a pessoa informou (05/12/2026); os de antes não têm
				$linha .= " &middot; para " . h($aviso['destino_rotulo'])
				        . (!empty($aviso['despesa']) ? " (\"" . h($aviso['despesa']) . "\")" : "");
			if ($aviso['obs'] !== null && $aviso['obs'] !== '') $linha .= " &middot; \"" . h($aviso['obs']) . "\"";
			if ($aviso['tem_copia'])
				$linha .= " &middot; <a href=\"comprovante_ver.php?pin=" . (int)$aviso['pin_id'] . "\" target=\"_blank\" rel=\"noopener\">ver comprovante</a>";
			else if ($aviso['drive'] !== null)
				$linha .= " &middot; comprovante guardado";
			echo("\t  <div style=\"padding:2px 0;\">" . $linha . " <button type=\"button\" class=\"btn btn-default btn-xs ip-cancelar\""
			   . " data-pin=\"" . (int)$aviso['pin_id'] . "\">cancelar</button></div>\n");
		}
		echo("\t  <div class=\"small\" style=\"margin-top:4px;\">Ainda não entra no saldo, que muda quando o pagamento for confirmado.</div>\n"
		   . "\t  <p id=\"ip-lista-retorno\" class=\"text-danger\" aria-live=\"polite\" style=\"margin:4px 0 0;\"></p>\n"
		   . "\t</div>\n");
	}

	if (!$outros) return;
	$cor = array('recusado' => 'text-warning', 'aprovado' => 'text-info');
?>
	<div id="ip-faixa" class="well well-sm hidden-print">
<?php foreach ($outros as $aviso) { ?>
	  <div style="padding:2px 0;">
	    <span class="<?php echo(isset($cor[$aviso['situacao']]) ? $cor[$aviso['situacao']] : ''); ?>"><strong>R$ <?php echo(h(formata_moeda($aviso['valor']))); ?></strong> de <?php echo(h(date('d/m', strtotime($aviso['dt'])))); ?> &middot; <?php echo(h(linha_do_aviso_do_cestante($aviso))); ?></span>
<?php   if (!empty($aviso['destino_rotulo'])) {   // para onde foi, como a pessoa informou (05/12/2026); os de antes não têm ?>
	    <small class="text-muted">&middot; para: <?php echo(h($aviso['destino_rotulo'])); ?><?php if (!empty($aviso['despesa'])) { ?> ("<?php echo(h($aviso['despesa'])); ?>")<?php } ?></small>
<?php   } ?>
<?php   if ($aviso['obs'] !== null && $aviso['obs'] !== '') { ?>
	    <small class="text-muted">&middot; "<?php echo(h($aviso['obs'])); ?>"</small>
<?php   } ?>
<?php   if ($aviso['tem_copia']) { ?>
	    &middot; <a href="comprovante_ver.php?pin=<?php echo((int)$aviso['pin_id']); ?>" target="_blank" rel="noopener">ver comprovante</a>
<?php   } else if ($aviso['drive'] !== null) { ?>
	    <small class="text-muted">&middot; comprovante guardado</small>
<?php   } ?>
	  </div>
<?php } ?>
	</div>
<?php
}


// O SCRIPT do formulário e do cancelar, uma vez por página.
function script_do_informar()
{
	script_le_comprovante();   // o leitor do arquivo, comum com o Registrar do núcleo (comprovante.inc.php)
?>
<script>
  (function () {
    var SESSAO = "Não deu para confirmar: a sessão pode ter expirado. Recarregue a página e confira os seus informes no Saldo.";


    // Um envio por vez: o botão fica travado desde o clique — enquanto o arquivo é lido e enquanto
    // grava —, e um Enter ou um clique a mais não faz um segundo aviso. Deu certo, a página muda (vai ao
    // topo no informe, recarrega no cancelar) e a mensagem vem do servidor; a trava fica até lá.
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

    // DEPOIS DE INFORMAR (13/12/2026, o feedback de uma cestante): recarregar deixava a página na mesma altura, com o
    // formulário aberto e em branco na frente dela, e a mensagem de que o informe chegou ficava no topo, fora da vista.
    // Agora o quadro do formulário fica fechado — guardado como a escolha deste aparelho, na mesma chave do título; quem
    // quiser informar outro pagamento abre de novo —, a página vai ao topo, onde está a mensagem, e o endereço volta sem o
    // ?informar=1, que abriria o quadro à força. Guardar pode falhar (janela anônima, armazenamento bloqueado): a
    // navegação vai assim mesmo. O topo antes de navegar vale para o navegador que trata o mesmo endereço como recarga e
    // devolveria a altura de antes.
    function volta_ao_topo() {
      var quadro = document.getElementById("ip-quadro");
      var chave = quadro ? quadro.getAttribute("data-chave") : null;
      if (chave) { try { window.localStorage.setItem(chave, "fechado"); } catch (e) {} }
      window.scrollTo(0, 0);
      location.href = location.pathname;
    }

    // A PERGUNTA DO INFORME QUE PODE SER REPETIDO (14/12/2026): com outro informe aguardando, o servidor não grava e
    // pergunta. "Sim, é outro" reenvia o mesmo envio (com o mesmo comprovante) dizendo que é outro; "Não" solta o botão sem
    // enviar nada. O botão Informar fica travado enquanto a pergunta está aberta.
    function pergunta(texto, dados, botao, retorno) {
      var caixa = $("#ip-pergunta");
      if (botao.data("rotulo")) botao.html(botao.data("rotulo"));   // nada está sendo enviado: diz Informar, ainda travado
      caixa.find(".ip-pergunta-texto").text(texto);
      caixa.prop("hidden", false);
      caixa.find(".ip-outro-nao").off("click").on("click", function () {
        caixa.prop("hidden", true);
        retorno.text("Nada foi enviado. Se o informe anterior está errado, cancele-o no quadro \u201cAguardando verificação\u201d, "
          + "mais abaixo, e informe de novo.");
        solta(botao);
      });
      caixa.find(".ip-outro-sim").off("click").on("click", function () {
        caixa.prop("hidden", true);
        if (botao.attr("data-enviando")) botao.text(botao.attr("data-enviando"));
        dados.outro = true;
        envia(dados, botao, retorno);
      }).focus();
    }

    // Quem chama já travou o botão. O valor vazio também vai: quem confere o valor é o servidor.
    function envia(dados, botao, retorno) {
      $.ajax({ url: "informar_pagamento.php", type: "POST", dataType: "json",
               contentType: "application/json; charset=utf-8", data: JSON.stringify(dados) })
        .done(function (r) {
          if (r && r.ok) {
            if (dados.o_que === "informar") volta_ao_topo();
            else location.reload();
            return;
          }
          if (r && r.pergunta && dados.o_que === "informar") { pergunta(r.mensagem, dados, botao, retorno); return; }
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


    // "O que você pagou?" só aparece, e só é obrigatório, com a despesa da Rede escolhida. Roda também ao abrir: o
    // navegador pode devolver a escolha de antes.
    function despesa_visivel() { return $("#ip-destino option:selected").attr("data-despesa") === "1"; }
    function mostra_despesa() {
      var v = despesa_visivel();
      $("#ip-despesa-linha").toggle(v);
      $("#ip-despesa").prop("required", v);
    }
    // "Qual produtor?" do mesmo jeito: só aparece, e só é obrigatório, com "Diretamente a um produtor" escolhido; o
    // destino que vai no envio é então o produtor escolhido.
    function produtor_visivel() { return $("#ip-destino option:selected").attr("data-produtor") === "1"; }
    function mostra_produtor() {
      var v = produtor_visivel();
      $("#ip-produtor-linha").toggle(v);
      $("#ip-produtor").prop("required", v);
    }
    $("#ip-destino").on("change", function () { mostra_despesa(); mostra_produtor(); });
    mostra_despesa();
    mostra_produtor();

    $("#ip-form").on("submit", function (ev) {
      ev.preventDefault();
      var botao = $("#ip-enviar"), retorno = $("#ip-retorno");
      if (!trava(botao)) return;
      retorno.text("");
      var dados = { o_que: "informar", valor: $("#ip-valor").val(), dia: $("#ip-dia").val(), obs: $("#ip-obs").val(),
                    destino: (produtor_visivel() ? $("#ip-produtor").val() : $("#ip-destino").val()) || "",
                    despesa: despesa_visivel() ? $("#ip-despesa").val() : "" };
      // Sem arquivo também vai: com a etapa 2 ligada, quem diz que falta o comprovante é o servidor,
      // depois de conferir o valor e o dia, na ordem da tela.
      var campo = document.getElementById("ip-arquivo");
      var arquivo = (campo && campo.files && campo.files.length) ? campo.files[0] : null;
      if (!arquivo) { envia(dados, botao, retorno); return; }
      window.leComprovante(arquivo, function (erro, anexo) {   // o leitor comum (comprovante.inc.php)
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

    // Só o dia do informar, com o limite de hoje: os outros campos de data da página seguem como o rodapé os deixa.
    $("#ip-dia").datepicker({ format: "dd/mm/yyyy", language: "pt-BR", autoclose: true, endDate: new Date() });
  })();
</script>
<?php
}
