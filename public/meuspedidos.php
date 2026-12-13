<?php  
  require  "common.inc.php"; 
  verifica_seguranca();
  top();
  
  campanha_atualizacao_cadastro();

  // O SALDO DO DIA (09/12/2026): quem vê o próprio Saldo encontra aqui o número de hoje e o caminho para o extrato. A
  // conta é a da tela do Saldo (extrato_do_cestante() e resumo_do_extrato()); consulta que não roda não vira número,
  // e fica só o caminho. O link diz "informar pagamento" só para quem pode informar. E os informes aguardando
  // confirmação (13/12/2026, o feedback de uma cestante: depois de informar, aqui seguia só o débito).
  require_once(__DIR__ . "/financeiro.inc.php");
  if (pode_ver_o_proprio_saldo())
  {
    $texto_saldo = texto_do_saldo_do_dia(resumo_do_extrato(extrato_do_cestante($_SESSION['usr.id'])));
    $link_saldo  = pode_informar_pagamento() ? 'ver o extrato e informar pagamento no Saldo' : 'ver o extrato no Saldo';
    $texto_informes = texto_dos_informes_aguardando(informes_aguardando_do_cestante($_SESSION['usr.id']));
?>
    <div class="well well-sm hidden-print" id="saldo-do-dia">
<?php if ($texto_saldo !== null) { ?>
      Seu saldo hoje: <strong><?php echo(h($texto_saldo)); ?></strong> <small class="text-muted">(em teste)</small><?php if ($texto_informes !== '') { ?> · <i class="glyphicon glyphicon-time" aria-hidden="true"></i> <?php echo(h($texto_informes)); ?><?php } ?> · <a href="conta_cestante.php"><?php echo(h($link_saldo)); ?></a>
<?php } else { ?>
      Consulte o seu saldo: <a href="conta_cestante.php"><?php echo(h($link_saldo)); ?></a>
<?php } ?>
    </div>
<?php
  }
