<?php
// O DESENHO DO CAIXA DA REDE (12/12/2026, as abas do Saldo): o mesmo para a tela de Finanças (caixa_rede.php) e para a aba
// do Saldo (saldo_caixa_rede.php), para quem lê pelo Saldo não ter como ver número diferente do de Finanças. Quem chama
// cuida da porta, da barra e da legenda, e calcula os números: $pos de posicao_da_rede(), $des de resultado_da_rede($ano),
// cada um null quando a consulta não roda.


// Do quadro "Onde o dinheiro está" ao script do fim: o que caixa_rede.php desenhava abaixo da legenda, movido como estava.
function desenha_caixa_da_rede($pos, $des, $ano, $modo = 'financas')
{
	$nome_mes = array(1=>'janeiro',2=>'fevereiro',3=>'março',4=>'abril',5=>'maio',6=>'junho',
	                  7=>'julho',8=>'agosto',9=>'setembro',10=>'outubro',11=>'novembro',12=>'dezembro');

	// O MODO DO CESTANTE (a aba do Saldo) só tira: os links para telas de Finanças viram texto, a instrução do ajuste de
	// contabilidade sai, e o ano vai do corrente ao do corte, com o formulário voltando à aba. Número nenhum muda.
	// O modo de Finanças sai byte a byte como antes. Por isso as linhas que terminam numa marca do PHP imprimem a
	// própria quebra ("\n"): o PHP come a quebra que vem logo depois da marca que fecha o código.
	$cestante = ($modo === 'cestante');
	$anos     = $cestante ? anos_das_abas_do_saldo() : range((int)date('Y') + 1, 2024);
	$link_ou_texto = function ($href, $texto_html) use ($cestante) {
		return $cestante ? $texto_html : '<a href="' . h($href) . '">' . $texto_html . '</a>';
	};
?>
<style>
  /* as sublinhas "por núcleo": recuadas e um tom abaixo da linha que as abre */
  .sub-linha td { font-size: 90%; }
  .sub-linha td:first-child { padding-left: 24px; }
  .alterna-sub { padding: 0 4px; vertical-align: baseline; }
  /* enquanto o ano novo carrega, o desempenho do anterior esmaece e não responde ao clique */
  #cx-desempenho.cx-esmaecido { opacity: .35; pointer-events: none; transition: opacity .15s; }
  .cx-gira { display: inline-block; animation: cx-gira 1s linear infinite; }
  @keyframes cx-gira { to { transform: rotate(360deg); } }
  @media (prefers-reduced-motion: reduce) { .cx-gira { animation: none; } #cx-desempenho.cx-esmaecido { transition: none; } }
</style>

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
      <?php foreach ($pos['caixa']['contas'] as $c) { ?>
        <tr>
          <td><?php echo(h($c['nome'])); ?></td>
          <td class="text-right<?php echo($c['em_caixa'] < -0.005 ? ' text-danger' : ''); ?>">
            <?php echo(h(formata_moeda($c['em_caixa']))); ?>
          </td>
        </tr>
      <?php } ?>
      <?php if (!count($pos['caixa']['contas'])) { ?>
        <tr><td colspan="2" class="text-muted">Nenhuma conta da Rede cadastrada.</td></tr>
      <?php } ?>
        <?php
          // O dinheiro nos núcleos É da Rede, só está na mão de outra pessoa. Deixá-lo
          // fora daria um total menor do que o que a Rede de fato tem, e é justamente
          // esse pedaço que ninguém conseguia ver somado.
          //
          // POR NÚCLEO, AQUI MESMO (05/12/2026): o total abre em sublinhas, uma por núcleo com
          // dinheiro em caixa (negativo em vermelho: o núcleo gastou mais do que recebeu). Os
          // zerados vão numa linha só, pelo nome — some da lista e pareceria esquecido.
          $cx_com = array(); $cx_zero = array();
          foreach ($pos['caixa']['por_nucleo'] as $n) { if (abs($n['valor']) < 0.005) $cx_zero[] = $n['nome']; else $cx_com[] = $n; }
        ?>
        <tr>
          <td>com os núcleos <small class="text-muted">&mdash; da Rede, no caixa deles</small>
            <?php if (count($pos['caixa']['por_nucleo'])) { ?>
            <button type="button" class="btn btn-link btn-xs hidden-print alterna-sub" data-sub="sub-caixa-nucleos"
                    aria-expanded="false" title="mostrar o que está com cada núcleo"><i class="glyphicon glyphicon-chevron-down"></i> por núcleo</button>
            <?php } ?>
          </td>
          <td class="text-right" data-total-de="sub-caixa-nucleos" data-total="<?php echo(h(sprintf('%.2f', $pos['caixa']['nucleos']))); ?>"><?php echo(h(formata_moeda($pos['caixa']['nucleos']))); ?></td>
        </tr>
        <?php foreach ($cx_com as $n) { ?>
        <tr class="sub-caixa-nucleos sub-linha" style="display:none;">
          <td><?php echo(h($n['nome'])); ?></td>
          <td class="text-right<?php echo($n['valor'] < -0.005 ? ' text-danger' : ''); ?>" data-valor="<?php echo(h(sprintf('%.2f', $n['valor']))); ?>"><?php echo(h(formata_moeda($n['valor']))); ?></td>
        </tr>
        <?php } ?>
        <?php if (count($cx_zero)) { ?>
        <tr class="sub-caixa-nucleos sub-linha" style="display:none;">
          <td colspan="2" class="text-muted">com 0,00: <?php echo(h(implode(', ', $cx_zero))); ?></td>
        </tr>
        <?php } ?>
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
<?php if (!$cestante) { ?>
      <br>Diferença com o banco que o sistema não explica se corrige com o <strong>ajuste de
      contabilidade</strong>, em <a href="contas_rede.php">Contas da Rede</a>, ao lado do extrato da conta.
<?php } ?>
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
        <?php
          // POR NÚCLEO, AQUI MESMO (05/12/2026), no lugar do link para o Quadro de Cestantes, que
          // mostra entregas e não dívida: o subtotal de cada núcleo, pelo núcleo do cadastro de quem
          // deve, e quantas pessoas. Quem está sem núcleo no cadastro aparece como "sem núcleo".
        ?>
        <tr>
          <td>
            cestantes com débito
            <?php if ($p['cestantes_quantos']) { ?>
            <small class="text-muted">&mdash; <?php echo(h($p['cestantes_quantos'])); ?> pessoa(s)</small>
            <?php } ?>
            <?php if (count($p['devem_por_nucleo'])) { ?>
            <button type="button" class="btn btn-link btn-xs hidden-print alterna-sub" data-sub="sub-devem-nucleos"
                    aria-expanded="false" title="mostrar quanto devem os cestantes de cada núcleo"><i class="glyphicon glyphicon-chevron-down"></i> por núcleo</button>
            <?php } ?>
          </td>
          <td class="text-right" data-total-de="sub-devem-nucleos" data-total="<?php echo(h(sprintf('%.2f', $p['cestantes_devem']))); ?>"><?php echo(h(formata_moeda($p['cestantes_devem']))); ?></td>
        </tr>
        <?php foreach ($p['devem_por_nucleo'] as $n) { ?>
        <tr class="sub-devem-nucleos sub-linha" style="display:none;">
          <td><?php echo(h($n['nome'])); ?> <small class="text-muted">&mdash; <?php echo(h($n['quantos'])); ?> pessoa(s)</small></td>
          <td class="text-right" data-valor="<?php echo(h(sprintf('%.2f', $n['valor']))); ?>"><?php echo(h(formata_moeda($n['valor']))); ?></td>
        </tr>
        <?php } ?>
        <?php if ($p['cestantes_credito'] > 0.005) { ?>
        <tr>
          <?php
            // Crédito NÃO se abate do que os outros devem: são pessoas diferentes, e a
            // soma líquida faria parecer que a Rede tem menos a receber do que tem.
            // O SALDO DE CADA UM É O DA TELA SALDO (12/12/2026): conta também a entrega de chamada ainda não
            // fechada. Só pelo razão, quem pagou a entrega antes do fechamento aparecia aqui com crédito.
          ?>
          <td>cestantes com crédito
            <small class="text-muted">&mdash; <?php echo(h($p['credito_quantos'])); ?> pessoa(s)</small>
            <?php if (count($p['credito_por_nucleo'])) { ?>
            <button type="button" class="btn btn-link btn-xs hidden-print alterna-sub" data-sub="sub-credito-nucleos"
                    aria-expanded="false" title="mostrar o crédito dos cestantes de cada núcleo"><i class="glyphicon glyphicon-chevron-down"></i> por núcleo</button>
            <?php } ?>
          </td>
          <td class="text-right" data-total-de="sub-credito-nucleos" data-total="<?php echo(h(sprintf('%.2f', $p['cestantes_credito']))); ?>"><?php echo(h(formata_moeda($p['cestantes_credito']))); ?></td>
        </tr>
        <?php foreach ($p['credito_por_nucleo'] as $n) { ?>
        <tr class="sub-credito-nucleos sub-linha" style="display:none;">
          <td><?php echo(h($n['nome'])); ?> <small class="text-muted">&mdash; <?php echo(h($n['quantos'])); ?> pessoa(s)</small></td>
          <td class="text-right" data-valor="<?php echo(h(sprintf('%.2f', $n['valor']))); ?>"><?php echo(h(formata_moeda($n['valor']))); ?></td>
        </tr>
        <?php } ?>
        <?php } ?>
        <?php
          // POR PRODUTOR, AQUI MESMO (05/12/2026): quanto a Rede deve a cada um, o mesmo saldo do A Pagar
          // Produtores (o acumulado, com a abertura). O nome leva ao extrato do produtor; a linha continua
          // levando à tela inteira.
        ?>
        <tr>
          <td>
            <?php echo($link_ou_texto('contas_produtores.php', 'a pagar a produtores') . "\n"); ?>
            <?php if ($p['produtores_quantos']) { ?>
            <small class="text-muted">&mdash; <?php echo(h($p['produtores_quantos'])); ?> produtor(es)</small>
            <?php } ?>
            <?php if (count($p['a_pagar_por_produtor'])) { ?>
            <button type="button" class="btn btn-link btn-xs hidden-print alterna-sub" data-sub="sub-a-pagar-produtores"
                    aria-expanded="false" title="mostrar quanto a Rede deve a cada produtor"><i class="glyphicon glyphicon-chevron-down"></i> por produtor</button>
            <?php } ?>
          </td>
          <td class="text-right" data-total-de="sub-a-pagar-produtores" data-total="<?php echo(h(sprintf('%.2f', $p['produtores_a_pagar']))); ?>"><?php echo(h(formata_moeda($p['produtores_a_pagar']))); ?></td>
        </tr>
        <?php foreach ($p['a_pagar_por_produtor'] as $x) { ?>
        <tr class="sub-a-pagar-produtores sub-linha" style="display:none;">
          <td><?php echo($link_ou_texto('conta_produtor.php?forn_id=' . $x['forn_id'], h($x['nome']))); ?></td>
          <td class="text-right" data-valor="<?php echo(h(sprintf('%.2f', $x['valor']))); ?>"><?php echo(h(formata_moeda($x['valor']))); ?></td>
        </tr>
        <?php } ?>
        <?php if ($p['produtores_adiantado'] > 0.005) { ?>
        <?php
          // O QUE A REDE PAGOU A PRODUTOR ALÉM DO CONFIRMADO (05/12/2026): sem vermelho e sem sinal, como as
          // outras linhas deste quadro, e com o rótulo curto, em paralelo com o "a pagar a produtores" logo
          // acima, para caber numa linha. Abre por produtor como o a pagar.
        ?>
        <tr>
          <td>pago a mais a produtores
            <small class="text-muted">&mdash; <?php echo(h($p['adiantado_quantos'])); ?> produtor(es)</small>
            <?php if (count($p['adiantado_por_produtor'])) { ?>
            <button type="button" class="btn btn-link btn-xs hidden-print alterna-sub" data-sub="sub-adiantado-produtores"
                    aria-expanded="false" title="mostrar quanto a Rede pagou a mais a cada produtor"><i class="glyphicon glyphicon-chevron-down"></i> por produtor</button>
            <?php } ?>
          </td>
          <td class="text-right" data-total-de="sub-adiantado-produtores" data-total="<?php echo(h(sprintf('%.2f', $p['produtores_adiantado']))); ?>"><?php echo(h(formata_moeda($p['produtores_adiantado']))); ?></td>
        </tr>
        <?php foreach ($p['adiantado_por_produtor'] as $x) { ?>
        <tr class="sub-adiantado-produtores sub-linha" style="display:none;">
          <td><?php echo($link_ou_texto('conta_produtor.php?forn_id=' . $x['forn_id'], h($x['nome']))); ?></td>
          <td class="text-right" data-valor="<?php echo(h(sprintf('%.2f', $x['valor']))); ?>"><?php echo(h(formata_moeda($x['valor']))); ?></td>
        </tr>
        <?php } ?>
        <?php } ?>
        <tr>
          <td>
            <?php echo($link_ou_texto('fechamento_chamada.php', 'estoque guardado') . "\n"); ?>
            <small class="text-muted">&mdash; produto pago que ainda não saiu</small>
          </td>
          <td class="text-right"><?php echo(h(formata_moeda($p['estoque']))); ?></td>
        </tr>
        <?php if (abs($p['passagem_a_casar']) > 0.005) { $id_pas = (int)$p['passagem_con_id']; ?>
        <tr>
          <?php
            // Só aparece quando não está casada. Fora do total em caixa de propósito: ela não
            // é banco, e o total é o que se confere com os extratos. A sobra que não vai casar se
            // corrige com o ajuste de contabilidade, em Contas da Rede, aberta pelo link.
            // O VALOR SEM SINAL (05/12/2026): era a única linha negativa do quadro, e confundia. Para
            // que lado está, a frase ao lado diz; o sinal continua no saldo de Contas da Rede.
          ?>
          <td>
            <?php echo($link_ou_texto('contas_rede.php?con=' . $id_pas, 'a casar na conta de passagem') . "\n"); ?>
            <small class="text-muted">&mdash; <?php echo($p['passagem_a_casar'] > 0
              ? 'pago por núcleo ou cestante, falta lançar a despesa da Rede'
              : 'despesa da Rede lançada, falta o registro de quem pagou'); ?></small>
          </td>
          <td class="text-right"><?php echo(h(formata_moeda(abs($p['passagem_a_casar'])))); ?></td>
        </tr>
        <?php } ?>
      </tbody>
    </table>

    <p class="small text-muted">
      Nada aqui é dinheiro: é o que a Rede tem a receber e o que tem a pagar. Os dois
      lados juntos mostram o giro — quando os cestantes têm muito débito e os produtores
      esperam muito ao mesmo tempo, a Rede está financiando os dois com o mesmo dinheiro.
      <br>O saldo de cada cestante é o mesmo que ele vê na tela Saldo: conta também as entregas das chamadas que ainda não foram fechadas.
<?php if ($cestante) { ?>
      <br>"Por núcleo" e "por produtor" abrem o total ali mesmo.
<?php } else { ?>
      <br>As linhas com link levam à tela que as detalha; "por núcleo" e "por produtor" abrem o total ali mesmo.
<?php } ?>
    </p>

  </div>
</div>

<?php
  // O SALDO DA CONTA DE RESULTADO SAIU DA TELA (05/12/2026): só confundia. Ela é a contrapartida
  // técnica do razão — o que foi cobrado dos cestantes, menos as despesas da Rede, mais o estoque —,
  // sem o custo dos produtos, que fica nas contas deles e no A Pagar; não é dinheiro nem resultado.
  // O resultado de verdade, receita menos custo mês a mês, é o Desempenho, logo abaixo.
?>
<legend style="font-size:medium;">Desempenho de <?php echo(h($ano)); ?></legend>

<form id="cx-periodo" class="form-inline hidden-print" method="get" action="<?php echo($cestante ? 'saldo_caixa_rede.php' : 'caixa_rede.php'); ?>" style="margin-bottom:10px;"
      autocomplete="off" data-ano="<?php echo(h($ano)); ?>">
  <div class="form-group">
    <label for="ano">Ano:&nbsp;</label>
    <select id="ano" name="ano" class="form-control">
      <?php foreach ($anos as $a) { ?>
      <option value="<?php echo(h($a)); ?>"<?php echo($a === $ano ? ' selected' : ''); ?>><?php echo(h($a)); ?></option>
      <?php } ?>
    </select>
  </div>
</form>
<p id="cx-carregando" class="text-info hidden-print" style="display: none; margin: 0 0 10px;" role="status" aria-live="polite">
  <i class="glyphicon glyphicon-refresh cx-gira"></i> <span class="cx-texto">carregando…</span>
</p>
<?php
  // O DESEMPENHO DO ANO NOVO LEVA ALGUNS SEGUNDOS (05/12/2026), e até ele chegar a tabela velha continua na
  // tela com o seletor já no ano novo. Como em A Pagar Produtores: o aviso diz o que está vindo, e o
  // desempenho do ano anterior esmaece e para de responder ao clique (o script no fim da página).
?>
<div id="cx-desempenho">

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

</div>

<?php } ?>

<script>
  // "por núcleo" e "por produtor": abre e fecha as sublinhas da linha, e o botão diz o estado
  // (aria-expanded e a seta).
  $(function () {
    $('.alterna-sub').on('click', function () {
      var b = $(this), abre = b.attr('aria-expanded') !== 'true';
      $('.' + b.data('sub')).toggle(abre);
      b.attr('aria-expanded', abre ? 'true' : 'false');
      b.find('.glyphicon').toggleClass('glyphicon-chevron-down', !abre).toggleClass('glyphicon-chevron-up', abre);
    });
  });

  // TROCAR O ANO RECARREGA A PÁGINA, e o desempenho leva alguns segundos: o aviso diz qual ano está
  // vindo, e o do ano anterior esmaece. Ao voltar pelo navegador, a página pode vir da memória com o
  // aviso aceso e o seletor no ano escolhido: o pageshow (que roda também na carga normal) apaga o
  // aviso e devolve o seletor ao ano que a tela mostra. Mesmo jeito de A Pagar Produtores.
  (function () {
    var form = document.getElementById('cx-periodo');
    var aviso = document.getElementById('cx-carregando');
    var conteudo = document.getElementById('cx-desempenho');
    if (!form || !aviso) return;
    var ano = form.elements['ano'];
    ano.addEventListener('change', function () {
      aviso.querySelector('.cx-texto').textContent = 'carregando ' + ano.options[ano.selectedIndex].text + '…';
      aviso.style.display = '';
      if (conteudo) conteudo.classList.add('cx-esmaecido');
      form.submit();
    });
    window.addEventListener('pageshow', function () {
      aviso.style.display = 'none';
      if (conteudo) conteudo.classList.remove('cx-esmaecido');
      ano.value = form.getAttribute('data-ano');
    });
  })();
</script>
<?php
}


