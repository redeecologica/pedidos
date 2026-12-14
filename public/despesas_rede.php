<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/correcao.inc.php");   // correção na avaliação, até 31/12/2026
  require_once(__DIR__ . "/comprovante.inc.php");   // o comprovante anexado ao lançar (09/12/2026)
  require_once(__DIR__ . "/anexar_depois.inc.php");   // e o anexado depois, numa despesa já lançada (09/12/2026)

  verifica_seguranca();

  // Dinheiro da Rede, e decisão sobre quanto cada núcleo carrega: é ato de quem cuida
  // das finanças, não de quem lança no caixa do núcleo. Por isso RESP_FINANÇAS ou ADM,
  // e não pode_lancar_no_caixa().
  //
  // A trava do módulo NÃO passa por verifica_seguranca(): aquela função valida qualquer
  // chamada de PAP_ADM sem olhar o parâmetro (common.inc.php:103-110).
  if (!financas_da_rede_na_sessao())
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  function campo($nome, $i = null)
  {
      $v = request_get($nome, "");
      if ($i !== null) $v = (is_array($v) && isset($v[$i])) ? $v[$i] : "";
      return (is_string($v) || is_int($v) || is_float($v)) ? trim((string)$v) : "";
  }

  // valor digitado como 1.234,56 vira float
  function valor_digitado($txt)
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

  $volta = "despesas_rede.php?ano=" . urlencode($ano) . "&mes=" . urlencode($mes);

  // SÓ POR POST. request_get() lê também a URL, e o cookie de sessão (SameSite=Lax) vai junto num
  // link aberto de outro site: sem esta trava, um link forjado corrigiria qualquer despesa desde
  // setembro, que é a janela da correção na avaliação. Os formulários desta tela são todos POST; o
  // único GET é o seletor de mês, que não grava nada.
  if (request_get("action", "") == ACAO_SALVAR
      && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
  {
      $o_que = campo("o_que");

      if ($o_que === "nova")
      {
          // SÓ DESPESA A RATEAR. O pagamento a produtor esteve aqui e saiu para a tela de
          // Produtores: lá a pessoa já vê quanto falta para cada um, que é a informação
          // sem a qual não se decide pagar. Aqui ele obrigava a chegar com nome e valor
          // trazidos de outra tela, e ainda precisava de um parágrafo explicando que não
          // era despesa e não se rateava — item que precisa disso está na tela errada.
          $valor    = valor_digitado(campo("valor"));
          $data     = data_digitada(campo("dt"));   // como no pagamento: 31/02 é recusado
          $sugerido = $data ? sugere_rateio($valor, campo("regra")) : null;

          // O COMPROVANTE ANEXADO (09/12/2026): a foto ou o PDF vem em base64 (anexo_tipo e anexo, num POST comum —
          // nunca multipart), e a despesa e a cópia gravam juntas (lanca_com_comprovante()); a cópia espera a passada da
          // noite. Arquivo recusado não grava nada e diz por quê; com arquivo, o texto do Comprovante é ignorado, porque
          // o link do Drive entra sozinho. Sem arquivo, o comprovante de texto vai como sempre.
          $anexo = anexo_do_post();
          $anexo_recusado = is_array($anexo) && empty($anexo['ok']);
          $provisorio = campo("provisorio") === "1" && correcao_livre();

          $tra = ($sugerido === null || $anexo_recusado) ? null
               : ($anexo
                  ? lanca_com_comprovante(function () use ($data, $valor, $sugerido, $provisorio) {
                        return lanca_despesa_da_rede($data, campo("categoria"), $valor, campo("origem"), campo("historico"),
                                                     $sugerido, null, $provisorio);
                    }, 'rede', null, $anexo)
                  : lanca_despesa_da_rede($data, campo("categoria"), $valor,
                        campo("origem"), campo("historico"), $sugerido, campo("comprovante"), $provisorio));

          // Sem Rateio não "rateia": a mensagem diz de onde a despesa sai (05/12/2026).
          adiciona_mensagem_status($tra ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
              $anexo_recusado
                ? "Não registrado. " . ((isset($anexo['erro']) && is_string($anexo['erro']) && $anexo['erro'] !== '')
                                        ? $anexo['erro'] : "Mande uma foto ou o PDF do comprovante.")
                : (!$tra ? "Não foi possível lançar. Confira a data, o valor, a área, a conta de origem e a regra de rateio."
                           . ($anexo ? " O arquivo anexado não foi guardado: anexe-o de novo." : "")
                    : (campo("regra") === "fundo"
                       ? "Despesa lançada, sem rateio: sai do fundo de reserva."
                       : "Despesa lançada e rateada. Confira o rateio antes de fechar o mês.")
                      . ($anexo ? " O comprovante vai ao Drive esta noite." : "")));
      }
      else if ($o_que === "rateio")
      {
          // Substitui a atribuição inteira: os campos vêm todos, e o que veio vazio
          // significa "este núcleo não carrega nada desta despesa".
          $tra_id = campo("tra_id");
          $nucs   = request_get("rat_nuc", array());
          $vals   = request_get("rat_valor", array());
          $novo   = array();

          if (is_array($nucs))
              foreach ($nucs as $i => $n)
                  $novo[(int)$n] = valor_digitado(is_array($vals) && isset($vals[$i]) ? $vals[$i] : "");

          $ok = redefine_rateio($tra_id, $novo);

          adiciona_mensagem_status($ok ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
              $ok ? "Rateio atualizado."
                  : "Não foi possível atualizar o rateio. A soma não pode passar do valor da despesa.");
      }
      else if ($o_que === "corrigir")
      {
          // CORREÇÃO NO LUGAR, e só dentro da janela. Quem decide se pode é
          // edita_despesa_da_rede(), que confere a data GRAVADA — a tela esconde o botão
          // fora da janela, mas o POST chega igual.
          $valor    = valor_digitado(campo("valor"));
          $data     = data_digitada(campo("dt"));   // como no pagamento: 31/02 é recusado
          // MANTER A DIVISÃO GRAVADA é o padrão (correção na avaliação): refazer pelas quotas de
          // hoje mudaria o Equilíbrio daquele mês de todos os núcleos por causa de um valor, ou
          // até de um comprovante. Escolher uma regra continua refazendo, como antes.
          $manter   = (campo("regra") === "manter");
          $sugerido = !$data ? null
                    : ($manter ? rateio_escalado(campo("tra_id"), $valor) : sugere_rateio($valor, campo("regra")));

          // O comprovante vem do formulário: antes ele não chegava, e corrigir apagava o que havia.
          $ok = ($sugerido === null) ? false
              : edita_despesa_da_rede(campo("tra_id"), $data,
                    campo("categoria"), $valor, campo("origem"), campo("historico"), $sugerido,
                    // sem o campo (o formulário mostrava a marca do anexado), null: o comprovante gravado não é tocado
                    isset($_POST['comprovante']) ? campo("comprovante") : null,
                    // depois do prazo a caixa não aparece: null deixa a marca como está
                    correcao_livre() ? (campo("provisorio") === "1") : null);

          // A RECUSA DIZ A CAUSA CERTA. "Mais de um mês atrás, lance um ajuste" só vale para a
          // despesa que está mesmo fora da janela (conferida pela data GRAVADA); dentro dela, inclusive
          // na correção na avaliação, o problema é o que foi digitado, e mandar lançar ajuste seria
          // indicar justamente o remédio que não conserta despesa.
          $fora_da_janela = false;
          if (!$ok && $data)
          {
              $r_dt = executa_sql("SELECT tra_dt FROM transacoes WHERE tra_id = " . prep_para_bd((int)campo("tra_id")));
              $l_dt = $r_dt ? mysqli_fetch_array($r_dt, MYSQLI_NUM) : null;
              $fora_da_janela = $l_dt && !despesa_da_rede_editavel($l_dt[0]);
          }

          // Data que não se lê tem recusa própria: a de baixo manda lançar ajuste, e quem
          // só digitou 31/02 ou o ano com dois dígitos faria um ajuste à toa.
          adiciona_mensagem_status($ok ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO,
              $ok ? ($manter ? "Despesa corrigida." : "Despesa corrigida, e o rateio refeito com o valor novo.")
                  : (!$data ? "Não foi possível corrigir. Confira a data (dd/mm/aaaa)."
                            : ($fora_da_janela
                                ? "Não foi possível corrigir. Despesa de mais de um mês atrás não muda"
                                  . " mais — para corrigi-la, lance um ajuste."
                                : "Não foi possível corrigir. Confira o valor, a área, a conta de origem"
                                  . " e a regra de rateio.")));
      }
      else if ($o_que === "anexar")
      {
          // O COMPROVANTE ANEXADO DEPOIS (09/12/2026): a regra e a gravação são de anexa_depois(), que confere tudo de
          // novo — a tela só esconde o clipe. A foto ou o PDF vem em base64 (anexo_tipo e anexo), nunca multipart.
          $r_anx = anexa_depois(campo("tra_id"), anexo_do_post());
          adiciona_mensagem_status($r_anx['ok'] ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO, $r_anx['mensagem']);
      }
      else if ($o_que === "repetir")
      {
          // O mês anterior inteiro, com o que a pessoa ajustou. São as mesmas catorze
          // linhas todo mês; digitá-las do zero é o tipo de tarefa que se abandona.
          $cats  = request_get("r_categoria", array());
          $criadas = 0; $recusadas = 0;

          if (is_array($cats))
              foreach ($cats as $i => $c)
              {
                  if (campo("r_marcada", $i) !== "1") continue;

                  $valor    = valor_digitado(campo("r_valor", $i));
                  $regra    = campo("r_regra", $i);
                  $sugerido = sugere_rateio($valor, $regra);

                  // A CONTA É POR LINHA. Era uma só para todas, e a pessoa que tinha uma
                  // despesa saindo de outra conta precisava lançá-la à parte — na
                  // prática, ou lançava tudo errado ou refazia uma no formulário de
                  // baixo. Cada linha vem preenchida com a conta do mês anterior, que é
                  // quase sempre a certa.
                  $tra = ($sugerido === null) ? null
                       : lanca_despesa_da_rede(sprintf('%04d-%02d-01', $ano, $mes), $c, $valor,
                             campo("r_origem", $i), campo("r_historico", $i), $sugerido);

                  if ($tra) $criadas++; else $recusadas++;
              }

          // As duas contas saem juntas: um "12 lançadas" que engole as outras duas é a
          // mentira que este módulo existe para não contar.
          adiciona_mensagem_status($recusadas ? MSG_TIPO_AVISO : MSG_TIPO_SUCESSO,
              "$criadas despesa(s) lançada(s)."
              . ($recusadas ? " $recusadas linha(s) NÃO foram lançadas — confira valor e regra." : ""));
      }

      redireciona($volta);
      exit();
  }

  top();
  aviso_da_correcao_livre();
  // o comprovante anexado que não chega ao Drive (09/12/2026)
  if (comprovantes_ligados()) aviso_de_envio_atrasado_de_lancamentos(lancamentos_com_envio_atrasado('rede'));
  abas_financeiras('rede', 'despesas');

  $despesas  = despesas_mais_recentes_primeiro(despesas_da_rede($de, $ate));   // como o extrato do Caixa
  $cats      = categorias_de_despesa_da_rede();
  $quotas    = quotas_de_rateio();
  $origens   = contas_de_destino_do_tipo('rede');
  // Produtor só entra na lista se tiver conta: sem conta não há perna onde lançar. As
  // contas nascem em Contas, no botão "criar as contas que faltam".

  $nomes_nuc = array();
  $res_n = executa_sql("SELECT nuc_id, nuc_nome_curto FROM nucleos");
  while ($res_n && $rn = mysqli_fetch_array($res_n, MYSQLI_ASSOC))
      $nomes_nuc[(int)$rn['nuc_id']] = (string)$rn['nuc_nome_curto'];

  $editar = request_get("editar", "");
  if (!is_string($editar) && !is_int($editar)) $editar = "";
  if (!ctype_digit((string)$editar)) $editar = "";

  $repetir = (request_get("repetir", "") === "1");

  // qual despesa está aberta para correção (diferente de `editar`, que abre só o rateio)
  $corrigir = request_get("corrigir", "");
  if (!is_string($corrigir) && !is_int($corrigir)) $corrigir = "";
  if (!ctype_digit((string)$corrigir)) $corrigir = "";

  // qual despesa está com o formulário do clipe aberto (anexar o comprovante depois, 09/12/2026)
  $anexar = request_get("anexar", "");
  if (!is_string($anexar) && !is_int($anexar)) $anexar = "";
  if (!ctype_digit((string)$anexar)) $anexar = "";

  $nome_mes = array(1=>'janeiro',2=>'fevereiro',3=>'março',4=>'abril',5=>'maio',6=>'junho',
                    7=>'julho',8=>'agosto',9=>'setembro',10=>'outubro',11=>'novembro',12=>'dezembro');

  // A PALAVRA QUE DISTINGUE, em caixa alta. As duas opções são frases parecidas numa
  // caixa de seleção estreita, e a diferença inteira está numa palavra no meio de cada
  // uma — destacá-la é o que faz a escolha se ler de relance, numa lista de doze linhas
  // em que a regra errada não produz erro visível, só um rateio com outra intenção.
  // SEM RATEIO (05/12/2026): nenhum núcleo paga, e a despesa sai do fundo de reserva. A opção tem o nome que foi
  // pedido; nas outras telas o dinheiro se chama "fundo de reserva". A regra se descobre de volta pela divisão vazia.
  $regras = array('igual' => 'IGUAL entre os núcleos', 'quota' => 'por quota de ENTREGA',
                  'fundo' => 'Sem Rateio (Usa Fundo da Rede)');

  // Exemplo por área, tirado da planilha da Rede. Placeholder genérico numa tela de
  // catorze linhas repetidas todo mês não ajuda ninguém; o que ajuda é lembrar o nome
  // que aquela área costuma ter, porque é o mesmo nome do mês passado.
  $exemplos = array(
      'mutirao'   => 'Apoio CAC, Apoio mutirão logística, Auxílio mutirão',
      'logistica' => 'Apoio Logística, Retorno das embalagens, Despesa Logística',
      'pedidos'   => 'Resp. pedidos',
      'financas'  => 'Resp. financeiro',
      'sistemas'  => 'Resp. sistemas, Hospedagem Site e Sistema, Registro do domínio',
      'admin'     => 'Despesas bancárias',
  );

  // O ", ..." mora AQUI, e não dentro de cada string: é convenção de exibição — "há
  // outros além destes" —, e repetida seis vezes a sétima área nasceria sem ela.
  foreach ($exemplos as $chave_ex => $texto_ex) $exemplos[$chave_ex] = $texto_ex . ', ...';


  escreve_mensagem_status();
?>

<legend>Despesas da Rede &middot; <?php echo(h($nome_mes[$mes] . ' de ' . $ano)); ?></legend>

<form class="form-inline hidden-print" method="get" action="despesas_rede.php">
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
  <?php
    // A data da despesa nova sai do mês da tela: aberta num mês lembrado de outra aba, a tela avisa
    // (periodo_veio_do_lembrado()), para uma conta de agora não ser lançada e rateada no mês errado.
    if (periodo_veio_do_lembrado($mes, $ano)) { ?>
  <small class="text-warning fin-mes-lembrado">&nbsp;mês lembrado das outras abas, e não o atual &middot;
    <a href="despesas_rede.php?mes=<?php echo(h(date('n'))); ?>&amp;ano=<?php echo(h(date('Y'))); ?>">ver o mês atual</a></small>
  <?php } ?>
</form>
<br>

<?php if (!is_array($despesas) || !is_array($quotas) || !is_array($origens)) { ?>
  <div class="alert alert-danger">
    <strong>Não foi possível carregar as despesas da Rede.</strong><br>
    Tente de novo daqui a alguns minutos.
  </div>
<?php } else if (!count($origens)) { ?>
  <div class="alert alert-warning">
    <strong>Nenhuma conta da Rede cadastrada.</strong><br>
    Toda despesa sai de uma conta, e sem nenhuma cadastrada não há de onde lançar.
    Cadastre em <a href="contas.php">Contas</a>.
  </div>
<?php } else { ?>

<?php
  $total_mes = 0.0; $total_rateado = 0.0;
  foreach ($despesas as $d) { $total_mes += $d['valor']; $total_rateado += $d['rateado']; }
?>

<?php
  // O QUADRO SE RECOLHE pelo título e abre como ficou da última vez neste aparelho, com chave própria
  // (abre_quadro_recolhivel()): quem deixa o Caixa do núcleo aberto pode querer este fechado.
  abre_quadro_recolhivel('dr-nova-corpo', 'despesas_rede_nova', 'Lançar despesa da Rede');
?>
    <form method="post" action="despesas_rede.php">
      <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />
      <input type="hidden" name="o_que" value="nova" />
      <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
      <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />

      <div class="row">
        <div class="col-sm-3">
          <label for="categoria">Área</label>
          <?php
            // SEM ÁREA PRÉ-ESCOLHIDA. O primeiro item da lista vinha selecionado só por
            // ser o primeiro, e quem não reparasse lançava tudo naquela área — o campo
            // parecia respondido sem ninguém ter respondido. Agora a escolha é explícita,
            // e o `required` recusa o envio sem ela.
          ?>
          <select id="categoria" name="categoria" class="form-control" required="required">
            <option value="">escolha a área</option>
            <?php foreach ($cats as $ck => $cr) { ?>
            <option value="<?php echo(h($ck)); ?>"><?php echo(h($cr)); ?></option>
            <?php } ?>
          </select>
        </div>
        <div class="col-sm-3">
          <label for="dt">Data</label>
          <input type="text" id="dt" name="dt" class="form-control data" required="required"
                 value="<?php echo(h(sprintf('01/%02d/%04d', $mes, $ano))); ?>" />
        </div>
        <div class="col-sm-3">
          <label for="valor">Valor</label>
          <input type="text" id="valor" name="valor" class="form-control numero" required="required" value="" />
        </div>
        <div class="col-sm-3">
          <label for="regra">Rateio</label>
          <select id="regra" name="regra" class="form-control">
            <?php foreach ($regras as $rk => $rr) { ?>
            <option value="<?php echo(h($rk)); ?>"><?php echo(h($rr)); ?></option>
            <?php } ?>
          </select>
          <span id="ajuda-fundo" class="help-block small">A descrição aparece no Equilíbrio de todos os núcleos.</span>
        </div>
      </div>

      <div class="row" style="margin-top:10px;">
        <div class="col-sm-6">
          <label for="historico">Descrição</label>
          <input type="text" id="historico" name="historico" class="form-control" maxlength="200"
                 placeholder="o que foi pago — escolha a área para ver exemplos" />
        </div>
        <div class="col-sm-3">
          <label for="origem">Sai da conta</label>
          <select id="origem" name="origem" class="form-control">
            <?php foreach ($origens as $cid => $rot) { ?>
            <option value="<?php echo(h($cid)); ?>"><?php echo(h($rot)); ?></option>
            <?php } ?>
          </select>
        </div>
        <div class="col-sm-3">
          <?php
            // OPCIONAL DE VERDADE. A despesa se lança quando se monta o mês, e o extrato
            // costuma aparecer depois — exigir aqui faria inventar algo para o campo, ou
            // adiar o lançamento, e lançamento adiado é o que não acontece. Preenche-se
            // depois, pelo botão de corrigir.
          ?>
          <label for="comprovante">Comprovante <small class="text-muted">(opcional)</small></label>
          <input type="text" id="comprovante" name="comprovante" class="form-control" maxlength="300"
                 placeholder="link, ou como achá-lo — pode vir depois" />
          <?php campo_de_anexo('comprovante');   // ou a foto ou o PDF, que vai ao Drive à noite (09/12/2026) ?>
          <?php if (correcao_livre()) { ?>
          <div class="checkbox"><label><input type="checkbox" name="provisorio" value="1" />
            valor ainda poderá ser alterado</label></div>
          <?php } ?>
        </div>
      </div>

      <div class="text-right" style="margin-top:12px;">
        <button class="btn btn-success" type="submit"><i class="glyphicon glyphicon-ok glyphicon-white"></i> lançar</button>
      </div>
    </form>
<?php fecha_quadro_recolhivel('dr-nova-corpo'); ?>

<script type="text/javascript">
// Troca o exemplo do campo Descrição conforme a área escolhida. É CONVENIÊNCIA: o
// placeholder inicial já vem certo do servidor, então sem JavaScript a tela continua
// inteira — só deixa de acompanhar a troca de área.
(function () {
  var exemplos = <?php echo(json_encode($exemplos)); ?>;
  var area = document.getElementById('categoria');
  var desc = document.getElementById('historico');
  if (!area || !desc) return;

  // Sem área escolhida o campo volta a pedir a escolha, em vez de ficar mudo: o
  // placeholder é a única pista de que a área muda o que se espera aqui.
  var sem_area = desc.placeholder;
  area.onchange = function () { desc.placeholder = exemplos[area.value] || sem_area; };
})();

</script>

<p>
  <a class="btn btn-default btn-sm" href="<?php echo(h($volta)); ?>&amp;repetir=1">
    <i class="glyphicon glyphicon-repeat"></i> repetir as despesas do mês anterior
  </a>
</p>

<?php
  if ($repetir)
  {
      $mes_ant = ($mes == 1) ? 12 : $mes - 1;
      $ano_ant = ($mes == 1) ? $ano - 1 : $ano;
      $de_ant  = sprintf('%04d-%02d-01 00:00:00', $ano_ant, $mes_ant);
      $anteriores = despesas_da_rede($de_ant, $de);
?>
<div class="panel panel-default">
  <div class="panel-heading">Repetir <?php echo(h($nome_mes[$mes_ant])); ?> em <?php echo(h($nome_mes[$mes])); ?></div>
  <div class="panel-body">
  <?php if (!is_array($anteriores) || !count($anteriores)) { ?>
    <p class="text-muted">Não há despesas em <?php echo(h($nome_mes[$mes_ant] . ' de ' . $ano_ant)); ?> para repetir.</p>
  <?php } else { ?>
    <form method="post" action="despesas_rede.php">
      <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />
      <input type="hidden" name="o_que" value="repetir" />
      <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
      <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />

      <table class="table table-condensed">
        <thead><tr><th></th><th>Área</th><th>Descrição</th><th>Valor</th><th>Sai da conta</th><th>Rateio</th></tr></thead>
        <tbody>
        <?php foreach ($anteriores as $i => $a) { ?>
          <tr>
            <td><input type="checkbox" name="r_marcada[<?php echo($i); ?>]" value="1" checked /></td>
            <td>
              <select name="r_categoria[<?php echo($i); ?>]" class="form-control input-sm">
                <?php foreach ($cats as $ck => $cr) { ?>
                <option value="<?php echo(h($ck)); ?>"<?php echo($ck === $a['categoria'] ? ' selected' : ''); ?>><?php echo(h($cr)); ?></option>
                <?php } ?>
              </select>
            </td>
            <td><input type="text" name="r_historico[<?php echo($i); ?>]" class="form-control input-sm" maxlength="200" value="<?php echo(h($a['historico'])); ?>" /></td>
            <td><input type="text" name="r_valor[<?php echo($i); ?>]" class="form-control input-sm numero" value="<?php echo(h(formata_moeda($a['valor']))); ?>" /></td>
            <td>
              <?php
                // pré-selecionada com a do mês anterior, que é quase sempre a mesma; se a
                // conta de então tiver sido arquivada, cai na primeira da lista
              ?>
              <select name="r_origem[<?php echo($i); ?>]" class="form-control input-sm">
                <?php foreach ($origens as $cid => $rot) { ?>
                <option value="<?php echo(h($cid)); ?>"<?php echo(((int)$cid === (int)$a['origem']) ? ' selected' : ''); ?>><?php echo(h($rot)); ?></option>
                <?php } ?>
              </select>
            </td>
            <td>
              <?php
                // A REGRA VEM HERDADA, descoberta a partir do rateio gravado — ela não
                // fica guardada na despesa, só o resultado dela, e sugere_rateio() é
                // determinística o bastante para o caminho de volta.
                //
                // Quando não dá para saber — rateio ajustado à mão, ou quotas que mudaram
                // desde então — a linha vem SEM escolha, e o `required` obriga a decidir.
                // É o mesmo princípio da área: campo que parece respondido sem ninguém
                // ter respondido é pior do que campo em branco.
                //
                // O rateio vai SEM o (array): leitura que falhou (null) continua sem escolha, e não vira divisão
                // vazia — que agora é a regra do fundo, e lançaria contra ele uma despesa que era rateada.
                $regra_herdada = regra_do_rateio($a['valor'], rateio_da_despesa($a['tra_id']));
              ?>
              <select name="r_regra[<?php echo($i); ?>]" class="form-control input-sm" required="required">
                <?php if ($regra_herdada === '') { ?>
                <option value="">escolha</option>
                <?php } ?>
                <?php foreach ($regras as $rk => $rr) { ?>
                <option value="<?php echo(h($rk)); ?>"<?php echo($rk === $regra_herdada ? ' selected' : ''); ?>><?php echo(h($rr)); ?></option>
                <?php } ?>
              </select>
            </td>
          </tr>
        <?php } ?>
        </tbody>
      </table>

      <p class="small text-muted">
        A regra de rateio vem <strong>descoberta</strong> a partir do rateio do mês
        anterior: ela não fica gravada na despesa, só o resultado dela, e daí se deduz qual
        regra o produziu. Confira mesmo assim — na planilha da Rede a mesma área aparece
        nas duas regras, então a área não decide sozinha.
        <br>Linha cujo rateio foi ajustado à mão vem <strong>sem regra escolhida</strong>:
        ali ela se perdeu de verdade, e escolher uma por você seria afirmar o que ninguém
        decidiu.
      </p>

      <div class="text-right">
        <a class="btn btn-link" href="<?php echo(h($volta)); ?>">cancelar</a>
        &nbsp;<button class="btn btn-success" type="submit"><i class="glyphicon glyphicon-ok glyphicon-white"></i> lançar as marcadas</button>
      </div>
    </form>
  <?php } ?>
  </div>
</div>
<?php } ?>

<table class="table table-bordered table-condensed table-striped">
  <thead>
    <tr>
      <th>Data</th><th>Área</th><th>Descrição</th><th>Conta que pagou</th>
      <th class="text-right">Valor</th>
      <th class="text-right">Rateado</th>
      <th class="text-right">Fica com a Rede</th>
      <th></th>
    </tr>
  </thead>
  <tbody>
  <?php
    // Correção na avaliação: quem pode apagar o quê, e o que já foi corrigido — uma pergunta
    // para a página inteira, a mesma regra do endpoint.
    $ids_pagina = array();
    foreach ($despesas as $d_) $ids_pagina[] = $d_['tra_id'];
    $apag = apagaveis($ids_pagina);
    $corr = ids_corrigidos($ids_pagina);
    $esperando = lancamentos_com_comprovante_esperando($ids_pagina);   // o comprovante anexado que espera a noite
    $acoes_anx = acoes_de_anexo($ids_pagina);   // o clipe de cada linha: anexar, trocar ou nada (null: sem clipe)
  ?>
  <?php foreach ($despesas as $d) {
        $em_edicao   = ((string)$d['tra_id'] === (string)$editar);
        $em_correcao = ((string)$d['tra_id'] === (string)$corrigir);
        // A JANELA, decidida pela mesma função que a gravação confere. Despesa recente
        // ainda está sendo trabalhada e se conserta digitando de novo; velha já entrou em
        // resultado que o núcleo leu, e ali o certo é lançar um ajuste, que aparece.
        $pode_corrigir = despesa_da_rede_editavel($d['dt']);
        // $rat_lido guarda a leitura como veio (null = falhou), para a regra da correção; $rat_atual é a
        // lista que o ajuste do rateio preenche, e ali vazio basta.
        $rat_lido  = ($em_edicao || $em_correcao) ? rateio_da_despesa($d['tra_id']) : array();
        $rat_atual = (array)$rat_lido; ?>
    <tr<?php echo(($em_edicao || $em_correcao) ? ' class="info"' : ''); ?>>
      <td><?php echo(h(date('d/m/Y', strtotime($d['dt'])))); ?></td>
      <?php
        // TEXTO SIMPLES, e não etiqueta. Com a lista agrupada por área, a etiqueta em toda
        // linha vira um bloco de cor que compete com os números — e ela também suja o
        // texto de quem copia a tabela para uma planilha, que foi o motivo de o selo
        // "parcial" sair da conferência.
      ?>
      <td><?php echo(h($d['categoria_rotulo'])); ?></td>
      <td>
        <?php echo(h($d['historico'])); ?>
        <?php
          // O comprovante vira link só quando é http/https — comprovante_como_link() é
          // quem decide. Texto que não é endereço aparece como texto, no title. O anexado que espera
          // a noite mostra a marca.
          if (is_array($esperando) && isset($esperando[(int)$d['tra_id']])) { ?>
          &nbsp;<?php echo(marca_de_comprovante_esperando()); ?>
        <?php } else if (trim($d['comprovante']) !== '') {
              $lk = comprovante_como_link($d['comprovante']); ?>
          <?php if ($lk !== '') { ?>
          &nbsp;<a href="<?php echo(h($lk)); ?>" target="_blank" rel="noopener noreferrer"
                   title="<?php echo(h($d['comprovante'])); ?>"><small><i class="glyphicon glyphicon-link"></i></small></a>
          <?php } else { ?>
          &nbsp;<small class="text-muted" title="<?php echo(h($d['comprovante'])); ?>"><i class="glyphicon glyphicon-paperclip"></i></small>
          <?php } ?>
        <?php } ?>
        <?php if (!empty($d['provisorio'])) selo_provisorio(); ?>
        <?php if (!empty($d['editado_em']) && isset($corr[$d['tra_id']])) { ?>
          <br><small class="text-muted"><em>corrigido em <?php echo(h(date('d/m', strtotime($d['editado_em'])))); ?></em></small>
        <?php } ?>
      </td>
      <td><?php echo(h($d['origem_nome'])); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($d['valor']))); ?></td>
      <td class="text-right"><?php echo(h(formata_moeda($d['rateado']))); ?></td>
      <?php
        // O VERMELHO É PARA RATEIO QUE NÃO FECHOU. A despesa Sem Rateio fica inteira com a Rede de propósito —
        // sai do fundo de reserva —, e leva a nota no lugar do alarme (05/12/2026).
        $do_fundo = despesa_paga_pelo_fundo($d);
      ?>
      <td class="text-right<?php echo(($d['sobra'] > 0.005 && !$do_fundo) ? ' text-danger' : ''); ?>"><?php echo(h(formata_moeda($d['sobra']))); ?><?php if ($do_fundo) { ?><br><small class="text-muted">fundo de reserva</small><?php } ?></td>
      <td class="text-right text-nowrap">
        <?php if (!$em_edicao && !$em_correcao) { ?>
        <a class="btn btn-default btn-xs" href="<?php echo(h($volta)); ?>&amp;editar=<?php echo(h($d['tra_id'])); ?>#d<?php echo(h($d['tra_id'])); ?>"
           title="conferir e ajustar para quem o custo foi apontado"><i class="glyphicon glyphicon-equalizer"></i> rateio</a>
        <?php if ($pode_corrigir) { ?>
        <a class="btn btn-default btn-xs" href="<?php echo(h($volta)); ?>&amp;corrigir=<?php echo(h($d['tra_id'])); ?>#d<?php echo(h($d['tra_id'])); ?>"
           title="corrigir valor, data, área ou descrição desta despesa"><i class="glyphicon glyphicon-pencil"></i> corrigir</a>
        <?php } else { ?>
        <span class="text-muted small" title="despesa de mais de um mês atrás: para corrigir, lance um ajuste">congelada</span>
        <?php } ?>
        <?php
          // O CLIPE (09/12/2026): anexar o comprovante depois — sem prazo, enquanto não há anexo — ou trocar o arquivo que
          // espera a noite, no prazo de edição. Numa linha própria, como o excluir, para a célula não alargar.
          $anx = (is_array($acoes_anx) && isset($acoes_anx[(int)$d['tra_id']])) ? $acoes_anx[(int)$d['tra_id']] : null;
          if ($anx && $anx['acao'] !== null) { ?>
        <br><a class="btn btn-default btn-xs" href="<?php echo(h($volta)); ?>&amp;anexar=<?php echo(h($d['tra_id'])); ?>#d<?php echo(h($d['tra_id'])); ?>"
           title="<?php echo($anx['acao'] === 'trocar' ? 'trocar o arquivo que ainda espera a noite' : 'anexar a foto ou o PDF do comprovante'); ?>"><i class="glyphicon glyphicon-paperclip" aria-hidden="true"></i> <?php echo($anx['acao'] === 'trocar' ? 'trocar o arquivo' : 'anexar'); ?></a>
        <?php } ?>
        <?php // numa linha própria: a célula não quebra (text-nowrap), e ao lado de rateio e corrigir
              // o apagar alargava a tabela no celular
          if (isset($apag[$d['tra_id']])) { echo('<br>'); botao_apagar_lancamento($d['tra_id'], $volta, $apag[$d['tra_id']]['par_de_passagem'],
                  isset($apag[$d['tra_id']]['aviso']) ? $apag[$d['tra_id']]['aviso'] : null); } ?>
        <?php } ?>
      </td>
    </tr>

    <?php
      // O FORMULÁRIO DO CLIPE: só o arquivo. Não mexe em valor, data, área nem rateio (09/12/2026).
      $anx_aqui = (!$em_edicao && !$em_correcao && (string)$d['tra_id'] === (string)$anexar
                   && is_array($acoes_anx) && isset($acoes_anx[(int)$d['tra_id']]) && $acoes_anx[(int)$d['tra_id']]['acao'] !== null)
                ? $acoes_anx[(int)$d['tra_id']] : null;
      if ($anx_aqui) { ?>
    <tr class="info" id="d<?php echo(h($d['tra_id'])); ?>">
      <td colspan="8">
        <form method="post" action="despesas_rede.php">
          <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />
          <input type="hidden" name="o_que" value="anexar" />
          <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
          <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />
          <input type="hidden" name="tra_id" value="<?php echo(h($d['tra_id'])); ?>" />
          <label class="small">Comprovante (foto ou PDF, até 2 MB)</label>
          <?php campo_de_anexo(''); ?>
          <?php if ($anx_aqui['acao'] === 'trocar') { ?>
          <p class="small text-muted" style="margin-top:6px;">O arquivo novo substitui o que espera a noite.</p>
          <?php } else if ($anx_aqui['texto'] !== '') { ?>
          <p class="small text-muted" style="margin-top:6px;">O texto de hoje (“<?php echo(h($anx_aqui['texto'])); ?>”) sai do campo e fica no histórico da despesa; o link do arquivo entra no lugar depois da passada da noite.</p>
          <?php } ?>
          <div style="margin-top:8px;">
            <button class="btn btn-success btn-sm" type="submit"><i class="glyphicon glyphicon-paperclip glyphicon-white" aria-hidden="true"></i> <?php echo($anx_aqui['acao'] === 'trocar' ? 'trocar o arquivo' : 'anexar'); ?></button>
            &nbsp;<a class="btn btn-link btn-sm" href="<?php echo(h($volta)); ?>">cancelar</a>
          </div>
        </form>
      </td>
    </tr>
    <?php } ?>

    <?php if ($em_correcao && !$pode_corrigir) { ?>
    <tr class="warning" id="d<?php echo(h($d['tra_id'])); ?>">
      <?php
        // O `corrigir=` na URL abre o formulário sem passar pelo botão, e o botão é o que
        // some fora da janela. Sem esta guarda a pessoa preencheria tudo para levar a
        // recusa no fim — o servidor barra de qualquer jeito, mas depois do trabalho.
      ?>
      <td colspan="8">
        Esta despesa é de mais de um mês atrás e não muda mais. Para corrigi-la, lance um
        ajuste — assim a correção aparece, em vez de reescrever um número que o núcleo já leu.
      </td>
    </tr>
    <?php } else if ($em_correcao) { ?>
    <tr class="info" id="d<?php echo(h($d['tra_id'])); ?>">
      <td colspan="8">
        <form method="post" action="despesas_rede.php">
          <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />
          <input type="hidden" name="o_que" value="corrigir" />
          <input type="hidden" name="tra_id" value="<?php echo(h($d['tra_id'])); ?>" />
          <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
          <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />

          <p class="small text-muted" style="margin-bottom:8px;">
            Corrigindo <strong><?php echo(h($d['historico'] !== '' ? $d['historico'] : 'despesa sem descrição')); ?></strong>.
            Com <strong>manter a divisão gravada</strong>, o rateio fica como foi decidido e só
            acompanha o valor novo, na mesma proporção. Escolhendo uma regra, ele é <strong>refeito</strong>
            pelas quotas de hoje. Depois, confira no botão de rateio, como sempre.
          </p>

          <div class="row">
            <div class="col-sm-3">
              <label for="c_categoria">Área</label>
              <select id="c_categoria" name="categoria" class="form-control" required="required">
                <option value="">escolha a área</option>
                <?php foreach ($cats as $ck => $cr) { ?>
                <option value="<?php echo(h($ck)); ?>"<?php echo($ck === $d['categoria'] ? ' selected' : ''); ?>><?php echo(h($cr)); ?></option>
                <?php } ?>
              </select>
            </div>
            <div class="col-sm-3">
              <label for="c_dt">Data</label>
              <input type="text" id="c_dt" name="dt" class="form-control data" required="required"
                     value="<?php echo(h(date('d/m/Y', strtotime($d['dt'])))); ?>" />
            </div>
            <div class="col-sm-3">
              <label for="c_valor">Valor</label>
              <input type="text" id="c_valor" name="valor" class="form-control numero" required="required"
                     value="<?php echo(h(formata_moeda($d['valor']))); ?>" />
            </div>
            <div class="col-sm-3">
              <label for="c_regra">Rateio</label>
              <?php
                // Herdada do rateio atual, pelo mesmo caminho de "repetir": corrigir o
                // valor de uma despesa não costuma vir junto com mudar a regra, e fazer a
                // pessoa reescolher convida a trocar sem querer.
                $regra_atual = regra_do_rateio($d['valor'], $rat_lido);
              ?>
              <select id="c_regra" name="regra" class="form-control" required="required" data-atual="<?php echo(h($regra_atual)); ?>">
                <?php
                  // MANTER A DIVISÃO GRAVADA vem primeiro e escolhida (correção na avaliação): o
                  // rateio daquele mês fica como foi decidido, e só escala se o valor mudar. As
                  // regras abaixo refazem pelas quotas de hoje, como sempre fizeram.
                ?>
                <option value="manter" selected>manter a divisão gravada</option>
                <?php foreach ($regras as $rk => $rr) { ?>
                <option value="<?php echo(h($rk)); ?>"><?php echo(h($rr)); ?></option>
                <?php } ?>
              </select>
              <span id="c_ajuda-fundo" class="help-block small">A descrição aparece no Equilíbrio de todos os núcleos.</span>
              <?php if ($regra_atual === '') { ?>
              <span class="help-block small">
                O rateio atual não veio de nenhuma das regras — foi ajustado à mão. Escolher
                uma aqui vai <strong>refazê-lo</strong>.
              </span>
              <?php } ?>
            </div>
          </div>

          <div class="row" style="margin-top:10px;">
            <div class="col-sm-6">
              <label for="c_historico">Descrição</label>
              <input type="text" id="c_historico" name="historico" class="form-control" maxlength="200"
                     value="<?php echo(h($d['historico'])); ?>" />
            </div>
            <div class="col-sm-3">
              <label for="c_origem">Sai da conta</label>
              <select id="c_origem" name="origem" class="form-control">
                <?php foreach ($origens as $cid => $rot) { ?>
                <option value="<?php echo(h($cid)); ?>"<?php echo(((int)$cid === (int)$d['origem']) ? ' selected' : ''); ?>><?php echo(h($rot)); ?></option>
                <?php } ?>
              </select>
            </div>
            <div class="col-sm-3">
              <?php
                // É AQUI que o comprovante costuma entrar: a despesa foi lançada quando se
                // montou o mês, e o extrato chegou depois. Vazio apaga — comprovante colado
                // errado não pode ficar preso.
              ?>
              <label for="c_comprovante">Comprovante <small class="text-muted">(opcional)</small></label>
              <?php if (is_array($esperando) && isset($esperando[(int)$d['tra_id']])) {   // o anexado espera a noite ?>
              <p class="form-control-static"><?php echo(marca_de_comprovante_esperando()); ?></p>
              <?php } else { ?>
              <input type="text" id="c_comprovante" name="comprovante" class="form-control" maxlength="300"
                     placeholder="link, ou como achá-lo"
                     value="<?php echo(h($d['comprovante'])); ?>" />
              <?php } ?>
              <?php if (correcao_livre()) { ?>
              <div class="checkbox"><label><input type="checkbox" name="provisorio" value="1"<?php echo(!empty($d['provisorio']) ? ' checked' : ''); ?> />
                valor ainda poderá ser alterado</label></div>
              <?php } ?>
            </div>
          </div>

          <div class="text-right" style="margin-top:12px;">
            <a class="btn btn-link" href="<?php echo(h($volta)); ?>">cancelar</a>
            &nbsp;<button class="btn btn-success" type="submit">
              <i class="glyphicon glyphicon-ok glyphicon-white"></i> corrigir
            </button>
          </div>
        </form>
      </td>
    </tr>
    <?php } ?>

    <?php if ($em_edicao) { ?>
    <tr class="info" id="d<?php echo(h($d['tra_id'])); ?>">
      <td colspan="8">
        <form method="post" action="despesas_rede.php">
          <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>" />
          <input type="hidden" name="o_que" value="rateio" />
          <input type="hidden" name="ano" value="<?php echo(h($ano)); ?>" />
          <input type="hidden" name="mes" value="<?php echo(h($mes)); ?>" />
          <input type="hidden" name="tra_id" value="<?php echo(h($d['tra_id'])); ?>" />

          <p class="small text-muted">
            Quanto desta despesa cada núcleo carrega. Campo em branco quer dizer que aquele
            núcleo não carrega nada. A soma não pode passar de
            <strong><?php echo(h(formata_moeda($d['valor']))); ?></strong>; o que sobrar fica com a Rede.
          </p>

          <div class="row">
            <?php foreach ($quotas as $nuc => $q) { ?>
            <div class="col-sm-3" style="margin-bottom:8px;">
              <label class="small" for="rn<?php echo(h($nuc)); ?>">
                <?php echo(h(isset($nomes_nuc[$nuc]) ? $nomes_nuc[$nuc] : '#' . $nuc)); ?>
                <span class="text-muted">(<?php echo(h(rtrim(rtrim(number_format($q, 1, ',', ''), '0'), ','))); ?> quota)</span>
              </label>
              <input type="hidden" name="rat_nuc[]" value="<?php echo(h($nuc)); ?>" />
              <input type="text" id="rn<?php echo(h($nuc)); ?>" name="rat_valor[]" class="form-control input-sm numero"
                     value="<?php echo(h(isset($rat_atual[$nuc]) ? formata_moeda($rat_atual[$nuc]) : '')); ?>" />
            </div>
            <?php } ?>
          </div>

          <div class="text-right" style="margin-top:8px;">
            <a class="btn btn-link" href="<?php echo(h($volta)); ?>">cancelar</a>
            &nbsp;<button class="btn btn-success" type="submit"><i class="glyphicon glyphicon-ok glyphicon-white"></i> salvar rateio</button>
          </div>
        </form>
      </td>
    </tr>
    <?php } ?>
  <?php } ?>

  <?php if (!count($despesas)) { ?>
    <tr><td colspan="8">Nenhuma despesa da Rede lançada neste mês.</td></tr>
  <?php } else { ?>
    <tr>
      <th colspan="4" class="text-right">total do mês</th>
      <th class="text-right"><?php echo(h(formata_moeda($total_mes))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($total_rateado))); ?></th>
      <th class="text-right"><?php echo(h(formata_moeda($total_mes - $total_rateado))); ?></th>
      <th></th>
    </tr>
  <?php } ?>
  </tbody>
