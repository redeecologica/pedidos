<?php  
  require  "common.inc.php"; 
  // abas_entregas() mora aqui. Cada tela declara o que usa em vez de o menu
  // carregar o arquivo nas 87 páginas: o Balanço vive na barra de Entregas, e
  // nenhuma outra parte do sistema precisa dele.
  require_once(__DIR__ . "/balanco.inc.php"); 
  require_once(__DIR__ . "/taxa_nucleo.inc.php"); // a taxa da Rede e o acréscimo do núcleo
  verifica_seguranca($_SESSION[PAP_RESP_ENTREGA]  || $_SESSION[PAP_RESP_FINANCAS]);    
  
  top();
  
 $cha_id=request_get("cha_id",-1);
 if($cha_id==-1)
 {
	 if(isset($_SESSION['cha_id_pref']))
	 {
		$cha_id=$_SESSION['cha_id_pref'];	 
	 }
 }
 $_SESSION['cha_id_pref']=$cha_id;
 
 $nuc_id=request_get("nuc_id",$_SESSION['usr.nuc']); 
 if($nuc_id==-1) $nuc_id=$_SESSION['usr.nuc'];
 
                      
 $sql = "SELECT prodt_nome, nuc_nome_curto, DATE_FORMAT(cha_dt_entrega,'%d/%m/%Y') cha_dt_entrega, cha_taxa_percentual,((cha_dt_prazo_contabil is null) OR (cha_dt_prazo_contabil > now() ) ) as cha_dentro_prazo, date_format(cha_dt_prazo_contabil,'%d/%m/%Y %H:%i') cha_dt_prazo_contabil ";
 $sql.= ", cha_aplica_taxa_nucleo, cha_dt_min "; // o que decide o acréscimo do núcleo
 $sql.= "FROM chamadas LEFT JOIN produtotipos ON prodt_id = cha_prodt ";
 $sql.= "LEFT JOIN nucleos on nuc_id = " . prep_para_bd($nuc_id) . " " ;
 $sql.= "WHERE cha_id = " . prep_para_bd($cha_id);


 $res = executa_sql($sql);
 $row = mysqli_fetch_array($res,MYSQLI_ASSOC);

 if(!$res)
 {
	 redireciona(PAGINAPRINCIPAL);
 }

$prodt_nome = $row["prodt_nome"];
$cha_dt_entrega = $row["cha_dt_entrega"];
$nuc_nome_curto = $row["nuc_nome_curto"];
$cha_taxa_percentual = $row["cha_taxa_percentual"];
// A tela é de um núcleo só (filtra ped_nuc), então o acréscimo é um só nela; a taxa de cada
// pessoa sai da mesma função do débito (taxa_nucleo.inc.php).
$cha_tx = $row ? array("cha_taxa_percentual" => $row["cha_taxa_percentual"], "cha_aplica_taxa_nucleo" => $row["cha_aplica_taxa_nucleo"],
                       "cha_dt_min" => $row["cha_dt_min"]) : null;
$hist_taxas  = historico_de_taxas_dos_nucleos();
$taxas_assoc = ($hist_taxas === null || !$cha_tx) ? null : taxas_do_pedido($cha_tx, $nuc_id, "1", $hist_taxas);
$cha_dt_prazo_contabil = $row["cha_dt_prazo_contabil"];
$cha_dentro_prazo = $row["cha_dentro_prazo"];


?>

