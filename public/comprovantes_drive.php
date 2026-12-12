<?php
  // COMPROVANTES ESPERANDO O DRIVE (09/12/2026): as cópias guardadas no banco até a passada da madrugada levá-las ao
  // Drive, de cestante, de núcleo e da Rede. Só mostra. Só o papel Administrador, como administracao.php, de onde se abre.
  require "common.inc.php";
  verifica_seguranca(!empty($_SESSION[PAP_ADM]));
  require_once(__DIR__ . "/fila_do_drive.inc.php");
  top();
?>
<p class="hidden-print"><a href="administracao.php"><i class="glyphicon glyphicon-chevron-left"></i> Administração</a></p>
<legend>Comprovantes esperando o Drive</legend>
<?php mostra_fila_do_drive(fila_do_drive()); ?>
<?php footer(); ?>