// A ABA CAIXA DA REDE DO SALDO LÊ UMA CÓPIA DE NO MÁXIMO 10 MINUTOS (13/12/2026). A conta (a posição da Rede e o desempenho
// do ano) é pesada, e fica mais lenta quanto mais gente a pede ao mesmo tempo; cada página segura uma conexão com o banco
// enquanto roda, então uma rajada de aberturas pode esgotar as conexões do site, e conexão recusada leva toda página a
// bd_fora.php. Com a cópia, uma rajada custa uma conta só. A tela de Finanças não passa por aqui: segue ao vivo.
//
// A cópia mora no banco (telas_em_cache), e não em arquivo: no servidor, trava de arquivo não é confiável, e o diretório
// temporário de quem serve as páginas não é provadamente o mesmo para todos. Uma conexão de cada vez recalcula, pela trava
// do MySQL sem espera; quem perde a trava não calcula nem espera: serve a cópia que houver, mesmo vencida, ou "calculando"
// quando não há nenhuma.
if (!defined('CAIXA_DO_SALDO_VALIDADE')) define('CAIXA_DO_SALDO_VALIDADE', 600);

// O nome da trava de um ano. As travas do MySQL valem para o servidor inteiro, e ele é compartilhado: o nome leva o banco.
function trava_do_caixa_em_cache($ano)
{
	return substr((string)DB_NAME, 0, 32) . '.caixa_rede.' . (int)$ano;
}

