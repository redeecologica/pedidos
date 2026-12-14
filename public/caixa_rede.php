<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/caixa_rede.inc.php");   // o desenho, o mesmo da aba do Saldo

  verifica_seguranca();

  // Mesma audiência das outras telas do grupo da Rede. A trava do módulo não passa por
  // verifica_seguranca(): aquela função valida qualquer chamada de PAP_ADM sem olhar o
  // parâmetro (common.inc.php:103-110).
  if (!pode_ver_financas_da_rede())
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // O AJUSTE DAS CONTAS DA REDE SAIU DAQUI (05/12/2026): é o "ajuste de contabilidade" de
  // Contas da Rede, ao lado do extrato de cada conta, que é onde se confere o banco. Esta tela
  // só lê: quanto há, e o que está pendurado.

  // O ANO DO MÊS LEMBRADO entre as abas de finanças quando o endereço não traz ano; a regra (com a do
  // eco do formulário) mora em ano_da_tela().
  $ano = ano_da_tela();

  top();
  abas_financeiras('rede', 'caixa');

  $pos = posicao_da_rede();
  $des = resultado_da_rede($ano);

  escreve_mensagem_status();
?>

<legend>Caixa da Rede</legend>

<?php desenha_caixa_da_rede($pos, $des, $ano); ?>

<?php footer(); ?>
