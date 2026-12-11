<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");

  verifica_seguranca();

  // Mesma regra de escopo do caixa e do fluxo, e pela mesma função: a spec exige o
  // núcleo IMPOSTO e não sugerido, e três cópias dela divergiriam.
  $manda_em_todos = alcanca_todo_nucleo();
  $nuc_id = nucleo_do_caixa_em_foco(request_get("nuc_id", ""));

  if ($nuc_id === "")
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  $res_nuc = executa_sql("SELECT nuc_nome_curto FROM nucleos WHERE nuc_id = " . prep_para_bd($nuc_id));
  $nucleo  = $res_nuc ? mysqli_fetch_array($res_nuc, MYSQLI_ASSOC) : null;

  if (!$nucleo)
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Núcleo não encontrado.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // SEM MÊS NEM ANO NO ENDEREÇO, vale o mês lembrado entre as abas (como a chamada em Entregas); sem
  // ele, o corrente. O que vem no endereço manda, e só a escolha diferente do padrão vira o lembrado
  // (o formulário reenvia mês e ano em todo envio). A regra mora em mes_e_ano_da_tela().
  list($mes, $ano) = mes_e_ano_da_tela();

  top();
  abas_financeiras('nucleo', 'resultado');

  $r          = resultado_do_nucleo($nuc_id, $ano, $mes);
  $categorias = categorias_de_despesa();
  $quota      = null;
  $quotas     = quotas_de_rateio();
  if (is_array($quotas) && isset($quotas[$nuc_id])) $quota = $quotas[$nuc_id];

  $nome_mes = array(1=>'janeiro',2=>'fevereiro',3=>'março',4=>'abril',5=>'maio',6=>'junho',
                    7=>'julho',8=>'agosto',9=>'setembro',10=>'outubro',11=>'novembro',12=>'dezembro');

  escreve_mensagem_status();
?>

<legend>Equilíbrio do núcleo <?php echo(h($nucleo['nuc_nome_curto'])); ?></legend>

<form class="form-inline hidden-print" method="get" action="equilibrio.php">
  <?php if ($manda_em_todos) { ?>
  <div class="form-group">
    <label for="nuc_id">Núcleo:&nbsp;</label>
    <select id="nuc_id" name="nuc_id" class="form-control" onchange="this.form.submit();">
      <?php foreach ((array)nucleos_com_caixa() as $id_nuc => $nome_nuc) { ?>
      <option value="<?php echo(h($id_nuc)); ?>"<?php echo(((string)$id_nuc === (string)$nuc_id) ? ' selected' : ''); ?>><?php echo(h($nome_nuc)); ?></option>
      <?php } ?>
    </select>
  </div>
  &nbsp;&nbsp;
  <?php } ?>
  <div class="form-group">
    <label for="mes">Mês:&nbsp;</label>
    <select id="mes" name="mes" class="form-control" onchange="this.form.submit();">
      <?php foreach ($nome_mes as $m => $nm) { ?>
      <option value="<?php echo(h($m)); ?>"<?php echo($m === $mes ? ' selected' : ''); ?>><?php echo(h($nm)); ?></option>
      <?php } ?>
    </select>
  </div>
  &nbsp;
  <div class="form-group">
    <select id="ano" name="ano" class="form-control" onchange="this.form.submit();">
      <?php for ($a = (int)date('Y') + 1; $a >= 2024; $a--) { ?>
      <option value="<?php echo(h($a)); ?>"<?php echo($a === $ano ? ' selected' : ''); ?>><?php echo(h($a)); ?></option>
      <?php } ?>
    </select>
  </div>
</form>
<br>

