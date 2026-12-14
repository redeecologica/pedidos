	</div> <!-- end #mainContent -->
    
    
<!-- ***** FOOTER ***** -->

<div class="container hidden-print" align="right">
    <hr>
    <a href="<?php echo(URL_GRUPO_CONSUMO); ?>" target="_blank"><?php echo(NOME_GRUPO_CONSUMO); ?></a>
 utiliza este sistema que é <a href="https://github.com/redeecologica/pedidos" target="_blank"> software livre disponibilizado na plataforma GitHub - 2013-<?php echo(h(date('Y'))); ?> <img src="img/copyleft-icon.png" width="12px" height="12px"/></a> 

</div>  <br />
  
     
   
  <?php require_once("registro_visita.inc.php"); ?>

  <script type="text/javascript">
    // TODO CAMPO DE DATA GANHA O CALENDÁRIO, em todas as telas: basta a classe "data".
    // Antes cada tela ligava o seu, e várias nasciam sem — o campo tinha a classe e nenhum
    // calendário. Tela que já liga o seu não muda: o plugin ignora um segundo pedido no mesmo
    // campo, e quem ligou primeiro fica com as opções que escolheu.
    $(function () {
      if ($.fn.datepicker)
        $("input.data").datepicker({ format: "dd/mm/yyyy", language: "pt-BR", autoclose: true });
    });
  </script>

  
  
  </body>
</html>


<?php 
	global $res;
	global $conn_link;
	
	if (isset($res) && !is_bool($res)) 		mysqli_free_result($res);
	if (isset($conn_link) && $conn_link)	mysqli_close($conn_link);
 ?>