<?php abas_entregas('cestantes'); ?>
<br>


  <div class="panel panel-default">
  <div class="panel-heading">
     <strong>Consolidado - Entregue aos Cestantes no Núcleo <?php if($prodt_nome) echo(" - " . $prodt_nome . " - " . $cha_dt_entrega); ?></strong>

  </div>

  	  
 <div class="panel-body">
 
 <form class="form-inline"  method="get" name="frm_filtro" id="frm_filtro">
	<?php  

	?>
     <fieldset>

     	<div class="form-group">
  				<label for="cha_id">Chamada: </label>            
                 <select name="cha_id" id="cha_id" onchange="javascript:frm_filtro.submit();" class="form-control">
                 	<option value="-1">SELECIONE</option>
                    <?php
                        
                       $sql = "SELECT cha_id, prodt_nome, cha_dt_entrega cha_dt_entrega_original, DATE_FORMAT(cha_dt_entrega,'%d/%m/%Y') cha_dt_entrega ";
                        $sql.= "FROM chamadas LEFT JOIN produtotipos ON prodt_id = cha_prodt ";
                        $sql.= "ORDER BY cha_dt_entrega_original DESC LIMIT 20";
						// 20, e não 10, em todo o módulo de Entregas: dez cobria pouco mais de
						// um mês, e quem confere costuma comparar com a chamada equivalente
						// anterior, que ficava de fora. A chamada em foco continua entrando
						// mesmo fora da lista, no bloco logo abaixo.
						
                        $res = executa_sql($sql);
                        if($res)
                        {
						  $achou=false;
						  while ($row = mysqli_fetch_array($res,MYSQLI_ASSOC)) 
                          {							
                             echo("<option value='" . $row['cha_id'] . "'");
                             if($row['cha_id']==$cha_id) 
							 {
								 echo(" selected");
								 $achou=true;
							 }
                             echo (">" . h($row['prodt_nome']) . " - " . $row['cha_dt_entrega'] . "</option>");
                          }
						  if($cha_id!=-1 && !$achou)
						  {
							  $sql = "SELECT cha_id, prodt_nome, cha_dt_entrega cha_dt_entrega_original, DATE_FORMAT(cha_dt_entrega,'%d/%m/%Y') cha_dt_entrega ";
							  $sql.= "FROM chamadas LEFT JOIN produtotipos ON prodt_id = cha_prodt ";
							  $sql.= "WHERE cha_id = " . prep_para_bd($cha_id);
							  $res2 = executa_sql($sql);
							  $row = mysqli_fetch_array($res2,MYSQLI_ASSOC);
							  if($row)
							  {
								  echo("<option value='" . $row['cha_id'] . "' selected>");
								  echo (h($row['prodt_nome']) . " - " . $row['cha_dt_entrega'] . "</option>");	
							  }
						  }
						  
                        }
                    ?>                        
                 </select>    
		</div>                 

		&nbsp;&nbsp;
          <div class="form-group">          
  				<label for="nuc_id">Núcleo: </label>            
                <select name="nuc_id" id="nuc_id" onchange="javascript:frm_filtro.submit();" class="form-control">
                    <option value="-1" <?php echo(($nuc_id==-1)?" selected" : ""); ?> >SELECIONAR</option>
                    <option value="-1">-------------</option>                     
                    <?php
                        
                        $sql = "SELECT nuc_id, nuc_nome_curto, nuc_archive ";
                        $sql.= "FROM nucleos WHERE nuc_id IN ";
						$sql.= " (SELECT chanuc_nuc FROM chamadanucleos WHERE chanuc_cha = " . prep_para_bd($cha_id) . ") ";						
                        $sql.= "ORDER BY nuc_archive, nuc_nome_curto ";
                        $res = executa_sql($sql);
                        if($res)
                        {
						  $arquivados=0;
                          while ($row = mysqli_fetch_array($res,MYSQLI_ASSOC)) 
                          {
							 if(!$arquivados)
							 {
								 if($row["nuc_archive"]==1) 
								 {
									 echo("<option value='-1'>-------------</option>");									 
									 $arquivados=1;
								 }
							 }
                             echo("<option value='" . $row['nuc_id'] . "'");
                             if($row['nuc_id']==$nuc_id) echo(" selected");
                             echo (">" . h($row['nuc_nome_curto']) . "</option>");
                          }
                        }
                    ?>                        
                </select>                           
       
       
                  <?php 
				   if($cha_id!=-1)
				   {
					 ?>  
                    &nbsp;&nbsp;
                    <label for="cha_dt_prazo_contabil">Prazo para Edição: </label>   <?php echo($cha_dt_prazo_contabil?$cha_dt_prazo_contabil:"ainda não configurado"); ?>
					
					<?php 
                        if(!$cha_dentro_prazo)
                        {
                            echo("<span class='alert alert-danger'>(encerrado)</span>");
                        }
				   }
				 ?>
       
       
           </div>
           
         </fieldset>
    </form>
    
    </div>
    
   </div> 
    
    
      	
  
    

<?php 

