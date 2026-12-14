<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/balanco.inc.php");

  // A MESMA LINHA das outras abas de Entregas — entrega_divergencias.php,
  // entrega_nucleos_consolidado.php e as demais usam exatamente esta. O Balanço é a
  // continuação daquelas telas, com o dinheiro ao lado das quantidades, e nada aqui
  // justifica uma regra própria: regra própria numa tela só é o que faz duas telas
  // irmãs divergirem sem ninguém decidir que deviam.
  verifica_seguranca($_SESSION[PAP_RESP_ENTREGA] || $_SESSION[PAP_RESP_FINANCAS]);

  // A chamada em foco é lembrada entre as telas de entrega, como em
  // entrega_divergencias.php:8-15 — quem está conferindo uma chamada não quer
  // reescolhê-la a cada clique.
  $cha_id = request_get("cha_id", -1);
  if ($cha_id == -1 && isset($_SESSION['cha_id_pref'])) $cha_id = $_SESSION['cha_id_pref'];
  if (!is_string($cha_id) && !is_int($cha_id)) $cha_id = -1;
  if (ctype_digit((string)$cha_id) && (int)$cha_id > 0) $_SESSION['cha_id_pref'] = (int)$cha_id;

  top();

  $conf = (ctype_digit((string)$cha_id) && (int)$cha_id > 0)
        ? balanco_da_chamada($cha_id) : null;

  // Chamada que não passa pelo mutirão não tem etapa intermediária nenhuma: o produtor
  // entrega direto no núcleo. Sem contagem central, sem remessa do mutirão, sem estoque
  // guardado entre chamadas — e nenhuma linha, coluna ou explicação sobre eles. Mostrar
  // "estoque no começo 0,00" numa chamada de Frescos inventa uma etapa que não existe e
  // faz quem lê procurar o que nunca foi registrado.
  $tem_mutirao = ($conf !== null && $conf['tem_mutirao']);

  // O DETALHE DE TODOS OS NÚCLEOS, de uma vez. Antes vinha um por vez, com o núcleo na
  // URL e a tabela numa seção lá embaixo — e a tela mentia duas vezes: o nome parecia
  // link para outra página, e o que abria não ficava onde se estava olhando.
  //
  // Carregar todos é praticamente instantâneo, medido numa chamada com todos os
  // núcleos — e paga uma expansão que abre debaixo da própria linha, na hora, sem
  // recarregar.
  // Recarregar a cada clique perderia a rolagem, e quem confere abre e fecha dezenas
  // de vezes enquanto lê.
  //
  // null aqui é consulta que não rodou, e não "núcleo sem nada a explicar" — a tela
  // distingue os dois logo abaixo.
  $detalhes_nuc = array();
  $detalhe_falhou = false;

  foreach ((array)($conf ? $conf['nucleos'] : array()) as $x)
  {
      $d = detalhe_do_nucleo_na_chamada($cha_id, $x['nuc_id']);
      if ($d === null) { $detalhe_falhou = true; continue; }
      $detalhes_nuc[(int)$x['nuc_id']] = $d;
  }

  // nuc_id na URL continua valendo: um link antigo, ou compartilhado, abre aquele
  // núcleo já expandido em vez de cair numa tela que perdeu o endereço.
  $nuc_id = request_get("nuc_id", "");
  if (!is_string($nuc_id) && !is_int($nuc_id)) $nuc_id = "";
  if (!ctype_digit((string)$nuc_id) || (int)$nuc_id <= 0) $nuc_id = "";

  // Diz quando um número é PISO e não total. As duas colunas do mutirão são preenchidas
  // numa fração das linhas, e sem isso um "enviou" bem abaixo do "recebeu" parece a
  // corrente quebrada, quando é só coluna vazia.
  function marca_parcial($linhas, $de)
  {
      if ($de <= 0 || $linhas >= $de) return;
      echo(" <span class=\"label label-default\" title=\"preenchido em " . h($linhas) . " de "
         . h($de) . " linhas — o valor é um piso, não o total\">parcial</span>");
  }

  // O DETALHE DE UM NÚCLEO, produto a produto. Numa função porque agora é desenhado uma
  // vez por linha da tabela, e não uma vez na página: dez cópias divergiriam na primeira
  // correção. Recebe tudo o que usa — não lê variável global — para a linha em que é
  // chamada dizer sozinha o que ela mostra.
  function tabela_detalhe($linhas, $tem_mutirao)
  {
      $cols = $tem_mutirao ? 9 : 8;
      $num  = function ($v) { return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ','); };
