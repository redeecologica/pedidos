<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");

  verifica_seguranca();

  // Mesma audiência das outras telas do grupo da Rede. A trava do módulo não passa por
  // verifica_seguranca(): aquela função valida qualquer chamada de PAP_ADM sem olhar o
  // parâmetro (common.inc.php:103-110).
  if (!pode_ver_financas_da_rede())
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // O AJUSTE DAS CONTAS DA REDE mora aqui porque conta da Rede não tem tela de extrato:
  // conta.php é o editor de rótulo e só Administrador o abre. Esta é a tela onde Finanças
  // lê estes saldos e os confere contra o extrato do banco.
  if (request_get("action", "") == ACAO_SALVAR && request_get("aj_form", "") === "1")
  {
      $con_aj = request_get("aj_con", "");
      $con_aj = ((is_string($con_aj) || is_int($con_aj)) && ctype_digit((string)$con_aj)) ? (int)$con_aj : 0;

      // A TRAVA CONFERE DE NOVO AQUI: a tela esconde o formulário, e o POST não.
      if (!$con_aj || !pode_lancar_ajuste($con_aj))
      {
          adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
          redireciona(PAGINAPRINCIPAL);
          exit();
      }

      // A data é lida como a do pagamento: data_digitada() devolve 'Y-m-d' ou null, recusa
      // data impossível (31/02 não vira 03/03) e não traz a hora do relógio. O ajuste
      // fica às 00:00, como o pagamento, e no dia de uma entrega entra na ordem de registro.
      $dt_aj = data_digitada(request_get("aj_dt", ""));
      $valor_aj = request_get("aj_valor", "");
      $valor_aj = (is_string($valor_aj) || is_int($valor_aj) || is_float($valor_aj))
                ? (float)str_replace(',', '.', str_replace('.', '', trim((string)$valor_aj))) : 0;
      $delta_aj = delta_do_ajuste('rede', (string)request_get("aj_sentido", ""), $valor_aj);

      $tra_aj = ($dt_aj && $delta_aj !== null)
              ? lanca_ajuste($con_aj, $dt_aj, $delta_aj,
                             (string)request_get("aj_motivo", ""))
              : null;

      adiciona_mensagem_status($tra_aj ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
          $tra_aj ? "Ajuste lançado."
                  : "Não foi possível lançar o ajuste. Confira a data, o valor e o motivo.");
      redireciona("caixa_rede.php");
      exit();
  }

  // O ANO DO MÊS LEMBRADO entre as abas de finanças quando o endereço não traz ano; a regra (com a do
  // eco do formulário) mora em ano_da_tela().
  $ano = ano_da_tela();

  top();
  abas_financeiras('rede', 'caixa');

  $pos = posicao_da_rede();
  $des = resultado_da_rede($ano);

  $nome_mes = array(1=>'janeiro',2=>'fevereiro',3=>'março',4=>'abril',5=>'maio',6=>'junho',
                    7=>'julho',8=>'agosto',9=>'setembro',10=>'outubro',11=>'novembro',12=>'dezembro');

  escreve_mensagem_status();
?>

<legend>Caixa da Rede</legend>

