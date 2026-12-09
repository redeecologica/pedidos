<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");

  // APAGA UM LANÇAMENTO — correção na avaliação, até 31/12/2026.
  //
  // SÓ POR POST: link, F5 de GET ou pré-carregamento do navegador não podem apagar nada. A regra é
  // toda de apaga_lancamento(), que pergunta a apagaveis() — a mesma que decide se a tela mostra o
  // botão. Aqui não há segunda cópia dela.
  //
  // A resposta é sempre a volta para a tela de onde se veio, com a mensagem. redireciona() só
  // aceita destino relativo do próprio app: um "volta" de fora termina na página inicial.
  verifica_seguranca();

  if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') redireciona(PAGINAPRINCIPAL);

  $ok = apaga_lancamento(request_get("tra_id", ""), request_get("motivo", ""));

  adiciona_mensagem_status($ok ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
      $ok ? "Lançamento excluído."
          : "Não foi possível excluir. O lançamento pode já ter sido excluído, ou não pode ser excluído por você.");

  $volta = request_get("volta", "");
  redireciona((is_string($volta) && $volta !== "") ? $volta : PAGINAPRINCIPAL);