?>
<table class="table table-bordered table-condensed table-striped" style="margin-bottom:0;">
  <thead>
    <tr>
      <th>Produto</th>
      <?php
        // O PEDIDO LOGO DEPOIS DO NOME, na mesma ordem da linha do núcleo logo acima: o
        // detalhe conta a mesma história, produto a produto, e as duas tabelas precisam
        // se ler na mesma sequência.
      ?>
      <th class="text-right">Pedido</th>
      <?php if ($tem_mutirao) { ?><th class="text-right">Enviado</th><?php } ?>
      <th class="text-right">Núcleo confirmou receber</th>
      <th class="text-right">Entregue</th>
      <?php
        // o mesmo "(recebido e entregue)" da tabela de cima, pelo mesmo motivo: com o
        // Pedido na linha, um "Diferença" solto convida a supor que é contra ele
      ?>
      <th class="text-right" title="o que o núcleo confirmou receber menos o que entregou, em unidades">Diferença <small class="text-muted" style="font-weight:normal;">(recebido e entregue)</small></th>
      <th class="text-right" title="a mesma diferença, a preço de venda">Diferença (R$) <small class="text-muted" style="font-weight:normal;">(recebido e entregue)</small></th>
      <th>Justificativa</th>
      <th>Linhas em branco</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($linhas as $d) { ?>
    <tr>
      <td><?php echo(h($d['nome'])); ?> <small class="text-muted"><?php echo(h($d['unidade'])); ?></small></td>
      <td class="text-right"><?php echo(h($num($d['pediu']))); ?></td>
      <?php if ($tem_mutirao) { ?>
      <td class="text-right">
        <?php echo($d['enviou'] > 0 ? h($num($d['enviou']))
                   : '<span class="text-muted" title="o mutirão não informou o enviado deste produto">&mdash;</span>'); ?>
      </td>
      <?php } ?>
      <td class="text-right"><?php echo(h($num($d['recebeu']))); ?></td>
      <td class="text-right"><?php echo(h($num($d['entregue']))); ?></td>
      <?php
        // cada diferença se marca pelo PRÓPRIO valor: produto sem preço diverge em
        // unidades e fecha em zero real
      ?>
      <td class="text-right<?php echo(abs($d['diferenca_qtd']) > 0.005 ? ' text-danger' : ''); ?>">
        <?php echo(h($num($d['diferenca_qtd']))); ?>
      </td>
      <td class="text-right<?php echo(abs($d['diferenca']) > 0.005 ? ' text-danger' : ''); ?>">
        <?php echo(h(formata_moeda($d['diferenca']))); ?>
      </td>
      <td>
        <?php if ($d['justificativa'] !== '') { ?>
          <?php echo(h($d['justificativa'])); ?>
        <?php } else if (abs($d['diferenca']) > 0.005) { ?>
          <span class="label label-danger">sem justificativa</span>
        <?php } else { ?>
          <span class="text-muted">&mdash;</span>
        <?php } ?>
      </td>
      <td>
        <?php
          // Nomear quem ficou em branco é o que faz a linha ser investigável. Sem os
          // nomes, "4 em branco" manda abrir outra tela e procurar.
          if (!count($d['em_branco'])) { ?>
          <span class="text-muted">&mdash;</span>
        <?php } else {
          // escapa CADA parte e junta com a marcação depois: h() sobre a string já
          // juntada escaparia o próprio separador, e o leitor via "&middot;" literal
          $partes = array();
          foreach ($d['em_branco'] as $b)
              $partes[] = h($b['nome']) . ' <span class="text-muted">(' . h($num($b['pediu'])) . ')</span>';
          echo('<small>' . implode(' &middot; ', $partes) . '</small>');
        } ?>
      </td>
    </tr>
    <?php
      // Os registros que deram origem à nota. Ficam ESCONDIDOS por padrão porque um
      // núcleo grande traz centenas de linhas e a tabela deixa de ser legível — mas
      // ficam AQUI, coladas ao produto, e não em outra tela: a justificativa e o que a
      // sustenta se leem juntas ou não se leem.
      if (count($d['cestantes'])) { ?>
    <tr class="registros" style="display:none;">
      <td colspan="<?php echo(h($cols)); ?>" style="background:#fbfbfb;">
        <small>
          <strong><?php echo(h($d['nome'] . ' ' . $d['unidade'])); ?></strong>
          <span class="text-muted">&middot; <?php echo(h(count($d['cestantes']))); ?> cestante(s) &middot; pediu &rarr; entregue</span>
          <br>
          <?php
            $regs = array();
            foreach ($d['cestantes'] as $c)
            {
                if ($c['entregue'] === null)
                    // em branco não é zero: ninguém anotou. É o que o aviso da tabela
                    // de cima conta, e o que quem confere precisa ver primeiro.
                    $ent = '<span class="label label-warning">em branco</span>';
                else if (abs($c['entregue'] - $c['pediu']) < 0.005)
                    $ent = h($num($c['entregue']));
                else
                    $ent = '<strong class="text-danger">' . h($num($c['entregue'])) . '</strong>';

                $regs[] = h($c['nome']) . ' <span class="text-muted">' . h($num($c['pediu'])) . ' &rarr;</span> ' . $ent;
            }
            echo(implode(' &nbsp;&middot;&nbsp; ', $regs));
          ?>
        </small>
      </td>
    </tr>
    <?php } ?>
  <?php } ?>
  </tbody>
</table>
<?php
  }

  escreve_mensagem_status();
?>

<?php abas_entregas('balanco'); ?>
<br>

