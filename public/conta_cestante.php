<?php
  require  "common.inc.php";
  // require_once e __DIR__, por simetria com o menu.inc.php:26, que também carrega o
  // módulo. Hoje esta linha roda antes do top(), então um `require` simples ainda seria
  // seguro; a simetria é para a página que vier depois e alcançar o menu antes daqui —
  // essa morreria por redeclaração de função.
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/correcao.inc.php");   // correção na avaliação, até 31/12/2026
  require_once(__DIR__ . "/comprovante.inc.php");   // o comprovante dos pagamentos informados (etapa 2)
  require_once(__DIR__ . "/informar.inc.php");      // o quadro de informar pagamento e a faixa dos avisos

  $usr_id = request_get("usr_id", isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : "");

  // Primeiro a sessão: logado, não arquivado. Sem parâmetro, porque a regra deste
  // módulo não cabe aqui dentro — ver logo abaixo.
  verifica_seguranca();

  // A trava do módulo NÃO passa por verifica_seguranca(). Aquela função valida
  // qualquer chamada vinda de PAP_ADM sem sequer olhar o parâmetro
  // (common.inc.php:103-110), então `verifica_seguranca(pode_ver_conta_de($usr_id))`
  // — a forma que o brief propõe — deixaria a tela aberta para todo administrador,
  // com ou sem o papel Beta Tester, que era justo o contrário de "o módulo fica
  // invisível até estar pronto". (Desde 05/12/2026 o administrador alcança o módulo sem o
  // Beta; a recusa explícita continua sendo a forma certa, porque é ela que lê a regra.)
  //
  // Medido por curl nesta cópia, com o mesmo administrador SEM o papel Beta Tester:
  // pela forma do brief a página respondeu HTTP 200 com a legenda "Conta de" e a
  // situação impressas; com a recusa abaixo responde HTTP 302 para inicio.php e
  // corpo nenhum. Fica antes de top() para a recusa acontecer com o cabeçalho ainda
  // não enviado.
  if (!pode_ver_conta_de($usr_id))
  {
    adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
    redireciona(PAGINAPRINCIPAL);
  }

  // pode_ver_conta_de() já recusou o que não fosse inteiro positivo: daqui para
  // baixo o cast é exato, e nada de texto da URL chega às consultas.
  $usr_id = (int)$usr_id;

  // Conta que a tela não confirmou existir não recebe afirmação nenhuma sobre dinheiro.
  // Um id que não existe não tem lançamento, o saldo sai zero e a tela afirmava "em dia".
  // Medido tirando esta recusa e pedindo ?usr_id=9999999: HTTP 200,
  // `<legend>Conta de </legend>` sem nome nenhum e o rótulo verde `em dia`. "Está quite"
  // e "não há esse alguém" não são a mesma frase.
  //
  // A recusa é a mesma dos outros alvos inválidos (-1, 0, texto): id que não designa
  // cestante não abre tela. Também não conta a ninguém quais ids existem: quem não é ADM
  // nem Responsável Finanças já foi barrado antes daqui — o ramo do próprio exige
  // igualdade e o de núcleo exige a linha do cestante no banco, então um id inexistente
  // não chega a este ponto por nenhum dos dois.
  //
  // O ramo 'indisponivel' NÃO cai aqui: a consulta que não roda é tratada com o extrato,
  // lá embaixo, porque "não sei se existe" não pode virar "não existe".
  $cestante = cestante_da_conta($usr_id);

  if ($cestante['estado'] === 'inexistente')
  {
    adiciona_mensagem_status(MSG_TIPO_ERRO, "Conta não encontrada.");
    redireciona(PAGINAPRINCIPAL);
  }

  // Qual lançamento abre em edição, e o POST que a grava. Os dois passam pelo MESMO
  // dono: cestante_da_transacao() tem de devolver o usr_id desta tela.
  //
  // Sem essa conferência, quem pode ver a própria conta editaria a descrição de um
  // lançamento de outra pessoa só passando o tra_id na URL — pode_ver_conta_de()
  // autorizou a CONTA, não a transação.
  // Quem pode editar. A pergunta é feita AQUI, no servidor, e não só na hora de
  // desenhar o lápis: esconder o botão não tranca nada. Um cestante com Beta Tester
  // vendo a própria conta chegava a gravar por POST direto, com o lápis escondido na
  // tela — conferido antes do conserto, o histórico mudava.
  //
  // É a mesma lição que esta branch aplicou ao pg_usr e à posse do tra_id, e que eu
  // não apliquei ao PAPEL: o formulário não é fonte de verdade sobre nada, nem sobre
  // quem é quem, nem sobre o que a pessoa pode fazer.
  $pode_editar = pode_lancar_pagamento();

  $editar_tra = request_get("editar_tra", "");
  if (!is_string($editar_tra) && !is_int($editar_tra)) $editar_tra = "";
  if (!ctype_digit((string)$editar_tra) || (int)$editar_tra <= 0) $editar_tra = "";
  if (!$pode_editar) $editar_tra = "";
  if ($editar_tra !== "" && cestante_da_transacao($editar_tra) !== (int)$usr_id) $editar_tra = "";

  // O AJUSTE CHEGA PELO MESMO ACAO_SALVAR do formulário de descrição, e por isso vem
  // ANTES dele: quem distingue os dois é o campo aj_form, e o de baixo trataria este
  // POST como edição de lançamento, sem tra_id, e mandaria a pessoa de volta com erro.
  if (request_get("action", "") == ACAO_SALVAR && request_get("aj_form", "") === "1")
  {
      $con_aj = conta_do_cestante($usr_id, true);

      // A TRAVA CONFERE DE NOVO AQUI: a tela esconde o formulário, e o POST não.
      if (!$con_aj || !pode_lancar_ajuste($con_aj))
      {
          adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
          redireciona(PAGINAPRINCIPAL);
          exit();
      }

      // A data é lida como a do pagamento: data_digitada() devolve 'Y-m-d' ou null, recusa
      // data impossível (31/02 não vira 03/03) e não traz a hora do relógio. O ajuste
      // fica às 00:00, como o pagamento, e no dia de uma entrega entra na ordem de registro.
      $dt_aj = data_digitada(request_get("aj_dt", ""));
      $valor_aj = request_get("aj_valor", "");
      $valor_aj = (is_string($valor_aj) || is_int($valor_aj) || is_float($valor_aj))
                ? (float)str_replace(',', '.', str_replace('.', '', trim((string)$valor_aj))) : 0;
      $delta_aj = delta_do_ajuste('cestante', (string)request_get("aj_sentido", ""), $valor_aj);

      $tra_aj = ($dt_aj && $delta_aj !== null)
              ? lanca_ajuste($con_aj, $dt_aj, $delta_aj,
                             (string)request_get("aj_motivo", ""),
                             array('comprovante' => trim((string)request_get("aj_comprovante", ""))))
              : null;

      adiciona_mensagem_status($tra_aj ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
          $tra_aj ? "Ajuste lançado."
                  : "Não foi possível lançar o ajuste. Confira a data, o valor e o motivo.");
      redireciona("conta_cestante.php?usr_id=" . urlencode($usr_id));
      exit();
  }

  if (request_get("action", "") == ACAO_SALVAR)
  {
      if (!$pode_editar)
      {
          adiciona_mensagem_status(MSG_TIPO_ERRO, "Sem permissão para editar lançamentos.");
          redireciona("conta_cestante.php?usr_id=" . urlencode($usr_id));
          exit();
      }

      $tra_salvar = request_get("tra_id", "");
      if (ctype_digit((string)$tra_salvar) && (int)$tra_salvar > 0
          && cestante_da_transacao($tra_salvar) === (int)$usr_id)
      {
          $ok = edita_descricao_transacao($tra_salvar,
                    request_get("tra_historico", ""), request_get("tra_comprovante", ""));

          adiciona_mensagem_status($ok ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
              $ok ? "Descrição do lançamento atualizada."
                  : "Não foi possível atualizar a descrição do lançamento.");
      }
      else
      {
          adiciona_mensagem_status(MSG_TIPO_ERRO, "Lançamento não pertence a esta conta.");
      }

      // POST-redirect-GET, pelo mesmo motivo da tela de pagamentos: volta para leitura
      // com o texto novo, e um F5 não repete a gravação.
      redireciona("conta_cestante.php?usr_id=" . urlencode($usr_id));
      exit();
  }

  top();
  // o aviso é para quem corrige; o próprio cestante (Saldo) não corrige nada
  if (pode_lancar_pagamento()) aviso_da_correcao_livre();

  // A tela não decide nada sobre o saldo por conta própria: resumo_do_extrato()
  // traduz o extrato — inclusive o null de "a consulta não rodou" — num estado, e
  // aqui só se escolhe o que desenhar para cada estado.
  $extrato = extrato_do_cestante($usr_id);
  $resumo  = resumo_do_extrato($extrato);
  // Os comprovantes que a passada da noite levou ao Drive: para quem não aprova pagamento, "comprovante
  // guardado" no lugar do link (comprovantes_guardados_de()). Consulta que não roda deixa os links como
  // sempre foram.
  $comprovantes_guardados = pode_lancar_pagamento() ? array() : (comprovantes_guardados_de($usr_id) ?: array());


  // Uma consulta recusada basta para a tela calar sobre dinheiro, seja a do nome, seja a
  // do extrato: as duas são "não deu para perguntar".
  $indisponivel = ($cestante['estado'] === 'indisponivel') || ($resumo['estado'] === 'indisponivel');

  // VOLTAR PARA A LISTA. O extrato de outra pessoa se abre pela lista de Pagamentos
  // Cestantes. Quem veio de lá volta pelo histórico do navegador, que devolve a lista como
  // estava (busca, filtro, rolagem); quem chegou por outro caminho (depois de gravar um
  // ajuste aqui, ou por um link salvo) vai para a lista do núcleo da pessoa. No próprio
  // extrato (Saldo) não há lista para onde voltar.
  $eh_outra_pessoa = ((int)$usr_id !== (int)(isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : 0));
  $volta_lista = "conta_pagamentos.php" . ($cestante['nuc_id'] ? "?nuc_id=" . urlencode($cestante['nuc_id']) : "");

  // AS ABAS DO SALDO (12/12/2026): Meu saldo, Equilíbrio do núcleo e Caixa da Rede, só no próprio extrato e só com a chave
  // ligada (pode_ver_abas_do_saldo()). O extrato de outra pessoa, aberto por quem cuida das finanças, fica sem a barra.
  if (!$eh_outra_pessoa && pode_ver_abas_do_saldo()) abas_financeiras('saldo', 'meu');