// A cópia guardada de uma chave: array('valor' => array, 'em' => int); false quando não há, ou quando não se lê; null
// quando a tabela não respondeu (a migração não rodou, banco com problema).
function copia_da_tela($chave)
{
	$res = executa_sql("SELECT tec_valor, tec_em FROM telas_em_cache WHERE tec_chave = " . prep_para_bd($chave));
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$row) return false;
	$valor = json_decode((string)$row['tec_valor'], true);
	if (!is_array($valor)) return false;
	return array('valor' => $valor, 'em' => (int)$row['tec_em']);
}

// Guarda (ou troca) a cópia de uma chave. JSON com os escapes padrão, que é ASCII (o banco é utf8mb3), e com o ".0" dos
// números redondos, para os tipos voltarem iguais. Devolve se gravou; quando não grava, deixa no log de erros o motivo — sem
// registro, uma cópia que nunca se guarda passaria despercebida, com uma conexão recalculando sem parar.
function guarda_copia_da_tela($chave, $valor, $em)
{
	global $conn_link;
	$json = json_encode($valor, JSON_PRESERVE_ZERO_FRACTION);
	if ($json === false)
	{
		error_log("pedidos: a cópia de '$chave' não virou JSON e não foi guardada: " . json_last_error_msg());
		return false;
	}
	$ok = executa_sql("INSERT INTO telas_em_cache (tec_chave, tec_valor, tec_em) VALUES (" . prep_para_bd($chave) . ", "
	    . prep_para_bd($json) . ", " . (int)$em . ") ON DUPLICATE KEY UPDATE tec_valor = VALUES(tec_valor), tec_em = VALUES(tec_em)");
	if (!$ok) error_log("pedidos: a cópia de '$chave' não foi guardada em telas_em_cache: " . mysqli_error($conn_link));
	return (bool)$ok;
}