<form class="form-inline hidden-print" method="get" action="balanco.php">
  <div class="form-group">
    <label for="cha_id">Chamada:&nbsp;</label>
    <select id="cha_id" name="cha_id" class="form-control" onchange="this.form.submit();">
      <option value="-1">escolha uma chamada</option>
      <?php
        // AS ÚLTIMAS VINTE, da mais recente para a mais antiga. A base guarda chamadas
        // desde 2013, e uma lista com todas é rolagem que ninguém percorre — as de dez
        // anos atrás não são conferidas por ninguém.
        //
        // LIMIT, e não recorte por data: vinte é vinte em qualquer semana do ano, e uma
        // janela de tempo encolheria a lista justamente depois de um período parado, que
        // é quando alguém volta querendo olhar o que ficou para trás.
        $res_cha = executa_sql(
            "SELECT c.cha_id, c.cha_dt_entrega, pt.prodt_nome FROM chamadas c "
          . "JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt "
          . "ORDER BY c.cha_dt_entrega DESC, c.cha_id DESC LIMIT 20");

        $achou = false;
        while ($res_cha && $rc = mysqli_fetch_array($res_cha, MYSQLI_ASSOC)) {
            $e_esta = ((string)$rc['cha_id'] === (string)$cha_id);
            if ($e_esta) $achou = true;
      ?>
      <option value="<?php echo(h($rc['cha_id'])); ?>"<?php echo($e_esta ? ' selected' : ''); ?>>
        <?php echo(h($rc['prodt_nome'] . ' — ' . date('d/m/Y', strtotime($rc['cha_dt_entrega'])))); ?>
      </option>
      <?php }
        // A CHAMADA EM FOCO ENTRA MESMO FORA DAS VINTE. Ela é lembrada na sessão entre as
        // telas de entrega, e pode vir de um link antigo — sem isto o seletor mostraria
        // "escolha uma chamada" com a tabela dela cheia logo abaixo, que é a tela se
        // contradizendo. Mesmo bloco de entrega_divergencias.php:91 e das irmãs.
        if (!$achou && $cha_id !== -1 && ctype_digit((string)$cha_id))
        {
            $r_foco = executa_sql(
                "SELECT c.cha_id, c.cha_dt_entrega, pt.prodt_nome FROM chamadas c "
              . "JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt "
              . "WHERE c.cha_id = " . prep_para_bd($cha_id));
            $rf = $r_foco ? mysqli_fetch_array($r_foco, MYSQLI_ASSOC) : null;
            if ($rf) {
      ?>
      <option value="<?php echo(h($rf['cha_id'])); ?>" selected>
        <?php echo(h($rf['prodt_nome'] . ' — ' . date('d/m/Y', strtotime($rf['cha_dt_entrega'])))); ?>
      </option>
      <?php } } ?>
    </select>
  </div>
  <?php
    // AO LADO DO SELETOR, e não no rodapé: é onde quem vai usar a tela já está olhando
    // quando escolhe a chamada. O pedido é explícito — se o número parecer errado, que a
    // pessoa avise, em vez de concluir sozinha que o sistema está certo ou que está errado.
  ?>
  &nbsp;&nbsp;<span class="small text-muted">
    <i class="glyphicon glyphicon-info-sign"></i>
    <strong>Funcionalidade em teste.</strong> Encontrou algo estranho? Avise no grupo.
  </span>
</form>
<br>