</table>

<p class="small text-muted">
  O rateio é <strong>sugerido</strong> ao lançar e fica sempre conferível no botão da linha —
  nunca é a última palavra. Ele <strong>não</strong> vira dívida do núcleo: é custo apontado,
  para o resultado dele poder dizer se se paga. Nenhum saldo de caixa se mexe.
  A sobra de centavos da divisão fica com a Rede. Com <strong>Sem Rateio (Usa Fundo da Rede)</strong>, a despesa
  inteira fica com a Rede: sai do fundo de reserva, e nenhum núcleo paga parte dela.
  <br>A <strong>data da despesa</strong> é o que decide em que mês o custo aparece para o
  núcleo — lançar em setembro uma despesa datada de agosto a faz cair no resultado de
  agosto, que o núcleo talvez já tenha conferido.
</p>

<?php } ?>

<script>
// A linha da descrição (Sem Rateio, 05/12/2026) só aparece quando a despesa vai para o fundo: no lançar, com
// "Sem Rateio" escolhido; no corrigir, com ele escolhido ou com "manter a divisão gravada" numa despesa que já é
// do fundo. Sem JavaScript ela fica sempre visível, o que não faz mal.
$(function () {
  function liga(sel, ajuda) {
    var s = $(sel); if (!s.length) return;
    var mostra = function () {
      var v = s.val();
      $(ajuda).toggle(v === 'fundo' || (v === 'manter' && s.data('atual') === 'fundo'));
    };
    s.on('change', mostra); mostra();
  }
  liga('#regra', '#ajuda-fundo');
  liga('#c_regra', '#c_ajuda-fundo');
});
</script>

<?php footer(); ?>
