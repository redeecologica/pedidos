<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/caixa_rede.inc.php");

  // A ABA CAIXA DA REDE DO SALDO (12/12/2026, a pedido da coordenação): onde o dinheiro da Rede está e o desempenho do ano,
  // só leitura, para quem vê o Saldo. O desenho é o da tela de Finanças (caixa_rede.inc.php), no modo do cestante: sem os
  // links para telas de Finanças e sem a instrução que é delas. A porta é pode_ver_abas_do_saldo(), e não a de Finanças.
  verifica_seguranca();

  if (!pode_ver_abas_do_saldo())
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // só os anos com dado, do corte do razão ao corrente (ano_das_abas_do_saldo())
  $ano = ano_das_abas_do_saldo(request_get("ano", null));

  top();
  abas_financeiras('saldo', 'caixa');

  $pos = posicao_da_rede();
  $des = resultado_da_rede($ano);
?>

<legend>Caixa da Rede</legend>

<?php aviso_das_abas_do_saldo(); ?>

<?php desenha_caixa_da_rede($pos, $des, $ano, 'cestante'); ?>

<?php footer(); ?>
