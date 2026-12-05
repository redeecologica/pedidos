<?php
  require  "common.inc.php";
  // require_once e __DIR__ pelo mesmo motivo do conta_cestante.php:7: o menu.inc.php também
  // carrega o módulo.
  require_once(__DIR__ . "/financeiro.inc.php");
  // O comprovante (etapa 2): informa_pagamento() pergunta a ele se a etapa está ligada.
  require_once(__DIR__ . "/comprovante.inc.php");
  require_once(__DIR__ . "/informar.inc.php");   // o formulário, a lista e o script, que o Saldo também usa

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
	<p class="text-info"><?php echo(h(frase_do_teste_do_informar(nomes_dos_nucleos_que_informam()))); ?></p>
<?php } ?>
	<p>Fez uma transferência para pagar a sua cesta? Informe aqui. Quem cuida das finanças do seu núcleo confere e registra; o saldo só muda depois disso.</p>

	<noscript>
	  <div class="alert alert-warning">Esta página precisa de JavaScript para enviar e cancelar avisos.</div>
	</noscript>

<?php if ($pode) formulario_de_informar($anexa); ?>

<?php lista_de_avisos($avisos); ?>

<?php script_do_informar(); ?>

<?php footer(); ?>
