<?php
  // O EDITOR ANTIGO DO PRAZO DE UMA CHAMADA SAIU EM 05/12/2026, com a versão antiga de Finanças
  // (e com o link "prazo finanças" dos Relatórios, que hoje leva ao Fechamento do mês da
  // chamada). O prazo de registro de entrega mora no Fechamento contábil, onde não muda depois
  // que a chamada fecha (este editor deixava). Quem tiver este endereço guardado cai no
  // Fechamento, e quem decide se a pessoa entra é a trava de lá.
  require "common.inc.php";
  redireciona("fechamento_chamada.php");
