<?php
  require  "common.inc.php";
  // require_once e __DIR__ pelo mesmo motivo do conta_cestante.php: a página que
  // alcançar o menu antes daqui morreria por redeclaração de função.
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/correcao.inc.php");   // correção na avaliação, até 31/12/2026
  require_once(__DIR__ . "/comprovante.inc.php");   // o comprovante anexado ao lançar (09/12/2026)
  require_once(__DIR__ . "/anexar_depois.inc.php");   // e o anexado depois, numa despesa já lançada (09/12/2026)

  // DEPOIS DE GRAVAR, A TELA VOLTA NO MESMO RECORTE. Com um mês escolhido, volta no mês da data
  // lançada, para o lançamento novo aparecer na tabela: quem está em setembro e lança com a
  // data de hoje vai parar em novembro, e isso também é um aviso. Sem mês, volta com tudo.
  function url_de_volta_ao_caixa($nuc_id, $dt_lancada)
  {
      $url = "conta_nucleo.php?nuc_id=" . urlencode($nuc_id);
      $mes = request_get("mes", "");
      // sem mês válido, quem lançou estava em "todos os meses": volta nele com mes= vazio, porque
      // sem o parâmetro a tela abriria no mês lembrado entre as abas
      if (!mes_valido($mes)) return $url . "&mes=";
      $mes_lancado = is_string($dt_lancada) ? substr($dt_lancada, 0, 7) : "";
      return $url . "&mes=" . urlencode(mes_valido($mes_lancado) ? $mes_lancado : $mes);
  }

  verifica_seguranca();

  // O núcleo em foco sai de nucleo_do_caixa_em_foco(), e não de um bloco escrito aqui:
  // a spec exige o escopo IMPOSTO e não sugerido, e esta tela e a do fluxo fariam duas
  // cópias da mesma regra. A função devolve "" quando não há núcleo alcançável.
  //
  // A trava do módulo tampouco passa por verifica_seguranca(): aquela função valida
  // qualquer chamada de PAP_ADM sem olhar o parâmetro (common.inc.php:103-110). Quem
  // recusa é pode_lancar_no_caixa(), lá dentro: a Rede (Finanças ou Administrador), ou o papel do núcleo.
  //
  // Antes de top(), para a recusa sair com o cabeçalho ainda não enviado.
  $manda_em_todos = alcanca_todo_nucleo();
  $nuc_id = nucleo_do_caixa_em_foco(request_get("nuc_id", ""));

  if ($nuc_id === "")
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // Núcleo que a tela não confirmou existir não recebe afirmação nenhuma sobre dinheiro:
  // um id sem núcleo não tem lançamento, o saldo sairia zero e a tela diria "em dia".
  $res_nuc = executa_sql("SELECT nuc_id, nuc_nome_curto FROM nucleos WHERE nuc_id = " . prep_para_bd($nuc_id));
  $nucleo  = $res_nuc ? mysqli_fetch_array($res_nuc, MYSQLI_ASSOC) : null;

  if (!$nucleo)
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Núcleo não encontrado.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // Campo de texto vindo do POST. request_get devolve ARRAY quando alguém manda
  // `mv_valor[]`, e converter array em string emite warning na tela; aqui vira "".
  function campo_texto($nome)
  {
      $v = request_get($nome, "");
      return (is_string($v) || is_int($v) || is_float($v)) ? trim((string)$v) : "";
  }

  // O AJUSTE CHEGA PELA MESMA AÇÃO do formulário de movimento, e por isso vem antes
  // dele: quem distingue os dois é o campo aj_form.
  // SÓ POR POST (09/12/2026), como Despesas da Rede e a correção de despesa: request_get() lê também a URL, e o cookie
  // de sessão (SameSite=Lax) vai junto num link aberto de outro site — sem esta trava, um link forjado
  // lançaria um ajuste no caixa para quem cuida das finanças e o abrisse. O formulário é POST; nada legítimo
  // chega aqui por GET.
  if (request_get("action", "") == ACAO_SALVAR && request_get("aj_form", "") === "1"
      && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
  {
      $con_aj = conta_do_nucleo($nuc_id);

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
      $delta_aj = delta_do_ajuste('nucleo', (string)request_get("aj_sentido", ""), $valor_aj);

      $tra_aj = ($dt_aj && $delta_aj !== null)
              ? lanca_ajuste($con_aj, $dt_aj, $delta_aj,
                             (string)request_get("aj_motivo", ""),
                             array('comprovante' => trim((string)request_get("aj_comprovante", ""))))
              : null;

      adiciona_mensagem_status($tra_aj ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
          $tra_aj ? "Ajuste lançado."
                  : "Não foi possível lançar o ajuste. Confira a data, o valor e o motivo.");
      redireciona(url_de_volta_ao_caixa($nuc_id, $tra_aj ? $dt_aj : null));
      exit();
  }

  // CORRIGIR UMA DESPESA NO LUGAR, no prazo de edição — o mesmo da Rede (09/12/2026): o mês atual e o anterior, e até
  // 31/12/2026 qualquer despesa desde o corte. A regra (quem pode, o prazo, o que vale) é toda de edita_despesa_do_nucleo():
  // a tela só lê o formulário. Só por
  // POST, e com ação própria, para não se confundir com o lançar logo abaixo.
  // ANEXAR O COMPROVANTE DEPOIS, numa despesa já lançada (09/12/2026). A regra e a gravação são de anexa_depois(), que
  // confere tudo de novo — a tela só esconde o clipe. Só por POST; a foto ou o PDF vem em base64, nunca multipart.
  if (request_get("action", "") === "anexar_despesa"
      && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
  {
      $r_anx = anexa_depois(request_get("tra_id", ""), anexo_do_post());
      adiciona_mensagem_status($r_anx['ok'] ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO, $r_anx['mensagem']);
      redireciona(url_de_volta_ao_caixa($nuc_id, null));
      exit();
  }

  if (request_get("action", "") === "corrigir_despesa"
      && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
  {
      $data  = data_digitada(request_get("cd_dt", ""));
      $valor = request_get("cd_valor", "");
      $valor = is_string($valor) || is_int($valor) || is_float($valor)
             ? (float)str_replace(',', '.', str_replace('.', '', trim((string)$valor))) : 0;

      $ok = $data && edita_despesa_do_nucleo(request_get("tra_id", ""), $data, $valor,
                request_get("cd_categoria", ""), request_get("cd_favorecido", ""),
                request_get("cd_historico", ""),
                // sem o campo (o formulário mostrava a marca do anexado), null: o comprovante gravado não é tocado
                isset($_POST['cd_comprovante']) ? request_get("cd_comprovante", "") : null,
                // depois da correção livre a caixa não aparece: null deixa a marca como está, como na Rede
                correcao_livre() ? (request_get("cd_provisorio", "") === "1") : null);

      adiciona_mensagem_status($ok ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
          $ok ? "Despesa corrigida."
              : "Não foi possível corrigir. Confira a data (dd/mm/aaaa, do corte até hoje), o valor e a categoria.");
      redireciona(url_de_volta_ao_caixa($nuc_id, $ok ? $data : null));
      exit();
  }

  // SÓ POR POST (09/12/2026), como Despesas da Rede e a correção de despesa: request_get() lê também a URL, e o cookie
  // de sessão (SameSite=Lax) vai junto num link aberto de outro site — sem esta trava, um link forjado
  // lançaria no caixa para quem cuida das finanças e o abrisse. O formulário é POST; nada legítimo
  // chega aqui por GET.
  if (request_get("action", "") == ACAO_SALVAR
      && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
  {
      // O nuc_id do POST NÃO é consultado aqui: o núcleo é o que já foi imposto e
      // autorizado lá em cima. O campo escondido do formulário serve só para o
      // responsável de finanças não perder o núcleo em foco ao gravar.
      $tipo = request_get("mv_tipo", "");
      if (!is_string($tipo)) $tipo = "";

      // A conta só é lida nos dois lançamentos que TÊM conta do outro lado. Em despesa
      // e outra receita quem recebe é o motorista ou o doador, que não têm cadastro —
      // a função usa a conta de contrapartida e ignora o que vier aqui.
      $contraparte = ($tipo === 'pagamento_produtor') ? request_get("mv_produtor", "")
                   : (($tipo === 'repasse')           ? request_get("mv_rede", "") : null);

      // A data é lida como a do pagamento: data_digitada() devolve 'Y-m-d' ou null e
      // recusa data impossível (31/02 não vira 03/03). Campo digitado torto cai na
      // mensagem de recusa, e não derruba a página.
      $data  = data_digitada(request_get("mv_dt", ""));
      $valor = request_get("mv_valor", "");
      $valor = is_string($valor) || is_int($valor) || is_float($valor)
             ? (float)str_replace(',', '.', str_replace('.', '', trim((string)$valor))) : 0;

      // O COMPROVANTE ANEXADO (09/12/2026): a foto ou o PDF vem em base64 (anexo_tipo e anexo, num POST comum — nunca
      // multipart) e espera a passada da noite preso ao lançamento (lanca_com_comprovante()). Arquivo recusado não grava
      // nada e diz por quê; com arquivo, o texto do Comprovante é ignorado, porque o link do Drive entra sozinho.
      $anexo = anexo_do_post();
      $anexo_recusado = is_array($anexo) && empty($anexo['ok']);
      $extras_mv = array(
          'categoria'   => request_get("mv_categoria", ""),
          'favorecido'  => request_get("mv_favorecido", ""),
          'historico'   => request_get("mv_historico", ""),
          'comprovante' => request_get("mv_comprovante", ""),
          // valor que ainda poderá ser alterado; a função só aceita em despesa
          'provisorio'  => request_get("mv_provisorio", "") === "1" && correcao_livre(),
      );
      if ($anexo && !$anexo_recusado) unset($extras_mv['comprovante']);

      $tra = null;
      if ($data && !$anexo_recusado)
          $tra = ($anexo)
               ? lanca_com_comprovante(function () use ($nuc_id, $tipo, $data, $valor, $contraparte, $extras_mv) {
                     return lanca_movimento_nucleo($nuc_id, $tipo, $data, $valor, $contraparte, $extras_mv);
                 }, 'nucleos', $nuc_id, $anexo)
               : lanca_movimento_nucleo($nuc_id, $tipo, $data, $valor, $contraparte, $extras_mv);

      // A recusa não diz QUAL guarda barrou, de propósito: lanca_movimento_nucleo()
      // não distingue engano de quem digitou e POST forjado, e as duas se tratam igual.
      // A mensagem lista o que a tela sabe conferir, que é o que ajuda quem errou.
      // "Confira a conta de destino" manda conferir um campo que a tela nem mostrou
      // quando não há produtor com conta aberta — e aí a recusa parece defeito.
      $sem_produtor = ($tipo === 'pagamento_produtor')
                   && !count((array)contas_de_destino_do_tipo('produtor'));
      // O custo da Rede sem descrição tem recusa própria (05/12/2026): a Rede só o casa com a despesa se souber o que
      // foi pago, e lanca_movimento_nucleo() recusa sem ela.
      $hist_mv = request_get("mv_historico", "");
      $sem_descricao_cr = ($tipo === 'custo_rede')
                       && trim((is_string($hist_mv) || is_int($hist_mv)) ? (string)$hist_mv : '') === '';

      // o anexo bom que se perde porque o lançamento foi recusado por outro motivo: o rascunho volta, o arquivo não
      $perdeu_anexo = (!$tra && $anexo && !$anexo_recusado) ? " O arquivo anexado não foi guardado: anexe-o de novo." : "";
      adiciona_mensagem_status($tra ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
          ($tra ? ($anexo ? "Lançamento registrado. O comprovante vai ao Drive esta noite." : "Lançamento registrado.")
               : ($anexo_recusado
                   ? "Não registrado. " . ((isset($anexo['erro']) && is_string($anexo['erro']) && $anexo['erro'] !== '')
                                           ? $anexo['erro'] : "Mande uma foto ou o PDF do comprovante.")
               : ($sem_produtor
                   ? "Nenhum produtor tem conta aberta, então não há como registrar pagamento"
                   . " a produtor. Quem abre essas contas é a administração, na tela de Contas."
                   : ($sem_descricao_cr
                       ? "Não registrado. Custo da Rede pago pelo núcleo: escreva na descrição o que foi pago."
                       : "Não foi possível registrar. Confira a data, o valor, a conta de destino"
                       . " e — se for despesa — a categoria.")))) . $perdeu_anexo);

      // O POST-redirect-GET existe para um F5 não relançar — numa tela de dinheiro
      // isso não é incômodo, é dano. Mas RECUSA não gravou nada, então não há reenvio
      // a temer, e devolver o formulário em branco cobra o preço do redirect sem a
      // contrapartida: quem esqueceu o valor perdia junto a data, a categoria, a conta
      // e a descrição que já tinha digitado.
      //
      // O rascunho atravessa o redirect pela sessão, do mesmo jeito que a mensagem de
      // status (common.inc.php:401), e é lido UMA vez só — senão reaparece na visita
      // seguinte, quando já não é rascunho de ninguém.
      if ($tra) unset($_SESSION['caixa.rascunho']);
      else $_SESSION['caixa.rascunho'] = array(
          'nuc'         => $nuc_id,
          'tipo'        => $tipo,
          'dt'          => campo_texto("mv_dt"),
          'valor'       => campo_texto("mv_valor"),
          'categoria'   => campo_texto("mv_categoria"),
          'rede'        => campo_texto("mv_rede"),
          'produtor'    => campo_texto("mv_produtor"),
          'favorecido'  => campo_texto("mv_favorecido"),
          'historico'   => campo_texto("mv_historico"),
          'comprovante' => campo_texto("mv_comprovante"),
          'provisorio'  => campo_texto("mv_provisorio"),
      );

      redireciona(url_de_volta_ao_caixa($nuc_id, $tra ? $data : null));
      exit();
  }

  top();
  abas_financeiras('nucleo', 'caixa');
  aviso_da_correcao_livre();
  // o comprovante anexado que não chega ao Drive (09/12/2026)
  if (comprovantes_ligados()) aviso_de_envio_atrasado_de_lancamentos(lancamentos_com_envio_atrasado('nucleos', $nuc_id));

  $extrato = extrato_do_nucleo($nuc_id);
  $nao_deu = ($extrato === null);
  $saldo   = $nao_deu ? null : (count($extrato) ? end($extrato)['saldo'] : 0.0);

  // O MÊS DO EXTRATO, quando há um: o escolhido, ou o lembrado entre as abas (abaixo). Sem mês, a
  // tabela mostra tudo; com mês, só as linhas dele e, na ponta de baixo, o saldo de antes, de onde
  // o mês partiu. O "Em caixa" do alto continua sendo o de hoje.
  //
  // SEM MÊS NO ENDEREÇO, vale o mês lembrado entre as abas (como a chamada em Entregas); sem mês
  // lembrado, tudo. "Todos os meses" chega como mes= vazio: é escolha desta visão, e não apaga o
  // mês lembrado. Mês válido no endereço manda e passa a ser o lembrado.
  $mes_pedido = request_get("mes", null);
  if ($mes_pedido === null) $mes_extrato = mes_lembrado();
  else
  {
      $mes_extrato = (is_string($mes_pedido) && mes_valido($mes_pedido)) ? $mes_pedido : "";
      if ($mes_extrato !== "") lembra_mes($mes_extrato);
  }
  $recorte = (!$nao_deu && $mes_extrato !== "") ? recorte_do_mes($extrato, $mes_extrato) : null;
  $linhas_extrato = $recorte ? $recorte['linhas'] : (array)$extrato;
  $meses_extrato = $nao_deu ? array() : meses_do_extrato($extrato);
  if ($mes_extrato !== "" && !in_array($mes_extrato, $meses_extrato, true)) { $meses_extrato[] = $mes_extrato; rsort($meses_extrato); }

  // só as contas de banco: custo da Rede pago pelo núcleo tem tipo próprio em "O que foi"
  $contas_rede = contas_da_rede_para_repasse();
  $grupos_forn = produtores_por_tipo();   // os produtores em blocos por tipo, como na tela de pagamentos
  $categorias  = categorias_de_despesa();
  $hoje        = date('d/m/Y');

  // Rascunho de uma tentativa recusada, se houver. O nuc_id faz parte da guarda: um
  // rascunho reaparecendo no caixa de OUTRO núcleo levaria alguém a lançar ali sem
  // perceber que os campos vieram de outra tela.
  $rascunho = array();
  if (isset($_SESSION['caixa.rascunho']) && is_array($_SESSION['caixa.rascunho'])
      && isset($_SESSION['caixa.rascunho']['nuc'])
      && (int)$_SESSION['caixa.rascunho']['nuc'] === $nuc_id)
      $rascunho = $_SESSION['caixa.rascunho'];

  unset($_SESSION['caixa.rascunho']);   // lido uma vez só, como a mensagem de status

  function rasc($rascunho, $chave, $padrao = "")
  {
      return (isset($rascunho[$chave]) && $rascunho[$chave] !== "") ? $rascunho[$chave] : $padrao;
  }

  $rotulo_tipo = array(
      // O pagamento de cestante se lança em Pagamentos Cestantes e só aparece aqui, no extrato.
      // Sem rótulo, a linha mostrava o nome interno do tipo, "pagamento", sem dizer de quem.
      'pagamento'          => 'pagamento de cestante',
      'despesa'            => 'despesa',
      'repasse'            => 'repasse à Rede',
      'custo_rede'         => 'custo da Rede pago pelo núcleo',
      'pagamento_produtor' => 'pagamento a produtor',
      'receita'            => 'outra receita (doação, rendimento)',
  );
  // Na lista de "O que foi", um exemplo ajuda a reconhecer o caso; no extrato, a linha leva só o nome.
  $dica_tipo = array('custo_rede' => ' (ex.: apoio logístico)');

  // Agrupados por dinheiro entrando e saindo, que é como quem cuida do caixa pensa —
  // e não pelo efeito no saldo, que fazia "despesa" e "repasse" parecerem a mesma coisa.
  $grupos_tipo = array(
      'Saiu dinheiro do caixa' => array('despesa', 'repasse', 'custo_rede', 'pagamento_produtor'),
      'Entrou dinheiro'        => array('receita'),
  );

  escreve_mensagem_status();
?>

<legend>Caixa do núcleo <?php echo(h($nucleo['nuc_nome_curto'])); ?></legend>

<?php if ($manda_em_todos) { ?>
<form class="form-inline hidden-print" method="get" action="conta_nucleo.php" name="frm_nucleo">
  <div class="form-group">
    <label for="nuc_id">Núcleo:&nbsp;</label>
    <select id="nuc_id" name="nuc_id" class="form-control" onchange="this.form.submit();">
      <?php foreach ((array)nucleos_com_caixa() as $id_nuc => $nome_nuc) { ?>
      <option value="<?php echo(h($id_nuc)); ?>"<?php echo(((string)$id_nuc === (string)$nuc_id) ? ' selected' : ''); ?>><?php echo(h($nome_nuc)); ?></option>
      <?php } ?>
    </select>
  </div>
</form>
<br>
<?php } ?>

<?php
  // O SALDO DE HOJE, SEMPRE. Com um mês PASSADO escolhido, o saldo no último dia dele vem ao lado,
  // com a data ("em 31/10"). "Saldo do mês" ficou de fora de propósito: lê-se como o resultado do
  // mês (o que entrou menos o que saiu), e não como o saldo no fim dele — e é justamente leitura
  // diferente por pessoa diferente que o topo não pode ter. No mês corrente os dois seriam o mesmo.
  $fim_mes = (!$nao_deu && $recorte && $mes_extrato !== "" && $mes_extrato < date('Y-m'))
           ? array('saldo'  => $recorte['saldo_final'],
                   'quando' => 'em ' . date('d/m', strtotime($mes_extrato . '-01 +1 month -1 day')))
           : null;

  // saldo null é "a consulta não rodou", e não "o caixa está zerado". Numa tela de
  // caixa a segunda leitura vira "não deve nada", que é a mentira mais cara do módulo.
  //
  // A SITUAÇÃO EM TEXTO, e não em selo colorido: dinheiro em caixa é o estado normal de
  // um núcleo, e o selo vermelho fazia parecer erro. O vermelho fica só para quando o
  // saldo não pôde ser calculado, que é erro de verdade.
  //
  // Cada cifra é um bloco que não quebra por dentro (inline-block + nowrap): no celular a segunda
  // desce inteira para a linha de baixo, em vez de partir "Em caixa em" de "31/10: R$ 80,00".
  $mostra_saldo = function ($saldo, $quando) {
      echo('<span style="display:inline-block; white-space:nowrap; margin-right:2em;">');
      if ($saldo < -0.005)
          echo('Em caixa ' . h($quando) . ': <strong>R$ ' . h(formata_moeda(-$saldo)) . '</strong>');
      else if ($saldo > 0.005)
          echo('A receber da Rede ' . h($quando) . ': <strong>R$ ' . h(formata_moeda($saldo)) . '</strong>');
      else
          echo('<strong class="text-success">Em dia ' . h($quando) . '</strong>');
      echo('</span>');
  };
  $explica_hoje = $nao_deu ? '' : (($saldo < -0.005) ? 'dinheiro que entrou e ainda não saiu — vai virar repasse ou despesa'
                                : (($saldo > 0.005) ? 'o núcleo gastou mais do que recebeu' : ''));
?>
<p id="situacao-caixa" style="font-size:larger;">
  <?php if ($nao_deu) { ?>
    <span class="label label-danger">não foi possível calcular o saldo</span>
  <?php } else { ?>
    <?php $mostra_saldo($saldo, 'hoje'); ?>
    <?php if (!$fim_mes && $explica_hoje !== '') { ?><small class="text-muted"><?php echo(h($explica_hoje)); ?></small><?php } ?>
    <?php if ($fim_mes) { ?>
    <?php $mostra_saldo($fim_mes['saldo'], $fim_mes['quando']); ?>
    <br><small class="text-muted">"hoje" conta todos os lançamentos até agora;
      <span style="white-space:nowrap;">"<?php echo(h($fim_mes['quando'])); ?>"</span> é o saldo no último dia do mês escolhido.</small>
    <?php } ?>
  <?php } ?>
</p>

<?php
  // Sem contraparte cadastrada não existe lançamento válido — contas_de_destino_do_tipo()
  // É a validação de lanca_movimento_nucleo(). As duas causas saem separadas porque
  // pedem providências diferentes: uma é esperar, a outra é cadastrar.
  $sem_rede = !is_array($contas_rede) || !count($contas_rede);
  if (!is_array($contas_rede)) { ?>
  <div class="alert alert-danger">
    <strong>Não foi possível carregar as contas de destino.</strong><br>
    Nada pode ser lançado agora. Tente de novo daqui a alguns minutos.
  </div>
<?php } else if (!count($contas_rede)) { ?>
  <div class="alert alert-warning">
    <strong>Nenhuma conta da Rede cadastrada.</strong><br>
    Despesa, repasse e outra receita precisam dizer contra qual conta da Rede foram —
    sem nenhuma cadastrada, não há como lançar. Quem cria essas contas é a administração,
    na tela de Contas.
  </div>
<?php } ?>

<?php if (!$sem_rede) { ?>
<form method="post" action="conta_nucleo.php" name="form_caixa" class="hidden-print">
  <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />
  <input type="hidden" name="nuc_id" value="<?php echo(h($nuc_id)); ?>" />
  <input type="hidden" name="mes" value="<?php echo(h($mes_extrato)); ?>" />

  <?php
    // O QUADRO SE RECOLHE pelo título e abre como ficou da última vez neste aparelho
    // (abre_quadro_recolhivel()). Com o rascunho de uma gravação que falhou, abre de qualquer jeito.
    // O identificador e a chave são os de quando o quadro nasceu aqui, em 02/12: mudar a chave
    // esqueceria a escolha que cada aparelho já guardou.
    abre_quadro_recolhivel('cx-novo-corpo', 'caixa_novo_lancamento', 'Lançar no caixa',
                           '(despesa, repasse, pagamento a produtor…)', !empty($rascunho));
  ?>

      <div class="row">
        <div class="col-sm-4">
          <label for="mv_tipo">O que foi</label>
          <select id="mv_tipo" name="mv_tipo" class="form-control">
            <?php foreach ($grupos_tipo as $titulo => $chaves) { ?>
            <optgroup label="<?php echo(h($titulo)); ?>">
              <?php foreach ($chaves as $chave) { ?>
              <option value="<?php echo(h($chave)); ?>"<?php echo(rasc($rascunho, 'tipo') === $chave ? ' selected' : ''); ?>><?php echo(h($rotulo_tipo[$chave] . (isset($dica_tipo[$chave]) ? $dica_tipo[$chave] : ''))); ?></option>
              <?php } ?>
              <?php if (in_array('receita', $chaves, true)) { ?>
              <?php // quem procura aqui o pagamento de cestante acha onde ele se lança: linha que não se escolhe nem se grava ?>
              <option disabled>pagamento de cestante: na aba Pagamentos Cestantes</option>
              <?php } ?>
            </optgroup>
            <?php } ?>
          </select>
        </div>
        <div class="col-sm-3">
          <label for="mv_dt">Data</label>
          <input type="text" id="mv_dt" class="form-control data" name="mv_dt" required="required"
                 value="<?php echo(h(rasc($rascunho, 'dt', $hoje))); ?>" />
        </div>
        <div class="col-sm-3">
          <label for="mv_valor">Valor</label>
          <input type="text" id="mv_valor" class="form-control numero" name="mv_valor" required="required"
                 value="<?php echo(h(rasc($rascunho, 'valor'))); ?>" autofocus />
        </div>
      </div>

      <div class="row" style="margin-top:10px;">
        <div class="col-sm-4" id="bloco_categoria">
          <label for="mv_categoria">Categoria <small class="text-muted">(só despesa)</small></label>
          <select id="mv_categoria" name="mv_categoria" class="form-control">
            <?php
              // Sem opção vazia: despesa SEM categoria é recusada, e uma primeira opção
              // em branco convidaria justamente a recusa. 'outros' existe para o gasto
              // que não cabe nas outras cinco, e é o padrão honesto.
              foreach ($categorias as $chave => $rotulo) { ?>
            <option value="<?php echo(h($chave)); ?>"<?php echo($chave === rasc($rascunho, 'categoria', 'outros') ? ' selected' : ''); ?>><?php echo(h($rotulo)); ?></option>
            <?php } ?>
          </select>
        </div>

        <?php if (correcao_livre()) { ?>
        <div class="col-sm-4" id="bloco_provisorio">
          <div class="checkbox" style="margin-top:25px;">
            <label><input type="checkbox" id="mv_provisorio" name="mv_provisorio" value="1"<?php echo(rasc($rascunho, 'provisorio') === '1' ? ' checked' : ''); ?> />
              valor ainda poderá ser alterado</label>
          </div>
        </div>
        <?php } ?>

        <div class="col-sm-4" id="bloco_favorecido">
          <label for="mv_favorecido" id="rotulo_favorecido">Quem recebeu</label>
          <input type="text" id="mv_favorecido" name="mv_favorecido" class="form-control" maxlength="120"
                 value="<?php echo(h(rasc($rascunho, 'favorecido'))); ?>" placeholder="nome do motorista, da loja…" />
        </div>

        <div class="col-sm-4" id="bloco_rede">
          <label for="mv_rede">Conta da Rede</label>
          <select id="mv_rede" name="mv_rede" class="form-control">
            <?php foreach ($contas_rede as $con_id => $rotulo) { ?>
            <option value="<?php echo(h($con_id)); ?>"<?php echo((string)$con_id === (string)rasc($rascunho, 'rede') ? ' selected' : ''); ?>><?php echo(h($rotulo)); ?></option>
            <?php } ?>
          </select>
        </div>

        <div class="col-sm-4" id="bloco_produtor">
          <label for="mv_produtor">Produtor</label>
          <?php if (is_array($grupos_forn) && count($grupos_forn)) { ?>
          <select id="mv_produtor" name="mv_produtor" class="form-control">
            <?php // Sem produtor pré-escolhido: o primeiro da lista virava o destino de quem não
                  // mexesse no campo, e com os blocos por tipo esse primeiro é o da Associação.
                  // Vazio, o servidor recusa e pede para conferir a conta de destino. ?>
            <option value="">-- escolha o produtor --</option>
            <?php foreach ($grupos_forn as $grupo) { ?>
            <optgroup label="<?php echo(h($grupo['titulo'])); ?>">
              <?php foreach ($grupo['contas'] as $con_id => $rotulo) { ?>
              <option value="<?php echo(h($con_id)); ?>"<?php echo((string)$con_id === (string)rasc($rascunho, 'produtor') ? ' selected' : ''); ?>><?php echo(h($rotulo)); ?></option>
              <?php } ?>
            </optgroup>
            <?php } ?>
          </select>
          <?php } else { ?>
          <p class="form-control-static text-muted"><small>Nenhum produtor com conta aberta.</small></p>
          <?php } ?>
        </div>
      </div>

      <div class="row" style="margin-top:10px;">
        <div class="col-sm-6">
          <label for="mv_historico">Descrição <small class="text-muted" id="mv_historico_nota">(opcional)</small></label>
          <input type="text" id="mv_historico" class="form-control" name="mv_historico" maxlength="200" value="<?php echo(h(rasc($rascunho, 'historico'))); ?>" />
        </div>
        <div class="col-sm-6">
          <label for="mv_comprovante">Comprovante <small class="text-muted">(opcional)</small></label>
          <input type="text" id="mv_comprovante" class="form-control" name="mv_comprovante" maxlength="300" value="<?php echo(h(rasc($rascunho, 'comprovante'))); ?>" placeholder="link do recibo, ou uma referência" />
          <?php campo_de_anexo('mv_comprovante');   // ou a foto ou o PDF, que vai ao Drive à noite (09/12/2026) ?>
        </div>
      </div>

      <div class="row" style="margin-top:12px;">
        <div class="col-sm-12 text-right">
          <button class="btn btn-success" type="submit"><i class="glyphicon glyphicon-ok glyphicon-white"></i> lançar</button>
        </div>
      </div>

  <?php fecha_quadro_recolhivel('cx-novo-corpo'); ?>
</form>

<script type="text/javascript">
// Esconde o campo que não vale para o tipo escolhido. É CONVENIÊNCIA: quem decide o que
// conta é o servidor — ele lê mv_rede só em repasse, mv_produtor só em pagamento a
// produtor, categoria e favorecido só onde cabem, e IGNORA o resto. Sem JavaScript a
// tela continua inteira: aparecem todos os campos e o lançamento sai igual.
(function () {
  var tipo = document.getElementById('mv_tipo');
  if (!tipo) return;

  function mostra(id, sim) {
    var el = document.getElementById(id);
    if (el) el.style.display = sim ? '' : 'none';
  }

  var rotulo     = document.getElementById('rotulo_favorecido');
  var favorecido = document.getElementById('mv_favorecido');

  function ajusta() {
    var v = tipo.value;
    // Cada campo aparece só onde significa alguma coisa. Conta da Rede em despesa era
    // uma escolha que não mudava nada — o dinheiro foi para o motorista, não para lá.
    mostra('bloco_categoria',   v === 'despesa');
    mostra('bloco_provisorio',  v === 'despesa');
    mostra('bloco_favorecido',  v === 'despesa' || v === 'receita' || v === 'custo_rede');
    mostra('bloco_rede',        v === 'repasse');
    mostra('bloco_produtor',    v === 'pagamento_produtor');

    if (rotulo) rotulo.innerHTML = (v === 'receita') ? 'De quem veio' : 'Quem recebeu';

    // NO CUSTO DA REDE A DESCRIÇÃO É OBRIGATÓRIA (05/12/2026): o rótulo diz, e o exemplo pede o que foi pago. Quem
    // exige é o servidor, que recusa com o pedido; o campo não leva "required", como em Pagamentos Cestantes.
    var nota = document.getElementById('mv_historico_nota');
    var hist = document.getElementById('mv_historico');
    if (nota) nota.textContent = (v === 'custo_rede') ? '(obrigatória: o que foi pago)' : '(opcional)';
    if (hist) hist.placeholder = (v === 'custo_rede') ? 'ex.: táxi da logística de 28/11' : '';

    // O EXEMPLO DO CAMPO ACOMPANHA O RÓTULO. "Motorista, loja" é de quem recebe numa
    // despesa; numa receita o campo pergunta de onde o dinheiro veio, e um exemplo de
    // despesa ali faz a pessoa duvidar de que escolheu o tipo certo.
    if (favorecido) favorecido.placeholder = (v === 'receita')
      ? 'nome de quem doou, do banco do rendimento…'
      : ((v === 'custo_rede') ? 'nome de quem recebeu…' : 'nome do motorista, da loja…');
  }

  tipo.onchange = ajusta;
  ajusta();
})();
</script>
<?php } ?>

<legend style="font-size:medium;">Extrato</legend>

<?php if ($nao_deu) { ?>
  <div class="alert alert-danger">
    <strong>Não foi possível carregar o extrato.</strong><br>
    Nenhum saldo pode ser mostrado agora. Tente de novo daqui a alguns minutos.
  </div>
<?php } else { ?>

<p class="small text-muted">
  O saldo é quanto dinheiro está com o núcleo.
  Pagamento de cestante ao núcleo aparece aqui sozinho — ele se lança em <strong>Pagamentos Cestantes</strong>.
</p>

<?php if (count($meses_extrato)) { ?>
<form class="form-inline hidden-print" method="get" action="conta_nucleo.php" style="margin-bottom:8px;">
  <input type="hidden" name="nuc_id" value="<?php echo(h($nuc_id)); ?>" />
  <label for="mes_extrato">Mês:&nbsp;</label>
  <select id="mes_extrato" name="mes" class="form-control input-sm" onchange="this.form.submit();">
    <option value="">todos os meses</option>
    <?php foreach ($meses_extrato as $m) { ?>
    <option value="<?php echo(h($m)); ?>"<?php echo($m === $mes_extrato ? ' selected' : ''); ?>><?php echo(h(rotulo_do_mes($m))); ?></option>
    <?php } ?>
  </select>
</form>
<?php } ?>

<table class="table table-striped table-bordered table-condensed extrato-caixa">
  <thead>
    <tr>
      <th>Data</th>
      <th>Lançamento</th>
      <?php
        // OS BALÕES DE VALOR E SALDO SÃO DESENHADOS NO CORPO DA PÁGINA e abrem para a esquerda.
        // Estes títulos são fixos no alto (position: sticky, complemento.css), e o balão desenhado
        // dentro deles ficava preso na célula: uns cem pixels de largura, uma palavra por linha,
        // fora do lugar e piscando por cima do ícone. À esquerda, por cima da tabela, há espaço.
      ?>
      <th class="text-right">Valor<?php adiciona_popover_descricao("Valor",
        "Positivo = <b>entrou</b> dinheiro no caixa (pagamento de cestante, doação).<br>Negativo = <b>saiu</b> (despesa, repasse, custo da Rede, pagamento a produtor).", 'left', true); ?></th>
      <th class="text-right">Saldo<?php adiciona_popover_descricao("Saldo",
        "Quanto dinheiro estava com o núcleo até aquela linha.<br>Negativo quer dizer que o núcleo gastou mais do que recebeu, e tem a receber da Rede.", 'left', true); ?></th>
    </tr>
  </thead>
  <tbody>
  <?php
    // Mais recente primeiro na EXIBIÇÃO, como no extrato do cestante. O saldo corrente
    // de cada linha já veio somado em ordem cronológica por extrato_do_nucleo(); inverter
    // aqui não o recalcula — e é por isso que a soma acontece lá, e não na tela.
    // CORREÇÃO NA AVALIAÇÃO (até 31/12/2026). Uma pergunta para a página inteira: quem pode apagar
    // o quê (apagaveis, a mesma regra do endpoint) e o que já foi corrigido (ids_corrigidos).
    $ids_pagina = array();
    foreach ($linhas_extrato as $l_) $ids_pagina[] = $l_['tra_id'];
    $apag     = apagaveis($ids_pagina);
    $corr     = ids_corrigidos($ids_pagina);
    $esperando = lancamentos_com_comprovante_esperando($ids_pagina);   // o comprovante anexado que espera a noite
    $acoes_anx = acoes_de_anexo($ids_pagina);   // o clipe de cada linha: anexar, trocar ou nada (null: sem clipe)
    // o "corrigir" da despesa vem por linha: pode_corrigir_despesa_do_nucleo() — quem lança no caixa, e o prazo de edição
    $corr_ab   = correcao_livre() && financas_da_rede_na_sessao();
    // sempre com mes=, mesmo vazio: sem ele a volta abriria no mês lembrado, e não em "todos os meses"
    $volta_cx  = "conta_nucleo.php?nuc_id=" . urlencode($nuc_id) . "&mes=" . urlencode($mes_extrato);
    $corrigir  = request_get("corrigir", "");
    if (!is_string($corrigir) || !ctype_digit($corrigir)) $corrigir = "";
    $anexar    = request_get("anexar", "");   // a linha com o formulário do clipe aberto (09/12/2026)
    if (!is_string($anexar) || !ctype_digit($anexar)) $anexar = "";
    $categorias_cd = categorias_de_despesa();

    foreach (array_reverse($linhas_extrato) as $linha)
    {
        $comp      = trim((string)$linha['comprovante']);
        $comp_link = comprovante_como_link($comp);
  ?>
    <tr>
      <td><?php echo(h(date('d/m/Y', strtotime($linha['dt'])))); ?></td>
      <td>
        <?php
          // Repasse para a conta de passagem aparece com o nome escolhido em "O que foi".
          $tipo_linha = !empty($linha['custo_rede']) ? 'custo_rede' : $linha['tipo'];
          echo(h(isset($rotulo_tipo[$tipo_linha]) ? $rotulo_tipo[$tipo_linha] : $tipo_linha)); ?>
        <?php if ($linha['categoria_rotulo'] !== '') { ?>
          <span class="label label-default"><?php echo(h($linha['categoria_rotulo'])); ?></span>
        <?php } ?>
        <?php if (!empty($linha['provisorio'])) selo_provisorio(); ?>
        <?php
          // Em despesa e outra receita a contraparte é a conta de encanamento, cujo nome
          // não diz nada a ninguém: ali o que interessa é QUEM recebeu. No custo da Rede pago
          // pelo núcleo, o nome da conta de passagem também fica de fora: ele cita o cestante.
          if ($linha['favorecido'] !== '') { ?>
          <small class="text-muted">&middot; <?php echo(h($linha['favorecido'])); ?></small>
        <?php } else if (trim((string)$linha['contraparte']) !== ''
                         && $linha['tipo'] !== 'despesa' && $linha['tipo'] !== 'receita'
                         && $tipo_linha !== 'custo_rede') { ?>
          <small class="text-muted">&middot; <?php echo(h($linha['contraparte'])); ?></small>
        <?php } ?>
        <?php
          // TUDO NA MESMA LINHA: descrição, comprovante, marca de corrigido e as ações. Com cada
          // um na sua linha, uma despesa ocupava três ou quatro, e o extrato do mês não cabia na
          // tela. A descrição só aparece quando diz algo novo: o texto padrão do lançamento (a
          // categoria, na despesa; "pagamento", "repasse à Rede"...) só repetiria a etiqueta. No
          // extrato do cestante ela continua: lá é o texto da linha.
          if (!historico_so_repete_o_rotulo($tipo_linha, $linha['historico'], $linha['categoria_rotulo'])) { ?>
          <small>&middot; <?php echo(h($linha['historico'])); ?></small>
        <?php } ?>

        <?php
          // Comprovante vira link só quando é http/https — lista de permissão, não de
          // bloqueio, para um javascript:… digitado aqui não virar clique executável. O anexado que
          // espera a noite mostra a marca: o link entra sozinho depois da passada.
          if (is_array($esperando) && isset($esperando[(int)$linha['tra_id']])) { ?>
          <small>&middot; <?php echo(marca_de_comprovante_esperando()); ?></small>
        <?php } else if ($comp_link !== '') { ?>
          <small>&middot; <a href="<?php echo(h($comp_link)); ?>" target="_blank" rel="noopener noreferrer"><i class="glyphicon glyphicon-link"></i> comprovante</a></small>
        <?php } else if ($comp !== '') { ?>
          <small class="text-muted">&middot; <i class="glyphicon glyphicon-paperclip"></i> <?php echo(h($comp)); ?></small>
        <?php } ?>

        <?php if (!empty($linha['editado_em'])) { ?>
          <small class="text-muted"><em>&middot; <?php echo(isset($corr[$linha['tra_id']])
              ? 'corrigido em ' . h(date('d/m', strtotime($linha['editado_em'])))
              : 'descrição editada em ' . h(date('d/m/Y', strtotime($linha['editado_em'])))); ?></em></small>
        <?php } ?>

        <?php
          // As ações da correção na avaliação. "corrigir" só em despesa (as outras se apagam e se
          // lançam de novo); a abertura se corrige pela Rede, com o valor como esta tela o mostra.
          if ($linha['tipo'] === 'despesa' && pode_corrigir_despesa_do_nucleo($nuc_id, $linha['dt']) && (string)$linha['tra_id'] !== $corrigir) { ?>
          <a class="btn btn-link btn-xs" href="<?php echo(h($volta_cx)); ?>&amp;corrigir=<?php echo(h($linha['tra_id'])); ?>#cx-<?php echo(h($linha['tra_id'])); ?>"
                 title="corrigir dia, valor, categoria ou descrição desta despesa">corrigir</a>
        <?php }
          // O CLIPE (09/12/2026): anexar o comprovante depois — sem prazo, enquanto não há anexo — ou trocar o arquivo que
          // espera a noite, no prazo de edição.
          $anx = (is_array($acoes_anx) && isset($acoes_anx[(int)$linha['tra_id']])) ? $acoes_anx[(int)$linha['tra_id']] : null;
          if ($anx && $anx['acao'] !== null && (string)$linha['tra_id'] !== $anexar) { ?>
          <a class="btn btn-link btn-xs" href="<?php echo(h($volta_cx)); ?>&amp;anexar=<?php echo(h($linha['tra_id'])); ?>#cx-<?php echo(h($linha['tra_id'])); ?>"
                 title="<?php echo($anx['acao'] === 'trocar' ? 'trocar o arquivo que ainda espera a noite' : 'anexar a foto ou o PDF do comprovante'); ?>"><i class="glyphicon glyphicon-paperclip" aria-hidden="true"></i> <?php echo($anx['acao'] === 'trocar' ? 'trocar o arquivo' : 'anexar'); ?></a>
        <?php }
          if (isset($apag[$linha['tra_id']]))
              botao_apagar_lancamento($linha['tra_id'], $volta_cx, $apag[$linha['tra_id']]['par_de_passagem'],
                  isset($apag[$linha['tra_id']]['aviso']) ? $apag[$linha['tra_id']]['aviso'] : null);
          if ($linha['tipo'] === 'abertura' && $corr_ab)
              formulario_corrigir_abertura($linha['tra_id'], -$linha['valor'], $volta_cx);
        ?>
      </td>
      <?php
        // SINAL INVERTIDO NA EXIBIÇÃO, e só aqui. No razão a perna do caixa é negativa
        // quando dinheiro ENTRA — o núcleo passa a segurar dinheiro que ainda vai sair.
        // Mas o rótulo no alto desta mesma tela diz "Em caixa: R$ 1.000,00", e a tabela
        // dizia -1.000,00 logo abaixo: o mesmo número, com sinais opostos, na mesma
        // página. O parágrafo que explicava isso era remendo de uma contradição que não
        // precisava existir.
        //
        // Aqui a coluna se lê como extrato de banco: entrou soma, saiu subtrai, e o
        // saldo é quanto dinheiro está com o núcleo. O razão não muda — quem inverte é
        // a exibição, no último passo.
        $valor_visto = -$linha['valor'];
        $saldo_visto = -$linha['saldo'];
      ?>
      <td class="text-right<?php echo($valor_visto < 0 ? ' text-danger' : ''); ?>"><?php echo(formata_moeda($valor_visto)); ?></td>
      <td class="text-right<?php echo($saldo_visto < 0 ? ' text-danger' : ''); ?>"><?php echo(formata_moeda($saldo_visto)); ?></td>
    </tr>
    <?php if ($linha['tipo'] === 'despesa' && pode_corrigir_despesa_do_nucleo($nuc_id, $linha['dt']) && (string)$linha['tra_id'] === $corrigir) { ?>
    <tr class="info" id="cx-<?php echo(h($linha['tra_id'])); ?>">
      <td colspan="4">
        <form method="post" action="conta_nucleo.php" class="form-inline">
          <input type="hidden" name="action" value="corrigir_despesa" />
          <input type="hidden" name="nuc_id" value="<?php echo(h($nuc_id)); ?>" />
          <?php if ($mes_extrato !== "") { ?><input type="hidden" name="mes" value="<?php echo(h($mes_extrato)); ?>" /><?php } ?>
          <input type="hidden" name="tra_id" value="<?php echo(h($linha['tra_id'])); ?>" />
          <label class="small">Dia <input type="text" name="cd_dt" class="form-control input-sm data" size="10"
                 value="<?php echo(h(date('d/m/Y', strtotime($linha['dt'])))); ?>" /></label>
          <label class="small">Valor <input type="text" name="cd_valor" inputmode="decimal" class="form-control input-sm" size="8"
                 value="<?php echo(h(formata_moeda(abs($linha['valor'])))); ?>" /></label>
          <label class="small">Categoria <select name="cd_categoria" class="form-control input-sm">
            <?php foreach ($categorias_cd as $ch => $rot) { ?>
            <option value="<?php echo(h($ch)); ?>"<?php echo($ch === $linha['categoria'] ? ' selected' : ''); ?>><?php echo(h($rot)); ?></option>
            <?php } ?></select></label>
          <label class="small">Quem recebeu <input type="text" name="cd_favorecido" maxlength="120" class="form-control input-sm"
                 value="<?php echo(h($linha['favorecido'])); ?>" /></label>
          <label class="small">Descrição <input type="text" name="cd_historico" maxlength="200" class="form-control input-sm"
                 value="<?php echo(h($linha['historico'])); ?>" /></label>
          <?php if (is_array($esperando) && isset($esperando[(int)$linha['tra_id']])) {   // o anexado espera a noite ?>
          <span class="small">Comprovante <?php echo(marca_de_comprovante_esperando()); ?></span>
          <?php } else { ?>
          <label class="small">Comprovante <input type="text" name="cd_comprovante" maxlength="300" class="form-control input-sm"
                 value="<?php echo(h($linha['comprovante'])); ?>" placeholder="link ou como identificá-lo" /></label>
          <?php } ?>
          <?php if (correcao_livre()) {   // depois da correção livre a marca fica como está, como na Rede ?>
          <div class="checkbox"><label class="small"><input type="checkbox" name="cd_provisorio" value="1"<?php echo(!empty($linha['provisorio']) ? ' checked' : ''); ?> />
            valor ainda poderá ser alterado</label></div>
          <?php } ?>
          <button type="submit" class="btn btn-primary btn-sm">Salvar correção</button>
          <a class="btn btn-link btn-sm" href="<?php echo(h($volta_cx)); ?>">cancelar</a>
        </form>
      </td>
    </tr>
    <?php } ?>
    <?php
      // O FORMULÁRIO DO CLIPE: só o arquivo. Não mexe em dia, valor, categoria nem descrição (09/12/2026).
      $anx_aqui = ((string)$linha['tra_id'] === $anexar && (string)$linha['tra_id'] !== $corrigir
                   && is_array($acoes_anx) && isset($acoes_anx[(int)$linha['tra_id']]) && $acoes_anx[(int)$linha['tra_id']]['acao'] !== null)
                ? $acoes_anx[(int)$linha['tra_id']] : null;
      if ($anx_aqui) { ?>
    <tr class="info" id="cx-<?php echo(h($linha['tra_id'])); ?>">
      <td colspan="4">
        <form method="post" action="conta_nucleo.php?nuc_id=<?php echo(h(urlencode($nuc_id))); ?>">
          <input type="hidden" name="action" value="anexar_despesa" />
          <input type="hidden" name="tra_id" value="<?php echo(h($linha['tra_id'])); ?>" />
          <?php if ($mes_extrato !== "") {   // a volta fica no mês da tela, como na correção ?><input type="hidden" name="mes" value="<?php echo(h($mes_extrato)); ?>" /><?php } ?>
          <label class="small">Comprovante (foto ou PDF, até 2 MB)</label>
          <?php campo_de_anexo(''); ?>
          <?php if ($anx_aqui['acao'] === 'trocar') { ?>
          <p class="small text-muted" style="margin-top:6px;">O arquivo novo substitui o que espera a noite.</p>
          <?php } else if ($anx_aqui['texto'] !== '') { ?>
          <p class="small text-muted" style="margin-top:6px;">O texto de hoje (“<?php echo(h($anx_aqui['texto'])); ?>”) sai do campo e fica no histórico da despesa; o link do arquivo entra no lugar depois da passada da noite.</p>
          <?php } ?>
          <div style="margin-top:8px;">
            <button type="submit" class="btn btn-primary btn-sm"><i class="glyphicon glyphicon-paperclip" aria-hidden="true"></i> <?php echo($anx_aqui['acao'] === 'trocar' ? 'trocar o arquivo' : 'anexar'); ?></button>
            <a class="btn btn-link btn-sm" href="<?php echo(h($volta_cx)); ?>">cancelar</a>
          </div>
        </form>
      </td>
    </tr>
    <?php } ?>
  <?php } ?>
  <?php if ($recorte) {
      // O PONTO DE PARTIDA do mês, na ponta de baixo (a mais antiga), como num extrato de banco.
      $anterior_visto = -$recorte['saldo_anterior']; ?>
    <?php if (!count($linhas_extrato)) { ?>
    <tr><td colspan="4">Nenhum lançamento em <?php echo(h(rotulo_do_mes($mes_extrato))); ?>.</td></tr>
    <?php } ?>
    <tr class="active"><td colspan="3"><em>saldo antes de <?php echo(h(rotulo_do_mes($mes_extrato))); ?></em></td><td class="text-right<?php echo($anterior_visto < 0 ? ' text-danger' : ''); ?>"><?php echo(formata_moeda($anterior_visto)); ?></td></tr>
  <?php } else if (!count($extrato)) { ?>
    <tr><td colspan="4">Nenhum lançamento neste caixa ainda.</td></tr>
  <?php } ?>
  </tbody>
</table>

<?php
  // O AJUSTE MORA ONDE A DIFERENÇA APARECE: quem confere este extrato contra o dinheiro
  // que tem na mão é quem descobre a diferença, e corrige aqui mesmo.
  //
  // Escondido por padrão, e com a frase que separa as duas coisas logo abaixo: despesa e
  // receita que aconteceram se lançam no formulário de movimento, lá em cima, porque são
  // elas que o Fluxo de caixa e o Equilíbrio leem.
  $con_ajuste = conta_do_nucleo($nuc_id);
  if ($con_ajuste && pode_lancar_ajuste($con_ajuste)) {
?>
<p class="hidden-print">
  <a href="#" class="btn btn-default btn-xs" onclick="document.getElementById('aj').style.display='block';return false;">
    <i class="glyphicon glyphicon-wrench"></i> lançar ajuste
  </a>
</p>
<div id="aj" style="display:none;" class="well well-sm hidden-print">
  <form method="post" action="conta_nucleo.php" class="form-inline">
    <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
    <input type="hidden" name="aj_form" value="1" />
    <input type="hidden" name="nuc_id" value="<?php echo(h($nuc_id)); ?>" />
    <input type="hidden" name="mes" value="<?php echo(h($mes_extrato)); ?>" />
    <div class="form-group">
      <label for="aj_dt">Data</label>
      <input type="text" class="form-control data" id="aj_dt" name="aj_dt" size="10" value="<?php echo(h(date('d/m/Y'))); ?>" />
    </div>
    <div class="form-group">
      <label for="aj_sentido">O que muda</label>
      <select class="form-control" id="aj_sentido" name="aj_sentido">
        <option value="entrou">entrou dinheiro no caixa</option>
        <option value="saiu">saiu dinheiro do caixa</option>
      </select>
    </div>
    <div class="form-group">
      <label for="aj_valor">Valor</label>
      <input type="text" class="form-control" id="aj_valor" name="aj_valor" size="8" />
    </div>
    <div class="form-group">
      <label for="aj_motivo">Motivo</label>
      <input type="text" class="form-control" id="aj_motivo" name="aj_motivo" size="40" maxlength="200" />
    </div>
    <button class="btn btn-primary" type="submit">lançar</button>
  </form>
  <p class="small text-muted" style="margin-top:8px;">
    O ajuste é para diferença sem origem conhecida. Despesa ou receita que aconteceu se
    lança no formulário de movimento, mesmo atrasada — é o que o Fluxo de caixa e o
    Equilíbrio leem.
  </p>
</div>
<?php } ?>

<?php } ?>

<?php footer(); ?>
