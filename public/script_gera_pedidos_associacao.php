<?php  
  require  "common.inc.php"; 
  require_once(__DIR__ . "/associacao.inc.php");
  verifica_seguranca($_SESSION[PAP_ADM] || $_SESSION[PAP_RESP_FINANCAS]);
  top();
  
  
	$cha_id =  request_get("cha_id","");	
	$out_message ="";	
	
	
	
	if ( $cha_id !=  "") 
	{
		$passos = gera_pedidos_associacao($cha_id);
		$tudo_ok = ($passos !== null);

		$out_message = "<hr>";
		foreach ((array)$passos as $p) {
			$out_message .= h($p['rotulo']) . "...<br>";
			if ($p['ok']) {
				$out_message .= "Sucesso! ";
				$out_message .= $p['afetados'] . " registros afetados.";
			}
			else
			{
				$tudo_ok = false;
				$out_message .= "ERRO!! ";
			}
			$out_message .="<hr>";
		}
		
		if ($passos === null)
		{
			// o gerador recusa chamada que não existe ou cujo prazo de registro já passou
			adiciona_mensagem_status(MSG_TIPO_ERRO, "Não foi possível gerar: confira se a chamada existe"
				. " e se o prazo de registro da entrega ainda não passou.");
		}
		else if($tudo_ok) 
		{			
			adiciona_mensagem_status(MSG_TIPO_SUCESSO,"Pedidos gerados com sucesso.");
		 }
		 else
		 {
			adiciona_mensagem_status(MSG_TIPO_ERRO,"Erro ao incluir alguns pedidos.");				 
			
		 }		 
		 escreve_mensagem_status();			 		
	}
	
	

  
?>


<div class="panel panel-default">
  <div class="panel-heading">
     <strong>Criação Automática de Pedidos de Associação</strong>

 </div>  
 
 <div class="panel-body">

<form class="form-inline" action="script_gera_pedidos_associacao.php" method="post" name="frm" id="frm">

	<?php  
		$cha_id = request_get("cha_id",-1);
	?>
     <fieldset>
                 <div class="form-group">
  				<label for="cha_id">Chamada: </label>&nbsp;     
                <select name="cha_id" id="cha_id"  class="form-control">
                    <?php
					$sql = "SELECT cha_id, cha_prodt, cha_dt_entrega as cha_dt_entrega_original, date_format(cha_dt_entrega,'%d/%m/%Y') cha_dt_entrega, prodt_nome ";
					$sql.= "FROM chamadas ";
					$sql.= "LEFT JOIN produtotipos ON cha_prodt = prodt_id ";	
					$sql.= "WHERE  ";
					#$sql.= " prodt_id = '10' ";						
					$sql.= " prodt_nome = 'Associação' ";											
					$sql.= "GROUP BY cha_id ";
					$sql.= "ORDER BY cha_dt_entrega_original DESC ";
					$sql.= "LIMIT 10 ";
					echo('sql=' . $sql);
													
					$res = executa_sql($sql);
					
					if($res)
					{
					  while ($row = mysqli_fetch_array($res,MYSQLI_ASSOC)) 
					  {
						 echo("<option value='" . $row['cha_id'] . "'");
						 if($row['cha_id']==$cha_id) echo(" selected");
						 echo (">" . h($row['prodt_nome']) . " " . $row['cha_dt_entrega'] . "</option>");
					  }
					}

                    ?>                        
                </select>    
                
             &nbsp;&nbsp;&nbsp;
                <a class="btn btn-success confirm-delete" href="javascript:document.frm.submit();">
                    <i class="glyphicon glyphicon-send glyphicon-white"></i> Gerar Pedidos
                    </a>
                <!--
                 <input type="submit" value="Gerar Pedidos" class="btn btn-warning confirm-delete" />
                    -->                   
                 </div>     
                                           
                  
     </fieldset>
</form>
    </div>      
    

<?php 

	echo($out_message);
 
	footer();
?>