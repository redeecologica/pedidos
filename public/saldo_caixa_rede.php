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

  // A CÓPIA DE 10 MINUTOS (13/12/2026): a mesma conta para todo cestante, guardada no banco, e uma rajada custa uma conta só
  // (caixa_da_rede_em_cache(), em caixa_rede.inc.php). A tela de Finanças segue ao vivo.
  $cx = caixa_da_rede_em_cache($ano);
?>

<legend>Caixa da Rede</legend>

<?php aviso_das_abas_do_saldo(); ?>

<?php if ($cx['origem'] === 'calculando') { ?>
<div class="alert alert-info">
  <strong>A conta do Caixa da Rede está sendo feita agora.</strong><br>
  Recarregue a página em alguns segundos.
</div>
<?php } else { ?>
<?php if (in_array($cx['origem'], array('copia', 'calculo'), true) && $cx['pos'] !== null && $cx['des'] !== null && $cx['em']) { ?>
<p class="small text-muted">Valores calculados <?php echo(h(date('Y-m-d', $cx['em']) === date('Y-m-d')
  ? 'às ' . date('H:i', $cx['em']) : 'em ' . date('d/m/Y', $cx['em']) . ' às ' . date('H:i', $cx['em']))); ?>; a conta é refeita a cada 10 minutos.</p>
<?php } ?>
<?php desenha_caixa_da_rede($cx['pos'], $cx['des'], $ano, 'cestante'); ?>
<?php } ?>

<?php footer(); ?>