?>
<?php if ($eh_outra_pessoa) { ?>
	<p class="hidden-print">
	  <a id="volta-lista" class="btn btn-default btn-sm" href="<?php echo(h($volta_lista)); ?>"><i class="glyphicon glyphicon-arrow-left"></i> voltar para Pagamentos Cestantes</a>
	</p>
	<script>
	  (function () {
	    var b = document.getElementById('volta-lista');
	    b.addEventListener('click', function (ev) {
	      // Só a lista COMPLETA conta. A de uma pessoa só (com usr_id) é a tela de registrar
	      // pagamento, aberta deste extrato: voltar para ela não é voltar para a lista.
	      try {
	        var r = new URL(document.referrer);
	        if (r.origin === location.origin && /\/conta_pagamentos\.php$/.test(r.pathname)
	            && !r.searchParams.has('usr_id') && history.length > 1) {
	          ev.preventDefault();
	          history.back();
	        }
	      } catch (e) {}   // sem página anterior (link salvo): segue o link
	    });
	  })();
	</script>
<?php } ?>

	<legend>
	  Conta de <?php echo(h($cestante['nome'])); ?><?php
	    // O núcleo é o de HOJE (usuarios.usr_nuc). Quem trocou de núcleo tem entregas
	    // de mais de um no extrato, então isto identifica a pessoa, não a procedência
	    // das linhas. Some quando não há núcleo, em vez de imprimir um travessão solto.
	    if ($cestante['nucleo'] !== null) { ?><small class="text-muted"> · núcleo <?php echo(h($cestante['nucleo'])); ?></small><?php } ?>
	</legend>

