<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/correcao.inc.php");

  // CORRIGE O VALOR DE UMA ABERTURA — correção na avaliação, até 31/12/2026, só pela Rede.
  //
  // O valor chega COMO A TELA O MOSTRA. O caixa do núcleo e as contas da Rede invertem o sinal do
  // razão para ler como extrato de banco; o cestante e o produtor não. O sinal sai do tipo da
  // conta, conferido no banco (conta_da_abertura + tipo_de_conta), e nunca do formulário.
  //
  // Só por POST. Quem decide se pode é edita_abertura(): a Rede, dentro do prazo.
  verifica_seguranca();

  if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') redireciona(PAGINAPRINCIPAL);

  $tra_id = request_get("tra_id", "");
  $valor  = valor_visto_digitado(request_get("valor", ""));

  $ok = false;
  if ($valor !== null)
  {
      $conta = conta_da_abertura($tra_id);
      $sinal = $conta ? sinal_de_exibicao(tipo_de_conta($conta)) : null;   // null: tipo que não se sabe, recusa
      if ($sinal !== null) $ok = edita_abertura($tra_id, $sinal * $valor);
  }

  adiciona_mensagem_status($ok ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
      $ok ? "Abertura corrigida."
          : "Não foi possível corrigir a abertura. Confira o valor (por exemplo, -300,00); só a Rede corrige abertura.");

  $volta = request_get("volta", "");
  redireciona((is_string($volta) && $volta !== "") ? $volta : PAGINAPRINCIPAL);
