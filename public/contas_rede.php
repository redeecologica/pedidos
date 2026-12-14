<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/correcao.inc.php");   // correção na avaliação, até 31/12/2026

  verifica_seguranca();

  // Dinheiro da Rede: a mesma audiência das outras telas do grupo. A trava do módulo não
  // passa por verifica_seguranca(), que valida qualquer chamada de PAP_ADM sem olhar o
  // parâmetro (common.inc.php:103-110).
  if (!pode_ver_financas_da_rede())
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // AS CONTAS QUE GUARDAM DINHEIRO, na ordem em que foram criadas: a conta 1 antes da 2.
  // Pelo nome, a ordem dependeria do nome de quem é titular de cada conta, e "conta 1"
  // poderia deixar de ser a primeira.
  $contas = contas_de_caixa_da_rede();
  if (is_array($contas)) ksort($contas);
  // a conta de passagem tem aba (o extrato dela é a lista do que falta casar), mas não é banco
  $id_passagem = conta_de_passagem();

  // valor digitado como 1.234,56 vira float; vazio ou texto viram 0
  function valor_da_tela($txt)
  {
      $txt = (is_string($txt) || is_int($txt)) ? trim((string)$txt) : "";
      if ($txt === "") return 0.0;
      if (strpos($txt, ',') !== false) $txt = str_replace('.', '', $txt);
      $txt = str_replace(',', '.', $txt);
      return is_numeric($txt) ? (float)$txt : 0.0;
  }

  function campo_cr($nome)
  {
      $v = isset($_POST[$nome]) ? $_POST[$nome] : "";
      return (is_string($v) || is_int($v)) ? trim((string)$v) : "";
  }

  // A CONTA LEMBRADA quando o endereço não traz uma (como o mês, entre as abas de finanças); a que
  // vem no endereço manda e passa a ser a lembrada. Conta que deixou de valer cai na primeira.
  $con_pedida = request_get("con", null);
  $con = conta_de_caixa_da_rede_valida($con_pedida === null ? conta_da_rede_lembrada() : $con_pedida, $contas);
  if ($con_pedida !== null && $con !== null) lembra_conta_da_rede($con);
  if ($con === null && is_array($contas) && count($contas)) { $ids = array_keys($contas); $con = $ids[0]; }

  // O MÊS LEMBRADO entre as abas de finanças (o mesmo do núcleo) quando o endereço não traz mês nem
  // ano; o que vem no endereço manda, e só a escolha diferente do padrão vira o lembrado (os
  // formulários reenviam o mês e o ano da tela). A regra mora em mes_e_ano_da_tela().
  list($mes, $ano) = mes_e_ano_da_tela();

  // ---- GRAVAÇÃO: só por POST, e os campos só do corpo do POST ----
  $e_post = (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST');
  if ($e_post && request_get("action", "") == ACAO_SALVAR)
  {
      $o_que = campo_cr("o_que");
      $dt    = data_digitada(campo_cr("dt"));
      $valor = valor_da_tela(campo_cr("valor"));
      $hist  = campo_cr("historico");
      $comp  = campo_cr("comprovante");
      $corte = date('d/m/Y', strtotime(DATA_CORTE_FINANCEIRO));

      // A função recusa calada; a tela diz o motivo. As mesmas conferências, na mesma
      // ordem, só para escolher a frase — quem decide continua sendo a função.
      $erro = "";
      if ($dt === null || !data_aceita_para_pagamento($dt))
          $erro = "Data inválida: use dd/mm/aaaa, de $corte até hoje.";
      else if ($valor <= 0)
          $erro = "Digite o valor.";

      $tra = null; $volta_con = $con;
      if ($erro === "" && $o_que === "transferencia")
      {
          $de   = conta_de_caixa_da_rede_valida(campo_cr("de"), $contas);
          $para = conta_de_caixa_da_rede_valida(campo_cr("para"), $contas);
          if ($de === null || $para === null) $erro = "Escolha de qual conta saiu e para qual foi.";
          else if ($de === $para)              $erro = "A transferência precisa ser entre duas contas diferentes.";
          else
          {
              $tra = lanca_transferencia_da_rede($dt, $de, $para, $valor, $hist, $comp);
              $volta_con = $de;
              if ($tra) adiciona_mensagem_status(MSG_TIPO_SUCESSO,
                  "Transferência registrada: R$ " . formata_moeda($valor) . " de " . $contas[$de]
                  . " para " . $contas[$para] . ", em " . date('d/m/Y', strtotime($dt)) . ".");
          }
      }
      else if ($erro === "" && $o_que === "receita")
      {
          $na = conta_de_caixa_da_rede_valida(campo_cr("conta"), $contas);
          if ($na === null) $erro = "Escolha em qual conta o dinheiro entrou.";
          else
          {
              $tra = lanca_receita_da_rede($dt, $na, $valor, $hist, $comp);
              $volta_con = $na;
              if ($tra) adiciona_mensagem_status(MSG_TIPO_SUCESSO,
                  "Receita registrada: R$ " . formata_moeda($valor) . " em " . $contas[$na]
                  . ", em " . date('d/m/Y', strtotime($dt)) . ".");
          }
      }
      else if ($erro === "" && $o_que === "ajuste")
      {
          // O AJUSTE DE CONTABILIDADE (veio do Caixa da Rede em 05/12/2026): a diferença sem origem
          // conhecida — o que o extrato do banco mostra e o sistema não explica — numa conta da Rede, ou
          // a sobra da conta de passagem que não vai casar. Mora aqui, ao lado do extrato da conta, que é
          // onde se confere o banco. A trava é a de sempre (pode_lancar_ajuste(): quem concilia o
          // dinheiro da Rede), conferida no POST; o sentido vira sinal em delta_do_ajuste(), a mesma
          // conta das outras telas; e lanca_ajuste() recusa sem motivo — ajuste sem motivo é buraco na
          // história.
          $na     = conta_de_caixa_da_rede_valida(campo_cr("conta"), $contas);
          $motivo = campo_cr("motivo");
          $delta  = delta_do_ajuste('rede', campo_cr("sentido"), $valor);
          if ($na === null)                  $erro = "Escolha a conta.";
          else if (!pode_lancar_ajuste($na)) $erro = "Sem permissão para ajustar esta conta.";
          else if ($delta === null)          $erro = "Escolha se o dinheiro entrou ou saiu.";
          else if ($motivo === "")           $erro = "Escreva o motivo do ajuste.";
          else
          {
              $tra = lanca_ajuste($na, $dt, $delta, $motivo);
              $volta_con = $na;
              if ($tra) adiciona_mensagem_status(MSG_TIPO_SUCESSO,
                  "Ajuste registrado: R$ " . formata_moeda($valor) . ($delta < 0 ? " entraram em " : " saíram de ")
                  . $contas[$na] . ", em " . date('d/m/Y', strtotime($dt)) . ".");
          }
      }
      else if ($erro === "") $erro = "Não foi possível registrar.";

      if ($erro !== "")          adiciona_mensagem_status(MSG_TIPO_ERRO, "Não registrado. " . $erro);
      else if (!$tra)            adiciona_mensagem_status(MSG_TIPO_ERRO, "Não foi possível registrar. Confira os campos e tente de novo.");

      // POST-redirect-GET. Gravou: volta para a conta e o MÊS do lançamento — quem registra
      // um rendimento de setembro quer ver a linha aparecer, e não o mês de hoje. Não gravou:
      // volta para onde a pessoa estava, com a mensagem do que faltou.
      $gravou    = ($erro === "" && $tra);
      if (!$gravou) $volta_con = $con;
      $volta_ano = $gravou ? (int)substr($dt, 0, 4) : $ano;
      $volta_mes = $gravou ? (int)substr($dt, 5, 2) : $mes;
      redireciona("contas_rede.php?con=" . urlencode($volta_con) . "&ano=" . $volta_ano . "&mes=" . $volta_mes);
      exit();
  }

  top();
  aviso_da_correcao_livre();
  abas_financeiras('rede', 'contas');

  $nome_mes = array(1=>'janeiro',2=>'fevereiro',3=>'março',4=>'abril',5=>'maio',6=>'junho',
                    7=>'julho',8=>'agosto',9=>'setembro',10=>'outubro',11=>'novembro',12=>'dezembro');

  $de_mes  = sprintf('%04d-%02d-01', $ano, $mes);
  $ate_mes = ($mes == 12) ? sprintf('%04d-01-01', $ano + 1) : sprintf('%04d-%02d-01', $ano, $mes + 1);
  $ext     = ($con === null) ? null : extrato_da_conta_da_rede($con, $de_mes, $ate_mes);

  $vespera = date('d/m/Y', strtotime($de_mes . ' -1 day'));
  $ultimo  = date('d/m/Y', strtotime($ate_mes . ' -1 day'));

  // A DATA DOS FORMULÁRIOS começa no mês que se está olhando: num mês que já passou, o
  // último dia dele (a recuperação de setembro registra coisas de setembro); no mês de
  // hoje, ou depois, hoje.
  $dt_form = (strtotime($ate_mes) <= strtotime(date('Y-m-d'))) ? $ultimo : date('d/m/Y');

  // O tipo de cada linha, no vocabulário da tela.
  $rotulo_tipo = array(
      'abertura'           => 'saldo de abertura',
      'pagamento'          => 'pagamento de cestante',
      'repasse'            => 'repasse do núcleo',
      'pagamento_produtor' => 'pagamento a produtor',
      'despesa_rede'       => 'despesa da Rede',
      'receita_rede'       => 'receita da Rede',
      'transferencia_rede' => 'transferência',
      'ajuste'             => 'ajuste',
  );
  $areas = categorias_de_despesa_da_rede();
?>

<style>
  .cr-tabela td, .cr-tabela th, .cr-saldos td { font-variant-numeric: tabular-nums; }
  .cr-forms .panel-body .form-group { margin-bottom: 8px; }
</style>

<legend>Contas da Rede</legend>

<?php if (!is_array($contas) || !count($contas)) { ?>

  <div class="alert alert-<?php echo(is_array($contas) ? 'warning' : 'danger'); ?>">
    <?php if (!is_array($contas)) { ?>
      <strong>Não foi possível carregar as contas da Rede.</strong> Tente de novo daqui a alguns minutos.
    <?php } else { ?>
      <strong>Nenhuma conta da Rede cadastrada.</strong>
    <?php } ?>
  </div>

<?php } else { ?>

  <ul class="nav nav-pills hidden-print" style="margin-bottom:10px;">
  <?php foreach ($contas as $cid => $cnome) { ?>
    <li<?php echo($cid === $con ? ' class="active"' : ''); ?>>
      <a href="contas_rede.php?con=<?php echo(h($cid)); ?>&amp;ano=<?php echo(h($ano)); ?>&amp;mes=<?php echo(h($mes)); ?>"><?php echo(h($cnome)); ?></a>
    </li>
  <?php } ?>
  </ul>

  <form class="form-inline hidden-print" method="get" action="contas_rede.php" style="margin-bottom:12px;">
    <input type="hidden" name="con" value="<?php echo(h($con)); ?>" />
    <div class="form-group">
      <label for="mes">Mês</label>&nbsp;
      <select name="mes" id="mes" class="form-control input-sm" onchange="this.form.submit();">
        <?php for ($m = 1; $m <= 12; $m++) { ?>
        <option value="<?php echo($m); ?>"<?php echo($m === $mes ? ' selected' : ''); ?>><?php echo(h($nome_mes[$m])); ?></option>
        <?php } ?>
      </select>
      <select name="ano" class="form-control input-sm" onchange="this.form.submit();" aria-label="ano">
        <?php // a faixa inclui o ano da tela: com o mês lembrado entre as abas, ele pode vir de 2024 ou 2025
              for ($a = max((int)date('Y') + 1, $ano); $a >= min(2026, $ano); $a--) { ?>
        <option value="<?php echo($a); ?>"<?php echo($a === $ano ? ' selected' : ''); ?>><?php echo($a); ?></option>
        <?php } ?>
      </select>
    </div>
    <?php
      // A data dos lançamentos sai do mês da tela: aberta num mês lembrado de outra aba, a tela
      // avisa (periodo_veio_do_lembrado()), com o caminho para o mês atual.
      if (periodo_veio_do_lembrado($mes, $ano)) { ?>
    <small class="text-warning fin-mes-lembrado">&nbsp;mês lembrado das outras abas, e não o atual &middot;
      <a href="contas_rede.php?con=<?php echo(h($con)); ?>&amp;mes=<?php echo(h(date('n'))); ?>&amp;ano=<?php echo(h(date('Y'))); ?>">ver o mês atual</a></small>
    <?php } ?>
  </form>

  <?php
    // OS LANÇAMENTOS QUE SÓ EXISTEM AQUI. Ficam gravados: transferência errada se desfaz
    // com outra de volta, e receita errada se corrige com o ajuste de contabilidade, abaixo.
    // Vêm ACIMA dos saldos e do extrato, cada um como faixa que se recolhe pelo título e abre como
    // ficou da última vez neste aparelho (abre_quadro_recolhivel(), uma preferência por quadro), como
    // o "Lançar no caixa" do Caixa do núcleo e o "Lançar despesa da Rede". O título começa pelo verbo
    // do botão do formulário.
    $outras = $contas; unset($outras[$con]);
    $para_padrao = count($outras) ? array_keys($outras)[0] : null;
  ?>
  <div class="row cr-forms hidden-print">
    <div class="col-sm-6">
      <?php abre_quadro_recolhivel('cr-transferencia-corpo', 'contas_rede_transferencia', 'Registrar transferência entre as contas da Rede'); ?>
          <form method="post" action="contas_rede.php">
            <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
            <input type="hidden" name="o_que" value="transferencia" />
            <input type="hidden" name="con" value="<?php echo(h($con)); ?>" />
            <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
            <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />
            <div class="row">
              <div class="col-xs-6 form-group">
                <label for="tr_de">Saiu de</label>
                <select id="tr_de" name="de" class="form-control input-sm">
                  <?php foreach ($contas as $cid => $cnome) { ?>
                  <option value="<?php echo(h($cid)); ?>"<?php echo($cid === $con ? ' selected' : ''); ?>><?php echo(h($cnome)); ?></option>
                  <?php } ?>
                </select>
              </div>
              <div class="col-xs-6 form-group">
                <label for="tr_para">Entrou em</label>
                <select id="tr_para" name="para" class="form-control input-sm">
                  <?php foreach ($contas as $cid => $cnome) { ?>
                  <option value="<?php echo(h($cid)); ?>"<?php echo($cid === $para_padrao ? ' selected' : ''); ?>><?php echo(h($cnome)); ?></option>
                  <?php } ?>
                </select>
              </div>
            </div>
            <div class="row">
              <div class="col-xs-6 form-group">
                <label for="tr_dt">Data</label>
                <input type="text" id="tr_dt" name="dt" class="form-control input-sm data" value="<?php echo(h($dt_form)); ?>" required="required" />
              </div>
              <div class="col-xs-6 form-group">
                <label for="tr_valor">Valor</label>
                <input type="text" id="tr_valor" name="valor" class="form-control input-sm text-right" inputmode="decimal" placeholder="0,00" required="required" />
              </div>
            </div>
            <div class="form-group">
              <label for="tr_hist">Descrição <small class="text-muted">(opcional)</small></label>
              <input type="text" id="tr_hist" name="historico" class="form-control input-sm" maxlength="200" placeholder="transferência entre contas da Rede" />
            </div>
            <div class="form-group">
              <label for="tr_comp">Comprovante <small class="text-muted">(opcional)</small></label>
              <input type="text" id="tr_comp" name="comprovante" class="form-control input-sm" maxlength="300" placeholder="link do comprovante, ou como identificá-lo" />
            </div>
            <button type="submit" class="btn btn-success btn-sm">Registrar transferência</button>
            <p class="small text-muted" style="margin-top:8px;">Fica gravada. Errou? Registre uma transferência de volta.</p>
          </form>
      <?php fecha_quadro_recolhivel('cr-transferencia-corpo'); ?>
    </div>

    <div class="col-sm-6">
      <?php abre_quadro_recolhivel('cr-receita-corpo', 'contas_rede_receita', 'Registrar receita da Rede', '(rendimento, juros)'); ?>
          <form method="post" action="contas_rede.php">
            <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
            <input type="hidden" name="o_que" value="receita" />
            <input type="hidden" name="con" value="<?php echo(h($con)); ?>" />
            <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
            <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />
            <div class="form-group">
              <label for="rc_conta">Entrou em</label>
              <select id="rc_conta" name="conta" class="form-control input-sm">
                <?php foreach ($contas as $cid => $cnome) { if ($id_passagem && $cid === $id_passagem) continue;   // rendimento não entra nela ?>
                <option value="<?php echo(h($cid)); ?>"<?php echo($cid === $con ? ' selected' : ''); ?>><?php echo(h($cnome)); ?></option>
                <?php } ?>
              </select>
            </div>
            <div class="row">
              <div class="col-xs-6 form-group">
                <label for="rc_dt">Data</label>
                <input type="text" id="rc_dt" name="dt" class="form-control input-sm data" value="<?php echo(h($dt_form)); ?>" required="required" />
              </div>
              <div class="col-xs-6 form-group">
                <label for="rc_valor">Valor</label>
                <input type="text" id="rc_valor" name="valor" class="form-control input-sm text-right" inputmode="decimal" placeholder="0,00" required="required" />
              </div>
            </div>
            <div class="form-group">
              <label for="rc_hist">Descrição <small class="text-muted">(opcional)</small></label>
              <input type="text" id="rc_hist" name="historico" class="form-control input-sm" maxlength="200" placeholder="rendimento" />
            </div>
            <div class="form-group">
              <label for="rc_comp">Comprovante <small class="text-muted">(opcional)</small></label>
              <input type="text" id="rc_comp" name="comprovante" class="form-control input-sm" maxlength="300" placeholder="link do comprovante, ou como identificá-lo" />
            </div>
            <button type="submit" class="btn btn-success btn-sm">Registrar receita</button>
            <p class="small text-muted" style="margin-top:8px;">Entra no resultado da Rede, numa linha própria, e não é rateada. Fica gravada; errou, corrija com um ajuste de contabilidade, logo abaixo.</p>
          </form>
      <?php fecha_quadro_recolhivel('cr-receita-corpo'); ?>
    </div>
  </div>

  <?php
    // O AJUSTE DE CONTABILIDADE (05/12/2026), que antes ficava no Caixa da Rede, na linha de cada
    // conta. Aqui ele fica ao lado do extrato, onde se confere o banco. Entrou ou saiu começa sem
    // escolha: é o sinal que ninguém acerta de cabeça, e ajuste com o sentido trocado dobra o erro.
    if ($con !== null && pode_lancar_ajuste($con)) { ?>
  <div class="row cr-forms hidden-print">
    <div class="col-sm-6">
      <?php abre_quadro_recolhivel('cr-ajuste-corpo', 'contas_rede_ajuste', 'Registrar ajuste de contabilidade', '(diferença sem origem conhecida)'); ?>
          <form method="post" action="contas_rede.php">
            <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
            <input type="hidden" name="o_que" value="ajuste" />
            <input type="hidden" name="con" value="<?php echo(h($con)); ?>" />
            <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
            <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />
            <div class="row">
              <div class="col-xs-6 form-group">
                <label for="aj_conta">Conta</label>
                <select id="aj_conta" name="conta" class="form-control input-sm">
                  <?php foreach ($contas as $cid => $cnome) { ?>
                  <option value="<?php echo(h($cid)); ?>"<?php echo($cid === $con ? ' selected' : ''); ?>><?php echo(h($cnome)); ?></option>
                  <?php } ?>
                </select>
              </div>
              <div class="col-xs-6 form-group">
                <label for="aj_sentido">O dinheiro</label>
                <select id="aj_sentido" name="sentido" class="form-control input-sm" required="required">
                  <option value="" selected>escolha</option>
                  <option value="entrou">entrou na conta</option>
                  <option value="saiu">saiu da conta</option>
                </select>
              </div>
            </div>
            <div class="row">
              <div class="col-xs-6 form-group">
                <label for="aj_dt">Data</label>
                <input type="text" id="aj_dt" name="dt" class="form-control input-sm data" value="<?php echo(h($dt_form)); ?>" required="required" />
              </div>
              <div class="col-xs-6 form-group">
                <label for="aj_valor">Valor</label>
                <input type="text" id="aj_valor" name="valor" class="form-control input-sm text-right" inputmode="decimal" placeholder="0,00" required="required" />
              </div>
            </div>
            <div class="form-group">
              <label for="aj_motivo">Motivo</label>
              <input type="text" id="aj_motivo" name="motivo" class="form-control input-sm" maxlength="200" required="required"
                     placeholder="o que o extrato do banco mostra e o sistema não explica" />
            </div>
            <button type="submit" class="btn btn-success btn-sm">Registrar ajuste</button>
            <p class="small text-muted" style="margin-top:8px;">
              Para diferença sem origem conhecida. Despesa da Rede que aconteceu se lança em Despesas da
              Rede, e pagamento a produtor, em A Pagar Produtores. Na conta de passagem, só para a sobra que
              não vai casar (valor digitado errado, pagamento registrado em dobro): "entrou" sobe o a casar,
              e "saiu" desce.
            </p>
          </form>
      <?php fecha_quadro_recolhivel('cr-ajuste-corpo'); ?>
    </div>
  </div>
  <?php } ?>

  <?php if ($ext === null) { ?>

  <div class="alert alert-danger">
    <strong>Não foi possível montar o extrato desta conta.</strong> Tente de novo daqui a alguns minutos.
  </div>

  <?php } else { ?>

  <table class="table table-condensed cr-saldos" style="width:auto;">
    <tbody>
      <tr><td>Saldo em <?php echo(h($vespera)); ?></td><td class="text-right">R$ <?php echo(h(formata_moeda($ext['saldo_inicial']))); ?></td></tr>
      <tr>
        <th>Saldo em <?php echo(h($ultimo)); ?></th>
        <th class="text-right">R$ <?php echo(h(formata_moeda($ext['saldo_final']))); ?></th>
      </tr>
    </tbody>
  </table>
  <p class="small text-muted">
    <?php if ($id_passagem && $con === $id_passagem) { ?>
    Esta conta não é banco: é por onde passa o custo da Rede pago por um núcleo ou por um
    cestante. Com tudo casado, o saldo é zero. Positivo, alguém pagou e falta lançar a despesa
    da Rede; negativo, a despesa foi lançada e falta o registro de quem pagou.
    <?php } else { ?>
    O saldo do fim do mês é o que se compara com o extrato do banco. As contas são pessoais:
    a diferença entre o banco e este número tem de ser a mesma em todo fim de mês. Se ela
    mudou, faltou registrar alguma linha da Rede, ou entrou uma linha pessoal.
    <?php } ?>
  </p>

  <table class="table table-striped table-bordered table-condensed cr-tabela">
    <thead>
      <tr>
        <th>Data</th>
        <th>O que foi</th>
        <th>Veio de / foi para</th>
        <th class="text-right">Entrou</th>
        <th class="text-right">Saiu</th>
        <th class="text-right">Saldo</th>
      </tr>
    </thead>
    <tbody>
    <?php
      // Correção na avaliação: quem pode apagar o quê, o que já foi corrigido, e a abertura (só a Rede).
      $ids_pagina = array();
      foreach ($ext['linhas'] as $l_) if (!empty($l_['tra_id'])) $ids_pagina[] = $l_['tra_id'];
      $apag  = apagaveis($ids_pagina);
      $corr  = ids_corrigidos($ids_pagina);
      $esperando = lancamentos_com_comprovante_esperando($ids_pagina);   // o comprovante anexado que espera a noite
      $volta_cr = "contas_rede.php?con=" . urlencode($con) . "&ano=" . urlencode($ano) . "&mes=" . urlencode($mes);
    ?>
    <?php
      // MAIS RECENTE PRIMEIRO na exibição (05/12/2026), como no Caixa do núcleo e no extrato do cestante.
      // O saldo de cada linha já veio somado em ordem cronológica por extrato_da_conta_da_rede(); inverter
      // aqui não o recalcula. A lista é invertida inteira, e não reordenada pelo dia: as linhas do mesmo dia
      // também saem da última para a primeira, senão o saldo pularia entre elas.
    ?>
    <?php foreach (array_reverse($ext['linhas']) as $l) {
        $tipo = isset($rotulo_tipo[$l['tipo']]) ? $rotulo_tipo[$l['tipo']] : $l['tipo'];
        // Veio de / foi para. A outra ponta só diz algo quando é gente, núcleo, produtor ou a outra
        // conta; na despesa, a área. O sentido (de / para) fica escrito na célula, para quem vê a tela
        // pela primeira vez não ter de perguntar: outra_ponta_no_extrato_da_rede().
        $area  = (isset($l['categoria']) && isset($areas[$l['categoria']])) ? $areas[$l['categoria']] : '';
        $outra = outra_ponta_no_extrato_da_rede($l['tipo'], $l['valor'], $l['contraparte'], $area);
        $link = comprovante_como_link($l['comprovante']);
    ?>
      <tr>
        <td><?php echo(h(date('d/m/Y', strtotime($l['dt'])))); ?></td>
        <td>
          <?php echo(h($tipo)); ?>
          <?php if ($l['favorecido'] !== '') { ?>
            <small class="text-muted">&middot; quem recebeu: <?php echo(h($l['favorecido'])); ?></small>
          <?php } ?>
          <?php
            // A descrição padrão da transferência repete o tipo; só a digitada informa.
            if ($l['historico'] !== '' && $l['historico'] !== $tipo
                && !($l['tipo'] === 'transferencia_rede' && $l['historico'] === 'transferência entre contas da Rede')) { ?>
            <br><small class="text-muted"><?php echo(h($l['historico'])); ?></small>
          <?php } ?>
          <?php if ($link !== '') { ?>
            <br><small><a href="<?php echo(h($link)); ?>" target="_blank" rel="noopener noreferrer"><i class="glyphicon glyphicon-link"></i> comprovante</a></small>
          <?php } else if ($l['comprovante'] !== '') { ?>
            <br><small class="text-muted"><i class="glyphicon glyphicon-paperclip"></i> <?php echo(h($l['comprovante'])); ?></small>
          <?php } else if (!empty($l['tra_id']) && is_array($esperando) && isset($esperando[(int)$l['tra_id']])) { ?>
            <br><?php echo(marca_de_comprovante_esperando()); ?>
          <?php } ?>
          <?php if (!empty($l['editado_em']) && isset($corr[$l['tra_id']])) { ?>
            <br><small class="text-muted"><em>corrigido em <?php echo(h(date('d/m', strtotime($l['editado_em'])))); ?></em></small>
          <?php } ?>
          <?php
            // Correção na avaliação: apagar (a mesma regra do endpoint) e, na abertura, corrigir o
            // valor como esta tela o mostra (o extrato já vem com o sinal invertido).
            if (!empty($l['tra_id']) && isset($apag[$l['tra_id']]))
                botao_apagar_lancamento($l['tra_id'], $volta_cr, $apag[$l['tra_id']]['par_de_passagem'],
                  isset($apag[$l['tra_id']]['aviso']) ? $apag[$l['tra_id']]['aviso'] : null);
            if (!empty($l['tra_id']) && $l['tipo'] === 'abertura' && correcao_livre() && financas_da_rede_na_sessao())
                formulario_corrigir_abertura($l['tra_id'], $l['valor'], $volta_cr);
          ?>
        </td>
        <td><?php if ($outra['sentido'] !== '') { ?><span class="text-muted"><?php echo(h($outra['sentido'])); ?></span> <?php } echo(h($outra['nome'])); ?></td>
        <td class="text-right"><?php echo($l['valor'] > 0 ? h(formata_moeda($l['valor'])) : ''); ?></td>
        <td class="text-right"><?php echo($l['valor'] < 0 ? h(formata_moeda(-$l['valor'])) : ''); ?></td>
        <td class="text-right"><?php echo(h(formata_moeda($l['saldo']))); ?></td>
      </tr>
    <?php } ?>
    <?php if (!count($ext['linhas'])) { ?>
      <tr><td colspan="6" class="text-muted">Nenhum lançamento nesta conta em <?php echo(h($nome_mes[$mes] . ' de ' . $ano)); ?>.</td></tr>
    <?php } ?>
    </tbody>
  </table>

  <?php } ?>


<?php } ?>

<?php footer(); ?>