?>


    <legend>Chamadas disponíveis para o seu núcleo</legend>
	<?php
        
		
		$filtro_disponiveis="RIGHT JOIN chamadanucleos ON chanuc_nuc = usr_nuc AND chanuc_cha = cha_id ";
		$filtro_disponiveis.="WHERE cha_dt_min <= now() AND NOW()<= cha_dt_max ORDER BY cha_dt_max_original, prodt_nome, cha_dt_min_original DESC ";
		
		$filtro_anteriores="WHERE NOW() > cha_dt_max  ORDER BY cha_dt_entrega_original DESC, prodt_nome, cha_dt_max_original DESC LIMIT 10"; 	
			
        $sql = "SELECT cha_id, cha_prodt, DATE(cha_dt_entrega)<=CURDATE() as entrega_passou, cha_dt_entrega cha_dt_entrega_original, date_format(cha_dt_entrega,'%d/%m/%Y') cha_dt_entrega, ";
        $sql.= "cha_dt_min cha_dt_min_original, date_format(cha_dt_min,'%d/%m/%Y %H:%i') cha_dt_min, cha_dt_max cha_dt_max_original, ";
        $sql.= "date_format(cha_dt_max,'%d/%m/%Y %H:%i') cha_dt_max, prodt_nome, ped_fechado, ped_id ";
        $sql.= "FROM chamadas ";
        $sql.= "LEFT JOIN pedidos ON cha_id = ped_cha AND ped_usr = " . prep_para_bd($_SESSION['usr.id']) . " ";	
        $sql.= "LEFT JOIN produtotipos ON cha_prodt = prodt_id ";	
		$sql.= "LEFT JOIN usuarios on usr_id = " . prep_para_bd($_SESSION['usr.id']) . " ";
		
        $res = executa_sql($sql . $filtro_disponiveis); 
		
		  
        $contador = 0;
        if($res && mysqli_num_rows($res))
        {			
			?>

            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Tipo</th>
                        <th>Data de Entrega</th>
                        <th>Prazo para enviar o Pedido</th>
                        <th>Status do seu Pedido</th>
                    </tr>
                </thead>
                <tbody>		    
            <?php
			$contador = 0;
			while ($row = mysqli_fetch_array($res,MYSQLI_ASSOC)) 
			{				
				
					?>
				  <tr class="<?php echo( $row['ped_fechado']==1 ? "success": ($row['ped_id'] ? "info" : "")); ?>" >
                  	 <td><?php echo(++$contador);?></td>               
					 <td><?php echo(h($row['prodt_nome']));?></td>               
					 <td><?php echo(h($row['cha_dt_entrega']));?></td>
					 <td><?php echo(h($row['cha_dt_max']));?> </td>                     
					 <td>
                     <?php
                     	if(!$row['ped_id'])
						{
							echo("Você ainda não enviou pedido para esta chamada. <a class=\"btn btn-default btn-sm\" href=\"pedido.php?action=" . ACAO_INCLUIR . "&amp;ped_cha=" . $row['cha_id']);
							echo("&amp;ped_usr=" . $_SESSION['usr.id'] . "\">");
							echo("<i class=\"glyphicon glyphicon-plus\"></i> criar pedido</a>");						
						}
                        else
                        {
							if($row['ped_fechado']==1) echo("Seu pedido foi enviado. ");
							else echo("Pedido em elaboração. Você ainda precisa enviá-lo.");
														
							echo("<a class=\"btn btn-default btn-sm\" href=\"pedido.php?action=" . ACAO_EXIBIR_LEITURA);
							echo("&amp;ped_id=" . $row['ped_id'] . "\">");
							echo("<i class=\"glyphicon glyphicon-search\"></i> ver pedido</a>");						
                        }
					 ?>
					 
                     </td>     
                     
				  </tr>
				<?php 
			   }
			?>
            </tbody>
        </table>
		<?php 
       }
	   else
	   {
		   echo("No momento não há chamadas disponíveis.<hr>");
	   }


        $res = executa_sql($sql . $filtro_anteriores);      
        $contador = 0;
        if($res && mysqli_num_rows($res))
        {			
			?>
		    <legend>Chamadas anteriores (últimas dez chamadas)</legend> 
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Tipo</th>
                        <th>Entrega</th>
                        <th>Prazo envio do Pedido</th>
                        <th>Chamada</th>
                        <th>Seu Pedido</th>
                    </tr>
                </thead>
                <tbody>		    
            <?php
			$contador=0;
			while ($row = mysqli_fetch_array($res,MYSQLI_ASSOC)) 
			{				
					?>
				  <tr class="<?php echo( $row['ped_fechado']==1 ? "success": ($row['ped_id'] ? "info" : "")); ?>" >
                  	 <td><?php echo(++$contador); ?></td>               
					 <td><?php echo(h($row['prodt_nome'])); ?></td>               
					 <td><?php echo(h($row['cha_dt_entrega'])); ?></td>
					 <td><?php echo(h($row['cha_dt_max'])); ?> </td>  
					 <td> <?php echo("<a class=\"btn btn-default btn-sm\" href=\"chamada_info.php?action=" . ACAO_EXIBIR_LEITURA .  "&amp;cha_id=" . $row['cha_id'] . "\"><i class=\"glyphicon glyphicon-leaf\"></i> ver chamada</a>");?></td>
                                                                                  
					 <td>
                     <?php
                     	if(!$row['ped_id'])
						{
							echo("Você não enviou pedido para esta chamada.");						
						}
                        else
                        {
							if($row['ped_fechado']==1) echo("Você enviou pedido para esta chamada.");
							else echo("Você criou o pedido mas não enviou.");		
																			
							echo("<br><a class=\"btn btn-default btn-sm\" href=\"pedido.php?action=" . ACAO_EXIBIR_LEITURA);
							echo("&amp;ped_id=" . $row['ped_id'] . "\">");
							echo("<i class=\"glyphicon glyphicon-search\"></i> ver pedido</a>");
							
							
							if($row['ped_fechado']==1 && $row['entrega_passou'] )
							{
								echo("&nbsp;&nbsp;<a class=\"btn btn-default btn-sm\" href=\"pedido_entregue.php?");
								echo("ped_id=" . $row['ped_id'] . "\">");
								echo("<i class=\"glyphicon glyphicon-grain\"></i> ver entrega</a>");
							}
                        }
					 ?>
					 
                     </td>     
                     
				  </tr>
				<?php 
			   }
			?>
            </tbody>
        </table>
		<?php 
       }



    ?>
    <a name="historico"></a>
    <legend>Histórico Completo de Pedidos Enviados</legend> 
         
    <?php
    if (request_get("carrega_historico",'')=='on')
	{
		
        $sql = "SELECT cha_id, cha_prodt, DATE(cha_dt_entrega)<=CURDATE() as entrega_passou, cha_dt_entrega cha_dt_entrega_original, date_format(cha_dt_entrega,'%d/%m/%Y') cha_dt_entrega, ";
        $sql.= "cha_dt_min cha_dt_min_original, date_format(cha_dt_min,'%d/%m/%Y %H:%i') cha_dt_min, cha_dt_max cha_dt_max_original, ";
        $sql.= "date_format(cha_dt_max,'%d/%m/%Y %H:%i') cha_dt_max, prodt_nome, ped_fechado, ped_id ";
        $sql.= "FROM pedidos ";
        $sql.= "LEFT JOIN chamadas ON cha_id = ped_cha AND ped_usr = " . prep_para_bd($_SESSION['usr.id']) . " ";	
        $sql.= "LEFT JOIN produtotipos ON cha_prodt = prodt_id ";	
		$sql.= "LEFT JOIN usuarios on usr_id = " . prep_para_bd($_SESSION['usr.id']) . " ";
		$sql.= "WHERE ped_fechado=1 AND ped_usr = " . prep_para_bd($_SESSION['usr.id']) . " ";	
		$sql.= "ORDER BY cha_dt_entrega_original DESC ";		
	
        $res = executa_sql($sql);      
        $contador = 0;
        if($res && mysqli_num_rows($res))
        {			
			?>
            <table class="table table-bordered table-condensed">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Tipo</th>
                        <th>Entrega</th>
                        <th>Prazo envio do Pedido</th>
                        <th>Chamada</th>
                        <th>Seu Pedido</th>
                    </tr>
                </thead>
                <tbody>		    
            <?php
			$contador=0;
			while ($row = mysqli_fetch_array($res,MYSQLI_ASSOC)) 
			{				
					?>
				  <tr class="<?php echo( $row['ped_fechado']==1 ? "success": ($row['ped_id'] ? "info" : "")); ?>" >
                  	 <td><?php echo(++$contador); ?></td>               
					 <td><?php echo(h($row['prodt_nome'])); ?></td>               
					 <td><?php echo(h($row['cha_dt_entrega'])); ?></td>
					 <td><?php echo(h($row['cha_dt_max'])); ?> </td>  
					 <td> <?php echo("<a class=\"btn btn-default btn-sm\" href=\"chamada_info.php?action=" . ACAO_EXIBIR_LEITURA .  "&amp;cha_id=" . $row['cha_id'] . "\"><i class=\"glyphicon glyphicon-leaf\"></i> ver chamada</a>");?></td>
                                                                                  
					 <td>
                     <?php
						echo("<a class=\"btn btn-default btn-sm\" href=\"pedido.php?action=" . ACAO_EXIBIR_LEITURA);
						echo("&amp;ped_id=" . $row['ped_id'] . "\">");
						echo("<i class=\"glyphicon glyphicon-search\"></i> ver pedido</a>");						
						
						if($row['entrega_passou'] )
						{
							echo("&nbsp;&nbsp;<a class=\"btn btn-default btn-sm\" href=\"pedido_entregue.php?");
							echo("ped_id=" . $row['ped_id'] . "\">");
							echo("<i class=\"glyphicon glyphicon-grain\"></i> ver entrega</a>");
						}
					 ?>
					 
                     </td>     
                     
				  </tr>
				<?php 
			   }
			?>
            </tbody>
        </table>
		<?php 
       }
	   else
	   {
		   echo("Você não possui histórico de pedidos.<hr>");
	   }


    		
	}
	else
	{
    ?>
     <a href="meuspedidos.php?carrega_historico=on#historico"  class="btn btn-default"><i class="glyphicon glyphicon-refresh"></i> carregar histórico</a>

<?php 
	}
	
	
 
	footer();
?>