<?php if ($r === null) { ?>

  <div class="alert alert-danger">
    <strong>Não foi possível calcular o equilíbrio.</strong><br>
    Nenhum número pode ser mostrado agora. Tente de novo daqui a alguns minutos.
  </div>

<?php } else { ?>

<?php
  // TOM. Este número é lido por quem cuida de um núcleo que muitas vezes está no
  // vermelho — e, como a Rede diz, estar no vermelho aqui não é erro nem falha: é o
  // ponto de partida do trabalho.
  //
  // O que pesava era a TARJA, não a cor: um bloco vermelho preenchido transforma um
  // dado em acusação. O número colorido em texto diz a mesma coisa sem levantar a voz.
?>
<p style="font-size:larger; margin-bottom:14px;">
  Equilíbrio de <?php echo(h($nome_mes[$mes] . ' de ' . $ano)); ?>:
  <?php if ($r['situacao'] === 'deficitario') { ?>
    <strong class="text-danger">&minus;R$ <?php echo(h(formata_moeda(-$r['resultado']))); ?></strong>
    <small class="text-muted">&nbsp;&mdash;&nbsp;já separado o fundo de reserva, o que o núcleo contribuiu não cobriu os custos do mês</small>
  <?php } else if ($r['situacao'] === 'superavitario') { ?>
    <strong class="text-success">R$ <?php echo(h(formata_moeda($r['resultado']))); ?></strong>
    <small class="text-muted">&nbsp;&mdash;&nbsp;já separado o fundo de reserva, o núcleo contribuiu mais do que custou neste mês</small>
  <?php } else { ?>
    <strong>R$ 0,00</strong>
    <small class="text-muted">&nbsp;&mdash;&nbsp;já separado o fundo de reserva, o mês fechou em equilíbrio</small>
  <?php } ?>
</p>

<style>
  /* Os balões nascem dentro da célula da tabela, e o Bootstrap 3 os espreme na sobra de espaço
     à direita do ícone: o texto saía em colunas de duas ou três palavras. A largura mínima vale
     do tablet para cima; no celular o balão fica como está, para não passar da tela. */
  @media (min-width: 768px) { .popover { min-width: 320px; } }
</style>

<div class="row">
  <div class="col-sm-6">
    <table class="table table-bordered table-condensed">
      <thead><tr><th colspan="2">Quanto o núcleo contribuiu</th></tr></thead>
      <tbody>
        <?php
          // PERCORRE o que a função devolveu, em vez de listar as linhas à mão. Listadas
          // à mão, a linha de "outras receitas" nasceu na função e não chegou aqui: o
          // total já a somava e nenhuma linha visível a explicava. Detalhe que não fecha
          // com o próprio total é o defeito que faz um relatório de dinheiro perder a
          // confiança de quem o lê — e foi o mesmo que o fluxo de caixa teve.
          //
          // Assim, chave nova aparece sempre. Sem rótulo ela sai com o próprio nome, que
          // é feio e visível — melhor do que bonita e ausente.
          $rotulos_receita = array(
              'associacao'           => 'associação',
              'taxa'                 => 'taxa sobre pedidos de associados',
              'taxa_nucleo'          => 'taxa do núcleo sobre pedidos de associados',
              'margem_nao_associado' => 'margem de não associados',
              'margem_produto'       => 'margem no produto (ex.: para cobrir frete adicional)',
              'outras'               => 'doações e outras receitas do núcleo',
          );

          // O BALÃO DA TAXA DO NÚCLEO diz para que ela serve: é a saída do núcleo que não fecha
          // o equilíbrio só com as associações. Por isso a linha aparece também zerada: o
          // balão chega justamente a quem ainda não usa a taxa. Redação definida pela equipe.
          $descricoes_receita = array(
              'taxa_nucleo' => array('Taxa do núcleo',
                  'Hoje temos na Rede núcleos que atingem o equilíbrio com as associações e outros que '
                  . 'não. A taxa do núcleo é uma estratégia que pode ser usada para aumentar a '
                  . 'arrecadação para os núcleos que não atingem o ponto de equilíbrio. A taxa incide '
                  . 'sobre o valor dos produtos, e assim quem compra mais paga um pouquinho mais.'),
              // A MARGEM NO PRODUTO (11/12/2026, a pedido da coordenação) é quase sempre zero, porque a Rede repassa a
              // custo, e zerada a linha some. Quando aparece, em geral é o frete que o produtor cobra em nota à parte,
              // coberto pela margem recomendada no cadastro dele (produtor.php).
              'margem_produto' => array('Margem no produto',
                  'Alguns produtores emitem uma nota separada para o frete, à parte do valor dos produtos. Nesse caso, '
                  . 'a Rede coloca uma margem no preço de venda ao associado para cobrir esse custo extra, estimada pela '
                  . 'média histórica do frete em relação ao volume dos pedidos.'),
          );

          foreach ($r['receita'] as $chave_r => $valor_r)
          {
              if ($chave_r === 'total') continue;
              // linha zerada some quando é rara; as quatro primeiras ficam sempre, porque
              // sumir e voltar faria a tabela mudar de forma de um mês para outro (e a da
              // taxa do núcleo leva o balão a quem ainda não a usa)
              $sempre = in_array($chave_r, array('associacao', 'taxa', 'taxa_nucleo', 'margem_nao_associado'));
              if (!$sempre && abs($valor_r) < 0.005) continue;
        ?>
        <tr>
          <td><?php echo(h(isset($rotulos_receita[$chave_r]) ? $rotulos_receita[$chave_r] : $chave_r));
                if (isset($descricoes_receita[$chave_r]))
                    adiciona_popover_descricao($descricoes_receita[$chave_r][0], $descricoes_receita[$chave_r][1]); ?></td>
          <td class="text-right"><?php echo(h(formata_moeda($valor_r))); ?></td>
        </tr>
        <?php } ?>
        <tr class="active"><th>total</th><th class="text-right"><?php echo(h(formata_moeda($r['receita']['total']))); ?></th></tr>
      </tbody>
    </table>
  </div>

  <div class="col-sm-6">
    <?php $leg_prov = marca_provisoria()['legenda']; $tem_prov = false;   // correção na avaliação ?>
    <table class="table table-bordered table-condensed">
      <thead><tr><th colspan="2">Custos do núcleo e gerais da Rede</th></tr></thead>
      <tbody>
        <?php
          // Todas as seis, mesmo zeradas: categoria que some no mês em que ninguém
          // gastou faria a tabela mudar de forma de um mês para outro.
          foreach ($categorias as $ck => $cr) {
              $v = isset($r['custo']['proprias'][$ck]) ? $r['custo']['proprias'][$ck] : 0.0; ?>
        <tr><td><?php echo(h($cr)); ?><?php if (!empty($r['custo']['provisorias'][$ck])) { $tem_prov = true; ?><sup title="<?php echo(h($leg_prov)); ?>">*</sup><?php } ?></td><td class="text-right"><?php echo(h(formata_moeda($v))); ?></td></tr>
        <?php } ?>
        <?php foreach ($r['custo']['proprias'] as $ck => $v) { if (isset($categorias[$ck])) continue; ?>
        <tr><td><?php echo(h($ck !== '' ? $ck : 'sem categoria')); ?><?php if (!empty($r['custo']['provisorias'][$ck])) { $tem_prov = true; ?><sup title="<?php echo(h($leg_prov)); ?>">*</sup><?php } ?></td><td class="text-right"><?php echo(h(formata_moeda($v))); ?></td></tr>
        <?php } ?>
        <tr><td><strong>rateio dos custos da Rede</strong></td><td class="text-right"><strong><?php echo(h(formata_moeda($r['custo']['total_rateio']))); ?></strong></td></tr>
        <tr class="active"><th>total</th><th class="text-right"><?php echo(h(formata_moeda($r['custo']['total']))); ?></th></tr>
      </tbody>
    </table>
  </div>
</div>

<?php
  // A CONTA DO EQUILÍBRIO, à vista. Os dois quadros acima mostram o que foi arrecadado e o que
  // custou; a conta tira do arrecadado o FUNDO DE RESERVA (2 dos 5% da taxa, que não pagam o mês:
  // ficam guardados para imprevistos da Rede) e chega ao mesmo número do topo. O texto dos usos
  // fica à vista, e não só no balão, porque tem quem ache que essas despesas não existem.
  $pct_reserva = (int)round(FUNDO_RESERVA_PERCENTUAL * 100);
  $classe_eq   = ($r['situacao'] === 'deficitario') ? 'text-danger'
               : (($r['situacao'] === 'superavitario') ? 'text-success' : '');
  $texto_eq    = (($r['situacao'] === 'deficitario') ? '&minus;' : '') . 'R$ ' . h(formata_moeda(abs($r['resultado'])));
?>
<div class="row" style="margin-top:4px; margin-bottom:24px;">
  <div class="col-sm-8 col-md-6">
    <table class="table table-condensed" style="margin-bottom:8px;">
      <thead><tr><th colspan="2">A conta do equilíbrio</th></tr></thead>
      <tbody>
        <tr><td>quanto o núcleo contribuiu</td><td class="text-right"><?php echo(h(formata_moeda($r['receita']['total']))); ?></td></tr>
        <tr>
          <td>(&minus;) fundo de reserva: <?php echo($pct_reserva); ?> dos 5% da taxa<?php adiciona_popover_descricao("Fundo de reserva",
              "Dos 5% da taxa sobre os pedidos de associados, " . $pct_reserva . "% vão para o fundo de reserva da Rede. "
              . "Os outros " . (5 - $pct_reserva) . "%, junto com as associações, pagam as despesas do mês da Rede e do núcleo; "
              . "o equilíbrio é medido com esses " . (5 - $pct_reserva) . "%."); ?></td>
          <td class="text-right"><?php echo(h(formata_moeda($r['fundo_reserva']))); ?></td>
        </tr>
        <tr><td>(&minus;) custos do núcleo e gerais da Rede</td><td class="text-right"><?php echo(h(formata_moeda($r['custo']['total']))); ?></td></tr>
        <tr class="active"><th>= equilíbrio do mês</th><th class="text-right <?php echo($classe_eq); ?>"><?php echo($texto_eq); ?></th></tr>
      </tbody>
    </table>
    <?php
      // O QUE É ESTAR EM EQUILÍBRIO, logo abaixo do número: o óbvio também precisa ser dito.
      // Texto da equipe, em tamanho normal, e não no cinza miúdo da nota do fundo de reserva.
    ?>
    <p style="margin-bottom:6px;">
      Para a Rede se manter saudável financeiramente, o ideal é que o ponto de equilíbrio não fique negativo.
      Ficar no zero ou um pouco acima é o sinal de que o núcleo está em equilíbrio.
    </p>
    <p class="small text-muted">
      O fundo de reserva guarda <?php echo($pct_reserva); ?> dos 5% da taxa para imprevistos da Rede: perda de produto,
      conserto, equipamento (como um freezer), obra no espaço do mutirão, inadimplência, cestas de Natal.
    </p>
  </div>
</div>

<legend style="font-size:medium;">De onde vem o rateio</legend>

<?php
  // O rateio ABERTO, despesa por despesa. Sem isto ele é um número que apareceu, e
  // número que aparece sem explicação se lê como imposto.
  if (!count($r['custo']['rateio'])) { ?>
  <p class="text-muted">Nenhum custo da Rede foi rateado para este núcleo em <?php echo(h($nome_mes[$mes] . ' de ' . $ano)); ?>.</p>
<?php } else { ?>
<table class="table table-bordered table-condensed table-striped">
  <?php
    // A DESPESA INTEIRA E A FATIA, lado a lado. Só o pedaço não deixa julgar nada:
    // "R$ 82,00 de hospedagem" não diz se é a conta toda ou um oitavo dela, e é a fatia
    // que faz a conversa ser outra. Com o total ao lado, o núcleo vê o tamanho do custo
    // da Rede e o quanto dele lhe coube — que é a pergunta que o rateio levanta.
  ?>
  <thead><tr>
    <th>Data</th><th>Área</th><th>Despesa da Rede</th>
    <th class="text-right">Total da despesa</th>
    <th class="text-right">Coube a este núcleo</th>
    <th class="text-right">%</th>
  </tr></thead>
  <tbody>
    <?php
      // A mais recente primeiro (05/12/2026), na mesma ordem de Despesas da Rede, que lista as mesmas
      // despesas: despesas_mais_recentes_primeiro() sobre a ordem por área e descrição.
      $soma_total_desp = 0.0;
      foreach (despesas_mais_recentes_primeiro($r['custo']['rateio']) as $l) {
          if ($l['total'] !== null) $soma_total_desp = round($soma_total_desp + $l['total'], 2);
    ?>
    <tr>
      <td><?php echo(h(date('d/m/Y', strtotime($l['dt'])))); ?></td>
      <td><?php echo(h($l['categoria_rotulo'])); ?></td>
      <td><?php echo(h($l['historico'])); ?><?php if (!empty($l['provisorio'])) { $tem_prov = true; ?><sup title="<?php echo(h($leg_prov)); ?>">*</sup><?php } ?></td>
      <td class="text-right">
        <?php echo($l['total'] === null
                   ? '<span class="text-muted">&mdash;</span>'
                   : h(formata_moeda($l['total']))); ?>
      </td>
      <td class="text-right"><?php echo(h(formata_moeda($l['valor']))); ?></td>
      <td class="text-right">
        <?php
          // Sem total não há percentual — e travessão é mais honesto que 0%, que se
          // leria como "não coube nada".
          echo(($l['total'] === null || $l['total'] <= 0.005)
               ? '<span class="text-muted">&mdash;</span>'
               : h(number_format(100 * $l['valor'] / $l['total'], 1, ',', '.')) . '%');
        ?>
      </td>
    </tr>
    <?php } ?>
    <tr class="active">
      <th colspan="3" class="text-right">total</th>
      <th class="text-right"><?php echo(h(formata_moeda($soma_total_desp))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($r['custo']['total_rateio']))); ?></th>
      <th class="text-right">
        <?php echo($soma_total_desp > 0.005
                   ? h(number_format(100 * $r['custo']['total_rateio'] / $soma_total_desp, 1, ',', '.')) . '%'
                   : '<span class="text-muted">&mdash;</span>'); ?>
      </th>
    </tr>
  </tbody>
</table>
<?php } ?>
<?php
  // PAGAS PELO FUNDO DE RESERVA (Sem Rateio, 05/12/2026): despesas da Rede que nenhum núcleo paga. Numa tabela
  // própria, e não na de cima: lá o total e o % dizem "o que coube a você", e uma despesa com 0,00 no que coube só
  // aumentaria o total e baixaria o % sem nada ter mudado para o núcleo. O 0,00 aparece de propósito — nenhum
  // núcleo paga parte —, e não há %. Lista que não carregou diz que não carregou; mês sem nenhuma não mostra nada.
  // A mais recente primeiro, como a tabela de cima e Despesas da Rede (null continua null).
  $pagas_fundo = despesas_mais_recentes_primeiro(despesas_pagas_pelo_fundo($ano, $mes));
  if ($pagas_fundo === null) { ?>
<p class="text-danger">Não foi possível carregar as despesas pagas pelo fundo de reserva.</p>
<?php } else if (count($pagas_fundo)) { ?>
<legend style="font-size:medium;">Pagas pelo fundo de reserva (sem rateio)</legend>
<table class="table table-bordered table-condensed table-striped">
  <thead><tr>
    <th>Data</th><th>Área</th><th>Despesa da Rede</th>
    <th class="text-right">Total da despesa</th>
    <th class="text-right">Coube a este núcleo</th>
  </tr></thead>
  <tbody>
    <?php
      $soma_fundo = 0.0;
      foreach ($pagas_fundo as $lf) {
          $soma_fundo = round($soma_fundo + $lf['valor'], 2);
    ?>
    <tr>
      <td><?php echo(h(date('d/m/Y', strtotime($lf['dt'])))); ?></td>
      <td><?php echo(h($lf['categoria_rotulo'])); ?></td>
      <td><?php echo(h($lf['historico'])); ?><?php if (!empty($lf['provisorio'])) { $tem_prov = true; ?><sup title="<?php echo(h($leg_prov)); ?>">*</sup><?php } ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($lf['valor']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda(0))); ?></td>
    </tr>
    <?php } ?>
    <tr class="active">
      <th colspan="3" class="text-right">total</th>
      <th class="text-right"><?php echo(h(formata_moeda($soma_fundo))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda(0))); ?></th>
    </tr>
  </tbody>