// A trava do MySQL de um ano, sem espera: '1' pegou, '0' outra conexão está com ela, null a consulta não respondeu.
function pega_trava_do_caixa($nome_sql)
{
	$res = executa_sql("SELECT GET_LOCK($nome_sql, 0)");
	$t = $res ? mysqli_fetch_array($res, MYSQLI_NUM) : null;
	return ($t && $t[0] !== null) ? (string)$t[0] : null;
}

// A posição da Rede e o desempenho do ano para a aba do cestante. $o é para a suíte: 'calcula' (recebe o ano, devolve
// array('pos', 'des')), 'trava' (recebe o nome da trava e devolve '1', '0' ou null), 'agora' (segundos) e 'validade'.
//
// CONTRATO: array('pos', 'des', 'em', 'origem'), com origem
//   'copia'      servida da tabela; pode estar vencida quando outra conexão recalcula, quando a conta nova falhou ou quando
//                a trava não respondeu;
//   'calculo'    calculada agora e guardada (ou, se a conta falhou sem cópia para servir, pos e des null);
//   'calculando' sem cópia e outra conexão calculando: pos, des e em null — a tela pede para recarregar;
//   'ao_vivo'    a tabela não respondeu: quem ganhou a trava calculou agora, sem guardar (e deixou registro);
//   'erro'       a trava não respondeu e não havia cópia: nada foi calculado, pos e des null (e ficou registro).
// A TRAVA MANDA SEMPRE: nem a tabela fora do ar faz duas conexões calcularem juntas, porque é justamente a rajada de contas
// que derruba o site. Sem trava (a consulta dela falhou), ninguém calcula: o banco já está com problema.
function caixa_da_rede_em_cache($ano, $o = array())
{
	$ano      = (int)$ano;
	$agora    = isset($o['agora']) ? (int)$o['agora'] : time();
	$validade = isset($o['validade']) ? (int)$o['validade'] : CAIXA_DO_SALDO_VALIDADE;
	$calcula  = isset($o['calcula']) ? $o['calcula']
	          : function ($a) { return array('pos' => posicao_da_rede(), 'des' => resultado_da_rede($a)); };
	$pega     = isset($o['trava']) ? $o['trava'] : 'pega_trava_do_caixa';
	$chave    = 'caixa_rede_' . $ano;
	$trava    = prep_para_bd(trava_do_caixa_em_cache($ano));

	// a cópia só vale com as duas partes; o resto conta como não lida (false); null = a tabela não respondeu
	$le = function () use ($chave) {
		$c = copia_da_tela($chave);
		if (is_array($c) && !(array_key_exists('pos', $c['valor']) && array_key_exists('des', $c['valor']))) return false;
		return $c;
	};
	$serve  = function ($c) { return array('pos' => $c['valor']['pos'], 'des' => $c['valor']['des'], 'em' => $c['em'], 'origem' => 'copia'); };
	$fresca = function ($c) use ($agora, $validade) { return is_array($c) && $agora - $c['em'] < $validade; };
	$nada   = function ($origem) { return array('pos' => null, 'des' => null, 'em' => null, 'origem' => $origem); };

	$copia      = $le();
	$sem_tabela = ($copia === null);
	if ($fresca($copia)) return $serve($copia);

	$t = $pega($trava);
	if ($t === null)
	{
		error_log("pedidos: a trava da cópia do Caixa da Rede ($ano) não respondeu" . ($sem_tabela ? ", nem a tabela telas_em_cache" : "")
		        . "; ninguém calcula agora");
		return is_array($copia) ? $serve($copia) : $nada('erro');
	}
	if ($t !== '1') return is_array($copia) ? $serve($copia) : $nada('calculando');

	try {
		// outra conexão pode ter acabado de guardar uma cópia nova
		if (!$sem_tabela)
		{
			$de_novo = $le();
			if ($fresca($de_novo)) return $serve($de_novo);
		}

		$v   = $calcula($ano);
		$pos = (is_array($v) && isset($v['pos'])) ? $v['pos'] : null;
		$des = (is_array($v) && isset($v['des'])) ? $v['des'] : null;
		if ($pos !== null && $des !== null)
		{
			if ($sem_tabela)
			{
				error_log("pedidos: a tabela telas_em_cache não respondeu; o Caixa da Rede ($ano) foi calculado ao vivo, sem cópia");
				return array('pos' => $pos, 'des' => $des, 'em' => $agora, 'origem' => 'ao_vivo');
			}
			guarda_copia_da_tela($chave, array('pos' => $pos, 'des' => $des), $agora);
			return array('pos' => $pos, 'des' => $des, 'em' => $agora, 'origem' => 'calculo');
		}
		// a conta falhou: falha não vira cópia, e a velha continua servindo
		return is_array($copia) ? $serve($copia)
		     : array('pos' => $pos, 'des' => $des, 'em' => $agora, 'origem' => $sem_tabela ? 'ao_vivo' : 'calculo');
	} finally {
		executa_sql("SELECT RELEASE_LOCK($trava)");
	}
}
