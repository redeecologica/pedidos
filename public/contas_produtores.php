<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/comprovante.inc.php");   // o comprovante anexado ao lançar (09/12/2026)

  verifica_seguranca();

  // FINANÇAS PRODUTORES (10/12/2026): veem Finanças da Rede, Acompanhamento de Produtor e Responsável Finanças do
  // Núcleo; só Finanças da Rede paga ($pode_pagar). Quem só lê não tem o botão, nem a linha do formulário, e o POST
  // dele volta com o aviso, sem gravar.
  if (!pode_ver_financas_produtores())
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }
  $pode_pagar = pode_editar_financas_produtores();

  function campo_prod($nome)
  {
      $v = request_get($nome, "");
      return (is_string($v) || is_int($v) || is_float($v)) ? trim((string)$v) : "";
  }

  // valor digitado como 1.234,56 vira float — mesma conversão de despesas_rede.php
  function valor_digitado_prod($txt)
  {
      $txt = trim((string)$txt);
      if ($txt === "") return 0.0;
      return (float)str_replace(',', '.', str_replace('.', '', $txt));
  }

  // O MÊS LEMBRADO entre as abas de finanças (o mesmo do núcleo) quando o endereço não traz mês nem
  // ano; o que vem no endereço manda, e só a escolha diferente do padrão vira o lembrado (os
  // formulários reenviam o mês e o ano da tela). A regra mora em mes_e_ano_da_tela().
  list($mes, $ano) = mes_e_ano_da_tela();

  $de  = sprintf('%04d-%02d-01 00:00:00', $ano, $mes);
  $ate = ($mes == 12) ? sprintf('%04d-01-01 00:00:00', $ano + 1)
                      : sprintf('%04d-%02d-01 00:00:00', $ano, $mes + 1);

  // O PAGAMENTO MORA AQUI, e não em Despesas da Rede, onde esteve primeiro. Esta tela já
  // mostra quanto falta para cada produtor — que é a informação sem a qual não se decide
  // pagar. Lá a pessoa precisava chegar com nome e valor trazidos de outra tela, e o
  // lançamento ainda exigia um parágrafo explicando que não era despesa e não se rateava.
  //
  // NÃO É DESPESA: quita o que a Rede já deve pelo produto entregue, cujo custo já foi
  // para quem o recebeu. Ratear cobraria o mesmo produto duas vezes, e por isso
  // lanca_pagamento_a_produtor_da_rede() não escreve em `rateios`.
  // SÓ POR POST (09/12/2026), como Despesas da Rede e a correção de despesa: request_get() lê também a URL, e o cookie
  // de sessão (SameSite=Lax) vai junto num link aberto de outro site — sem esta trava, um link forjado
  // pagaria um produtor para quem cuida das finanças e o abrisse. O formulário é POST; nada legítimo
  // chega aqui por GET.
  if (request_get("action", "") == ACAO_SALVAR
      && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
  {
      if (!$pode_pagar)
      {
          adiciona_mensagem_status(MSG_TIPO_ERRO, FINANCAS_PRODUTORES_SO_LEITURA);
          redireciona("contas_produtores.php?ano=" . urlencode($ano) . "&mes=" . urlencode($mes));
          exit();
      }
      $data = data_digitada(campo_prod("dt"));   // como no pagamento: 31/02 é recusado

      // O COMPROVANTE ANEXADO (09/12/2026): como em Despesas da Rede — o pagamento e a cópia gravam juntos
      // (lanca_com_comprovante()), arquivo recusado não grava nada, e com arquivo o texto do Comprovante é ignorado.
      $anexo = anexo_do_post();
      $anexo_recusado = is_array($anexo) && empty($anexo['ok']);

      $tra = (!$data || $anexo_recusado) ? null
           : ($anexo
              ? lanca_com_comprovante(function () use ($data) {
                    return lanca_pagamento_a_produtor_da_rede($data,
                        campo_prod("con_produtor"), valor_digitado_prod(campo_prod("valor")),
                        campo_prod("origem"), campo_prod("historico"), '');
                }, 'rede', null, $anexo)
              : lanca_pagamento_a_produtor_da_rede($data,
                    campo_prod("con_produtor"), valor_digitado_prod(campo_prod("valor")),
                    campo_prod("origem"), campo_prod("historico"), campo_prod("comprovante")));

      adiciona_mensagem_status($tra ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
          $anexo_recusado
            ? "Não registrado. " . ((isset($anexo['erro']) && is_string($anexo['erro']) && $anexo['erro'] !== '')
                                    ? $anexo['erro'] : "Mande uma foto ou o PDF do comprovante.")
            : ($tra ? "Pagamento lançado na conta do produtor." . ($anexo ? " O comprovante vai ao Drive esta noite." : "")
                    : "Não foi possível lançar o pagamento. Confira a data, o valor, o produtor"
                    . " e a conta de origem." . ($anexo ? " O arquivo anexado não foi guardado: anexe-o de novo." : "")));

      // POST-redirect-GET: volta para o mês em que se estava, e um F5 não repete o
      // pagamento — que aqui seria pagar duas vezes.
      redireciona("contas_produtores.php?ano=" . urlencode($ano) . "&mes=" . urlencode($mes));
      exit();
  }

  top();
  abas_financeiras('produtores', 'produtores');   // Finanças Produtores (10/12/2026)
  echo(aviso_so_leitura_financas_produtores());

  // o produtor cuja linha está aberta para pagamento
  $pagar = request_get("pagar", "");
  if (!is_string($pagar) && !is_int($pagar)) $pagar = "";
  if (!ctype_digit((string)$pagar) || (int)$pagar <= 0) $pagar = "";
  if (!$pode_pagar) $pagar = "";   // quem só lê não abre a linha de pagamento

  $origens = contas_de_destino_do_tipo('rede');
  // a conta de passagem não paga produtor: ela é para custo da Rede pago a quem não é produtor
  $id_passagem = conta_de_passagem();
  if (is_array($origens) && $id_passagem) unset($origens[$id_passagem]);
  // conta de cada produtor, para o formulário saber onde lançar
  // O NOME COMPLETO vem junto: no quadro de pagamento ele é o que confirma que se está
  // pagando quem se pretendia. A tabela mostra o nome curto, que é ambíguo entre
  // produtores parecidos — e um pagamento no produtor errado é dos erros mais caros de
  // desfazer, porque some do saldo de um e aparece no de outro.
  $conta_de   = array();
  $completo_de = array();
  $res_cp = executa_sql("SELECT c.con_id, c.con_forn, f.forn_nome_completo "
          . "FROM contas c JOIN fornecedores f ON f.forn_id = c.con_forn "
          . "WHERE c.con_tipo = 'produtor'");
  while ($res_cp && $rcp = mysqli_fetch_array($res_cp, MYSQLI_ASSOC))
  {
      $conta_de[(int)$rcp['con_forn']]    = (int)$rcp['con_id'];
      $completo_de[(int)$rcp['con_forn']] = (string)$rcp['forn_nome_completo'];
  }

  $mesa  = posicao_dos_produtores($de, $ate);
  // desde a data de corte: a posição acumulada, que é a fila de quem espera receber
  $desde = posicao_dos_produtores(DATA_CORTE_FINANCEIRO, '2200-01-01 00:00:00', true);   // com a abertura de cada um

  $acum = array();
  foreach ((array)$desde as $d) $acum[$d['forn_id']] = $d;

  // QUEM TEM CONTA ABERTA APARECE, mesmo sem movimento no mês escolhido. A pergunta que
  // esta tela responde é "a quem devemos", e ela não é sobre o mês: produtor que entregou
  // em maio e não foi pago segue esperando em agosto, e some da lista justamente quando
  // já esperou demais. O contrário também conta — pago a mais é dinheiro que saiu e não
  // voltou, e sumir de vista é como ele vira prejuízo.
  //
  // Entram com as colunas do MÊS zeradas, que é a verdade: no mês não houve nada.
  $tem_no_mes = array();
  foreach ((array)$mesa as $m) $tem_no_mes[$m['forn_id']] = true;

  $pendentes = array();
  foreach ((array)$desde as $d)
  {
      if (isset($tem_no_mes[$d['forn_id']]))  continue;
      if (abs($d['saldo']) < 0.005)           continue;

      $pendentes[] = array(
          'forn_id'   => $d['forn_id'],
          'nome'      => $d['nome'],
          'arquivado' => $d['arquivado'],
          'a_receber' => 0.0,
          'pago'      => 0.0,
          'saldo'     => 0.0,
          'tipo'      => isset($d['tipo']) ? $d['tipo'] : null,
          // marca a linha: sem isso ela se lê como "entregou nada e recebeu nada neste
          // mês", que é verdade mas não é o motivo de ela estar aqui
          'so_pendencia' => true,
      );
  }

  if (is_array($mesa) && count($pendentes)) $mesa = array_merge($mesa, $pendentes);
  // A FILA DE QUEM ESPERA, SEMPRE (11/12/2026): a tabela sai do servidor pela falta acumulada, da maior para a menor,
  // que é a ordem inicial. A pessoa troca no lugar, por Nome ou Pendente no mês (js/ordem-produtores.js).
  if (is_array($mesa)) $mesa = ordena_pela_fila_de_quem_espera($mesa, $acum);

  $nome_mes = array(1=>'janeiro',2=>'fevereiro',3=>'março',4=>'abril',5=>'maio',6=>'junho',
                    7=>'julho',8=>'agosto',9=>'setembro',10=>'outubro',11=>'novembro',12=>'dezembro');

  escreve_mensagem_status();
?>

<?php if (comprovantes_ligados()) aviso_de_envio_atrasado_de_lancamentos(lancamentos_com_envio_atrasado('rede'));   // o comprovante anexado que não chega ao Drive (09/12/2026) ?>
<legend>Produtores &middot; <?php echo(h($nome_mes[$mes] . ' de ' . $ano)); ?></legend>

<?php
  // O MÊS DA TELA vai no formulário (data-mes/data-ano) para o script devolver o seletor a ele quando
  // a página volta pelo navegador; autocomplete="off" impede o navegador de repor sozinho o mês que
  // a pessoa tinha escolhido e deixar o seletor dizendo um mês e a tabela mostrando outro.
?>
<form id="cp-periodo" class="form-inline hidden-print" method="get" action="contas_produtores.php" autocomplete="off"
      data-mes="<?php echo(h($mes)); ?>" data-ano="<?php echo(h($ano)); ?>">
  <div class="form-group">
    <label for="mes">Mês:&nbsp;</label>
    <select id="mes" name="mes" class="form-control">
      <?php foreach ($nome_mes as $m => $nm) { ?>
      <option value="<?php echo(h($m)); ?>"<?php echo($m === $mes ? ' selected' : ''); ?>><?php echo(h($nm)); ?></option>
      <?php } ?>
    </select>
  </div>
  &nbsp;
  <div class="form-group">
    <select id="ano" name="ano" class="form-control">
      <?php for ($a = (int)date('Y') + 1; $a >= 2024; $a--) { ?>
      <option value="<?php echo(h($a)); ?>"<?php echo($a === $ano ? ' selected' : ''); ?>><?php echo(h($a)); ?></option>
      <?php } ?>
    </select>
  </div>
  &nbsp;&nbsp;
  <?php
    // A ORDEM DA TABELA (11/12/2026): três ordens fixas, sem crescente nem decrescente, para não poluir de opções. O
    // clique reordena no lugar, sem recarregar (js/ordem-produtores.js), e a escolha fica lembrada no navegador. O
    // grupo só aparece quando o script roda: sem ele, o botão não faria nada. Pendente acumulado vem apertado porque é
    // nessa ordem que o servidor manda a tabela.
  ?>
  <div class="form-group cp-ordem-grupo" style="display:none">
    <label id="cp-ordem-rotulo">Ordenar por:&nbsp;</label>
    <div class="btn-group btn-group-sm" role="group" aria-labelledby="cp-ordem-rotulo">
      <button type="button" class="btn btn-default cp-ordem" data-ordem="nome" aria-pressed="false">Nome</button>
      <button type="button" class="btn btn-default cp-ordem" data-ordem="mes" aria-pressed="false">Pendente no mês</button>
      <button type="button" class="btn btn-primary active cp-ordem" data-ordem="acumulado" aria-pressed="true">Pendente acumulado</button>
    </div>
  </div>
</form>
<p id="cp-carregando" class="text-info hidden-print" style="display: none; margin: 10px 0 0;" role="status" aria-live="polite">
  <i class="glyphicon glyphicon-refresh cp-gira"></i> <span class="cp-texto">carregando…</span>
</p>
<br>

<style>
  /* Enquanto o mês novo carrega, a tabela do anterior esmaece e não responde ao clique. */
  #cp-conteudo.cp-esmaecido { opacity: .35; pointer-events: none; transition: opacity .15s; }
  .cp-gira { display: inline-block; animation: cp-gira 1s linear infinite; }
  @keyframes cp-gira { to { transform: rotate(360deg); } }
  @media (prefers-reduced-motion: reduce) { .cp-gira { animation: none; } #cp-conteudo.cp-esmaecido { transition: none; } }
  /* A cor do Pendente do mês (classe_da_falta_no_mes). O id na frente vence o azul da linha do produtor
     aberto, que no Bootstrap cobriria a cor da célula; vale também para as amostras do texto. */
  #cp-conteudo .falta-a-pagar     { background-color: #fcf8e3; }
  #cp-conteudo .falta-pago-a-mais { background-color: #dff0d8; }
</style>
<?php
  // A versão no endereço do script é a data do arquivo: cada deploy que o muda faz o navegador buscar o novo.
  $v_ordem = is_file(__DIR__ . '/js/ordem-produtores.js') ? filemtime(__DIR__ . '/js/ordem-produtores.js') : false;
?>
<script src="js/ordem-produtores.js<?php echo($v_ordem ? '?v=' . (int)$v_ordem : ''); ?>"></script>
<div id="cp-conteudo">

<?php if ($mesa === null || $desde === null) { ?>

  <div class="alert alert-danger">
    <strong>Não foi possível montar a posição dos produtores.</strong><br>
    Tente de novo daqui a alguns minutos.
  </div>

<?php } else { ?>

<table class="table table-bordered table-condensed table-striped">
  <thead>
    <tr>
      <?php
        // A MARCA DA ORDEM no título da coluna usada, só indicativa: "Pendente" aparece duas vezes, e o botão sozinho
        // não diz qual delas. O script mostra a da ordem que vale; sem ele, fica a do Pendente acumulado, a ordem do
        // servidor. (A coluna se chamava "Falta" até 11/12/2026.)
      ?>
      <th rowspan="2">Produtor <i class="glyphicon glyphicon-sort-by-alphabet cp-ordem-icone" data-ordem="nome" title="em ordem de nome" aria-hidden="true" style="display:none"></i></th>
      <th rowspan="2" class="hidden-print"></th>
      <th colspan="3" class="text-center">No mês</th>
      <th colspan="3" class="text-center">Acumulado desde <?php echo(h(date('m/Y', strtotime(DATA_CORTE_FINANCEIRO)))); ?></th>
    </tr>
    <tr>
      <th class="text-right">A pagar</th>
      <th class="text-right">Pago</th>
      <th class="text-right"><i class="glyphicon glyphicon-sort-by-attributes-alt cp-ordem-icone" data-ordem="mes" title="do maior para o menor" aria-hidden="true" style="display:none"></i> Pendente</th>
      <th class="text-right">A pagar</th>
      <th class="text-right">Pago</th>
      <th class="text-right"><i class="glyphicon glyphicon-sort-by-attributes-alt cp-ordem-icone" data-ordem="acumulado" title="do maior para o menor" aria-hidden="true"></i> Pendente</th>
    </tr>
  </thead>
  <tbody>
  <?php
    $t = array('r'=>0.0,'p'=>0.0,'ar'=>0.0,'ap'=>0.0);
    foreach ($mesa as $f)
    {
        $a = isset($acum[$f['forn_id']]) ? $acum[$f['forn_id']]
           : array('a_receber'=>0.0,'pago'=>0.0,'saldo'=>0.0);
        $t['r'] += $f['a_receber']; $t['p'] += $f['pago'];
        $t['ar'] += $a['a_receber']; $t['ap'] += $a['pago'];
  ?>
    <?php
      $em_pagamento = ((string)$f['forn_id'] === (string)$pagar);
      $tem_conta    = isset($conta_de[(int)$f['forn_id']]);
      // O QUE FALTA é o acumulado, não o do mês: é a fila de quem espera receber, e é
      // esse o número que se paga. Vem sugerido no campo, para a pessoa conferir em vez
      // de transcrever de outra tela — mas segue editável, porque pagamento parcial e
      // adiantamento existem.
      $sugerido_pg = ($a['saldo'] > 0.005) ? formata_moeda($a['saldo']) : '';
    ?>
    <?php
      // O QUE A ORDEM PRECISA, em data-*: o nome e as duas faltas, com ponto decimal (%F não segue a localidade do PHP),
      // para o script reordenar no lugar sem ler o texto formatado das células.
    ?>
    <tr class="linha-produtor<?php echo($em_pagamento ? ' info' : ($f['arquivado'] ? ' text-muted' : '')); ?>" data-forn="<?php echo(h($f['forn_id'])); ?>"
        data-nome="<?php echo(h($f['nome'])); ?>" data-mes="<?php echo(h(sprintf('%.2F', $f['saldo']))); ?>" data-acumulado="<?php echo(h(sprintf('%.2F', $a['saldo']))); ?>">
      <td>
        <?php
          // O nome abre o extrato do produtor: cada entrega e cada pagamento, com o saldo.
          // Esta tela mostra só os totais, e é nas linhas que se acha o pagamento que não bate.
        ?>
        <a href="conta_produtor.php?forn_id=<?php echo(h($f['forn_id'])); ?>" title="ver entregas e pagamentos deste produtor"><?php echo(h($f['nome'])); ?></a>
        <?php if ($f['arquivado']) { ?>&nbsp;<span class="label label-default">arquivado</span><?php } ?>
        <?php
          // O TIPO, o do cadastro do produtor: o mesmo dos blocos "Produtores · tipo" dos seletores de
          // pagamento. Embaixo do nome, sem mexer na ordem da fila. Consulta dos tipos que não rodou: some.
          if (isset($f['tipo']) && is_string($f['tipo'])) { ?>
        <br><small class="text-muted"><?php echo(h($f['tipo'] !== '' ? $f['tipo'] : 'sem tipo')); ?></small>
        <?php } ?>
        <?php if (!empty($f['so_pendencia'])) { ?>
        <br><small class="text-muted">sem movimento no mês &mdash; está aqui pelo acumulado</small>
        <?php } ?>
      </td>
      <td class="hidden-print text-right">
        <?php if (!$pode_pagar) { ?>
        <?php } else if (!$tem_conta) { ?>
          <span class="text-muted small" title="produtor sem conta no razão: crie em Contas, no botão de criar as que faltam">sem conta</span>
        <?php } else { ?>
          <?php
            // SEM RECARREGAR. O formulário de cada produtor já vem no HTML, escondido, e
            // o botão só o mostra — a página fica exatamente onde está. Recarregando, a
            // pessoa perdia a rolagem numa lista de quase trinta linhas e precisava achar
            // de novo o produtor que tinha acabado de escolher.
          ?>
          <button type="button" class="btn btn-default btn-xs abre-pagamento"
                  data-forn="<?php echo(h($f['forn_id'])); ?>"
                  title="registrar um pagamento JÁ FEITO a este produtor — o sistema anota, não transfere">
            <i class="glyphicon glyphicon-usd"></i> <span class="rotulo"><?php echo($em_pagamento ? 'cancelar' : 'registrar'); ?></span>
          </button>
        <?php } ?>
      </td>
      <td class="text-right"><?php echo(h(formata_moeda($f['a_receber']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($f['pago']))); ?></td>
      <?php $cor_falta = classe_da_falta_no_mes($f['saldo']);   // amarelo: falta pagar; verde: pagou-se mais ?>
      <td class="text-right<?php echo($cor_falta !== '' ? ' ' . $cor_falta : ''); ?>"><?php echo(h(formata_moeda($f['saldo']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($a['a_receber']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($a['pago']))); ?></td>
      <td class="text-right<?php echo($a['saldo'] > 0.005 ? ' text-danger' : ''); ?>">
        <strong><?php echo(h(formata_moeda($a['saldo']))); ?></strong>
      </td>
    </tr>
    <?php if ($tem_conta && $pode_pagar) { ?>
    <tr class="linha-pagamento" data-forn="<?php echo(h($f['forn_id'])); ?>"<?php echo($em_pagamento ? '' : ' style="display:none;"'); ?>>
      <td colspan="8" style="background:#f7f7f7;">
        <?php if (!count((array)$origens)) { ?>
          <div class="alert alert-warning" style="margin:8px 0;">
            <strong>Nenhuma conta da Rede cadastrada.</strong><br>
            Todo pagamento sai de uma conta, e sem nenhuma cadastrada não há de onde
            lançar. Cadastre em <a href="contas.php">Contas</a>.
          </div>
        <?php } else { ?>
        <?php
          // QUEM SE ESTÁ PAGANDO, dito por extenso e em destaque. A linha da tabela traz
          // só o nome curto, e entre produtores parecidos ele é ambíguo — pagamento
          // lançado no produtor errado some do saldo de um e aparece no de outro, e
          // desfazer exige dois lançamentos e a explicação dos dois.
          $nome_completo_pg = isset($completo_de[(int)$f['forn_id']]) ? $completo_de[(int)$f['forn_id']] : '';
        ?>
        <p style="margin:4px 0 10px;">
          Registrando pagamento a
          <strong style="font-size:larger;"><?php echo(h($f['nome'])); ?></strong>
          <?php if ($nome_completo_pg !== '' && $nome_completo_pg !== $f['nome']) { ?>
          <span class="text-muted">&mdash; <?php echo(h($nome_completo_pg)); ?></span>
          <?php } ?>
        </p>
        <?php
          // AUTOCOMPLETE="OFF" (revisão final, 11/12/2026): ao Voltar para esta tela, o navegador devolve o que se
          // digitou pela POSIÇÃO dos formulários, que são todos iguais. Com a ordem trocada entre a saída e a volta
          // (outra aba, a ordem do servidor depois de um pagamento, navegador que não guarda a escolha), o valor e o
          // histórico de um produtor reapareciam no formulário de outro — e pagamento lançado no produtor errado é dos
          // erros mais caros de desfazer. O preço: o que se digitou não volta nem no formulário certo.
        ?>
        <form method="post" action="contas_produtores.php" autocomplete="off" style="margin:8px 0;">
          <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />
          <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
          <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />
          <input type="hidden" name="con_produtor" value="<?php echo(h($conta_de[(int)$f['forn_id']])); ?>" />

          <div class="row">
            <div class="col-sm-3">
              <label for="pg_dt">Data</label>
              <input type="text" id="pg_dt" name="dt" class="form-control data" required="required"
                     value="<?php echo(h(date('d/m/Y'))); ?>" />
            </div>
            <div class="col-sm-3">
              <?php
                // O NOME NÃO SE REPETE nos campos: a linha de cima do quadro já diz de
                // quem é, com nome curto e completo. Repetir em cada rótulo alonga o
                // campo sem acrescentar nada, e empurra o valor para fora da vista.
              ?>
              <label for="pg_valor">Valor pago</label>
              <input type="text" id="pg_valor" name="valor" class="form-control numero" required="required"
                     value="<?php echo(h($sugerido_pg)); ?>" />
              <span class="help-block small">
                <?php echo($sugerido_pg !== '' ? 'Vem preenchido com o que falta — confira e ajuste.'
                                               : 'Nada consta em aberto para este produtor.'); ?>
              </span>
            </div>
            <div class="col-sm-6">
              <label for="pg_origem">Sai da conta</label>
              <select id="pg_origem" name="origem" class="form-control">
                <?php foreach ($origens as $cid => $rot) { ?>
                <option value="<?php echo(h($cid)); ?>"><?php echo(h($rot)); ?></option>
                <?php } ?>
              </select>
            </div>
          </div>

          <div class="row" style="margin-top:8px;">
            <div class="col-sm-5">
              <label for="pg_historico">Descrição</label>
              <input type="text" id="pg_historico" name="historico" class="form-control" maxlength="200"
                     placeholder="Referente a que entrega, ou o mês pago" />
            </div>
            <div class="col-sm-4">
              <?php
                // MESMO CAMPO do pagamento de cestante, e pelo mesmo motivo: é o que
                // transforma "consta que pagamos" em "aqui está". Quem cobra de novo por
                // engano é justamente quem não achou o registro. Opcional — pagamento em
                // dinheiro não tem link, e exigir um faria inventar.
              ?>
              <?php $id_comp = 'pg_comprovante_' . (int)$f['forn_id'];   // um por produtor: os formulários estão todos na página ?>
              <label for="<?php echo(h($id_comp)); ?>">Comprovante</label>
              <input type="text" id="<?php echo(h($id_comp)); ?>" name="comprovante" class="form-control" maxlength="300"
                     placeholder="link do comprovante, ou como identificá-lo" />
              <?php campo_de_anexo($id_comp);   // ou a foto ou o PDF, que vai ao Drive à noite (09/12/2026) ?>
            </div>
            <div class="col-sm-3" style="padding-top:24px;">
              <button class="btn btn-success" type="submit">
                <i class="glyphicon glyphicon-ok glyphicon-white"></i> lançar pagamento
              </button>
            </div>
          </div>
        </form>
        <?php } ?>
      </td>
    </tr>
    <?php } ?>
  <?php } ?>
  <?php if (!count($mesa)) { ?>
    <tr><td colspan="8">Nenhum produtor com entrega ou pagamento em <?php echo(h($nome_mes[$mes] . ' de ' . $ano)); ?>.</td></tr>
  <?php } else { ?>
    <tr class="active">
      <th>total</th>
      <th class="hidden-print"></th>
      <th class="text-right"><?php echo(h(formata_moeda($t['r']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($t['p']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($t['r'] - $t['p']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($t['ar']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($t['ap']))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($t['ar'] - $t['ap']))); ?></th>
    </tr>
  <?php } ?>
  </tbody>
</table>
<script>if (window.OrdemProdutores) OrdemProdutores.inicia(document);</script>

<p class="small text-muted">
  <strong>A pagar</strong> é o que o produtor entregou e Finanças confirmou — o mesmo
  número da Previsão de Pagamento, a preço de compra. Ele é <strong>calculado</strong>, não
  gravado: acompanha a confirmação e não pode divergir dela.
  <br><strong>Pago</strong> vem do razão, e junta os dois caminhos: o cestante que pagou
  direto ao produtor e o núcleo que pagou por ele.
  <br>No <strong>Pendente</strong> do mês, <span class="falta-a-pagar">&nbsp;amarelo&nbsp;</span> é o que ainda falta pagar
  das entregas do mês, e <span class="falta-pago-a-mais">&nbsp;verde&nbsp;</span> é quando se pagou mais do que elas pediram —
  pagamento de entrega de outro mês, adiantamento ou produtor errado.
  <br><strong>Pendente</strong> acumulado é a fila de quem espera receber. Negativo quer dizer
  que se pagou mais do que foi confirmado — adiantamento, ou pagamento lançado no produtor
  errado; nos dois casos vale olhar.
  <br>Produtor que aparece só na coluna de pago não entregou no período: recebeu por
  entrega de outro mês, ou o lançamento está no produtor errado.
</p>

<?php } ?>

</div>

<script type="text/javascript">
	// TROCAR O MÊS RECARREGA A PÁGINA, e até a nova chegar a antiga continua na tela: o seletor já
	// mostra o mês novo e a tabela ainda é a do anterior. O aviso diz o que está vindo, e a tabela
	// velha esmaece e para de responder ao clique, para ninguém ler os números do mês anterior
	// como se fossem do novo. Ao voltar pelo navegador, a página pode vir da memória ainda com o
	// aviso aceso e o seletor no mês escolhido: o pageshow (que também roda na carga normal)
	// apaga o aviso e devolve o seletor ao mês que a tela mostra.
	(function () {
		var form = document.getElementById('cp-periodo');
		var aviso = document.getElementById('cp-carregando');
		var conteudo = document.getElementById('cp-conteudo');
		if (!form || !aviso) return;
		var mes = form.elements['mes'], ano = form.elements['ano'];
		function troca() {
			aviso.querySelector('.cp-texto').textContent = 'carregando '
				+ mes.options[mes.selectedIndex].text + ' de ' + ano.options[ano.selectedIndex].text + '…';
			aviso.style.display = '';
			if (conteudo) conteudo.classList.add('cp-esmaecido');
			form.submit();
		}
		mes.addEventListener('change', troca);
		ano.addEventListener('change', troca);
		window.addEventListener('pageshow', function () {
			aviso.style.display = 'none';
			if (conteudo) conteudo.classList.remove('cp-esmaecido');
			mes.value = form.getAttribute('data-mes');
			ano.value = form.getAttribute('data-ano');
		});
	})();
</script>

<script type="text/javascript">
	// O rodapé (footer.inc.php) já liga o calendário em todo campo .data; esta chamada repete
	// as mesmas opções e não muda nada — o plugin ignora o segundo pedido no mesmo campo.
	$(function() {
		$(".data").datepicker({
			format: 'dd/mm/yyyy',
			language: 'pt-BR',
			autoclose: true
		});
	});

	// ABRE E FECHA NO LUGAR. O formulário de cada produtor já veio no HTML, escondido —
	// abrir é mostrar o que está aqui, e a página não se mexe. Antes recarregava, e numa
	// lista de quase trinta linhas a pessoa perdia a rolagem e precisava achar de novo o
	// produtor que tinha acabado de escolher.
	$(function() {
		$('.abre-pagamento').on('click', function () {
			var forn  = $(this).data('forn');
			var linha = $('tr.linha-pagamento[data-forn="' + forn + '"]');
			var abrir = !linha.is(':visible');

			// um de cada vez: dois formulários abertos convidam a preencher um e
			// confirmar o outro
			$('tr.linha-pagamento').hide();
			$('tr.linha-produtor').removeClass('info');
			$('.abre-pagamento .rotulo').text('registrar');

			if (abrir) {
				linha.show();
				$('tr.linha-produtor[data-forn="' + forn + '"]').addClass('info');
				$(this).find('.rotulo').text('cancelar');
				linha.find('input[name="valor"]').focus();
			}
		});
	});
</script>

<?php footer(); ?>
