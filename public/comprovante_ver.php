<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/comprovante.inc.php");

  // VER A CÓPIA DO COMPROVANTE de um aviso de pagamento, enquanto ela espera no banco: da hora em que a
  // pessoa informa até a decisão ou o envio ao Drive. Abre para quem informou e para quem aprova aquele
  // aviso (copia_para_ver()). "Não existe" e "não pode" dão a mesma resposta, 404: a página não conta se
  // um aviso existe.
  //
  // O tipo é o conferido pelo conteúdo, e o nosniff impede o navegador de adivinhar outro: um arquivo
  // que diz ser imagem nunca roda como página. Sem cache: o comprovante tem dado bancário.
  // Spec: docs/superpowers/specs/2026-11-30-pagamento-informado-design.md (seção 6)

  verifica_seguranca();

  if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'GET')
  {
      http_response_code(405);
      header('Allow: GET');
      header('Cache-Control: private, no-store');
      exit();
  }

  $pin   = id_informado(isset($_GET['pin']) ? $_GET['pin'] : null);
  $copia = $pin ? copia_para_ver($pin) : false;
  if (!is_array($copia))
  {
      http_response_code(404);
      header('Content-Type: text/plain; charset=utf-8');
      header('Cache-Control: private, no-store');
      echo "Comprovante não encontrado.";
      exit();
  }

  $extensao = array('image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf');
  header('Content-Type: ' . $copia['tipo']);
  header('X-Content-Type-Options: nosniff');
  header('Content-Disposition: inline; filename="comprovante-' . $pin . '.' . $extensao[$copia['tipo']] . '"');
  header('Cache-Control: private, no-store');
  header('Content-Length: ' . strlen($copia['conteudo']));
  echo $copia['conteudo'];