</table>
<?php } ?>
<?php if (!empty($tem_prov)) { ?>
<p class="small text-muted">* <?php echo(h($leg_prov)); ?></p>
<?php } ?>

<p class="small text-muted">
  Este quadro <strong>não é o caixa</strong>. Ele não diz quanto dinheiro está com o núcleo —
  diz se o núcleo se paga. O que ele <strong>contribui</strong> é só o que a Rede cobra a
  mais: quase tudo que o cestante paga é do produtor e passa direto.
  O rateio é a parte dos custos fixos da Rede apontada para este núcleo<?php if ($quota !== null) { ?>,
  que entra na divisão por entrega com <strong><?php echo(h(rtrim(rtrim(number_format($quota, 1, ',', ''), '0'), ','))); ?> quota(s)</strong><?php } ?>.
  Ele <strong>não</strong> é dívida: nenhum saldo de caixa se mexe por causa dele.
  As despesas pagas pelo fundo de reserva não entram no resultado: nenhum núcleo paga parte delas.
  Fechar o mês no negativo não é erro — é o sinal de que aquele núcleo precisa de mais
  associados ou de menos custo.
  A conta é por <strong>entrega</strong>, não por pagamento, então quem pagou atrasado não
  muda este número.
</p>

<?php } ?>

<?php footer(); ?>
