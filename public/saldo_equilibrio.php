<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/equilibrio.inc.php");

  // A ABA EQUILÍBRIO DO NÚCLEO DO SALDO (12/12/2026, a pedido da coordenação): o equilíbrio de qualquer núcleo, só leitura,
  // para quem vê o Saldo. O desenho é o mesmo da tela de Finanças (equilibrio.inc.php); a porta é outra. A de Finanças,
  // nucleo_do_caixa_em_foco(), também autoriza lançar no caixa, e por isso não se alarga: aqui a pergunta é
  // pode_ver_abas_do_saldo(), e o núcleo vem de nucleo_das_abas_do_saldo(), que só escolhe, sem lembrar nada.
  verifica_seguranca();

  if (!pode_ver_abas_do_saldo())
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  $lista   = nucleos_com_caixa();
  $nuc_id  = nucleo_das_abas_do_saldo(request_get("nuc_id", ""), $lista);
  // só os meses com dado, do corte do razão ao corrente (mes_das_abas_do_saldo())
  $periodo = mes_das_abas_do_saldo(request_get("periodo", null));
  $ano     = (int)substr($periodo, 0, 4);
  $mes     = (int)substr($periodo, 5, 2);

  $nome_mes = array(1=>'janeiro',2=>'fevereiro',3=>'março',4=>'abril',5=>'maio',6=>'junho',
                    7=>'julho',8=>'agosto',9=>'setembro',10=>'outubro',11=>'novembro',12=>'dezembro');

  top();
  abas_financeiras('saldo', 'equilibrio');

  // A lista de núcleos que não carregou (ou vazia) não vira equilíbrio de núcleo nenhum.
  if (!$nuc_id)
  {
?>
<div class="alert alert-danger">
  <strong>Não foi possível montar a lista de núcleos.</strong><br>
  Tente de novo daqui a alguns minutos.
</div>
<?php
      footer();
      exit();
  }
?>

<legend>Equilíbrio do núcleo <?php echo(h($lista[$nuc_id])); ?></legend>

<?php aviso_das_abas_do_saldo(); ?>

<form class="form-inline hidden-print" method="get" action="saldo_equilibrio.php">
  <div class="form-group">
    <label for="nuc_id">Núcleo:&nbsp;</label>
    <select id="nuc_id" name="nuc_id" class="form-control" onchange="this.form.submit();">
      <?php foreach ($lista as $id_nuc => $nome_nuc) { ?>
      <option value="<?php echo(h($id_nuc)); ?>"<?php echo(((int)$id_nuc === $nuc_id) ? ' selected' : ''); ?>><?php echo(h($nome_nuc)); ?></option>
      <?php } ?>
    </select>
  </div>
  &nbsp;&nbsp;
  <div class="form-group">
    <label for="periodo">Mês:&nbsp;</label>
    <select id="periodo" name="periodo" class="form-control" onchange="this.form.submit();">
      <?php foreach (meses_das_abas_do_saldo() as $m) { ?>
      <option value="<?php echo(h($m)); ?>"<?php echo($m === $periodo ? ' selected' : ''); ?>><?php echo(h($nome_mes[(int)substr($m, 5, 2)] . ' de ' . substr($m, 0, 4))); ?></option>
      <?php } ?>
    </select>
  </div>
</form>
<br>

<?php
  // A DÚVIDA QUE MAIS APARECE (10/12/2026): "como o núcleo deve, se eu tenho crédito?". São contas diferentes, e a tela diz.
?>
<p>
  Seu saldo e o equilíbrio do núcleo são contas diferentes: o saldo é seu; o equilíbrio compara o que o núcleo contribuiu (associações e taxas) com os custos dele e a parte que lhe cabe dos custos da Rede. Crédito no Saldo e núcleo no negativo podem acontecer juntos.
</p>

<?php desenha_equilibrio(dados_do_equilibrio($nuc_id, $ano, $mes), $mes, $ano); ?>

<?php footer(); ?>
