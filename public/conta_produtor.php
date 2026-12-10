<?php
  require  "common.inc.php";
  require_once(__DIR__ . "/financeiro.inc.php");
  require_once(__DIR__ . "/correcao.inc.php");   // correção na avaliação, até 31/12/2026

  verifica_seguranca();

  // A mesma audiência de A Pagar Produtores, de onde esta tela se abre: é dinheiro da Rede.
  // A trava do módulo não passa por verifica_seguranca(): aquela função valida qualquer
  // chamada de PAP_ADM sem olhar o parâmetro (common.inc.php:103-110).
  if (!pode_ver_financas_produtores())
  {
      adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
      redireciona(PAGINAPRINCIPAL);
      exit();
  }

  // extrato_do_produtor() recusa o que não for inteiro positivo, inclusive ?forn_id[]=1.
  $forn_id = request_get("forn_id", "");
  $ext     = extrato_do_produtor($forn_id);

  top();
  if (pode_editar_financas_produtores()) aviso_da_correcao_livre();   // quem só lê não corrige nada aqui
  abas_financeiras('produtores', 'produtores');   // Finanças Produtores (10/12/2026)
  echo(aviso_so_leitura_financas_produtores());

  // Os rótulos de cada tipo de lançamento, no vocabulário da tela.
  $rotulo_tipo = array(
      'entrega'            => 'entrega',
      'pagamento_produtor' => 'pagamento',
      'pagamento'          => 'pago por cestante',
      'ajuste'             => 'ajuste',
      'abertura'           => 'saldo de abertura',
  );

  $inicio = date('d/m/Y', strtotime(DATA_CORTE_FINANCEIRO));
?>

