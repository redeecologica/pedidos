<?php
  require "common.inc.php";
  require_once(__DIR__ . "/taxa_nucleo.inc.php");

  // TAXA DO NÚCLEO: cada núcleo registra o acréscimo que põe sobre a taxa da chamada, e
  // acompanha o que vale agora, o que está agendado e o histórico.
  //
  // VALE PARA TODOS, SEM BETA TESTER. A permissão é pode_definir_taxa_do_nucleo(), que não
  // passa por pode_ver_financeiro(): Administrador e Responsável Finanças em qualquer
  // núcleo, Responsável Finanças do Núcleo só no próprio. Ver e gravar fazem a mesma pergunta, e
  // as duas antes de top(), para a recusa sair com o cabeçalho ainda não enviado.
  //
  // verifica_seguranca() só confere o login aqui: ela aprova Administrador sem olhar o
  // parâmetro (common.inc.php), então quem decide o resto é a função de permissão.
  verifica_seguranca();

  $ve_todos    = !empty($_SESSION[PAP_ADM]) || !empty($_SESSION[PAP_RESP_FINANCAS]);
  // no núcleo, quem define a taxa é quem cuida das finanças dele (Responsável Finanças do Núcleo)
  $fin_nucleo  = nucleo_das_financas_da_sessao() > 0;

  if (!$ve_todos && !$fin_nucleo)
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // nuc_id da URL ou do formulário. Array (?nuc_id[]=) vira vazio, sem warning.
  $nuc_id = request_get("nuc_id", "");
  $nuc_id = (is_string($nuc_id) || is_int($nuc_id)) ? trim((string)$nuc_id) : "";

  // Responsável Finanças do Núcleo não escolhe núcleo: vai direto ao da sessão.
  if ($nuc_id === "" && !$ve_todos)
      $nuc_id = isset($_SESSION['usr.nuc']) ? trim((string)$_SESSION['usr.nuc']) : "";

  if (!$ve_todos && $nuc_id === "")
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Seu cadastro não tem núcleo.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // O nuc_id trocado na URL é recusado aqui, antes de mostrar qualquer coisa do núcleo.
  if ($nuc_id !== "" && !pode_definir_taxa_do_nucleo($nuc_id))
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Sem permissão para mudar a taxa deste núcleo.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // SÓ POST GRAVA. registra_taxa_do_nucleo() confere de novo a permissão, o núcleo, o valor
  // e o início, e devolve a mensagem de recusa que a tela mostra como está.
  if ($nuc_id !== "" && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST'
      && request_get("action", "") == ACAO_SALVAR)
  {
      $pct    = request_get("nuctx_percentual", "");
      $pct    = (is_string($pct) || is_int($pct)) ? (string)$pct : "";
      $quando = request_get("nuctx_quando", "agora");
      $data   = request_get("nuctx_data", "");
      $inicio = ($quando === "data") ? ((is_string($data)) ? trim($data) : "") : "agora";

      $r = registra_taxa_do_nucleo($nuc_id, $pct, $inicio);
      if (is_int($r))        adiciona_mensagem_status(MSG_TIPO_SUCESSO, "Taxa do núcleo registrada.");
      elseif (is_string($r)) adiciona_mensagem_status(MSG_TIPO_ERRO, $r);
      else                   adiciona_mensagem_status(MSG_TIPO_ERRO, "Não foi possível registrar a taxa. Tente de novo.");

      redireciona("taxa_nucleo.php?nuc_id=" . urlencode($nuc_id));
      exit();
  }

  top();

  // datas do banco, 'Y-m-d H:i:s', para a tela
  function tn_dia_e_hora($dt) { $t = strtotime((string)$dt); return $t ? date('d/m/Y H:i', $t) : ''; }
  function tn_dia($dt)        { $t = strtotime((string)$dt); return $t ? date('d/m/Y', $t) : ''; }
  function tn_mais_pct($fracao)  { $p = percentual_inteiro($fracao); return ($p > 0) ? "+" . $p . "%" : "sem acréscimo"; }
?>