<?php if ($pos === null) { ?>

  <div class="alert alert-danger">
    <strong>Não foi possível montar a posição da Rede.</strong><br>
    Tente de novo daqui a alguns minutos.
  </div>

<?php } else { ?>

<div class="row">
  <div class="col-sm-6">

    <legend style="font-size:medium;">Onde o dinheiro está</legend>

    <table class="table table-bordered table-condensed">
      <tbody>
      <?php foreach ($pos['caixa']['contas'] as $c) { $pode_aj = pode_lancar_ajuste($c['con_id']); ?>
        <tr>
          <td><?php echo(h($c['nome'])); ?>
            <?php
              // O ajuste da conta da Rede fica na linha dela, e o formulário abre logo
              // abaixo — sem coluna nova, que empurraria o valor para longe do nome.
              if ($pode_aj) { ?>
            <a href="#" class="btn btn-default btn-xs hidden-print"
               onclick="document.getElementById('aj<?php echo(h($c['con_id'])); ?>').style.display='table-row';return false;"
               title="lançar ajuste nesta conta"><i class="glyphicon glyphicon-wrench"></i></a>
            <?php } ?>
          </td>
          <td class="text-right<?php echo($c['em_caixa'] < -0.005 ? ' text-danger' : ''); ?>">
            <?php echo(h(formata_moeda($c['em_caixa']))); ?>
          </td>
        </tr>
        <?php if ($pode_aj) { ?>
        <tr id="aj<?php echo(h($c['con_id'])); ?>" style="display:none;" class="hidden-print">
          <td colspan="2">
            <form method="post" action="caixa_rede.php" class="form-inline">
              <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
              <input type="hidden" name="aj_form" value="1" />
              <input type="hidden" name="aj_con" value="<?php echo(h($c['con_id'])); ?>" />
              <div class="form-group">
                <input type="text" class="form-control input-sm data" name="aj_dt" size="10"
                       value="<?php echo(h(date('d/m/Y'))); ?>" title="data" />
              </div>
              <div class="form-group">
                <select class="form-control input-sm" name="aj_sentido">
                  <option value="entrou">entrou dinheiro</option>
                  <option value="saiu">saiu dinheiro</option>
                </select>
              </div>
              <div class="form-group">
                <input type="text" class="form-control input-sm" name="aj_valor" size="8" placeholder="valor" />
              </div>
              <div class="form-group">
                <input type="text" class="form-control input-sm" name="aj_motivo" size="28" maxlength="200" placeholder="motivo" />
              </div>
              <button class="btn btn-primary btn-sm" type="submit">lançar</button>
            </form>
            <p class="small text-muted" style="margin:6px 0 0;">
              O ajuste é para diferença sem origem conhecida — o que o extrato do banco mostra
              e o sistema não explica. Despesa da Rede que aconteceu se lança em Despesas da
              Rede, e pagamento a produtor, em A Pagar Produtores.
            </p>
          </td>
        </tr>
        <?php } ?>
      <?php } ?>
      <?php if (!count($pos['caixa']['contas'])) { ?>
        <tr><td colspan="2" class="text-muted">Nenhuma conta da Rede cadastrada.</td></tr>
      <?php } ?>
        <tr>
          <?php
            // O dinheiro nos núcleos É da Rede, só está na mão de outra pessoa. Deixá-lo
            // fora daria um total menor do que o que a Rede de fato tem, e é justamente
            // esse pedaço que ninguém conseguia ver somado.
          ?>
          <td>com os núcleos <small class="text-muted">&mdash; da Rede, na mão deles</small></td>
          <td class="text-right"><?php echo(h(formata_moeda($pos['caixa']['nucleos']))); ?></td>
        </tr>
        <tr class="active">
          <th>total em caixa</th>
          <?php
            // Total negativo é alarme, não detalhe: significa que a Rede gastou mais do
            // que tem em mão, e quem lê precisa ver isso antes de qualquer outra coisa.
          ?>
          <th class="text-right<?php echo($pos['caixa']['total'] < -0.005 ? ' text-danger' : ''); ?>">
            <?php echo(h(formata_moeda($pos['caixa']['total']))); ?>
          </th>
        </tr>
      </tbody>
    </table>

    <p class="small text-muted">
      É o único número desta tela que se confere contra extrato bancário: some o que cada
      pessoa tem na conta dela, mais o que está com os núcleos.
      <br>Conta com valor <strong>negativo</strong> pagou mais do que recebeu — adiantou
      dinheiro próprio, e a Rede deve isso a ela.
      <br>O que um núcleo ou um cestante pagou por conta da Rede (o apoio logístico, por
      exemplo) não entra aqui: passa pela conta de passagem e aparece ao lado, em "O que está
      pendurado", enquanto não estiver casado com a despesa da Rede.
    </p>

  </div>
  <div class="col-sm-6">

    <legend style="font-size:medium;">O que está pendurado</legend>

    <?php $p = $pos['pendurado']; ?>
    <table class="table table-bordered table-condensed">
      <tbody>
        <tr>
          <td>
            <a href="cestantes_quadro.php">cestantes devem</a>
            <?php if ($p['cestantes_quantos']) { ?>
            <small class="text-muted">&mdash; <?php echo(h($p['cestantes_quantos'])); ?> pessoa(s)</small>
            <?php } ?>
          </td>
          <td class="text-right"><?php echo(h(formata_moeda($p['cestantes_devem']))); ?></td>
        </tr>
        <?php if ($p['cestantes_credito'] > 0.005) { ?>
        <tr>
          <?php
            // Crédito NÃO se abate do que os outros devem: são pessoas diferentes, e a
            // soma líquida faria parecer que a Rede tem menos a receber do que tem.
          ?>
          <td>cestantes com crédito
            <small class="text-muted">&mdash; <?php echo(h($p['credito_quantos'])); ?> pessoa(s), pagaram adiantado</small>
          </td>
          <td class="text-right"><?php echo(h(formata_moeda($p['cestantes_credito']))); ?></td>
        </tr>
        <?php } ?>
        <tr>
          <td>
            <a href="contas_produtores.php">a pagar a produtores</a>
            <?php if ($p['produtores_quantos']) { ?>
            <small class="text-muted">&mdash; <?php echo(h($p['produtores_quantos'])); ?> produtor(es)</small>
            <?php } ?>
          </td>
          <td class="text-right"><?php echo(h(formata_moeda($p['produtores_a_pagar']))); ?></td>
        </tr>
        <?php if ($p['produtores_adiantado'] > 0.005) { ?>
        <tr>
          <td>pago a produtor além do confirmado
            <small class="text-muted">&mdash; <?php echo(h($p['adiantado_quantos'])); ?>; vale conferir</small>
          </td>
          <td class="text-right text-danger"><?php echo(h(formata_moeda($p['produtores_adiantado']))); ?></td>
        </tr>
        <?php } ?>
        <tr>
          <td>
            <a href="fechamento_chamada.php">estoque guardado</a>
            <small class="text-muted">&mdash; produto pago que ainda não saiu</small>
          </td>
          <td class="text-right"><?php echo(h(formata_moeda($p['estoque']))); ?></td>
        </tr>
        <?php if (abs($p['passagem_a_casar']) > 0.005) {
                $id_pas = (int)$p['passagem_con_id'];
                $pode_aj_pas = $id_pas && pode_lancar_ajuste($id_pas); ?>
        <tr>
          <?php
            // Só aparece quando não está casada. Fora do total em caixa de propósito: ela não
            // é banco, e o total é o que se confere com os extratos. O ajuste dela mora aqui,
            // porque ela saiu da tabela do caixa, onde ficam os das contas de banco.
          ?>
          <td>
            <a href="contas_rede.php?con=<?php echo(h($id_pas)); ?>">a casar na conta de passagem</a>
            <small class="text-muted">&mdash; <?php echo($p['passagem_a_casar'] > 0
              ? 'pago por núcleo ou cestante, falta lançar a despesa da Rede'
              : 'despesa da Rede lançada, falta o registro de quem pagou'); ?></small>
            <?php if ($pode_aj_pas) { ?>
            <a href="#" class="btn btn-default btn-xs hidden-print"
               onclick="document.getElementById('aj<?php echo(h($id_pas)); ?>').style.display='table-row';return false;"
               title="corrigir com ajuste uma sobra que não vai casar"><i class="glyphicon glyphicon-wrench"></i></a>
            <?php } ?>
          </td>
          <td class="text-right"><?php echo(h(formata_moeda($p['passagem_a_casar']))); ?></td>
        </tr>
        <?php if ($pode_aj_pas) { ?>
        <tr id="aj<?php echo(h($id_pas)); ?>" style="display:none;" class="hidden-print">
          <td colspan="2">
            <form method="post" action="caixa_rede.php" class="form-inline">
              <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
              <input type="hidden" name="aj_form" value="1" />
              <input type="hidden" name="aj_con" value="<?php echo(h($id_pas)); ?>" />
              <div class="form-group">
                <input type="text" class="form-control input-sm data" name="aj_dt" size="10"
                       value="<?php echo(h(date('d/m/Y'))); ?>" title="data" />
              </div>
              <div class="form-group">
                <select class="form-control input-sm" name="aj_sentido">
                  <option value="saiu">desce o a casar</option>
                  <option value="entrou">sobe o a casar</option>
                </select>
              </div>
              <div class="form-group">
                <input type="text" class="form-control input-sm" name="aj_valor" size="8" placeholder="valor" />
              </div>
              <div class="form-group">
                <input type="text" class="form-control input-sm" name="aj_motivo" size="28" maxlength="200" placeholder="motivo" />
              </div>
              <button class="btn btn-primary btn-sm" type="submit">lançar</button>
            </form>
            <p class="small text-muted" style="margin:6px 0 0;">
              Ajuste aqui só a sobra que não vai casar — valor digitado errado, pagamento registrado
              em dobro —, com o mesmo valor do lado de quem pagou (no caixa do núcleo ou no extrato
              do cestante). O que falta registrar não é ajuste: lance a despesa da Rede ou, do lado
              de quem pagou, o custo da Rede pago pelo núcleo (no caixa do núcleo) ou o pagamento do
              cestante (em Pagamentos Cestantes).
            </p>
          </td>
        </tr>
        <?php } ?>
        <?php } ?>
      </tbody>
    </table>

    <p class="small text-muted">
      Nada aqui é dinheiro: é o que a Rede tem a receber e o que tem a pagar. Os dois
      lados juntos mostram o giro — quando cestantes devem muito e produtores esperam
      muito ao mesmo tempo, a Rede está financiando os dois com o mesmo dinheiro.
      <br>Cada linha leva à tela que a detalha.
    </p>

  </div>
</div>

<p class="small text-muted">
  <?php
    // A conta de resultado aparece à parte e nomeada, senão alguém a soma ao caixa. Ela é
    // do tipo 'rede' como as outras, e a diferença entre "quanto temos" e "como estamos"
    // não se lê sozinha num número solto.
  ?>
  A <strong>conta de resultado</strong> da Rede está em
  <strong><?php echo(h(formata_moeda($pos['resultado']))); ?></strong>. Ela não é dinheiro
  e por isso fica fora do caixa: acumula o que a Rede absorveu de custo e o que os
  cestantes lhe devem. O desempenho mês a mês, com as despesas, é a próxima parte desta
  tela.
</p>

<legend style="font-size:medium;">Desempenho de <?php echo(h($ano)); ?></legend>

<form class="form-inline hidden-print" method="get" action="caixa_rede.php" style="margin-bottom:10px;">
  <div class="form-group">
    <label for="ano">Ano:&nbsp;</label>
    <select id="ano" name="ano" class="form-control" onchange="this.form.submit();">
      <?php for ($a = (int)date('Y') + 1; $a >= 2024; $a--) { ?>
      <option value="<?php echo(h($a)); ?>"<?php echo($a === $ano ? ' selected' : ''); ?>><?php echo(h($a)); ?></option>
      <?php } ?>
    </select>
  </div>
</form>

<?php if ($des === null) { ?>
  <div class="alert alert-danger">Não foi possível montar o desempenho do ano.</div>
<?php } else { ?>

<div class="tabela-rolante">
<table class="table table-bordered table-condensed table-striped">
  <thead>
    <tr>
      <th rowspan="2">Mês</th>
      <th colspan="6" class="text-center">O que a Rede gerou de próprio</th>
      <th colspan="2" class="text-center">O que custou</th>
      <th rowspan="2" class="text-right">Resultado</th>
    </tr>
    <tr>
      <th class="text-right">Associação</th>
      <th class="text-right">Taxa</th>
      <th class="text-right" title="acréscimo de cada núcleo sobre a taxa da chamada">Taxa dos núcleos</th>
      <th class="text-right">Margem</th>
      <th class="text-right" title="receitas lançadas nos caixas dos núcleos">Outras</th>
      <th class="text-right" title="rendimento e outras receitas lançadas nas contas da Rede">Receitas da Rede</th>
      <th class="text-right">Nos núcleos</th>
      <th class="text-right">Da Rede</th>
    </tr>
  </thead>
  <tbody>
  <?php
    $algum = false;
    $pulados_corte = 0;
    $leg_prov = marca_provisoria()['legenda'];   // correção na avaliação: o texto muda com o prazo
    $tem_prov = false;
    foreach ($des['meses'] as $m => $x) {
        // MÊS ANTES DO CORTE não vira linha, e é contado à parte: ali a receita existe e
        // o custo não, porque o razão ainda não tinha começado. Mostrá-lo daria um mês
        // lucrativo por falta de dado.
        if ($x['antes_do_corte']) { $pulados_corte++; continue; }
        // mês sem nada não vira linha: doze linhas zeradas escondem as que têm número
        if (abs($x['receita']) < 0.005 && abs($x['custo']) < 0.005) continue;
        $algum = true;
  ?>
    <tr>
      <td><?php echo(h($nome_mes[$m])); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($x['associacao']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($x['taxa']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($x['taxa_nucleos']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($x['margem_nao_associado'] + $x['margem_produto']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($x['outras']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($x['receitas_rede']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($x['despesas_nucleos']))); ?><?php if (!empty($x['provisorio_nucleos'])) { $tem_prov = true; ?><sup title="<?php echo(h($leg_prov)); ?>">*</sup><?php } ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($x['despesas_rede']))); ?><?php if (!empty($x['provisorio_rede'])) { $tem_prov = true; ?><sup title="<?php echo(h($leg_prov)); ?>">*</sup><?php } ?></td>
      <?php
        // TOM. Mês no vermelho não é acusação — a Rede opera perto do equilíbrio de
        // propósito. O número colorido diz o que precisa dizer sem levantar a voz, como
        // no equilíbrio do núcleo.
      ?>
      <td class="text-right"><strong class="<?php echo($x['resultado'] < -0.005 ? 'text-danger' : ($x['resultado'] > 0.005 ? 'text-success' : '')); ?>">
        <?php echo(h(formata_moeda($x['resultado']))); ?>
      </strong></td>
    </tr>
  <?php }
    if (!$algum) { ?>
    <tr><td colspan="10" class="text-muted">
      <?php if ($pulados_corte >= 12) { ?>
        Todo o ano de <?php echo(h($ano)); ?> é anterior ao início da contabilidade
        (<?php echo(h(date('m/Y', strtotime($des['corte'])))); ?>), e por isso não há
        desempenho a mostrar.
      <?php } else { ?>
        Nada registrado em <?php echo(h($ano)); ?>.
      <?php } ?>
    </td></tr>
  <?php } else { $a = $des['ano_total']; ?>
    <tr class="active">
      <th>o ano</th>
      <th class="text-right"><?php echo(h(formata_moeda($a['associacao']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($a['taxa']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($a['taxa_nucleos']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($a['margem_nao_associado'] + $a['margem_produto']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($a['outras']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($a['receitas_rede']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($a['despesas_nucleos']))); ?><?php if (!empty($des['provisorio_ano']['nucleos'])) { ?><sup title="<?php echo(h($leg_prov)); ?>">*</sup><?php } ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($a['despesas_rede']))); ?><?php if (!empty($des['provisorio_ano']['rede'])) { ?><sup title="<?php echo(h($leg_prov)); ?>">*</sup><?php } ?></th>
      <th class="text-right"><strong class="<?php echo($a['resultado'] < -0.005 ? 'text-danger' : ($a['resultado'] > 0.005 ? 'text-success' : '')); ?>">
        <?php echo(h(formata_moeda($a['resultado']))); ?>
      </strong></th>
    </tr>
  <?php } ?>
  </tbody>
</table>
</div>
<?php if (!empty($tem_prov) || !empty($des['provisorio_ano']['nucleos']) || !empty($des['provisorio_ano']['rede'])) { ?>
<p class="small text-muted">* <?php echo(h(marca_provisoria()['legenda'])); ?></p>
<?php } ?>

<p class="small text-muted">
  <strong>Esta receita não é dinheiro novo.</strong> É a mesma associação, taxa e margem
  que aparece no equilíbrio de cada núcleo — aqui somada, ali repartida. Somar as duas
  telas faria a Rede parecer arrecadar o dobro.
  <br><strong>O rateio não entra no custo</strong>, e é de propósito: ele move custo da
  Rede para os núcleos no papel e não muda um centavo do total. Contá-lo aqui somaria o
  mesmo gasto duas vezes. O que entra é a despesa da Rede inteira, antes de repartir, mais
  o que os núcleos gastaram do caixa deles.
  <?php if ($pulados_corte > 0 && $pulados_corte < 12) { ?>
  <br><strong><?php echo(h($pulados_corte)); ?> mês(es) deste ano ficaram de fora</strong>:
  são anteriores a <?php echo(h(date('m/Y', strtotime($des['corte'])))); ?>, quando a
  contabilidade começou. Neles a receita existe — sai dos pedidos, que são de sempre — mas
  o custo não, porque o razão ainda não estava em uso. Mostrá-los daria meses lucrativos
  por falta de dado.
  <?php } ?>
  <br><strong>Pago pelo fundo de reserva</strong> no ano:
  <strong><?php echo(h(formata_moeda($des['ano_total']['pago_pelo_fundo']))); ?></strong> —
  despesas da Rede lançadas sem rateio, que nenhum núcleo paga.
  <br><strong>Sobrou com a Rede</strong> no ano:
  <strong><?php echo(h(formata_moeda(round($des['ano_total']['sobra'] - $des['ano_total']['pago_pelo_fundo'], 2)))); ?></strong> —
  a parte das despesas rateadas que não foi carimbada em núcleo nenhum. Junto com o que o fundo de reserva pagou, com as
  <strong>receitas da Rede</strong> (rendimento das contas da Rede, que ficam com ela e não vão para
  os núcleos) e com o <strong>fundo de reserva</strong> que os núcleos separam (2 dos 5% da taxa, que
  no equilíbrio de cada núcleo não pagam o mês), é a distância entre este resultado e a soma dos
  resultados dos núcleos: este resultado é a soma dos núcleos, mais o fundo de reserva, menos o que ele pagou,
  menos a sobra, mais as receitas da Rede. Centavos aqui são a sobra da divisão; um valor alto quer dizer que
  algum rateio ficou incompleto.
</p>

<?php } ?>

<?php } ?>

<?php footer(); ?>
