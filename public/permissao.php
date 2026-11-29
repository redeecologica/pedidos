<?php  
  require  "common.inc.php"; 
  verifica_seguranca($_SESSION[PAP_ADM]);

  // Como cada pessoa aparece na caixa de conceder permissão: "nome curto (nome completo) - email".
  // Há pessoas com o mesmo nome, e o email desfaz a dúvida. Sem email, fica sem o " - "; sem um dos
  // nomes, sem os parênteses.
  function rotulo_do_cestante_na_permissao($row)
  {
      $curto    = trim((string)$row['usr_nome_curto']);
      $completo = trim((string)$row['usr_nome_completo']);
      $email    = trim((string)$row['usr_email']);
      $rotulo   = ($curto !== '') ? $curto : $completo;
      if ($curto !== '' && $completo !== '') $rotulo .= " (" . $completo . ")";
      if ($email !== '') $rotulo .= " - " . $email;
      return $rotulo;
  }
  
  top();
?>

<?php

		$action = request_get("action",-1);
		if($action==-1) redireciona(PAGINAPRINCIPAL);

		$usr_id =  request_get("usr_id","");
		$pap_id =  request_get("pap_id","");		

		if ( $action == ACAO_INCLUIR) // exibe formulário vazio para inserir novo registro
		{

		}		
		else if ( $action == ACAO_EXCLUIR) // exclui permissão
		{
			$sql = "DELETE FROM usuariopapeis  ";
			$sql.= " WHERE usrp_usr = " . prep_para_bd($usr_id) . " AND usrp_pap = " . prep_para_bd($pap_id) . " ";
 			$res = executa_sql($sql);
			 
			 if($res) 
			 {
				adiciona_mensagem_status(MSG_TIPO_SUCESSO,"Permissão excluída com sucesso.");				
			 }
			 else
			 {
				adiciona_mensagem_status(MSG_TIPO_ERRO,"Erro ao tentar excluir permissão.");			
			 }
			
			redireciona("permissoes.php?pap_id=" . $pap_id); 
		}		
		else if ($action == ACAO_SALVAR) // salvar formulário preenchido
		{	
			// Papel e pessoa escolhidos de verdade: "[Selecionar]" manda -1, e o INSERT só caía na
			// chave estrangeira, com um erro que não dizia o que faltou.
			$escolheu = (is_string($usr_id) || is_int($usr_id)) && ctype_digit((string)$usr_id) && (int)$usr_id > 0
			         && (is_string($pap_id) || is_int($pap_id)) && ctype_digit((string)$pap_id) && (int)$pap_id > 0;
			if (!$escolheu)
			{
				adiciona_mensagem_status(MSG_TIPO_ERRO, "Escolha o papel e a pessoa antes de conceder a permissão.");
				redireciona("permissao.php?action=" . ACAO_INCLUIR);   // redireciona() encerra a página
			}

		
			$sql = "INSERT INTO usuariopapeis (usrp_usr, usrp_pap, usrp_por_usr) ";
			$sql.= "VALUES (" . prep_para_bd($usr_id) . "," . prep_para_bd($pap_id) . ", ";
			$sql.= prep_para_bd($_SESSION['usr.id']) .  ") ";
			$sql.= "ON DUPLICATE KEY UPDATE ";
			$sql.= "usrp_por_usr = " . prep_para_bd($_SESSION['usr.id']);
	
	 		 $res = executa_sql($sql);
			 
			 
			 if($res) 
			 {
				adiciona_mensagem_status(MSG_TIPO_SUCESSO,"Permissão incluída com sucesso.");				
			 }
			 else
			 {
				adiciona_mensagem_status(MSG_TIPO_ERRO,"Erro ao tentar conceder permissão.");			
			 }
			
			redireciona("permissoes.php?pap_id=" . $pap_id); 
//			escreve_mensagem_status();
			
		 
		}


		
?>

<?php 
 if($action==ACAO_INCLUIR)  //visualização para inclusão
 {

?>
  <form id="form_permisao" class="form-horizontal" action="permissao.php" method="post">
    <fieldset>
    <div class="panel panel-default">
      <div class="panel-heading">
         <strong>Concessão de Permissão</strong>
      </div>
      
      <div class="panel-body">
          <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />  
          
                 <div class="form-group">
                   <label class="control-label col-sm-2" for="pap_id">Papel</label>
                   <div class="col-sm-4">
                    <select name="pap_id" id="pap_id" class="form-control">
                        <option value="-1">[Selecionar]</option>
                        <?php
                            
                            $sql = "SELECT pap_id, pap_nome FROM papeis ORDER BY pap_nome ";
                            $res = executa_sql($sql);
                            if($res)
                            {
                              while ($row = mysqli_fetch_array($res,MYSQLI_ASSOC)) 
                              {
                                 echo("<option value='" . $row['pap_id'] . "'>" . h($row['pap_nome']) . "</option>");
                              }
                            }
                        ?>                        
                    </select>            
                   </div>
                 </div>
          
                 <div class="form-group">
                   <label class="control-label col-sm-2" for="usr_id">Cestante</label>
                   <div class="col-sm-8">                
                     <select name="usr_id" id="usr_id" class="form-control">
                        <option value="-1">[Selecionar]</option>
                        <?php
                            
                            // Ativos e inativos em grupos separados (inativo é o cadastro arquivado, que não entra no
                            // sistema), em ordem de nome curto, que é o começo do rótulo.
                            $sql = "SELECT usr_id, usr_nome_curto, usr_nome_completo, usr_email, usr_archive FROM usuarios ";
                            $sql.= "ORDER BY (usr_archive = '1'), usr_nome_curto, usr_nome_completo ";
                            $res = executa_sql($sql);
                            $grupo_aberto = null;
                            if ($res)
                            {
                              while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
                              {
                                 $grupo = ((string)$row['usr_archive'] === '1') ? 'Inativos' : 'Ativos';
                                 if ($grupo !== $grupo_aberto)
                                 {
                                    if ($grupo_aberto !== null) echo("</optgroup>");
                                    echo("<optgroup label=\"" . h($grupo) . "\">");
                                    $grupo_aberto = $grupo;
                                 }
                                 echo("<option value='" . h($row['usr_id']) . "'>" . h(rotulo_do_cestante_na_permissao($row)) . "</option>");
                              }
                              if ($grupo_aberto !== null) echo("</optgroup>");
                            }
                        ?>                        
                    </select>                               
                    </div>
                 </div>                          
          
     </div> <!-- div panel-body --> 
     
  		<div class="panel-footer">          
		  <div class="form-group">
	          <div class="col-sm-offset-2">
                   <button class="btn btn-primary" type="submit"><i class="glyphicon glyphicon-ok glyphicon-white"></i> incluir permissão</button>
                   &nbsp;&nbsp;
                   <button class="btn btn-default" type="button" onclick="javascript:location.href='permissoes.php'"><i class="glyphicon glyphicon-off"></i> descartar alterações</button>
              </div>
          </div> <!-- div panel-footer --> 
          
               
  </div>  <!-- div panel -->     
            
          
      </fieldset> 
    </form>

    <?php  
   }

   footer();
?>