<style>
  .ex-resumo td, .ex-tabela td, .ex-tabela th { font-variant-numeric: tabular-nums; }
  .ex-tabela .ex-entrega { color: #333; }
</style>

<p class="hidden-print"><a href="contas_produtores.php"><i class="glyphicon glyphicon-chevron-left"></i> A Pagar Produtores</a></p>

<?php if ($ext === null) { ?>

  <div class="alert alert-danger">
    <strong>Não foi possível montar o extrato deste produtor.</strong><br>
    O produtor não foi encontrado, ou a consulta não rodou. Volte para A Pagar Produtores e
    abra o extrato pelo nome dele.
  </div>

<?php } else { ?>

  <legend>
    Extrato do produtor <small class="text-muted">· <?php echo(h($ext['produtor'])); ?></small>
  </legend>
  <?php if ($ext['nome_completo'] !== '' && $ext['nome_completo'] !== $ext['produtor']) { ?>
  <p class="text-muted"><?php echo(h($ext['nome_completo'])); ?></p>
  <?php } ?>

  <table class="table table-condensed ex-resumo" style="width:auto;">
    <tbody>
      <tr><td>Entregue desde <?php echo(h($inicio)); ?></td><td class="text-right">R$ <?php echo(h(formata_moeda($ext['a_receber']))); ?></td></tr>
      <tr><td>Pago</td><td class="text-right">R$ <?php echo(h(formata_moeda($ext['pago']))); ?></td></tr>
      <tr>
        <th>
          <?php
            // O saldo dito em palavras: positivo é o que a Rede ainda deve; negativo é
            // pagamento adiantado (ou entrega anterior ao corte, que não foi carregada).
            if ($ext['saldo'] > 0.005)      echo('A Rede deve');
            else if ($ext['saldo'] < -0.005) echo('Pago a mais (adiantado)');
            else                             echo('Em dia');
          ?>
        </th>
        <th class="text-right<?php echo($ext['saldo'] > 0.005 ? ' text-danger' : ''); ?>">
          <?php if (abs($ext['saldo']) >= 0.005) { ?>R$ <?php echo(h(formata_moeda(abs($ext['saldo'])))); ?><?php } ?>
        </th>
      </tr>
    </tbody>
  </table>

  <table class="table table-striped table-bordered table-condensed ex-tabela">
    <thead>
      <tr>
        <th>Data</th>
        <th>O que foi</th>
        <th>Quem pagou</th>
        <th class="text-right">Entregue</th>
        <th class="text-right">Pago</th>
        <th class="text-right">A Rede deve</th>
      </tr>
    </thead>
    <tbody>
    <?php
      // Correção na avaliação: quem pode apagar o quê, numa pergunta para a página inteira.
      $ids_pagina = array();
      foreach ($ext['linhas'] as $l_) if (!empty($l_['tra_id'])) $ids_pagina[] = $l_['tra_id'];
      // Quem só lê não exclui nada por aqui, nem os lançamentos do próprio núcleo (10/12/2026).
      $apag = pode_editar_financas_produtores() ? apagaveis($ids_pagina) : array();
      $esperando = lancamentos_com_comprovante_esperando($ids_pagina);   // o comprovante anexado que espera a noite
      $volta_pr = "conta_produtor.php?forn_id=" . urlencode($forn_id);
    ?>
    <?php
      // Mais recente em cima, como no extrato do cestante. A inversão é SÓ aqui: o saldo de cada linha é
      // um acumulado somado em ordem crescente por extrato_do_produtor(), e segue o de quando ela aconteceu.
      foreach (array_reverse($ext['linhas']) as $l) {
        $tipo = isset($rotulo_tipo[$l['tipo']]) ? $rotulo_tipo[$l['tipo']] : $l['tipo'];
        $link = comprovante_como_link($l['comprovante']);
    ?>
      <tr class="<?php echo($l['tipo'] === 'entrega' ? 'ex-entrega' : ''); ?>">
        <td><?php echo(h(date('d/m/Y', strtotime($l['dt'])))); ?></td>
        <td>
          <?php if ($l['tipo'] === 'entrega') { ?>
            <?php
              // O NOME DA ENTREGA VAI SEM LINK, com a data inteira: a chamada se reconhece pelo tipo
              // e pela data, e não pelo número — é assim que o núcleo e quem paga falam dela. Ao lado,
              // as duas telas da chamada (05/12/2026): o detalhe do que foi confirmado, onde se vê
              // produto entregue sem quantidade confirmada, e a Confirmação Recebido, onde se revisa a
              // quantidade — as duas mudam este valor. O número fica no título, para quem precisar.
            ?>
            <?php echo(h($l['descricao'] . ' ' . date('d/m/Y', strtotime($l['dt'])))); ?>
            &middot; <a href="rel_previsao_pagamento_detalhado.php?cha_id=<?php echo(h($l['cha'])); ?>" title="o que foi confirmado nesta entrega (chamada <?php echo(h($l['cha'])); ?>)">ver detalhamento</a>
            &middot; <a href="recebimento.php?action=0&amp;recebimento=final&amp;cha_id=<?php echo(h($l['cha'])); ?>" title="a Confirmação Recebido dos Produtores desta entrega (chamada <?php echo(h($l['cha'])); ?>)">revisar quantidade</a>
          <?php } else { ?>
            <?php echo(h($tipo)); ?>
            <?php if ($l['descricao'] !== '' && $l['descricao'] !== $tipo) { ?>
              <br><small class="text-muted"><?php echo(h($l['descricao'])); ?></small>
            <?php } ?>
            <?php if ($link !== '') { ?>
              <br><small><a href="<?php echo(h($link)); ?>" target="_blank" rel="noopener noreferrer"><i class="glyphicon glyphicon-link"></i> comprovante</a></small>
            <?php } else if ($l['comprovante'] !== '') { ?>
              <br><small class="text-muted"><i class="glyphicon glyphicon-paperclip"></i> <?php echo(h($l['comprovante'])); ?></small>
            <?php } else if (!empty($l['tra_id']) && is_array($esperando) && isset($esperando[(int)$l['tra_id']])) { ?>
              <br><?php echo(marca_de_comprovante_esperando()); ?>
            <?php } ?>
            <?php
              // Correção na avaliação: apagar, pela mesma regra do endpoint. A entrega e o estoque vêm
              // do fechamento da chamada e não se apagam por aqui.
              if (!empty($l['tra_id']) && isset($apag[$l['tra_id']]))
                  botao_apagar_lancamento($l['tra_id'], $volta_pr, $apag[$l['tra_id']]['par_de_passagem'],
                  isset($apag[$l['tra_id']]['aviso']) ? $apag[$l['tra_id']]['aviso'] : null);
            ?>
          <?php } ?>
        </td>
        <td><?php echo(h($l['quem'])); ?></td>
        <td class="text-right"><?php echo($l['valor'] > 0 ? h(formata_moeda($l['valor'])) : ''); ?></td>
        <td class="text-right"><?php echo($l['valor'] < 0 ? h(formata_moeda(-$l['valor'])) : ''); ?></td>
        <td class="text-right<?php echo($l['saldo'] < -0.005 ? ' text-muted' : ''); ?>">
          <?php echo(h(formata_moeda($l['saldo']))); ?>
        </td>
      </tr>
    <?php } ?>
    <?php if (!count($ext['linhas'])) { ?>
      <tr><td colspan="6">Nenhuma entrega nem pagamento desde <?php echo(h($inicio)); ?>.</td></tr>
    <?php } ?>
    </tbody>
  </table>

  <p class="small text-muted">
    "Entregue" é o que foi confirmado no recebimento, pelo preço de compra: o mesmo número de
    A Pagar Produtores. Corrigir a confirmação de uma entrega muda a linha dela aqui.
    O extrato começa em <?php echo(h($inicio)); ?>, quando a contabilidade começou, pelo saldo de
    abertura quando ele foi carregado. Sem saldo de abertura, um pagamento de entrega anterior
    aparece como pago a mais.
  </p>

<?php } ?>

<?php footer(); ?>