<?php
  // O AVISO DE NOVIDADE (09/12/2026): o Saldo abriu para todos os núcleos em teste e validação. Só no próprio extrato:
  // quem cuida das finanças e abre o extrato de alguém não precisa do aviso.
  if (!$eh_outra_pessoa) { ?>
	<div class="alert alert-info hidden-print"><strong>Novidade em teste:</strong> o Saldo é uma funcionalidade nova, em teste e validação. Se algum valor parecer errado, avise quem cuida das finanças do seu núcleo.</div>
<?php }
  // INFORMAR PAGAMENTO, só no próprio extrato e só para quem pode informar: o formulário num quadro recolhível, o
  // mesmo do "Lançar no caixa" — abre como ficou neste aparelho; ?informar=1, o endereço para onde a tela antiga
  // manda, abre à força sem gravar a escolha. Fora do ramo do extrato, como era o botão: não some quando a consulta
  // do extrato não roda. Os avisos que pedem atenção ficam na faixa, abaixo do saldo.
  $script_informar = false;
  if (!$eh_outra_pessoa && pode_informar_pagamento())
  {
    $script_informar = true;
?>
	<div class="hidden-print">
<?php abre_quadro_recolhivel('ip-quadro', 'saldo_informar', 'Informar pagamento', '', request_get('informar', '') === '1', 'novo'); ?>
	  <p class="text-info"><?php echo(h(frase_do_teste_do_informar(nomes_dos_nucleos_que_informam()))); ?></p>
	  <p>Fez uma transferência para pagar a sua cesta, ou pagou uma despesa da Rede? Informe aqui. Quem cuida das finanças do seu núcleo confere e registra; o saldo só muda depois disso.</p>
	  <noscript>
	    <div class="alert alert-warning">Informar pagamento precisa de JavaScript.</div>
	  </noscript>
<?php formulario_de_informar(comprovantes_ligados(), destinos_do_informe($_SESSION['usr.id']),
                             confirmacoes_de_destino(isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : null)); ?>
<?php fecha_quadro_recolhivel('ip-quadro'); ?>
	</div>

<?php }


  // O botão do lançamento avulso. A pergunta é pode_lancar_pagamento(), e não uma lista
  // de papéis escrita aqui: a mesma regra vive no menu e na tela de pagamentos, e três
  // cópias dela seriam duas a mais do que dá para manter de acordo.
  //
  // Fica FORA do ramo do extrato de propósito. Ele é navegação para outra tela, que faz
  // as próprias conferências; escondê-lo quando a consulta do extrato não roda tiraria o
  // caminho justamente de quem foi ali para resolver alguma coisa.
  if (pode_lancar_pagamento()) { ?>

	<div class="hidden-print" style="margin-bottom:10px;">
	  <a class="btn btn-info" href="conta_pagamentos.php?usr_id=<?php echo(h($usr_id)); ?>">
		<i class="glyphicon glyphicon-plus"></i> registrar pagamento deste cestante
	  </a>
	</div>

<?php }

  // Consulta que não rodou não vira número. A tela para aqui: sem situação, sem tabela
  // e, principalmente, sem dizer que está quite quem não chegou a ser consultado — a
  // mentira que o contrato de null de extrato_do_cestante() existe para impedir. Erro
  // visível é o resultado certo; silêncio não é.
  //
  // Comentário de PHP, e não de HTML: comentário de HTML é enviado ao navegador. O
  // primeiro rascunho desta tela explicava o ramo num <!-- --> que citava a expressão
  // "em dia", e ela saía no corpo da página justamente no caso em que a tela não pode
  // dizer isso. Raciocínio fica no arquivo.
  if ($indisponivel) { ?>

	<div class="alert alert-danger">
	  <strong>Não foi possível carregar o extrato desta conta.</strong><br>
	  Nenhum valor pode ser mostrado agora — inclusive o saldo. Tente de novo daqui a
	  alguns minutos e, se continuar assim, avise a coordenação.
	</div>

<?php } else { ?>

	<div class="row">
	  <div class="col-md-6">
		<?php
		  // A SITUAÇÃO EM TEXTO, como no caixa do núcleo, e não em selo colorido: ficar em aberto
		  // depois de uma entrega é o normal de quem paga depois, e o selo vermelho fazia parecer
		  // erro. O valor vai em negrito; o verde fica para o crédito e o "em dia".
		?>
		<p id="situacao-conta" style="font-size:larger;">
		<?php if ($resumo['estado'] === 'devedor') { ?>
		  Débito em aberto: <strong>R$ <?php echo(formata_moeda(-$resumo['saldo'])); ?></strong>
		<?php } else if ($resumo['estado'] === 'credor') { ?>
		  <span class="text-success">Crédito: <strong>R$ <?php echo(formata_moeda($resumo['saldo'])); ?></strong></span>
		<?php } else { ?>
		  <strong class="text-success">Em dia</strong>
		<?php } ?>
		</p>
	  </div>
	</div>

	<?php
	  // A FAIXA dos avisos que pedem atenção — o que espera conferência; o recusado e o confirmado diferente do
	  // informado, até 30 dias —, logo abaixo do saldo, que ela explica. Só no próprio extrato, e para quem já não
	  // informa também: o aviso que ficou esperando precisa do cancelar.
	  if (!$eh_outra_pessoa)
	  {
	    $meus_avisos = avisos_do_cestante($usr_id);
	    if ($meus_avisos === null) faixa_de_avisos(null);   // não carregou: a faixa diz, em vez de sumir
	    else
	    {
	      $atencao = avisos_que_pedem_atencao($meus_avisos);
	      if ($atencao) { faixa_de_avisos($atencao); $script_informar = true; }
	    }
	  }
	?>


	<?php
	  // Uma linha, não o parágrafo que havia antes. E ela some sozinha no dia da carga de
	  // abertura, que é quando deixa de ser verdade — a promessa que este comentário fazia
	  // e que abertura_lancada() passou a cumprir.
	  //
	  // Sem hidden-print: o rótulo de situação também não tem, e esconder isto na
	  // impressão entregaria o número sem a única frase que o qualifica.
	  if (!abertura_lancada()) {
	?>
	<p class="small text-muted">Não inclui o saldo de abertura, que ainda está na planilha.</p>
	<?php } ?>

	<table class="table table-striped table-bordered table-condensed">
	  <thead>
		<tr><th>Data</th><th>Histórico</th><th class="text-right">Valor</th><th class="text-right">Saldo</th></tr>
	  </thead>
	  <tbody>
	  <?php
	    // Mais recente em cima. A inversão é SÓ aqui: o saldo de cada linha é um
	    // acumulado somado em ordem crescente, e o resumo_do_extrato() lê o saldo
	    // atual como end($extrato)['saldo']. Inverter no modelo faria o resumo ler
	    // a linha mais antiga como se fosse a de hoje — e em silêncio, porque a
	    // lista continuaria ordenada, só que ao contrário.
	    // CORREÇÃO NA AVALIAÇÃO (até 31/12/2026): uma pergunta para a página inteira — quem pode apagar
	    // o quê (apagaveis, a mesma regra do endpoint) e o que já foi corrigido. Linha derivada da
	    // entrega não tem tra_id e não entra.
	    $ids_pagina = array();
	    foreach ($extrato as $l_) if (!empty($l_['tra_id'])) $ids_pagina[] = $l_['tra_id'];
	    $apag     = apagaveis($ids_pagina);
	    $corr     = ids_corrigidos($ids_pagina);
	    $corr_ab  = correcao_livre() && financas_da_rede_na_sessao();
	    $volta_ex = "conta_cestante.php?usr_id=" . urlencode($usr_id);

	    foreach (array_reverse($extrato) as $linha) {
	      $em_edicao_tra = ($editar_tra !== "" && (int)$linha['tra_id'] === (int)$editar_tra
	                        && !empty($linha['editavel']));
	    ?>
		<tr<?php echo($em_edicao_tra ? ' class="info"' : ''); ?>>
		  <td><?php echo(date('d/m/Y', strtotime($linha['dt']))); ?></td>
		  <td>
			<?php echo(h($linha['historico'])); ?>
			<?php
			  // Para onde foi o pagamento — o produtor, o caixa do núcleo, a conta da Rede —, ao lado da descrição.
			  $destino_pg = destino_do_pagamento_no_extrato($linha);
			  if ($destino_pg !== '') { ?><span class="text-muted">&middot; <?php echo(h($destino_pg)); ?></span><?php } ?>
			<?php
			  // O aviso é sobre o valor PODER MUDAR, não sobre estar lançado no razão.
			  // Enquanto o prazo contábil não vence, a entrega ainda pode ser corrigida
			  // e o valor acompanha; depois disso ele está fechado, mesmo que ninguém
			  // tenha lançado nada ainda. Marcar toda linha derivada avisaria sobre 606
			  // das 679 chamadas do cestante 101, todas já encerradas.
			  if ($linha['situacao'] === 'derivado' && empty($linha['congelavel'])) { ?>
			  &nbsp;<span class="label label-default">a confirmar</span>
			<?php } ?>

			<?php
			  // Comprovante do lançamento. Vira link só quando é http/https —
			  // comprovante_como_link() recusa o resto, inclusive javascript:.
			  $comp      = trim((string)$linha['comprovante']);
			  $comp_link = comprovante_como_link($comp);
			  // O comprovante que a pessoa anexou ao informar o pagamento, já no Drive da Rede: o link abre só
			  // para quem tem a pasta, então quem não aprova pagamento lê só que ele está guardado.
			  if ($comp_link !== '' && !empty($linha['tra_id']) && isset($comprovantes_guardados[(int)$linha['tra_id']])
			      && $comprovantes_guardados[(int)$linha['tra_id']] === $comp) { ?>
			  <br><small class="text-muted"><i class="glyphicon glyphicon-paperclip"></i> comprovante guardado</small>
			<?php } else if ($comp_link !== '') { ?>
			  <br><small><a href="<?php echo(h($comp_link)); ?>" target="_blank" rel="noopener noreferrer"><i class="glyphicon glyphicon-link"></i> comprovante</a></small>
			<?php } else if ($comp !== '') { ?>
			  <br><small class="text-muted"><i class="glyphicon glyphicon-paperclip"></i> <?php echo(h($comp)); ?></small>
			<?php } ?>

			<?php
			  // O rastro. Só aparece quando alguém editou — e é a razão de a edição
			  // existir com carimbo: sem isto, o texto mudaria e a linha continuaria
			  // dizendo que foi registrada por quem a criou, na data original.
			  if (!empty($linha['editado_em'])) { ?>
			  <br><small class="text-muted"><em><?php echo((!empty($linha['tra_id']) && isset($corr[$linha['tra_id']]))
			      ? 'corrigido em ' . h(date('d/m', strtotime($linha['editado_em'])))
			      : 'descrição editada em ' . h(date('d/m/Y', strtotime($linha['editado_em'])))); ?></em></small>
			<?php } ?>

			<?php
			  // Só lançamento gravado se edita. Linha derivada não é lançamento: ela
			  // existe porque a entrega existe, e não há texto próprio para corrigir. A
			  // entrega CONGELADA também não: é a mesma entrega, já conferida e fechada.
			  if ($linha['situacao'] === 'gravado' && !empty($linha['editavel']) && !$em_edicao_tra && $pode_editar) { ?>
			  &nbsp;<a class="btn btn-default btn-xs" href="conta_cestante.php?usr_id=<?php echo(h($usr_id)); ?>&amp;editar_tra=<?php echo(h($linha['tra_id'])); ?>" title="editar descrição e comprovante"><i class="glyphicon glyphicon-pencil"></i></a>
			<?php } ?>

			<?php
			  // As ações da correção na avaliação: apagar (quem pode, pela mesma regra do endpoint) e, na
			  // abertura, corrigir o valor (só a Rede). Aqui o valor aparece como está no razão.
			  if (!empty($linha['tra_id']) && isset($apag[$linha['tra_id']]))
			      botao_apagar_lancamento($linha['tra_id'], $volta_ex, $apag[$linha['tra_id']]['par_de_passagem'],
                  isset($apag[$linha['tra_id']]['aviso']) ? $apag[$linha['tra_id']]['aviso'] : null);
			  if (!empty($linha['tra_id']) && $linha['tipo'] === 'abertura' && $corr_ab)
			      formulario_corrigir_abertura($linha['tra_id'], $linha['valor'], $volta_ex);
			?>
		  </td>
		  <td class="text-right"><?php echo(formata_moeda($linha['valor'])); ?></td>
		  <td class="text-right"><?php echo(formata_moeda($linha['saldo'])); ?></td>
		</tr>

		<?php if ($em_edicao_tra) { ?>
		<tr class="info">
		  <td colspan="4">
		    <form method="post" action="conta_cestante.php">
		      <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />
		      <input type="hidden" name="usr_id" value="<?php echo(h($usr_id)); ?>" />
		      <input type="hidden" name="tra_id" value="<?php echo(h($linha['tra_id'])); ?>" />
		      <?php
		        // A conta do outro lado, só para LER. Ela não se edita — trocar a conta de
		        // um lançamento gravado mudaria em silêncio de quem é aquele dinheiro —,
		        // mas quem vem corrigir a descrição precisa poder conferir para onde o
		        // pagamento foi. Sem isto o rodapé dizia "contas não se editam" a respeito
		        // de uma conta que a tela nunca mostrou.
		        //
		        // "Destino" só vale para pagamento: no débito de entrega a contraparte é a
		        // conta da Rede, que não é destino de dinheiro nenhum.
		        $rotulo_contra = ($linha['tipo'] === 'pagamento') ? 'Destino' : 'Conta do outro lado';
		      ?>
		      <div class="row">
		        <div class="col-sm-12">
		          <label><?php echo(h($rotulo_contra)); ?></label>
		          <p class="form-control-static" style="margin-top:0;">
		            <?php if (trim((string)$linha['contraparte']) !== '') { ?>
		              <strong><?php echo(h($linha['contraparte'])); ?></strong>
		            <?php } else { ?>
		              <span class="text-muted">&mdash;</span>
		            <?php } ?>
		            <small class="text-muted">&nbsp;não se edita aqui</small>
		          </p>
		        </div>
		      </div>
		      <div class="row" style="margin-top:8px;">
		        <div class="col-sm-12">
		          <label for="tra_historico">Descrição</label>
		          <input type="text" id="tra_historico" class="form-control" name="tra_historico" maxlength="200" value="<?php echo(h($linha['historico'])); ?>" autofocus />
		        </div>
		      </div>
		      <div class="row" style="margin-top:8px;">
		        <div class="col-sm-12">
		          <label for="tra_comprovante">Comprovante</label>
		          <input type="text" id="tra_comprovante" class="form-control" name="tra_comprovante" maxlength="300" value="<?php echo(h($comp)); ?>" placeholder="link do comprovante, ou como identificá-lo" />
		        </div>
		      </div>
		      <div class="row" style="margin-top:12px;">
		        <div class="col-sm-12 text-right">
		          <a class="btn btn-link" href="conta_cestante.php?usr_id=<?php echo(h($usr_id)); ?>">cancelar</a>
		          &nbsp;<button class="btn btn-success" type="submit"><i class="glyphicon glyphicon-ok glyphicon-white"></i> salvar descrição</button>
		        </div>
		      </div>
		      <p class="small text-muted" style="margin-top:8px;">
		        Só a descrição e o comprovante mudam. Valor, data e contas não se editam —
		        para corrigir dinheiro, lance um ajuste.
		      </p>
		    </form>
		  </td>
		</tr>
		<?php } ?>
	  <?php } ?>
	  <?php if (!count($extrato)) { ?>
		<tr><td colspan="4">Nenhum lançamento nesta conta.</td></tr>
	  <?php } ?>
	  </tbody>
	</table>

<?php
  // O AJUSTE MORA ONDE A DIFERENÇA APARECE. Quem lê este extrato e vê um saldo que não
  // bate é quem sabe o que aconteceu — e é aqui que ele corrige, sem pedir a ninguém.
  //
  // O formulário nasce escondido: na maioria das visitas ninguém vai ajustar nada, e um
  // formulário aberto embaixo do extrato convida a usar o ajuste como atalho para o
  // pagamento que ninguém registrou. A frase abaixo dele diz isso em palavras.
  //
  // SEM CONTA NÃO HÁ BOTÃO, e não é esquecimento: conta de cestante nasce no primeiro
  // pagamento, na materialização do débito ou na carga de abertura. Quem nunca teve
  // nenhum dos três não tem lançamento nenhum, e não há saldo para conciliar.
  $con_ajuste = conta_do_cestante($usr_id, false);
  if ($con_ajuste && pode_lancar_ajuste($con_ajuste)) {
?>
<p class="hidden-print">
  <a href="#" class="btn btn-default btn-xs" onclick="document.getElementById('aj').style.display='block';return false;">
    <i class="glyphicon glyphicon-wrench"></i> lançar ajuste
  </a>
</p>
<div id="aj" style="display:none;" class="well well-sm hidden-print">
  <form method="post" action="conta_cestante.php" class="form-inline">
    <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
    <input type="hidden" name="aj_form" value="1" />
    <input type="hidden" name="usr_id" value="<?php echo(h($usr_id)); ?>" />
    <div class="form-group">
      <label for="aj_dt">Data</label>
      <input type="text" class="form-control data" id="aj_dt" name="aj_dt" size="10" value="<?php echo(h(date('d/m/Y'))); ?>" />
    </div>
    <div class="form-group">
      <label for="aj_sentido">O que muda</label>
      <select class="form-control" id="aj_sentido" name="aj_sentido">
        <option value="deve_menos">diminui o que a pessoa deve</option>
        <option value="deve_mais">aumenta o que a pessoa deve</option>
      </select>
    </div>
    <div class="form-group">
      <label for="aj_valor">Valor</label>
      <input type="text" class="form-control" id="aj_valor" name="aj_valor" size="8" />
    </div>
    <div class="form-group">
      <label for="aj_motivo">Motivo</label>
      <input type="text" class="form-control" id="aj_motivo" name="aj_motivo" size="40" maxlength="200" />
    </div>
    <button class="btn btn-primary" type="submit">lançar</button>
  </form>
  <p class="small text-muted" style="margin-top:8px;">
    O ajuste é para diferença sem origem conhecida. Pagamento que aconteceu se registra em
    Pagamentos Cestantes, mesmo atrasado — lá o dinheiro anda para o caixa do núcleo, e o
    Equilíbrio do núcleo enxerga.
  </p>
</div>
<?php } ?>

<?php } ?>

<?php if ($script_informar) script_do_informar();   // o do formulário e do cancelar da faixa, uma vez ?>

<?php footer(); ?>
