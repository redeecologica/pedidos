<?php
  // A TELA ANTIGA DE PRAZOS SAIU EM 05/12/2026, com a versão antiga de Finanças. O prazo de
  // registro de entrega mora no Fechamento contábil, junto do congelamento que ele autoriza, e
  // lá ele não muda depois que a chamada fecha (esta tela deixava). Quem tiver este endereço
  // guardado cai no Fechamento, e quem decide se a pessoa entra é a trava de lá.
  require "common.inc.php";
  redireciona("fechamento_chamada.php");