<?php if ($nuc_id === "") {
  // ---- a lista, para Administrador e Responsável Finanças ----
  $res_nucs = executa_sql("SELECT nuc_id, nuc_nome_curto FROM nucleos WHERE nuc_archive = 0 ORDER BY nuc_nome_curto");
?>
<div class="panel panel-default">
  <div class="panel-heading"><strong>Taxa do núcleo</strong></div>
  <div class="panel-body">
    <p>O acréscimo de cada núcleo se soma à taxa da chamada, nos pedidos dos associados do núcleo.
       Uma mudança vale para as chamadas que abrirem depois dela.</p>
    <?php if (!$res_nucs) { ?>
      <div class="alert alert-danger">Não foi possível listar os núcleos.</div>
    <?php } else { ?>
    <table class="table table-condensed table-striped">
      <thead><tr><th>Núcleo</th><th>Agora</th><th>Mudança agendada</th><th></th></tr></thead>
      <tbody>
      <?php while ($n = mysqli_fetch_array($res_nucs, MYSQLI_ASSOC)) {
          $s = situacao_da_taxa_do_nucleo($n['nuc_id']); ?>
        <tr>
          <td><?php echo(h($n['nuc_nome_curto'])); ?></td>
          <?php if ($s === null) { ?>
            <td colspan="2" class="text-danger">não foi possível ler a taxa</td>
          <?php } else { ?>
            <td><?php echo(h($s['em_vigor'] ? tn_mais_pct($s['em_vigor']['percentual']) : "sem acréscimo")); ?></td>
            <td><?php
              $ag = array();
              foreach ($s['agendadas'] as $a) $ag[] = tn_mais_pct($a['percentual']) . " a partir de " . tn_dia($a['vigencia']);
              echo(h(count($ag) ? implode("; ", $ag) : "")); ?></td>
          <?php } ?>
          <td><a href="taxa_nucleo.php?nuc_id=<?php echo(h(urlencode($n['nuc_id']))); ?>">ver ou mudar</a></td>
        </tr>
      <?php } ?>
      </tbody>
    </table>
    <?php } ?>
  </div>
</div>

<?php } else {
  // ---- um núcleo: o que vale agora, o agendado, as chamadas abertas e o histórico ----
  $res_n   = executa_sql("SELECT nuc_nome_curto FROM nucleos WHERE nuc_id = " . prep_para_bd((int)$nuc_id));
  $nuc     = $res_n ? mysqli_fetch_array($res_n, MYSQLI_ASSOC) : null;
  $sit     = situacao_da_taxa_do_nucleo($nuc_id);
  $hist    = historico_de_taxas_dos_nucleos();
  $amanha  = null;
  $res_am  = executa_sql("SELECT CURDATE() + INTERVAL 1 DAY amanha");
  if ($res_am && ($ra = mysqli_fetch_array($res_am, MYSQLI_ASSOC))) $amanha = $ra['amanha'];

  // A taxa padrão de Frescos é o exemplo da prévia: é a chamada que todo núcleo conhece.
  $res_fr  = executa_sql("SELECT prodt_taxa_percentual_padrao FROM produtotipos WHERE prodt_nome = 'Frescos'");
  $fr      = $res_fr ? mysqli_fetch_array($res_fr, MYSQLI_ASSOC) : null;
  $pct_fr  = $fr ? percentual_inteiro($fr['prodt_taxa_percentual_padrao']) : null;

  // As chamadas abertas agora em que o núcleo entra, e que aplicam o acréscimo: continuam
  // com o acréscimo da abertura delas, mude o que mudar daqui para frente.
  $sql_ab  = "SELECT c.cha_id, c.cha_dt_entrega, c.cha_dt_min, pt.prodt_nome FROM chamadas c ";
  $sql_ab .= "JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt ";
  $sql_ab .= "WHERE c.cha_dt_min <= NOW() AND c.cha_dt_max > NOW() AND c.cha_aplica_taxa_nucleo = 1 ";
  $sql_ab .= "AND EXISTS (SELECT 1 FROM chamadanucleos cn WHERE cn.chanuc_cha = c.cha_id AND cn.chanuc_nuc = " . prep_para_bd((int)$nuc_id) . ") ";
  $sql_ab .= "ORDER BY c.cha_dt_entrega, c.cha_id";
  $res_ab  = executa_sql($sql_ab);

  $atual   = ($sit && $sit['em_vigor']) ? percentual_inteiro($sit['em_vigor']['percentual']) : 0;
?>
<div class="panel panel-default">
  <div class="panel-heading"><strong>Taxa do núcleo: <?php echo(h($nuc ? $nuc['nuc_nome_curto'] : '')); ?></strong></div>
  <div class="panel-body">
    <p>O acréscimo do núcleo se soma à taxa de cada chamada, nos pedidos dos associados do núcleo.
       Uma mudança vale para as chamadas que abrirem depois dela; as que já estão abertas continuam como estão.</p>

    <?php if ($sit === null || $hist === null) { ?>
      <div class="alert alert-danger">Não foi possível ler a taxa do núcleo.</div>
    <?php } else { ?>

    <h4>Agora</h4>
    <p><?php
      if ($sit['em_vigor'] && $atual > 0)
          echo(h("+" . $atual . "% desde " . tn_dia_e_hora($sit['em_vigor']['vigencia'])
                 . ", registrada por " . $sit['em_vigor']['usr_nome_curto'] . " em " . tn_dia($sit['em_vigor']['dt_registro'])));
      else
          echo("Sem acréscimo.");
    ?></p>

    <?php if (count($sit['agendadas'])) { ?>
    <h4>Mudança agendada</h4>
    <ul>
      <?php foreach ($sit['agendadas'] as $a) { ?>
      <li><?php echo(h(tn_mais_pct($a['percentual']) . " a partir de " . tn_dia($a['vigencia'])
                       . " (registrada por " . $a['usr_nome_curto'] . " em " . tn_dia($a['dt_registro']) . ")")); ?></li>
      <?php } ?>
    </ul>
    <?php } ?>

    <h4>Chamadas já abertas</h4>
    <?php if (!$res_ab) { ?>
      <p class="text-danger">Não foi possível listar as chamadas abertas.</p>
    <?php } else {
      $abertas = array();
      while ($c = mysqli_fetch_array($res_ab, MYSQLI_ASSOC)) $abertas[] = $c;
      if (!count($abertas)) { ?>
      <p class="text-muted">Nenhuma chamada aberta agora.</p>
    <?php } else { ?>
    <ul>
      <?php foreach ($abertas as $c) { ?>
      <li><?php echo(h($c['prodt_nome'] . " " . date('d/m', strtotime($c['cha_dt_entrega'])) . " — continua com "
                       . tn_mais_pct(taxa_no_historico($hist, $nuc_id, $c['cha_dt_min'])))); ?></li>
      <?php } ?>
    </ul>
    <?php } } ?>

    <h4>Registrar uma mudança</h4>
    <form method="post" action="taxa_nucleo.php" class="form-horizontal">
      <input type="hidden" name="action" value="<?php echo(ACAO_SALVAR); ?>"/>
      <input type="hidden" name="nuc_id" value="<?php echo(h($nuc_id)); ?>"/>

      <div class="form-group">
        <label class="control-label col-sm-3" for="nuctx_percentual">Taxa do núcleo</label>
        <div class="col-sm-2">
          <select name="nuctx_percentual" id="nuctx_percentual" class="form-control">
            <?php for ($p = 0; $p <= 10; $p++) { ?>
            <option value="<?php echo($p); ?>"<?php echo(($p === $atual) ? " selected" : ""); ?>><?php echo($p === 0 ? "0% (sem acréscimo)" : "+" . $p . "%"); ?></option>
            <?php } ?>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-sm-3">Vale para as chamadas que abrirem</label>
        <div class="col-sm-6">
          <div class="radio"><label><input type="radio" name="nuctx_quando" value="agora" checked="checked"/> a partir de agora</label></div>
          <div class="radio"><label><input type="radio" name="nuctx_quando" value="data" id="nuctx_quando_data"/> a partir do dia
            <input type="date" name="nuctx_data" id="nuctx_data" class="form-control input-sm" style="display:inline-block;width:auto"
                   <?php if ($amanha) echo('min="' . h($amanha) . '"'); ?>/></label></div>
        </div>
      </div>

      <?php if ($pct_fr !== null) { ?>
      <p class="help-block col-sm-offset-3" id="previa_taxa" data-rede="<?php echo(h($pct_fr)); ?>"></p>
      <?php } ?>

      <div class="form-group">
        <div class="col-sm-offset-3 col-sm-6">
          <button type="submit" class="btn btn-primary"><i class="glyphicon glyphicon-ok"></i> Registrar taxa</button>
        </div>
      </div>
    </form>

    <h4>Histórico</h4>
    <?php if (!count($sit['historico'])) { ?>
      <p class="text-muted">Nenhuma mudança registrada.</p>
    <?php } else { ?>
    <table class="table table-condensed table-striped">
      <thead><tr><th>Valor</th><th>A partir de</th><th>Registrada por</th><th>Em</th></tr></thead>
      <tbody>
        <?php foreach ($sit['historico'] as $l) { ?>
        <tr>
          <td><?php echo(h(percentual_inteiro($l['percentual']) . "%")); ?></td>
          <td><?php echo(h(tn_dia_e_hora($l['vigencia']))); ?></td>
          <td><?php echo(h($l['usr_nome_curto'])); ?></td>
          <td><?php echo(h(tn_dia_e_hora($l['dt_registro']))); ?></td>
        </tr>
        <?php } ?>
      </tbody>
    </table>
    <?php } ?>

    <?php } ?>
  </div>
  <?php if ($ve_todos) { ?>
  <div class="panel-footer"><a class="btn btn-default" href="taxa_nucleo.php"><i class="glyphicon glyphicon-list"></i> todos os núcleos</a></div>
  <?php } ?>
</div>

<script>
// A prévia diz o efeito antes de gravar: "numa chamada de Frescos, associados pagam 5% + 2% = 7%".
(function () {
  var previa = document.getElementById('previa_taxa');
  var sel    = document.getElementById('nuctx_percentual');
  var data   = document.getElementById('nuctx_data');
  if (data) data.addEventListener('focus', function () { document.getElementById('nuctx_quando_data').checked = true; });
  if (!previa || !sel) return;
  var rede = parseInt(previa.getAttribute('data-rede'), 10);
  function atualiza() {
    var n = parseInt(sel.value, 10);
    previa.textContent = 'numa chamada de Frescos, associados pagam ' + rede + '% + ' + n + '% = ' + (rede + n) + '%';
  }
  sel.addEventListener('change', atualiza);
  atualiza();
})();
</script>
<?php } ?>

<?php
  footer();
?>
