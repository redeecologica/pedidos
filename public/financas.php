<?php  
  require  "common.inc.php"; 
  require_once(__DIR__ . "/financeiro.inc.php");
  verifica_seguranca($_SESSION[PAP_RESP_FINANCAS]);
  top();

  // A barra sai de abas_financeiras(), e não escrita aqui: são seis telas, e seis cópias
  // da mesma barra divergem na primeira que alguém esquecer de atualizar. A Confirmação
  // Recebido final e A Pagar Produtores moram em Finanças Produtores desde 10/12/2026.
  //
  // UMA VERSÃO SÓ DESDE 05/12/2026. Quem não tinha Beta Tester via aqui a barra antiga, de
  // duas abas, e as instruções de antes do módulo; a versão antiga saiu, e quem chega a esta
  // tela (Responsável Finanças ou Administrador) vê a nova.
  abas_financeiras('rede', 'hub');
?>

    <div class="panel panel-primary">
      <div class="panel-heading">Instruções para Finanças</div>
      <div class="panel-body">
         <ul>
          <li>
          <strong>Confirmação Recebido e A Pagar Produtores</strong> — agora no menu ADM, em
          <a href="recebimento.php?action=0&amp;recebimento=final">Finanças Produtores</a>. Lá
          Finanças da Rede confirma o total que cada produtor entregou e registra os pagamentos;
          Acompanhamento de Produtor e Responsável Finanças do Núcleo veem só para leitura.
          </li>

          <br>
          <li>
          <strong>Fechamento contábil</strong> — o prazo para registro da entrega e o
          congelamento, na mesma tela. Enquanto o prazo não vence, os núcleos ainda anotam
          e corrigem; depois dele os números param, e aí se congela o que a chamada mexeu —
          o estoque de secos e o débito de cada cestante. Uma chamada por vez.
          </li>
          <br>
          <li>
          <strong>Despesas da Rede</strong> — lance os custos do mês e confirme quanto cabe
          a cada núcleo. O rateio é sugerido, nunca automático. Despesa deste mês ou do
          passado ainda pode ser corrigida no lugar; mais velha, só por lançamento de
          ajuste. O comprovante é opcional e pode ser preenchido depois.
          </li>
          <br>
          <li>
          <strong>Quotas de rateio</strong> — quanto cada núcleo pesa na divisão por
          entrega. Sugerida pelo tipo do núcleo, e editável.
          </li>
          <br>
          <li>
          <strong>Caixa da Rede</strong> — onde o dinheiro está, o que ainda não entrou nem
          saiu, e o desempenho mês a mês do ano. É consulta, não tarefa: nada se lança
          daqui. Por isso fica no fim da barra, depois do trabalho que a alimenta.
          </li>
         </ul>     
          
        
            
      </div>
    </div>


<?php 
 
	footer();
?>