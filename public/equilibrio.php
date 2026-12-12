<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/equilibrio.inc.php");   // o desenho, o mesmo da aba do Saldo

  verifica_seguranca();

  // Mesma regra de escopo do caixa e do fluxo, e pela mesma função: a spec exige o
  // núcleo IMPOSTO e não sugerido, e três cópias dela divergiriam.
  $manda_em_todos = alcanca_todo_nucleo();
  $nuc_id = nucleo_do_caixa_em_foco(request_get("nuc_id", ""));

  if ($nuc_id === "")
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  $res_nuc = executa_sql("SELECT nuc_nome_curto FROM nucleos WHERE nuc_id = " . prep_para_bd($nuc_id));
  $nucleo  = $res_nuc ? mysqli_fetch_array($res_nuc, MYSQLI_ASSOC) : null;

  if (!$nucleo)
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Núcleo não encontrado.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // SEM MÊS NEM ANO NO ENDEREÇO, vale o mês lembrado entre as abas (como a chamada em Entregas); sem
  // ele, o corrente. O que vem no endereço manda, e só a escolha diferente do padrão vira o lembrado
  // (o formulário reenvia mês e ano em todo envio). A regra mora em mes_e_ano_da_tela().
  list($mes, $ano) = mes_e_ano_da_tela();

  top();
  abas_financeiras('nucleo', 'resultado');

  // os números do mês, que o desenho (equilibrio.inc.php) mostra
  $d = dados_do_equilibrio($nuc_id, $ano, $mes);

  $nome_mes = array(1=>'janeiro',2=>'fevereiro',3=>'março',4=>'abril',5=>'maio',6=>'junho',
                    7=>'julho',8=>'agosto',9=>'setembro',10=>'outubro',11=>'novembro',12=>'dezembro');

  escreve_mensagem_status();
?>

<legend>Equilíbrio do núcleo <?php echo(h($nucleo['nuc_nome_curto'])); ?></legend>

<form class="form-inline hidden-print" method="get" action="equilibrio.php">
  <?php if ($manda_em_todos) { ?>
  <div class="form-group">
    <label for="nuc_id">Núcleo:&nbsp;</label>
    <select id="nuc_id" name="nuc_id" class="form-control" onchange="this.form.submit();">
      <?php foreach ((array)nucleos_com_caixa() as $id_nuc => $nome_nuc) { ?>
      <option value="<?php echo(h($id_nuc)); ?>"<?php echo(((string)$id_nuc === (string)$nuc_id) ? ' selected' : ''); ?>><?php echo(h($nome_nuc)); ?></option>
      <?php } ?>
    </select>
  </div>
  &nbsp;&nbsp;
  <?php } ?>
  <div class="form-group">
    <label for="mes">Mês:&nbsp;</label>
    <select id="mes" name="mes" class="form-control" onchange="this.form.submit();">
      <?php foreach ($nome_mes as $m => $nm) { ?>
      <option value="<?php echo(h($m)); ?>"<?php echo($m === $mes ? ' selected' : ''); ?>><?php echo(h($nm)); ?></option>
      <?php } ?>
    </select>
  </div>
  &nbsp;
  <div class="form-group">
    <select id="ano" name="ano" class="form-control" onchange="this.form.submit();">
      <?php for ($a = (int)date('Y') + 1; $a >= 2024; $a--) { ?>
      <option value="<?php echo(h($a)); ?>"<?php echo($a === $ano ? ' selected' : ''); ?>><?php echo(h($a)); ?></option>
      <?php } ?>
    </select>
  </div>
</form>
<br>

<?php desenha_equilibrio($d, $mes, $ano); ?>

<?php footer(); ?>