<?php if ($conf === null) { ?>

  <div class="alert alert-info">Escolha uma chamada para conferir onde o produto entrou e saiu.</div>

<?php } else { ?>

<legend style="font-size:medium;">
  <?php echo(h($conf['tipo'] . ' — entrega de ' . date('d/m/Y', strtotime($conf['dt'])))); ?>
</legend>

<?php
  // O SINAL NÃO DIZ NADA SOZINHO. "confirmado e não cobrado" com um menos na frente se lê
  // como o que o rótulo afirma, mais um sinal que ninguém sabe interpretar sem uma
  // referência de qual é o lado normal. E o negativo significa o CONTRÁRIO do rótulo: saiu
  // mais produto do que Finanças confirmou. Então quem muda é a palavra, e o número sai
  // sempre positivo — a mesma escolha de fechamento_chamada.php, onde "guardou"/"consumiu"
  // substituíram o sinal do lançamento.
  //
  // E A PALAVRA NÃO FALA EM PAGAR. Dizia "pago e não cobrado", e na Associação ninguém é
  // pago: a anuidade tem compra 0 e fica inteira com a Rede. O que vale para toda chamada é
  // o que Finanças confirmou — para onde isso vai está logo acima, na corrente.
  $saldo_conf = $conf['nao_cobrado'];

  if ($saldo_conf > 0.005)
  {
      $rot_saldo = 'confirmado e não cobrado';
      $sub_saldo = 'Finanças confirmou produto que ninguém foi cobrado';
  }
  else if ($saldo_conf < -0.005)
  {
      $rot_saldo = 'saiu além do confirmado';
      $sub_saldo = 'saiu mais produto do que Finanças confirmou';
  }
  else
  {
      $rot_saldo = 'confirmado e cobrado se equivalem';
      $sub_saldo = '';
  }
?>

<div class="row">
  <div class="col-sm-7">
    <table class="table table-bordered table-condensed">
      <tbody>
        <?php if ($tem_mutirao) { ?>
        <tr><td>estoque no começo</td><td class="text-right"><?php echo(h(formata_moeda($conf['estoque']['antes']))); ?></td></tr>
        <?php } ?>
        <?php
          // A DEMANDA, e o único número da tabela que não depende de alguém conferir
          // produto — todos os outros são contagem posterior. Vem crua: o que foi
          // pedido, sem nada abatido de estoque. Sem ela a corrente começa pelo meio,
          // e não dá para ver se a chamada atendeu o que pediram.
          //
          // Fora do bloco do mutirão de propósito: chamada de Frescos também tem pedido,
          // e nela esta é a primeira linha.
        ?>
        <tr><td>pedido pelos cestantes <small class="text-muted">&mdash; a demanda, sem nada abatido</small></td>
            <td class="text-right"><?php echo(h(formata_moeda($conf['total']['pediu']))); ?></td></tr>
        <?php if ($tem_mutirao) { ?>
        <tr><td>recebido pelo mutirão <small class="text-muted">&mdash; a contagem no dia</small>
              <?php marca_parcial($conf["mutirao_linhas"], $conf["confirmado_linhas"]); ?></td>
            <td class="text-right"><?php echo(h(formata_moeda($conf['mutirao']))); ?></td></tr>
        <tr><td>enviado aos núcleos <small class="text-muted">&mdash; o que saiu do mutirão</small>
              <?php marca_parcial($conf["total"]["enviou_linhas"], $conf["total"]["recebeu_linhas"]); ?></td>
            <td class="text-right"><?php echo(h(formata_moeda($conf['total']['enviou']))); ?></td></tr>
        <tr><td>estoque no fim</td><td class="text-right"><?php echo(h(formata_moeda($conf['estoque']['depois']))); ?></td></tr>
        <?php } ?>
        <tr><td>confirmado pelos núcleos <small class="text-muted">&mdash; o que chegou lá</small></td>
            <td class="text-right"><?php echo(h(formata_moeda($conf['total']['recebeu']))); ?></td></tr>
        <tr><td>entregue aos cestantes <small class="text-muted">&mdash; cobra o cestante</small></td>
            <td class="text-right"><?php echo(h(formata_moeda($conf['total']['distribuiu']))); ?></td></tr>
        <?php
          // Finanças confirma POR ÚLTIMO, e a ordem da tabela diz isso: ela olha as
          // justificativas que os núcleos escreveram depois da entrega, e só então fecha a
          // conta. Posta no meio, parecia etapa do caminho do produto; no fim, é o
          // julgamento que ela de fato é.
        ?>
        <tr><td>confirmado por Finanças <small class="text-muted">&mdash; fecha a conta</small></td>
            <td class="text-right"><?php echo(h(formata_moeda($conf['confirmado']))); ?></td></tr>
        <?php
          // PARA ONDE O CONFIRMADO VAI. O produtor recebe a preço de COMPRA — a mesma conta
          // de A Pagar Produtores —, e a diferença até a venda fica com a Rede. É o que o
          // módulo de Finanças separa: o que a Rede deve ao produtor, e o que é receita dela.
          // Numa chamada comum quase tudo vai ao produtor; na Associação, nada vai.
          //
          // Se um dia a venda ficar abaixo da compra, a Rede põe a diferença do bolso: a
          // palavra muda e o número segue positivo, como no saldo abaixo.
          $rede_completa = ($conf['com_a_rede'] < -0.005);
        ?>
        <tr><td style="padding-left:24px;">vai para o produtor <small class="text-muted">&mdash; a preço de compra</small></td>
            <td class="text-right"><?php echo(h(formata_moeda($conf['ao_produtor']))); ?></td></tr>
        <tr><td style="padding-left:24px;"><?php echo($rede_completa ? 'a Rede completa' : 'fica com a Rede'); ?>
              <small class="text-muted">&mdash; <?php echo($rede_completa ? 'a venda ficou abaixo da compra'
                                                                          : 'a diferença entre venda e compra'); ?></small></td>
            <td class="text-right"><?php echo(h(formata_moeda(abs($conf['com_a_rede'])))); ?></td></tr>
        <tr class="active">
          <th><?php echo(h($rot_saldo)); ?>
            <?php if ($sub_saldo !== '') { ?>
            <small class="text-muted" style="font-weight:normal;">&mdash; <?php echo(h($sub_saldo)); ?></small>
            <?php } ?>
          </th>
          <th class="text-right<?php echo(abs($saldo_conf) > 0.005 ? ' text-danger' : ''); ?>">
            <?php echo(h(formata_moeda(abs($saldo_conf)))); ?>
          </th>
        </tr>
      </tbody>
    </table>
  </div>
  <div class="col-sm-5">
    <?php
      // A CONTA, aberta. O total de "confirmado e não cobrado" costuma sair bem acima da
      // diferença direta entre as duas primeiras linhas, e isso faz quem lê desconfiar do
      // número — a explicação em prosa dizia só metade da verdade: que o estoque
      // desconta. Ele entra NOS DOIS SENTIDOS, e soma quando a entrega consumiu
      // produto que já estava guardado.
      $dif_direta  = round($conf['confirmado'] - $conf['total']['distribuiu'], 2);
      // positivo = o estoque encolheu, ou seja, saiu produto guardado sem ser cobrado
      $mov_estoque = round($conf['estoque']['antes'] - $conf['estoque']['depois'], 2);
    ?>
    <table class="table table-condensed" style="margin-bottom:10px;">
      <tbody>
        <tr>
          <td class="small">Finanças confirmou</td>
          <td class="text-right small"><?php echo(h(formata_moeda($conf['confirmado']))); ?></td>
        </tr>
        <tr>
          <td class="small">menos o que foi cobrado dos cestantes</td>
          <td class="text-right small"><?php echo(h(formata_moeda($conf['total']['distribuiu']))); ?></td>
        </tr>
        <tr>
          <td class="small"><em>diferença</em></td>
          <td class="text-right small"><em><?php echo(h(formata_moeda($dif_direta))); ?></em></td>
        </tr>
        <?php if ($tem_mutirao && abs($mov_estoque) > 0.005) { ?>
        <tr>
          <td class="small">
            <?php echo($mov_estoque > 0 ? 'mais o estoque que a entrega <strong>consumiu</strong>'
                                        : 'menos o estoque que a entrega <strong>guardou</strong>'); ?>
          </td>
          <td class="text-right small"><?php echo(h(formata_moeda(abs($mov_estoque)))); ?></td>
        </tr>
        <?php } ?>
        <tr class="active">
          <th class="small"><?php echo(h($rot_saldo)); ?></th>
          <th class="text-right small"><?php echo(h(formata_moeda(abs($saldo_conf)))); ?></th>
        </tr>
      </tbody>
    </table>

    <?php
      // O QUE FICA À VISTA são as duas frases que quem abre a tela precisa: o que o número
      // é, e a que preço tudo está. O resto explica POR QUE ele se forma assim — vale
      // muito quando surge a dúvida, e é parede de texto quando não surge. Vai para o
      // popover, atrás de "Mais detalhes", em vez de sumir.
      $detalhes = array();

      if ($tem_mutirao)
      {
          // A versão anterior dizia que o produto consumido "saiu sem ninguém ser
          // cobrado por ele", e isso se lê de dois jeitos: como fato da conta, ou como
          // acusação de que alguém deixou de cobrar. Agora o texto fala do que a conta
          // faz — de que lado cada parcela entra — e não do que teria acontecido.
          $detalhes[] = 'O <strong>estoque entra nos dois sentidos</strong>, e é aí que o'
                      . ' número costuma surpreender.'
                      . '<br><br>Se o estoque <strong>encolheu</strong> nesta chamada, saiu'
                      . ' produto do que estava guardado. Finanças o confirmou numa chamada'
                      . ' anterior, e ele está entre o que saiu nesta aqui — então entra do'
                      . ' lado do confirmado, e <strong>soma</strong>.'
                      . '<br><br>Se o estoque <strong>cresceu</strong>, ficou produto'
                      . ' guardado para a próxima chamada. Finanças o confirmou, mas ele não'
                      . ' foi entregue agora e continua sendo da Rede — então sai da conta'
                      . ' desta chamada, e <strong>desconta</strong>.'
                      . '<br><br>As duas primeiras linhas sozinhas respondem "<em>nesta'
                      . ' chamada, confirmamos mais do que cobramos?</em>". Com o estoque, a'
                      . ' pergunta passa a ser "<em>de tudo que estava disponível para'
                      . ' entregar, quanto não virou cobrança?</em>".';

          $detalhes[] = 'O mesmo produto é contado <strong>cinco vezes</strong>, por gente'
                      . ' diferente, e cada distância entre duas contagens significa uma'
                      . ' coisa. Mutirão contra Finanças é o que ela <strong>abateu</strong>'
                      . ' ao ler as justificativas — produto vencido sai da conta do produtor.'
                      . ' Enviado contra confirmado é o que se perdeu <strong>no caminho</strong>'
                      . ' até o núcleo. Confirmado contra entregue é o que ficou'
                      . ' <strong>no núcleo</strong>.';

          $detalhes[] = 'As duas contagens do <strong>mutirão</strong> vêm marcadas como'
                      . ' <span class="label label-default">parcial</span> quando não estão'
                      . ' preenchidas em toda linha. Neste caso o número delas é'
                      . ' <strong>piso</strong>, não total, e não vale compará-lo com os'
                      . ' outros.';
      }
      else
      {
          $detalhes[] = 'Nesta chamada o produtor entrega <strong>direto no núcleo</strong>:'
                      . ' não há contagem do mutirão, remessa a caminho nem estoque guardado'
                      . ' entre chamadas, e por isso essas linhas não aparecem. O produto'
                      . ' é contado <strong>três vezes</strong> — o núcleo confirma o que'
                      . ' chegou, o cestante recebe, e Finanças fecha a conta — o que vai'
                      . ' para o produtor e o que fica com a Rede.'
                      . ' Confirmado contra entregue é o que ficou <strong>no núcleo</strong>;'
                      . ' confirmado contra Finanças é o que ela <strong>abateu</strong> ao ler'
                      . ' as justificativas.';
      }
    ?>
    <p class="small text-muted">
      <?php if ($saldo_conf < -0.005) { ?>
      <strong>Saiu além do confirmado</strong> é o contrário do caso comum: saiu mais produto
      — entregue aos cestantes, mais o que ficou guardado — do que Finanças confirmou.
      Costuma ser produto que chegou a mais e foi aceito, ou contagem de recebimento que
      ficou abaixo do que de fato entrou.
      <?php } else { ?>
      <strong>Confirmado e não cobrado</strong> é o que Finanças confirmou e ninguém foi
      cobrado. Sobrou, foi doado, estragou depois de aceito, ou a entrega não foi anotada.
      <?php } ?>
      <?php
        // .btn-popover é a classe que pedido.js:389 inicializa em toda página. O gatilho é
        // CLIQUE, e não o hover de adiciona_popover_descricao(): este texto é longo, e um
        // balão que some quando o mouse escapa não se termina de ler.
        //
        // data-html com a marcação escapada pelo h(): o navegador desfaz o escape ao ler o
        // atributo, e o Bootstrap injeta como HTML. Escapar é o que impede a marcação de
        // fechar o atributo aqui.
      ?>
      <a href="#" onclick="return false;" class="btn-popover"
         data-trigger="click" data-placement="left" data-container="body" data-html="true"
         data-title="Mais detalhes"
         data-content="<?php echo(h(implode('<br><br>', $detalhes))); ?>">
        <i class="glyphicon glyphicon-info-sign"></i> Mais detalhes</a>
      <br><br>
      Tudo a <strong>preço de venda</strong>, menos a linha do produtor, que é a preço de
      compra. A pergunta aqui é quanto disto virou dívida de alguém.
    </p>

    <?php
      // A ARRECADAÇÃO EM TAXAS, PARA REFERÊNCIA. É o que se cobrou além do preço de venda — a
      // taxa dos associados e a margem de quem não é associado —, e fica FORA da conta: a
      // conta acima é inteira a preço de venda, então nenhum real daqui aparece nela. A taxa
      // é a mesma do Entregue aos Cestantes, somada nos núcleos.
      //
      // O número sai sempre positivo e a palavra diz o sentido, como no resto da tela: há
      // produto com preço de não associado abaixo do de associado.
      $rec       = $conf['receita'];
      $tem_taxa  = ($rec['taxa_percentual'] > 0.00001);
      $tem_nao_a = (abs($rec['nao_associados']) > 0.005);
      // o acréscimo dos núcleos só aparece quando existe: sem ele a tabela fica como era
      $tem_tx_nuc = (isset($rec['taxa_nucleos']) && $rec['taxa_nucleos'] > 0.005);
      $pct_taxa  = formata_numero_de_mysql(round($rec['taxa_percentual'] * 100, 2));
    ?>
    <p class="small" style="margin:16px 0 4px;"><strong>Arrecadação em taxas nesta chamada</strong><br>
      <span class="text-muted">para referência — não entra na conta acima</span></p>
    <table class="table table-condensed" style="margin-bottom:10px;">
      <tbody>
        <?php if ($tem_taxa) { ?>
        <tr>
          <td class="small">taxa de <?php echo(h($pct_taxa)); ?>% dos associados
            <span class="text-muted">&mdash; sobre o entregue a associados</span></td>
          <td class="text-right small"><?php echo(h(formata_moeda($rec['taxa']))); ?></td>
        </tr>
        <?php } else { ?>
        <tr><td class="small text-muted" colspan="2">sem taxa nesta chamada</td></tr>
        <?php } ?>
        <?php if ($tem_tx_nuc) { ?>
        <tr>
          <td class="small">taxa dos núcleos
            <span class="text-muted">&mdash; acréscimo de cada núcleo, sobre o entregue a associados</span></td>
          <td class="text-right small"><?php echo(h(formata_moeda($rec['taxa_nucleos']))); ?></td>
        </tr>
        <?php } ?>
        <?php if ($tem_nao_a) { ?>
        <tr>
          <td class="small"><?php echo($rec['nao_associados'] > 0 ? 'margem' : 'desconto'); ?> de quem não é associado
            <span class="text-muted">&mdash; o que ele paga <?php echo($rec['nao_associados'] > 0 ? 'acima' : 'abaixo'); ?> do preço de venda</span></td>
          <td class="text-right small"><?php echo(h(formata_moeda(abs($rec['nao_associados'])))); ?></td>
        </tr>
        <?php } ?>
        <?php
          // o total só quando há duas linhas: com uma só, ele repetiria o número dela
          if ($tem_taxa && $tem_nao_a) { ?>
        <tr class="active">
          <th class="small"><?php echo($rec['alem_da_venda'] >= -0.005 ? 'cobrado além do preço de venda'
                                                                  : 'abaixo do preço de venda, no total'); ?></th>
          <th class="text-right small"><?php echo(h(formata_moeda(abs($rec['alem_da_venda'])))); ?></th>
        </tr>
        <?php } ?>
      </tbody>
    </table>
  </div>
</div>

<legend style="font-size:medium;" id="porNucleo">Por núcleo</legend>

<?php if ($detalhe_falhou) { ?>
  <?php
    // Sem isto, núcleo cujo detalhe não carregou fica IGUAL a núcleo sem nada a explicar:
    // não abre, e a tela deixa de prometer o que não pode entregar em silêncio. É a
    // mesma distinção que o resto do módulo faz entre null e lista vazia.
  ?>
  <div class="alert alert-warning">
    <strong>O detalhe de pelo menos um núcleo não pôde ser carregado.</strong><br>
    Esses núcleos não abrem ao clique. Os números da tabela continuam válidos.
  </div>
<?php } ?>

<p class="small text-muted hidden-print" style="margin-bottom:6px;">
  Clique num núcleo para abrir o detalhe dele, produto a produto, logo abaixo da linha.
  Núcleo sem nada a explicar &mdash; nenhuma diferença, nenhuma linha em branco, nenhuma
  justificativa &mdash; não abre.
</p>

<div class="checkbox hidden-print" style="margin-top:0;">
  <label>
    <input type="checkbox" id="ver_registros" />
    <strong>ver os registros</strong>
    <small class="text-muted">&mdash; dentro do detalhe, abre sob cada produto as linhas de cestante que deram origem à nota</small>
  </label>
</div>

<table class="table table-bordered table-condensed table-striped">
  <thead>
    <tr>
      <th>Núcleo</th>
      <?php
        // A DEMANDA VEM PRIMEIRO, logo depois do nome, porque é o começo da história:
        // tudo o que vem à direita é o que aconteceu com aquilo que se pediu. Sem ela a
        // linha começa pelo meio, e não dá para ver o núcleo que pediu muito e recebeu
        // pouco — que é diferente do que pediu pouco e recebeu tudo.
      ?>
      <th class="text-right">Pediu</th>
      <?php if ($tem_mutirao) { ?><th class="text-right">Mutirão enviou</th><?php } ?>
      <th class="text-right">Núcleo confirmou receber</th>
      <th class="text-right">Entregou aos cestantes</th>
      <?php
        // O QUE A DIFERENÇA COMPARA, dito no cabeçalho. Numa linha com cinco números, um
        // "Diferença" solto convida a supor que é contra o pedido — a coluna mais à
        // esquerda —, e não contra as duas ao lado. Ela é recebido menos entregue, e é
        // esse par que ela mede.
        //
        // E diz R$ porque o detalhe de cada núcleo traz a mesma diferença também em
        // unidades: sem a moeda no cabeçalho, as duas se confundem.
      ?>
      <th class="text-right">Diferença (R$) <small class="text-muted" style="font-weight:normal;">(recebido e entregue)</small></th>
      <th></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($conf['nucleos'] as $n) {
        // A LINHA INTEIRA ABRE E FECHA, e o detalhe nasce logo abaixo dela. Antes o nome
        // era um link — e em todo o resto do sistema link leva a outra página, enquanto
        // aqui ele abria uma seção lá no fim. Depois virou um botão "detalhes", que
        // prometia algo perto e entregava longe. Agora a promessa e o que acontece são a
        // mesma coisa: clicou, abriu ali.
        $tem_detalhe = (isset($detalhes_nuc[(int)$n['nuc_id']])
                        && count($detalhes_nuc[(int)$n['nuc_id']]) > 0);
        $aberto = ($tem_detalhe && (string)$n['nuc_id'] === (string)$nuc_id);
  ?>
    <tr<?php echo($tem_detalhe ? ' class="linha-nucleo' . ($aberto ? ' info' : '') . '" data-nuc="' . h($n['nuc_id']) . '" style="cursor:pointer;"' : ''); ?>>
      <?php
        // nome em UMA linha: "Vargem Grande" e "Nova Iguaçu" quebravam em duas, e a
        // tabela ficava com linhas de alturas diferentes sem nenhum motivo
      ?>
      <td style="white-space:nowrap;">
        <?php if ($tem_detalhe) { ?>
        <i class="glyphicon glyphicon-chevron-<?php echo($aberto ? 'down' : 'right'); ?> text-muted seta-nucleo"
           style="font-size:11px; margin-right:5px;"></i>
        <?php } else { ?>
        <span style="display:inline-block; width:16px;"></span>
        <?php } ?>
        <?php echo(h($n['nome'])); ?>
      </td>
      <td class="text-right"><?php echo(h(formata_moeda($n['pediu']))); ?></td>
      <?php if ($tem_mutirao) { ?>
      <td class="text-right">
        <?php
          // SEM destaque vermelho e SEM o selo "parcial". dist_quantidade é preenchida em
          // uma fração das linhas em que dist_quantidade_recebido é, então marca aqui
          // apareceria em quase todo núcleo — vira ruído numa coluna inteira de números, e
          // suja o texto de quem copia a tabela para uma planilha. A ressalva fica dita uma
          // vez, na tabela de cima, onde é uma linha só.
          echo(h(formata_moeda($n['enviou'])));
        ?>
      </td>
      <?php } ?>
      <td class="text-right"><?php echo(h(formata_moeda($n['recebeu']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($n['distribuiu']))); ?></td>
      <td class="text-right<?php echo(abs($n['diferenca']) > 0.005 ? ' text-danger' : ''); ?>">
        <?php echo(h(formata_moeda($n['diferenca']))); ?>
      </td>
      <td>
        <?php
          // O aviso conta as linhas que PODEM explicar a conta: pedido feito, entrega não
          // anotada, num produto que o núcleo confirmou ter recebido. Antes contava toda
          // linha sem entrega, inclusive de produto que o núcleo nunca recebeu — e essas
          // contribuem zero dos dois lados, o que dava a um núcleo com diferença 0,00 um
          // aviso de "29 sem entrega registrada" ao lado.
          //
          // O TEXTO MUDA CONFORME AS LINHAS EM BRANCO POSSAM OU NÃO EXPLICAR ALGUMA
          // COISA — e a pergunta é POR PRODUTO, não pelo total do núcleo. Um núcleo pode
          // ter diferença e ainda assim ter todas as linhas em branco em produto que
          // fechou certo: aí a diferença vem de outro produto, que em geral já tem
          // justificativa escrita, e mandar "abrir os detalhes para ver quais" manda
          // procurar onde não há o que achar.
          //
          // A conta sai do detalhe que a página já carregou, sem consulta nova: basta ver
          // se alguma linha em branco cai em produto cuja diferença não fechou.
          //
          // Quando não cai em nenhum, isso é normal e não se acusa. As duas causas comuns
          // são repasse entre cestantes (alguém desiste e outro leva) e entrega parcial
          // anotada em outra linha — apenas se diz o que aconteceu, para quem confere
          // decidir se vale olhar.
          // Sem o detalhe carregado não dá para afirmar nem uma coisa nem outra, e o
          // texto tranquilizador seria um palpite: aí ele não aparece.
          if ($n['sem_registro'] > 0) {
              $sabe_detalhe   = isset($detalhes_nuc[(int)$n['nuc_id']]);
              $branco_explica = $sabe_detalhe
                              && brancos_explicam_diferenca($detalhes_nuc[(int)$n['nuc_id']]);
        ?>
          <span class="label label-warning"><?php echo(h($n['sem_registro'])); ?> em branco</span>
          <small class="text-muted">&nbsp;<?php
            if (!$sabe_detalhe)          echo('');
            else if ($branco_explica)    echo('abra os detalhes para ver quais');
            else                         echo('(mas todas em produto que fechou certo, então pode ser'
                                            . ' repasse entre cestantes ou entrega parcial)');
          ?></small>
        <?php }
          // O contrapeso do aviso: uma coisa é o núcleo dever explicação, outra é ele já
          // ter explicado. Sem este número as duas apareciam iguais aqui, e o núcleo que
          // escreveu cada justificativa ficava indistinguível do que não escreveu nenhuma.
          if ($n['justificativas'] > 0) { ?>
          <?php if ($n['sem_registro'] > 0) { ?><br><?php } ?>
          <span class="label label-info"><?php echo(h($n['justificativas'])); ?> justificada<?php echo($n['justificativas'] > 1 ? 's' : ''); ?></span>
          <small class="text-muted">&nbsp;divergência<?php echo($n['justificativas'] > 1 ? 's' : ''); ?> que o núcleo já explicou por escrito</small>
        <?php } ?>
      </td>
    </tr>
    <?php
      // O DETALHE, colado na linha do núcleo. É a mudança inteira: antes ele nascia numa
      // seção no fim da página, e quem clicava perdia de vista a linha que tinha clicado.
      if ($tem_detalhe) { ?>
    <tr class="detalhe-nucleo" data-nuc="<?php echo(h($n['nuc_id'])); ?>"<?php echo($aberto ? '' : ' style="display:none;"'); ?>>
      <td colspan="<?php echo($tem_mutirao ? 7 : 6); ?>" style="padding:0 0 0 24px; background:#f7f7f7;">
        <?php tabela_detalhe($detalhes_nuc[(int)$n['nuc_id']], $tem_mutirao); ?>
      </td>
    </tr>
    <?php } ?>
  <?php } ?>
  <?php if (!count($conf['nucleos'])) { ?>
    <tr><td colspan="<?php echo($tem_mutirao ? 7 : 6); ?>">Nenhum núcleo movimentou esta chamada.</td></tr>
  <?php } else { ?>
    <tr class="active">
      <th>total</th>
      <th class="text-right"><?php echo(h(formata_moeda($conf['total']['pediu']))); ?></th>
      <?php if ($tem_mutirao) { ?><th class="text-right"><?php echo(h(formata_moeda($conf['total']['enviou']))); ?></th><?php } ?>
      <th class="text-right"><?php echo(h(formata_moeda($conf['total']['recebeu']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($conf['total']['distribuiu']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($conf['total']['diferenca']))); ?></th>
      <th><small class="text-muted"><?php
        $partes_tot = array();
        if ($conf['total']['sem_registro'] > 0)   $partes_tot[] = h($conf['total']['sem_registro']) . ' em branco';
        if ($conf['total']['justificativas'] > 0) $partes_tot[] = h($conf['total']['justificativas']) . ' justificada(s)';
        echo(implode(' &middot; ', $partes_tot));
      ?></small></th>
    </tr>
  <?php } ?>
  </tbody>
</table>

<script>
(function () {
  // TUDO SEM RECARREGAR. Os detalhes de todos os núcleos já vieram no HTML, a um custo
  // praticamente instantâneo, então abrir é mostrar o que já está aqui. Quem
  // confere abre e fecha dezenas de vezes enquanto lê, e ida ao servidor a cada clique
  // perderia a rolagem e o lugar da leitura.
  $('tr.linha-nucleo').on('click', function (e) {
      // link dentro da linha continua sendo link, e não abre o detalhe junto
      if ($(e.target).closest('a').length) return;

      var nuc  = $(this).data('nuc');
      var alvo = $('tr.detalhe-nucleo[data-nuc="' + nuc + '"]');
      var vai_abrir = !alvo.is(':visible');

      alvo.toggle(vai_abrir);
      $(this).toggleClass('info', vai_abrir);
      $(this).find('i.seta-nucleo')
             .toggleClass('glyphicon-chevron-right', !vai_abrir)
             .toggleClass('glyphicon-chevron-down',   vai_abrir);
  });

  // O interruptor vale para TODOS os detalhes abertos de uma vez: quem liga "ver os
  // registros" quer a mesma profundidade em qualquer núcleo que abrir depois.
  $('#ver_registros').on('change', function () {
      $('tr.registros').toggle(this.checked);
  });
})();
</script>

<p class="small text-muted">
  No detalhe de um núcleo só aparece o produto que tem algo a dizer: diferença, linha em
  branco, ou justificativa escrita. <strong>Diferença com justificativa</strong> está
  explicada e não precisa de mais nada. <strong>Sem justificativa</strong> é o que vale
  investigar — e se escreve em <a href="entrega_divergencias.php">Divergências</a>.
  <br>Linha em branco num produto que fechou em zero não muda a conta: alguém desistiu e
  outro levou.
</p>

<p class="small text-muted">
  O aviso <strong>sem entrega registrada</strong> conta só as linhas que podem explicar a
  conta: pedido feito, entrega não anotada, num produto que o núcleo confirmou ter recebido.
  Havendo diferença, ela pode ser só isso — não cobre do núcleo antes de conferir. Sem
  diferença, a conta fecha, e aí as causas comuns são <strong>repasse entre cestantes</strong>
  — alguém desiste e outro leva — e <strong>entrega parcial</strong> anotada em outra linha.
  <br>Diferença <strong>positiva</strong>: o núcleo confirmou receber mais do que entregou.
  <strong>Negativa</strong>: entregou sem ter confirmado o recebimento — a conta não fecha
  por falta de registro, não por falta de produto.
</p>

<?php } ?>

<?php footer(); ?>