if($nuc_id!=-1 && $cha_id!=-1)
{
	$sql="SELECT usr_nome_completo, ped_usr_associado, ped_id, ";
	$sql.="IF(ped_usr_associado='0', SUM(prod_valor_venda_margem * pedprod_quantidade),SUM(prod_valor_venda * pedprod_quantidade)) AS valor_pedido, ";
	$sql.="IF(ped_usr_associado='0', SUM(prod_valor_venda_margem * pedprod_entregue),SUM(prod_valor_venda * pedprod_entregue)) AS valor_entregue, ";
	$sql.=" SUM(pedprod_entregue) AS total_itens_entregues, ";
	$sql.="IF(ped_usr_associado='0', SUM(prod_valor_venda_margem * (IFNULL(pedprod_entregue,0) - IFNULL(pedprod_quantidade,0))),SUM(prod_valor_venda * (IFNULL(pedprod_entregue,0) - IFNULL(pedprod_quantidade,0))) ) AS valor_extra ";
	$sql.="FROM chamadaprodutos ";
	$sql.="LEFT JOIN chamadas on cha_id = chaprod_cha LEFT JOIN produtos on prod_id = chaprod_prod ";
	$sql.="LEFT JOIN pedidos ON ped_cha = cha_id LEFT JOIN usuarios on ped_usr = usr_id ";
	$sql.="LEFT JOIN pedidoprodutos ON pedprod_ped = ped_id AND pedprod_prod=chaprod_prod ";
	
	$sql.="WHERE ped_cha = " . prep_para_bd($cha_id) . " AND ped_nuc = " . prep_para_bd($nuc_id) . " ";
	$sql.=" AND ped_fechado = '1' AND chaprod_disponibilidade <> '0' ";
	$sql.=" AND prod_ini_validade<=cha_dt_entrega AND prod_fim_validade>=cha_dt_entrega ";
	$sql.="GROUP BY usr_id, ped_id ";
	$sql.="ORDER BY usr_nome_completo";
	
	$res = executa_sql($sql); 
	
	
	if($res) 
	{	
		?>		
        
			 <input class="btn btn-success" type="button" value="selecionar tabela para copiar"  onclick="selectElementContents( document.getElementById('selectable') );"> 
            &nbsp;&nbsp;&nbsp;&nbsp;

             <a class="btn btn-default" href="entrega_cestante_incluir.php?action=<?php echo(ACAO_EXIBIR_EDICAO); ?>&cha_id=<?php echo($cha_id); ?>&nuc_id=<?php echo($nuc_id); ?>">
               <i class="glyphicon glyphicon-plus"></i> incluir na entrega cestante que não fez pedido
             </a>
							  
                                        
            
             <p />

        
                <?php if ($taxas_assoc === null) { ?>
                <div class="alert alert-danger">Não foi possível calcular a taxa do núcleo. A taxa e o total ficam em branco até a tela carregar de novo.</div>
                <?php } ?>
                <table id="selectable" class="table table-striped table-bordered table-condensed table-hover">
                <thead>
                    <tr>
                        <th colspan="9">Consolidado Entrega Cestantes - Núcleo <?php echo(h($nuc_nome_curto)); ?> - <?php echo($prodt_nome . " " .  $cha_dt_entrega); ?> </th>
                    </tr>
					<tr>
                    	<th>Cestante</th>
                        <th>Associado</th>
                        <th>Pedido (R$)</th>
                        <th>Extra (R$)</th>
                        <th>Entregue (R$)</th>
                        <th>Taxa <?php echo($taxas_assoc === null ? "" : h(percentual_inteiro($taxas_assoc['rede'] + $taxas_assoc['nucleo'])) . "%"); ?> (R$)<?php
                          if ($taxas_assoc !== null && percentual_inteiro($taxas_assoc['nucleo']) > 0)
                              echo("<br><small>" . h(percentual_inteiro($taxas_assoc['rede'])) . "% da Rede + "
                                   . h(percentual_inteiro($taxas_assoc['nucleo'])) . "% do núcleo</small>"); ?></th>   
                        <th>Total (R$)</th>                                                
                        <th>Ações</th>
                    </tr>
                </thead>
                
                <tbody>
                <?php

			   $somatorio_pedido=0;
			   $somatorio_extra=0;
			   $somatorio_entregue=0;
			   $somatorio_taxa=0;
		   			   			   
               while ($row = mysqli_fetch_array($res,MYSQLI_ASSOC))
               {
				   // A TAXA DE QUEM NÃO É ASSOCIADO É ZERO: ele paga o preço com margem, e não
				   // a taxa. A coluna mostrava o entregue inteiro como se fosse taxa, e o TOTAL
				   // somava esse valor duas vezes — a linha de cada pessoa sempre esteve certa.
				   //
				   // E a taxa sai arredondada por pessoa, como no débito do cestante
				   // (debitos_derivados): o TOTAL é a soma do que cada linha mostra, e bate com
				   // a taxa que o Balanço dá à chamada.
				   // Com o acréscimo do núcleo, a taxa é a inteira (taxa_nucleo.inc.php). Histórico
				   // ilegível: sem número, e o aviso aparece acima da tabela.
				   $taxa_linha = ($taxas_assoc === null) ? 0.0
				               : valores_da_taxa(round((float)$row["valor_entregue"], 2),
				                     taxas_do_pedido($cha_tx, $nuc_id, $row["ped_usr_associado"], $hist_taxas))['total'];

				   $somatorio_pedido+=$row["valor_pedido"];
				   $somatorio_extra+=$row["valor_extra"];
				   // arredondado por linha, como a taxa: o TOTAL fecha com o que as linhas mostram
				   $somatorio_entregue+=round((float)$row["valor_entregue"], 2);
				   $somatorio_taxa+=$taxa_linha;
              
                    ?>
                    <tr>                              
                    <td><?php echo(h($row["usr_nome_completo"]));?></td>
                    <td><?php echo($row["ped_usr_associado"]=='0'?"Não":"Sim"); ?></td> 
                    <td><?php echo(formata_moeda($row["valor_pedido"])); ?></td>
                    <td><?php echo(formata_moeda($row["valor_extra"])); ?></td>
                    <td><?php echo(formata_moeda($row["valor_entregue"])); ?></td> 
                    <td><?php echo($taxas_assoc === null ? "&mdash;" : formata_moeda($taxa_linha)); ?></td>
                    <td><?php echo($taxas_assoc === null ? "&mdash;" : formata_moeda(round((float)$row["valor_entregue"], 2) + $taxa_linha)); ?></td>
                    <!--                      
                    <td>
                        <a class="btn btn-default" href="entrega_cestante.php?action=<?php echo(ACAO_EXIBIR_LEITURA . "&cha_id=" . $cha_id .  "&ped_id=" . $row["ped_id"]);?>"><i class="glyphicon glyphicon-search glyphicon-white"></i> visualizar</a>
                        
                    </td>
                    -->
                    <td nowrap="nowrap">
                       

<?php 
						if($cha_dentro_prazo)
						{
						?>
                        <a class="btn btn-default <?php echo( ($row["valor_entregue"]>0  || $row["valor_extra"]>0 || $row["total_itens_entregues"]>0) ? "": "btn-danger"  ); ?>" href="entrega_cestante.php?action=<?php echo(ACAO_EXIBIR_EDICAO . "&cha_id=" . $cha_id .  "&ped_id=" . $row["ped_id"]);?>"><i class="glyphicon glyphicon-pencil glyphicon-white"></i> atualizar</a>
 
						<?php
						}
						?>                      
                         <a class="btn btn-default" href="entrega_cestante.php?action=<?php echo(ACAO_EXIBIR_LEITURA . "&cha_id=" . $cha_id .  "&ped_id=" . $row["ped_id"]);?>"><i class="glyphicon glyphicon-search glyphicon-white"></i> ver</a>  
                         

                    </td>
                                        
                    </tr>
                     
                    <?php

               }
          ?>             
          <tr>          
            <th>TOTAL</th>
            <th>&nbsp;</th>
            <th><?php echo(formata_moeda($somatorio_pedido));?></th>
            <th><?php echo(formata_moeda($somatorio_extra));?></th>
            <th><?php echo(formata_moeda($somatorio_entregue));?></th>
            <th><?php echo($taxas_assoc === null ? "&mdash;" : formata_moeda($somatorio_taxa));?></th>
            <th><?php echo($taxas_assoc === null ? "&mdash;" : formata_moeda($somatorio_entregue + $somatorio_taxa));?></th>                                     
            <th>&nbsp;</th>
                        
          </tr>
                         
          </tbody></table>
       

        <?php 
	}

}
	
	

 ?>             
                         
          </div>
       

 <?php 


footer();

?>