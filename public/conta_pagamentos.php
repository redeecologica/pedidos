<?php
  require  "common.inc.php";
  // require_once e __DIR__ pelo mesmo motivo do conta_cestante.php:7 — o menu.inc.php
  // também carrega o módulo, e um `require` simples morreria por redeclaração no dia em
  // que uma página alcançasse o menu antes daqui.
  require_once(__DIR__ . "/financeiro.inc.php");
  // O comprovante dos pagamentos informados (etapa 2): o aviso dos envios ao Drive que falharam.
  require_once(__DIR__ . "/comprovante.inc.php");

  // Primeiro a sessão: logado, não arquivado. Sem parâmetro, porque a regra deste
  // módulo não cabe aqui dentro — ver logo abaixo.
  verifica_seguranca();

  // A trava do módulo NÃO passa por verifica_seguranca(). Aquela função valida qualquer
  // chamada vinda de PAP_ADM sem sequer olhar o parâmetro (common.inc.php:103-110),
  // então `verifica_seguranca(pode_lancar_pagamento())` deixaria ESTA tela, que grava
  // dinheiro, aberta para todo administrador sem a regra ser lida de verdade. É a mesma
  // recusa explícita do conta_cestante.php:27, e fica antes de qualquer saída.
  if (!pode_lancar_pagamento())
  {
    adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
    redireciona(PAGINAPRINCIPAL);
  }

  $action = request_get("action", ACAO_EXIBIR_EDICAO);

  // Lançamento avulso: com usr_id na URL a tela vira a MESMA lista com uma linha só, e
  // não uma segunda tela para manter. O id chega da URL e passa por pode_ver_conta_de()
  // ANTES de virar listagem — é ela que confere no banco o vínculo de núcleo e que recusa
  // o que não for inteiro positivo, inclusive ?usr_id[]=1, que chega como array.
  $usr_url = request_get("usr_id", "");
  $um_so   = ($usr_url !== "" && $usr_url !== null);

  if ($um_so && !pode_ver_conta_de($usr_url))
  {
    adiciona_mensagem_status(MSG_TIPO_ERRO, "Usuário não possui permissão para a ação executada.");
    redireciona(PAGINAPRINCIPAL);
  }

  // pode_ver_conta_de() já recusou o que não fosse inteiro positivo: daqui para baixo o
  // cast é exato, e nada de texto da URL chega às consultas.
  $usr_id = $um_so ? (int)$usr_url : 0;

  // Núcleo da lista. Quem cuida das finanças de um núcleo NÃO escolhe: é sempre o dele. Escolhe
  // só quem alcança todo núcleo, e quem diz isso é alcanca_todo_nucleo() (a Rede: Finanças ou
  // Administrador), e não os papéis lidos soltos: uma cópia da regra aqui divergiria das outras
  // na primeira mudança (o Beta Tester saiu dela em 05/12/2026), e abriria a lista de saldos de
  // outro núcleo a quem não alcança todos, trocando nuc_id na URL — e esta lista
  // mostra quanto cada pessoa deve.
  //
  // Ela protege a LISTAGEM. Quem protege a gravação é pode_ver_conta_de(), chamada linha
  // a linha lá embaixo: o formulário não é fonte de verdade sobre a quem o responsável
  // alcança, e um POST não precisa ter vindo desta listagem.
  // O NÚCLEO LEMBRADO entre as abas (como a chamada em Entregas) é o padrão de quem alcança todo
  // núcleo; o que vem no endereço manda e passa a ser o lembrado, mais abaixo.
  $nuc_padrao = nucleo_lembrado_valido();
  if ($nuc_padrao === "") $nuc_padrao = isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : "";
  $nuc_id = request_get("nuc_id", $nuc_padrao);
  if (!alcanca_todo_nucleo())
      $nuc_id = isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : "";

  // nuc_id vira consulta: inteiro positivo ou nada. Com o sql_mode vazio deste servidor
  // o banco NÃO recusa texto colado num id — é a mesma guarda de entrada que
  // pode_ver_conta_de() faz, e pelo mesmo motivo. Só string e int passam: ?nuc_id[]=1
  // entrega array a request_get, e converter array em string emitiria aviso na tela.
  if (!is_string($nuc_id) && !is_int($nuc_id)) $nuc_id = "";
  if (!ctype_digit((string)$nuc_id) || (int)$nuc_id <= 0) $nuc_id = "";

  $escolhe_nucleo = alcanca_todo_nucleo();
  // a conta de um cestante só (usr_id) não é escolha de núcleo: não muda o lembrado
  if ($escolhe_nucleo && !$um_so && $nuc_id !== "") lembra_nucleo($nuc_id);

  // O DIA DA LISTA, escolhido uma vez no topo, em "Saldos do dia". Ele decide duas coisas: a
  // data com que cada pagamento nasce (cada linha pode trocar a sua em "Quando") e o dia do
  // saldo que a lista mostra — e é desse saldo que sai o valor já preenchido. Sem ele, quem
  // registra hoje os pagamentos de setembro veria o saldo de hoje, que já soma outubro e
  // novembro. Vem pela URL na listagem e por campo escondido no POST, com o mesmo nome (dt).
  //
  // Data pedida que não vale (impossível, antes do corte, depois de hoje) NÃO vira "hoje"
  // calada: a lista mostraria saldos de outro dia e cada linha gravaria com outra data.
  // Vira hoje com aviso na tela.
  //
  // SEM DIA NO ENDEREÇO, vale o dia lembrado entre as abas: o dia escolhido aqui antes, se ele cai
  // no mês lembrado; senão o último dia desse mês, ou hoje (dia_padrao_dos_pagamentos()). O dia que
  // vem no endereço manda e passa a ser o lembrado, com o mês dele.
  //
  // A conta de um cestante só (usr_id) abre hoje, como sempre: ela chega do extrato da pessoa, que
  // mostra o saldo de hoje, e um dia lembrado ali levaria a registrar com a data e o valor de outro
  // dia. É o mesmo cuidado que já não deixa o núcleo lembrado entrar nesse modo.
  $dt_padrao  = $um_so ? date('Y-m-d') : dia_padrao_dos_pagamentos();
  $dt_veio    = request_get("dt", null);
  $dt_pedida  = ($dt_veio === null) ? "" : $dt_veio;
  $dt_pedida  = (is_string($dt_pedida) || is_int($dt_pedida)) ? trim((string)$dt_pedida) : "";
  $dt_ref     = ($dt_veio === null) ? $dt_padrao : data_digitada($dt_pedida);
  $corte_br   = date('d/m/Y', strtotime(DATA_CORTE_FINANCEIRO));   // o aviso e o balão do topo
  $aviso_data = "";
  if ($dt_ref === null || !data_aceita_para_pagamento($dt_ref))
  {
      if ($dt_pedida !== "")
          $aviso_data = "A data " . $dt_pedida . " não vale: use dd/mm/aaaa, de "
                      . $corte_br . " até hoje. A lista abaixo é de hoje.";
      $dt_ref = date('Y-m-d');
  }
  // LEMBRA SÓ O QUE A PESSOA ESCOLHEU: um dia válido e diferente do que a lista já abriria. Os
  // formulários desta tela devolvem o dia do topo em todo envio (registrar, desfazer, trocar o
  // núcleo); gravar esse eco como escolha prenderia o "hoje" e mudaria o padrão das outras abas
  // sem ninguém ter escolhido nada.
  if (!$um_so && $dt_veio !== null && $dt_pedida !== "" && $aviso_data === "" && $dt_ref !== $dt_padrao)
      lembra_dia($dt_ref);
  // FORA DE HOJE, A TELA AVISA (14/12/2026, a pedido da coordenação; antes só o dia lembrado avisava, em letra pequena):
  // quem escolhe outro dia esquece de voltar e acha que o saldo da pessoa está errado. O aviso tem o botão "Voltar para
  // hoje"; e, com o dia antes de hoje, a lista mostra também o saldo de hoje, o mesmo que a pessoa vê no Saldo dela. O
  // valor sugerido, a data do pagamento, o filtro e a contagem seguem o dia escolhido.
  $fora_de_hoje = ($dt_ref !== date('Y-m-d'));
  $mostra_hoje  = ($dt_ref < date('Y-m-d'));
  $dt_ref_br    = date('d/m/Y', strtotime($dt_ref));
  $dt_ref_curta = date('d/m',   strtotime($dt_ref));

  // O recorte da tela, para voltar a ele: núcleo ou cestante, e a data.
  $ctx        = $um_so ? ("usr_id=" . urlencode($usr_id))
                       : ($nuc_id !== "" ? ("nuc_id=" . urlencode($nuc_id)) : "");
  $volta_para = "conta_pagamentos.php" . ($ctx !== "" ? "?" . $ctx . "&dt=" . urlencode($dt_ref_br) : "");

  // O saldo dito em palavras sai de texto_do_saldo(), em financeiro.inc.php, que tem teste.

  // Resposta da linha, para o registro sem recarregar. Sai ANTES de top(): uma única
  // linha de HTML antes do JSON e o navegador não conseguiria ler a resposta.
  function responde_json($dados)
  {
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store');
      echo json_encode($dados, JSON_INVALID_UTF8_SUBSTITUTE);
      exit();
  }

  // A RESPOSTA DE UM PAGAMENTO GRAVADO, pelo Registrar ou pela aprovação de um pagamento informado:
  // os mesmos campos, para a mesma confirmação na linha e o mesmo Desfazer.
  //
  // O SALDO QUE VOLTA É O DE DEPOIS DESTE PAGAMENTO. Pagamento datado depois do dia do topo não
  // entraria no saldo daquele dia, e a linha diria que a pessoa continua devendo tudo logo depois
  // de pagar — parece que não gravou.
  $resposta_do_pagamento = function ($tra, $usr, $l) use ($dt_ref) {
      $planos   = contas_de_destino();
      $dt_saldo = max($dt_ref, $l['dt']);
      $ext      = extrato_do_cestante($usr);
      $saldo    = saldo_na_data($ext, $dt_saldo);
      $hoje     = resumo_do_extrato($ext)['saldo'];   // o de hoje, como no Saldo da pessoa (14/12/2026)

      return array(
          'ok'          => true,
          'tra_id'      => (int)$tra,
          'valor'       => (float)$l['valor'],
          'valor_txt'   => formata_moeda($l['valor']),
          'destino_txt' => rotulo_de_destino_do_cestante($l['destino'], $planos),
          'dt_txt'      => date('d/m/Y', strtotime($l['dt'])),
          'saldo'       => $saldo,
          'saldo_dt'    => date('d/m', strtotime($dt_saldo)),
          'saldo_txt'   => texto_do_saldo($saldo),
          'deve'        => ($saldo !== null && $saldo < -0.005),
          'saldo_hoje'     => $hoje,
          'saldo_hoje_txt' => texto_do_saldo($hoje),
          'desfazer_em' => MINUTOS_PARA_DESFAZER * 60,
      );
  };

  // GRAVA SÓ POR POST, e os campos que decidem a gravação vêm só do corpo do POST.
  // request_get() também lê a URL, e aí um link ou uma imagem em qualquer página bastaria
  // para desfazer o pagamento que a pessoa logada acabou de registrar. O lote já lia só
  // $_POST (linhas_de_pagamento); o desfazer e as marcas abaixo passam a ler também.
  $e_post = (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST');
  $do_post = function ($nome) {
      return (isset($_POST[$nome]) && (is_string($_POST[$nome]) || is_int($_POST[$nome])))
           ? (string)$_POST[$nome] : "";
  };

  $quer_json = ($e_post && $do_post("formato") === "json");

  if ($action == ACAO_SALVAR && $e_post)
  {
      $o_que = $do_post("o_que");

      // ---- DESFAZER, nos primeiros minutos, por quem registrou ----
      if ($o_que === "desfazer")
      {
          $tra_d = $do_post("tra_id");
          $tra_d = ((is_string($tra_d) || is_int($tra_d)) && ctype_digit((string)$tra_d)) ? (int)$tra_d : 0;
          $usr_d = $tra_d ? cestante_da_transacao($tra_d) : null;

          // Desfazer mexe na conta de alguém: a mesma regra de acesso do registro. O
          // resto — se é pagamento, se foi esta pessoa, se ainda está no prazo — quem
          // confere é desfaz_pagamento(), no banco.
          $ok = ($usr_d !== null && pode_ver_conta_de($usr_d)) ? desfaz_pagamento($tra_d) : false;

          $msg = $ok ? "Pagamento desfeito."
                     : "Não foi possível desfazer. Só quem registrou desfaz, e só nos primeiros "
                       . MINUTOS_PARA_DESFAZER . " minutos; depois disso, corrija com um ajuste.";

          if ($quer_json)
          {
              $ext_d = $ok ? extrato_do_cestante($usr_d) : null;
              $saldo = $ok ? saldo_na_data($ext_d, $dt_ref) : null;
              $hoje  = $ok ? resumo_do_extrato($ext_d)['saldo'] : null;
              responde_json(array(
                  'ok'        => (bool)$ok,
                  'mensagem'  => $msg,
                  'saldo'     => $saldo,
                  'saldo_txt' => texto_do_saldo($saldo),
                  'deve'      => ($saldo !== null && $saldo < -0.005),
                  'saldo_hoje'     => $hoje,
                  'saldo_hoje_txt' => texto_do_saldo($hoje),
              ));
          }

          adiciona_mensagem_status($ok ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO, $msg);
          redireciona($volta_para);
      }

      // ---- PAGAMENTO INFORMADO: APROVAR, no bloco de cima ----
      // A linha é lida pelo mesmo linhas_de_pagamento() do Registrar, com os mesmos campos; a
      // pessoa vem do aviso, no banco (o pg_usr[] vai só porque a leitura o exige). Quem confere
      // permissão, trava e repetido é aprova_aviso(), que tem teste.
      if ($o_que === "aprovar")
      {
          $lote_a = linhas_de_pagamento($_POST);
          $r_a    = (count($lote_a['linhas']) === 1)
                  ? aprova_aviso($do_post("pin_id"), $lote_a['linhas'][0], $do_post("confirmar_repetido") === "1")
                  : array('estado' => 'invalido', 'tra_id' => null, 'usr_id' => null, 'dia_repetido' => null);

          if ($r_a['estado'] === 'aprovado')
          {
              $resp = $resposta_do_pagamento($r_a['tra_id'], $r_a['usr_id'], $lote_a['linhas'][0]);
              $resp['usr_id'] = (int)$r_a['usr_id'];
              $resp['pin_id'] = (int)$do_post("pin_id");
              if ($quer_json) responde_json($resp);
              adiciona_mensagem_status(MSG_TIPO_SUCESSO, "Pagamento informado aprovado: R$ " . $resp['valor_txt']
                                       . " em " . $resp['dt_txt'] . ".");
              redireciona($volta_para);
          }

          if ($r_a['estado'] === 'repetido')
          {
              $c_a = cestante_da_conta($r_a['usr_id']);
              $l_a = $lote_a['linhas'][0];
              $msg = texto_do_pagamento_repetido((is_array($c_a) && $c_a['estado'] === 'ok') ? $c_a['nome'] : '',
                                                 $l_a['valor'], $r_a['dia_repetido'], $l_a['dt']);
              if ($quer_json) responde_json(array('ok' => false, 'repetido' => true, 'mensagem' => $msg));
              // A mensagem de sessão sai crua na tela (escreve_mensagem_status), e o nome é texto que a
              // própria pessoa digita no cadastro: escapado aqui.
              adiciona_mensagem_status(MSG_TIPO_AVISO, h($msg));
              redireciona($volta_para);
          }

          // sem destino é recusa explícita: o aviso abre sem destino escolhido, e quem aprova tem de escolher
          $sem_destino = (count($lote_a['linhas']) === 1 && trim((string)$lote_a['linhas'][0]['destino']) === '');
          $mensagens_a = array(
              'decidido' => "Este informe já foi decidido. Recarregue a página para ver a lista atual.",
              'negado'   => "Não aprovado: esta conta não está ao seu alcance.",
              'invalido' => "Não aprovado. Confira o valor, a data e para onde foi o dinheiro.",
          );
          // e a despesa da Rede sem descrição também (05/12/2026): a Rede precisa saber o que foi pago
          $sem_descricao = (count($lote_a['linhas']) === 1 && falta_descricao_da_despesa_da_rede(
              $lote_a['linhas'][0]['destino'], $lote_a['linhas'][0]['descricao']));
          $msg = ($r_a['estado'] === 'invalido' && $sem_destino) ? "Não aprovado: escolha para onde foi o dinheiro."
               : (($r_a['estado'] === 'invalido' && $sem_descricao)
                  ? "Não aprovado. Pagamento de despesa da Rede: escreva na descrição o que foi pago."
               : (isset($mensagens_a[$r_a['estado']]) ? $mensagens_a[$r_a['estado']]
                  : "Não foi possível aprovar agora. Nada foi registrado; tente de novo."));
          if ($quer_json) responde_json(array('ok' => false, 'mensagem' => $msg)
                                        + (($r_a['estado'] === 'invalido' && $sem_descricao) ? array('descricao' => true) : array()));
          adiciona_mensagem_status(MSG_TIPO_ERRO, $msg);
          redireciona($volta_para);
      }

      // ---- PAGAMENTO INFORMADO: RECUSAR, com o motivo que quem pagou vai ler ----
      if ($o_que === "recusar")
      {
          $r_r = recusa_aviso($do_post("pin_id"), $do_post("motivo"));
          $mensagens_r = array(
              'recusado' => "Informe recusado.",
              'invalido' => "Escreva o motivo da recusa (até 200 caracteres).",
              'decidido' => "Este informe já foi decidido. Recarregue a página para ver a lista atual.",
              'negado'   => "Não recusado: esta conta não está ao seu alcance.",
          );
          $ok_r = ($r_r['estado'] === 'recusado');
          $msg  = isset($mensagens_r[$r_r['estado']]) ? $mensagens_r[$r_r['estado']]
                : "Não foi possível recusar agora. Nada mudou; tente de novo.";
          if ($quer_json)
              responde_json(array('ok' => $ok_r, 'mensagem' => $msg,
                                  'motivo' => $ok_r ? texto_informado($do_post("motivo"), 200) : ''));
          adiciona_mensagem_status($ok_r ? MSG_TIPO_SUCESSO : MSG_TIPO_ERRO, $msg);
          redireciona($volta_para);
      }

      // A leitura do POST mora em linhas_de_pagamento() para poder ter teste: escrita
      // aqui, nenhuma asserção da suíte a alcançaria. Ela devolve só as linhas que dão
      // para ler, e conta à parte as que estavam preenchidas e não deram.
      //
      // $_POST, e não $_REQUEST: o formulário é method="post", e a composição do
      // $_REQUEST depende do request_order do servidor.
      $lote = linhas_de_pagamento($_POST);

      // ---- REGISTRO DE UMA LINHA, sem recarregar ----
      if ($quer_json)
      {
          // Cada pessoa é um formulário, e a resposta fala dela: uma linha por pedido.
          if (count($lote['linhas']) !== 1)
              responde_json(array('ok' => false, 'mensagem' => $lote['ignoradas']
                  ? "Não registrado. Confira o valor e a data (dd/mm/aaaa, de "
                    . date('d/m/Y', strtotime(DATA_CORTE_FINANCEIRO)) . " até hoje)."
                  : "Não registrado. Digite quanto a pessoa pagou."));

          $l = $lote['linhas'][0];

          // O formulário NÃO é fonte de verdade sobre a quem o responsável alcança.
          if (!pode_ver_conta_de($l['usr']))
              responde_json(array('ok' => false,
                  'mensagem' => "Não registrado: esta conta não está ao seu alcance."));

          $c    = cestante_da_conta($l['usr']);
          $nome = (is_array($c) && $c['estado'] === 'ok') ? $c['nome'] : '';

          // PERGUNTAR ANTES? Duas suspeitas de pagamento em dobro, numa pergunta só:
          //  - a pessoa INFORMOU um pagamento que espera no bloco de cima. O lançamento à mão e o
          //    aviso nascem com datas diferentes (o dia do topo e o dia da transferência), e o
          //    repetido sozinho não pegaria o mesmo dinheiro chegando pelos dois caminhos;
          //  - REPETIDO: com um Enter registrando, duas pessoas recuperando o mesmo mês — ou a mesma
          //    pessoa com a data trocada por um dia — lançariam o mesmo pagamento duas vezes.
          // O mesmo "Registrar mesmo assim" responde às duas, e por isso a pergunta traz as duas
          // quando as duas valem (pergunta_antes_de_registrar(), que tem teste). Só a pessoa
          // decide; consulta que não roda não pergunta, como sempre foi.
          // DESPESA DA REDE PEDE DESCRIÇÃO (05/12/2026): sem o que foi pago não há o que perguntar — recusa logo, com o
          // pedido; registra_pagamento() recusaria de qualquer jeito, só que sem dizer por quê.
          if (falta_descricao_da_despesa_da_rede($l['destino'], $l['descricao']))
              responde_json(array('ok' => false, 'descricao' => true,   // a tela abre o detalhe e põe o cursor na descrição
                  'mensagem' => "Não registrado. Pagamento de despesa da Rede: escreva na descrição o que foi pago."));

          // O COMPROVANTE ANEXADO (05/12/2026): com a etapa 2 ligada, a foto ou o PDF vem em base64 (anexo_tipo e anexo,
          // num POST comum — nunca multipart) e segue o caminho do comprovante do cestante: um aviso já aprovado, de
          // origem núcleo, com a cópia, que vai ao Drive de madrugada (registra_pagamento_com_comprovante()). Arquivo
          // recusado diz por quê, antes de qualquer gravação; o link digitado é ignorado, porque o do Drive entra sozinho.
          // Veio anexo quando veio o tipo OU o conteúdo — inclusive vazio, ou fora do formato: um PDF de 0 byte, lido pelo
          // navegador, chega como "anexo=", e tratá-lo como "sem anexo" gravaria o pagamento sem comprovante e sem aviso.
          $anexo = null;
          $anexo_tipo = $do_post("anexo_tipo");
          $anexo_b64  = $do_post("anexo");
          // ($do_post devolve sempre texto: vazio quando o campo não veio ou não é texto, como "anexo[]=")
          if (comprovantes_ligados() && ($anexo_tipo !== '' || $anexo_b64 !== ''))
          {
              $anexo = comprovante_do_envio($anexo_tipo, $anexo_b64);
              if (!is_array($anexo) || empty($anexo['ok']))
                  responde_json(array('ok' => false, 'anexo' => true,   // a tela solta o arquivo e devolve o campo de link
                      'mensagem' => "Não registrado. "
                      . ((is_array($anexo) && !empty($anexo['erro']) && is_string($anexo['erro'])) ? $anexo['erro']
                         : "Mande uma foto ou o PDF do comprovante.")));
          }

          if ($do_post("confirmar_repetido") !== "1")
          {
              $pergunta = pergunta_antes_de_registrar($l['usr'], $nome, $l['dt'], $l['valor']);
              if ($pergunta !== null)
                  responde_json(array('ok' => false, 'repetido' => true, 'mensagem' => $pergunta));
          }

          // O destino também não vem conferido do formulário — quem o confere contra
          // contas_de_destino() é registra_pagamento(), porque um POST carrega qualquer con_id.
          $pin_anexo = null;
          if ($anexo)
          {
              $r_anexo   = registra_pagamento_com_comprovante($l['usr'], $l['dt'], $l['valor'], $l['destino'], "",
                                                              $l['descricao'], $anexo);
              $tra       = $r_anexo ? $r_anexo['tra_id'] : null;
              $pin_anexo = $r_anexo ? $r_anexo['pin_id'] : null;
          }
          else
              $tra = registra_pagamento($l['usr'], $l['dt'], $l['valor'], $l['destino'],
                                        $l['comprovante'], "", $l['descricao']);
          if (!$tra)
              responde_json(array('ok' => false,
                  'mensagem' => "Não registrado. Confira para onde foi o dinheiro."));

          // com anexo, a tela mostra "vai para o Drive automaticamente de madrugada · ver comprovante"
          responde_json($resposta_do_pagamento($tra, $l['usr'], $l)
                        + ($pin_anexo ? array('comprovante_pin' => (int)$pin_anexo) : array()));
      }

      // ---- SEM JAVASCRIPT: o formulário chega inteiro, e a tela volta para a lista ----
      $gravados  = 0;
      $recusados = $lote['ignoradas'];
      $sem_descricao_lote = 0;   // despesa da Rede sem o que foi pago: recusa própria, que diz o que falta (05/12/2026)

      foreach ($lote['linhas'] as $linha)
      {
          if (!pode_ver_conta_de($linha['usr'])) { $recusados++; continue; }
          if (falta_descricao_da_despesa_da_rede($linha['destino'], $linha['descricao'])) { $sem_descricao_lote++; continue; }

          $tra = registra_pagamento($linha['usr'], $linha['dt'], $linha['valor'],
                                    $linha['destino'], $linha['comprovante'], "", $linha['descricao']);

          if ($tra) $gravados++;
          else      $recusados++;
      }

      // As duas contas saem juntas, sempre: quem lançou precisa saber que ficou faltando.
      $aviso = "$gravados pagamento(s) registrado(s).";
      if ($recusados)
          $aviso .= " $recusados linha(s) preenchida(s) NÃO foram gravadas — confira a data,"
                 .  " o valor e o destino de cada uma.";
      if ($sem_descricao_lote)
          $aviso .= " $sem_descricao_lote pagamento(s) de despesa da Rede NÃO foram gravados: escreva na descrição o que foi pago.";

      adiciona_mensagem_status(($recusados || $sem_descricao_lote) ? MSG_TIPO_AVISO : MSG_TIPO_SUCESSO, $aviso);

      // POST-redirect-GET: um F5 não relança o pagamento. Volta ancorado na linha de quem
      // acabou de receber lançamento, senão gravar joga quem lançou para o topo da lista.
      // A âncora só entra quando JÁ existe query: redireciona() exige `nome.php` ou
      // `nome.php?...` (common.inc.php:205).
      if (count($lote['linhas']) === 1 && strpos($volta_para, '?') !== false)
          $volta_para .= "#cestante-" . urlencode($lote['linhas'][0]['usr']);

      redireciona($volta_para);
  }

  top();
  abas_financeiras('nucleo', 'pagamentos');

  // CONTRATO de contas_de_destino(): null é "a consulta não rodou", array() é "não há
  // destino cadastrado". São coisas diferentes e a tela diz as duas de forma diferente.
  // O núcleo da tela vai junto: muda a ORDEM da lista, nunca o conteúdo. O conteúdo
  // tem de ser igual ao que registra_pagamento() valida, e ela chama sem núcleo.
  //
  // No caminho avulso o núcleo em foco é o da pessoa: o caixa dela vem primeiro na lista, e
  // é por ele que o destino lembrado se separa entre núcleos.
  $nuc_avulso = "";
  if ($um_so)
  {
      $res_na = executa_sql("SELECT usr_nuc FROM usuarios WHERE usr_id = " . prep_para_bd($usr_id));
      if ($res_na && ($row_na = mysqli_fetch_array($res_na, MYSQLI_ASSOC)) && (int)$row_na['usr_nuc'] > 0)
          $nuc_avulso = (string)(int)$row_na['usr_nuc'];
  }
  $nuc_foco     = $um_so ? ($nuc_avulso !== "" ? $nuc_avulso : null) : ($nuc_id !== "" ? $nuc_id : null);
  $destinos     = contas_de_destino_por_grupo($nuc_foco);
  $confirma_dest = confirmacoes_de_destino($nuc_foco);   // a pergunta antes de enviar, por conta (09/12/2026)
  $sem_destinos = !is_array($destinos) || !count($destinos);   // grupo nenhum = destino nenhum

  // Destino padrão: a primeira conta da Rede, que é para onde vai a maior parte dos
  // pagamentos. A partir da primeira escolha, o navegador lembra a última deste núcleo.
  // A opção vazia continua a primeira da lista: destino em branco é recusado por
  // registra_pagamento(), e não vira dinheiro creditado para quem não recebeu.
  $destino_padrao = "";
  foreach ((is_array($destinos) ? $destinos : array()) as $grupo)
      if ($grupo['titulo'] === 'Contas da Rede' && count($grupo['contas']))
      {
          $ids_rede = array_keys($grupo['contas']);
          $destino_padrao = (string)$ids_rede[0];
          break;
      }

  // Os cestantes ATIVOS do núcleo, tenham conta ou não — a conta nasce no primeiro
  // lançamento, e quem nunca pagou nada é justamente quem mais deve aparecer aqui —, e os
  // ARQUIVADOS que ainda têm saldo no dia da tela ou movimento no mês dele, marcados. Quem
  // decide quem entra é cestantes_para_pagamentos(), que tem teste.
  //
  // No caminho avulso é só o cestante pedido, e sem filtro de usr_archive — quem saiu da
  // Rede pode continuar devendo, e quem autorizou a tela a olhar para ele foi
  // pode_ver_conta_de(), que já conferiu o vínculo de núcleo no banco.
  $tem_lista = ($um_so || $nuc_id !== "");
  if ($um_so)
  {
      $res_um = executa_sql("SELECT usr_id, usr_nome_curto, usr_archive FROM usuarios WHERE usr_id = " . prep_para_bd($usr_id));
      $lista  = $res_um ? array() : null;
      while ($res_um && ($r_um = mysqli_fetch_array($res_um, MYSQLI_ASSOC)))
          $lista[] = array('usr_id' => (int)$r_um['usr_id'], 'usr_nome_curto' => (string)$r_um['usr_nome_curto'],
                           'arquivado' => ((int)$r_um['usr_archive'] !== 0));
  }
  else if ($nuc_id !== "")
      $lista = cestantes_para_pagamentos($nuc_id, $dt_ref);
  else
      $lista = array();

  // executa_sql() não aborta: devolve false quando o servidor recusa e 0 sem conexão.
  // Lista que não veio não pode virar lista vazia, que se leria como "não há cestante".
  $lista_falhou = ($tem_lista && $lista === null);

  // O núcleo do cabeçalho. Quem não escolhe núcleo (quem cuida das finanças de um núcleo) não tem o
  // seletor abaixo, e sem isto a tela não diria de qual núcleo é a lista.
  $nucleo_titulo = null;
  $sql_nuc = $um_so
      ? "SELECT n.nuc_nome_curto FROM usuarios u JOIN nucleos n ON n.nuc_id = u.usr_nuc "
        . "WHERE u.usr_id = " . prep_para_bd($usr_id)
      : ($nuc_id !== "" ? "SELECT nuc_nome_curto FROM nucleos WHERE nuc_id = " . prep_para_bd($nuc_id) : "");

  if ($sql_nuc !== "")
  {
      $res_nuc_titulo = executa_sql($sql_nuc);
      if ($res_nuc_titulo && $row_nuc_titulo = mysqli_fetch_array($res_nuc_titulo, MYSQLI_ASSOC))
      {
          $nome_nuc = trim((string)$row_nuc_titulo['nuc_nome_curto']);
          if ($nome_nuc !== '') $nucleo_titulo = $nome_nuc;
      }
  }

  // As opções de destino. <optgroup> separa os blocos e diz o que cada um é; os con_id são os da lista plana que
  // registra_pagamento() valida, então a tela não oferece destino que a fronteira recuse. $monta_opcoes marca a
  // conta pedida só se ela estiver na lista: um destino que saiu dela (conta arquivada) abre sem nada marcado.
  //
  // SÓ O CAIXA DO NÚCLEO E AS CONTAS DA REDE PODEM VIRAR DESTINO LEMBRADO (data-lembra).
  // Um cestante que pagou direto a um produtor faria daquele produtor o destino de todo
  // mundo dali em diante — e um Enter creditaria o produtor no lugar do caixa.
  //
  // $rotulo_do_destino: como cada conta aparece no resumo do aviso ("destino informado"). A passagem aparece pelo
  // nome do bloco, sem o exemplo da opção.
  $rotulo_do_destino = array();
  $monta_opcoes = function ($selecionado) use ($destinos, &$rotulo_do_destino, $confirma_dest) {
      $html = '<option value="">-- escolha o destino --</option>';
      foreach ((is_array($destinos) ? $destinos : array()) as $grupo)
      {
          $lembravel = isset($grupo['chave']) && in_array($grupo['chave'], array('nucleo_em_foco', 'rede'), true);
          $passagem  = isset($grupo['chave']) && $grupo['chave'] === 'passagem';
          $html .= '<optgroup label="' . h($grupo['titulo']) . '">';
          foreach ($grupo['contas'] as $con_id => $rotulo)
          {
              // A conta de passagem leva aqui o nome do caso desta tela, com um exemplo: quem pagou foi
              // o cestante. O nome dela cita também o núcleo, que só faz sentido nas telas da Rede. O bloco
              // se chama "Pagamento de despesa da Rede" e vem logo antes dos produtores (05/12/2026).
              $rotulo_do_destino[(string)$con_id] = $passagem ? $grupo['titulo'] : $rotulo;
              if ($passagem) $rotulo = ROTULO_PASSAGEM_CESTANTE . ' (ex.: apoio logístico)';
              $html .= '<option value="' . h($con_id) . '"' . ($lembravel ? ' data-lembra="1"' : '')
                     . ($passagem ? ' data-despesa="1"' : '')   // a tela pede a descrição (o script, no fim)
                     . (isset($confirma_dest[(int)$con_id]) ? ' data-confirma="' . h($confirma_dest[(int)$con_id]) . '"' : '')
                     . (((string)$con_id === (string)$selecionado) ? ' selected' : '') . '>' . h($rotulo) . '</option>';
          }
          $html .= '</optgroup>';
      }
      return $html;
  };
  $opcoes_destino = $monta_opcoes($destino_padrao);
  // O COMPROVANTE ANEXADO NO REGISTRAR (05/12/2026), só com a etapa 2 ligada: o mesmo caminho do comprovante do
  // cestante (cópia no banco, Drive de madrugada, link no pagamento).
  $anexa_registro = comprovantes_ligados();
?>

<style>
  /* Uma pessoa por faixa, separadas como as linhas de tabela do resto do sistema. */
  .pg-topo .form-group, .pg-ferramentas > * { margin-right: 12px; }
  .pg-ferramentas { margin: 10px 0 6px; }
  .pg-ferramentas input[type=search] { width: 220px; }
  .pg-cabecalho { font-weight: bold; border-bottom: 2px solid #ddd; padding-bottom: 4px; }
  .pg-linha { border-bottom: 1px solid #ddd; padding: 6px 0; }
  .pg-linha:focus-within { background-color: #f5f9fc; }
  .pg-linha .pg-nome, .pg-linha .pg-saldo, .pg-linha .pg-saldo-hoje { padding-top: 5px; }
  .pg-saldo, .pg-saldo-hoje, .pg-valor, .pg-total { font-variant-numeric: tabular-nums; }
  .pg-saldo, .pg-saldo-hoje { white-space: nowrap; }
  .pg-fora-de-hoje { margin-left: 6px; }
  .pg-valor { text-align: right; }
  .pg-formulario { margin: 8px 0 2px; padding: 10px 12px 0; background-color: #f7f9fb; border: 1px solid #e1e6ec; border-radius: 4px; }
  .pg-formulario .form-group { margin-bottom: 10px; }
  .pg-formulario label { margin-bottom: 3px; }
  .pg-comprovante-campos { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
  .pg-comprovante-campos .pg-link { flex: 1 1 160px; width: auto; min-width: 0; }
  .pg-formulario .pg-anexar { margin-bottom: 0; max-width: 220px; overflow: hidden; text-overflow: ellipsis; }
  .pg-botoes { padding-bottom: 10px; }
  .pg-anexo:focus + .pg-anexar { outline: thin dotted; outline: 5px auto -webkit-focus-ring-color; outline-offset: -2px; }
  .pg-anexo:disabled + .pg-anexar { opacity: .65; cursor: not-allowed; }
  .pg-retorno { padding: 4px 0 0; }
  .pg-retorno:empty { display: none; }
  .pg-linha.pg-feito { background-color: #dff0d8; }
  .pg-confirmacao { padding: 2px 0; }
  .pg-total { padding: 8px 0; }
  /* O bloco dos pagamentos informados: um informe por faixa. Com o detalhe sempre aberto (13/12/2026), cada informe ficou
     mais alto, e eles pareciam colados: mais espaço entre eles e uma divisa mais marcada, para não se confundir o que é
     de qual (a pedido da coordenação). */
  .pa-bloco .panel-body { padding-top: 0; padding-bottom: 0; }
  /* Cada informe vai de uma borda à outra do quadro (a margem negativa come o respiro do panel-body, e o padding o devolve
     por dentro: o texto fica onde estava), para a zebra e as cores de estado pintarem a faixa inteira. Zebra na cor das
     tabelas listradas do sistema (table-striped); a primeira faixa fica branca, sob o título cinza. A zebra vem antes das
     cores de estado (quem está editando, o aprovado, o recusado), que ganham dela por virem depois. */
  .pa-linha { border-bottom: 2px solid #ddd; margin: 0 -15px; padding: 16px 15px; }
  .pa-linha:nth-child(even) { background-color: #f9f9f9; }
  .pa-linha:last-child { border-bottom: 0; border-radius: 0 0 3px 3px; }
  .pa-linha:focus-within { background-color: #f5f9fc; }
  .pa-linha .pa-nome { padding-top: 5px; }
  .pa-info { margin-top: 2px; }
  .pa-detalhes, .pa-recusa { margin-top: 6px; }
  .pa-detalhes label, .pa-recusa label { font-weight: normal; margin-bottom: 2px; }
  .pa-recusa .pa-motivo { display: inline-block; width: 320px; max-width: 100%; vertical-align: middle; }
  .pa-retorno { padding: 4px 0 0; }
  .pa-retorno:empty { display: none; }
  .pa-linha.pa-feito { background-color: #dff0d8; }
  .pa-linha.pa-recusado { background-color: #f5f5f5; }
  .pa-nucleos a { white-space: nowrap; }
  .pa-nucleos .badge { margin-right: 10px; }
  /* O balão do (i) de "Saldos do dia" tem três parágrafos: no computador abre mais largo, e por isso mais baixo. */
  @media (min-width: 768px) { .popover { min-width: 400px; } }
  @media (max-width: 767px) {
    .pg-linha .row > div { margin-bottom: 4px; }
    .pg-ferramentas input[type=search] { width: 100%; margin-bottom: 6px; }
    .pa-linha .row > div { margin-bottom: 4px; }
    .pa-recusa .pa-motivo { width: 100%; margin-bottom: 4px; }
  }
</style>
<?php // SEM JAVASCRIPT o detalhe das linhas aparece (05/12/2026): só o script o abre, e a despesa da Rede pede a descrição ?>
<noscript><style>.pg-formulario[hidden] { display: block !important; } .pg-abrir, .pg-cancelar { display: none !important; }</style></noscript>

  <?php
    // VOLTAR PARA O EXTRATO. Com uma pessoa só, a tela foi aberta pelo "registrar pagamento
    // deste cestante" do extrato dela. Quem veio de lá volta pelo histórico do navegador; as
    // páginas não ficam em cache (no-store), então o extrato chega de novo, já com o pagamento.
    // Quem chegou de outro jeito (trocou o dia e clicou em "atualizar lista", ou abriu um
    // link salvo) segue o link para o extrato.
    if ($um_so) { ?>
  <p class="hidden-print">
    <a id="volta-extrato" class="btn btn-default btn-sm" href="conta_cestante.php?usr_id=<?php echo(h($usr_id)); ?>" data-usr="<?php echo(h($usr_id)); ?>"><i class="glyphicon glyphicon-arrow-left"></i> voltar para o extrato</a>
  </p>
  <script>
    (function () {
      var b = document.getElementById('volta-extrato');
      b.addEventListener('click', function (ev) {
        try {
          var r = new URL(document.referrer);
          if (r.origin === location.origin && /\/conta_cestante\.php$/.test(r.pathname)
              && r.searchParams.get('usr_id') === b.getAttribute('data-usr') && history.length > 1) {
            ev.preventDefault();
            history.back();
          }
        } catch (e) {}   // sem página anterior (link salvo): segue o link
      });
    })();
  </script>
  <?php } ?>

  <legend>
    Registro de pagamentos<?php if ($nucleo_titulo !== null) { ?><small class="text-muted"> · núcleo <?php echo(h($nucleo_titulo)); ?></small><?php } ?>
  </legend>

  <?php
    // A data e o núcleo andam juntos num formulário só: trocar qualquer um dos dois
    // remonta a lista, porque o saldo de cada pessoa depende dos dois.
    //
    // O NOME DA DATA DIZ O QUE ELA MUDA: os saldos da lista. "Data dos pagamentos" ao lado de
    // um botão "mostrar" se lia como filtro ("mostrar os pagamentos desse dia"), e esta lista
    // não mostra pagamento nenhum. O balão (i) explica o resto. Ele mora aqui no topo, e não
    // nos títulos das colunas, porque a linha de títulos some no celular. Para que lado ele
    // abre, ver o script logo depois do formulário.
    $rotulo_dia = $um_so ? "Saldo do dia" : "Saldos do dia";
    $ajuda_dia  = "A lista mostra quanto cada pessoa devia ao fim deste dia, com as entregas e os pagamentos até ali. "
                . "Em \"Registrar pagamento\", o valor já vem com o que a pessoa devia, e a data, com este dia. "
                . "Mude no formulário se ela pagou outro valor ou em outro dia.\n\n"
                . ($um_so ? "Para os pagamentos de hoje, não precisa mudar nada. "
                          : "A lista abre no último dia escolhido nas abas de Finanças do núcleo, ou hoje se nenhum foi escolhido: "
                          . "confira o dia antes de registrar. ")
                . "Para os de outro dia (por exemplo, os de setembro), "
                . "escolha o dia e clique em \"atualizar lista\". Vale de " . $corte_br . " até hoje.\n\n"
                . "Trocar o dia recarrega a lista. O que foi digitado e não registrado se perde, e o botão Desfazer some. "
                . "Os pagamentos já registrados aparecem no extrato de cada pessoa (clique no nome).";
  ?>
  <form class="form-inline hidden-print pg-topo" method="get" action="conta_pagamentos.php" name="frm_nucleo">
    <?php if ($escolhe_nucleo && !$um_so) { ?>
    <div class="form-group">
      <label for="nuc_id">Núcleo</label>&nbsp;
      <select name="nuc_id" id="nuc_id" class="form-control input-sm" onchange="this.form.submit();">
        <option value="">-- escolha o núcleo --</option>
      <?php
        $res_nuc = executa_sql("SELECT nuc_id, nuc_nome_curto FROM nucleos WHERE nuc_archive = 0 ORDER BY nuc_nome_curto");
        while ($res_nuc && $row_nuc = mysqli_fetch_array($res_nuc, MYSQLI_ASSOC))
        {
      ?>
        <option value="<?php echo(h($row_nuc['nuc_id'])); ?>"<?php echo(((string)$row_nuc['nuc_id'] === (string)$nuc_id) ? ' selected' : ''); ?>><?php echo(h($row_nuc['nuc_nome_curto'])); ?></option>
      <?php } ?>
      </select>
    </div>
    <?php } else if ($um_so) { ?>
    <input type="hidden" name="usr_id" value="<?php echo(h($usr_id)); ?>" />
    <?php } else { ?>
    <input type="hidden" name="nuc_id" value="<?php echo(h($nuc_id)); ?>" />
    <?php } ?>
    <div class="form-group">
      <label for="dt"><?php echo(h($rotulo_dia)); ?></label><?php adiciona_popover_descricao($rotulo_dia, $ajuda_dia, 'bottom'); ?>&nbsp;
      <input type="text" name="dt" id="dt" class="form-control input-sm data" size="10" value="<?php echo(h($dt_ref_br)); ?>" />
    </div>
    <button type="submit" class="btn btn-default btn-sm">atualizar lista</button>
    <?php if ($fora_de_hoje) { ?>
    <span class="text-warning pg-fora-de-hoje"><i class="glyphicon glyphicon-warning-sign" aria-hidden="true"></i>
      <strong>Saldos de <?php echo(h($dt_ref_curta)); ?>, não de hoje</strong></span>
    <a class="btn btn-warning btn-sm" href="conta_pagamentos.php?<?php echo(h(($ctx !== "" ? $ctx . "&" : "") . "dt=" . date('d/m/Y'))); ?>">Voltar para hoje</a>
    <?php } ?>
  </form>
  <script>
    // O BALÃO DO TOPO abre à direita no computador, onde o Bootstrap o mantém inteiro na altura
    // da janela: para baixo, num notebook, o último parágrafo ficava fora da tela, e balão de
    // passar o mouse não deixa rolar até ele. No celular abre para baixo, como diz o HTML: à
    // direita sairia da tela, e ali o balão aberto com um toque fica aberto enquanto se rola.
    // O pedido.js liga todos os balões ao carregar, antes deste trecho; por isso este é desligado
    // e ligado de novo. Sem este script, vale o "para baixo" do HTML.
    $(function () {
      $(".pg-topo .btn-popover").popover("destroy").popover({
        placement: function () { return window.innerWidth >= 768 ? "right" : "bottom"; },
        viewport: { selector: "body", padding: 8 }   // uma folga das bordas da janela
      });
    });
  </script>

  <?php if ($aviso_data !== "") { ?>
  <br>
  <div class="alert alert-warning"><?php echo(h($aviso_data)); ?></div>
  <?php } ?>

<?php
  // Uma tela que grava dinheiro sem destino cadastrado não tem o que fazer, e calar
  // sobre isso deixaria o <select> vazio e ninguém entendendo por quê. As duas causas
  // saem separadas porque pedem providências diferentes.
  if (!is_array($destinos)) { ?>

  <br>
  <div class="alert alert-danger">
    <strong>Não foi possível carregar as contas de destino.</strong><br>
    Nada pode ser lançado agora. Tente de novo daqui a alguns minutos e, se continuar
    assim, avise a coordenação.
  </div>

<?php } else if (!count($destinos)) { ?>

  <br>
  <div class="alert alert-warning">
    <strong>Nenhuma conta de destino cadastrada.</strong><br>
    O pagamento precisa dizer para onde o dinheiro foi — o caixa do núcleo, uma conta da
    Rede ou um produtor. Enquanto não houver nenhuma dessas contas, não há como registrar
    pagamento.
  </div>

<?php } ?>

<?php
  // ONDE MAIS HÁ PAGAMENTO INFORMADO ESPERANDO, para a Rede. O contador do menu e da aba soma todos os
  // núcleos, e o bloco abaixo mostra só o da tela: sem esta linha, quem alcança todo núcleo via o
  // número e não achava os avisos. O núcleo da tela fica de fora, porque os avisos dele estão no bloco.
  // Antes de escolher o núcleo, a mesma linha aparece embaixo do "Escolha um núcleo".
  $avisos_por_nucleo = ($escolhe_nucleo && !$um_so) ? avisos_aguardando_por_nucleo() : array();
  $linha_dos_nucleos = function ($rotulo, $exceto) use ($avisos_por_nucleo) {
      if ($avisos_por_nucleo === null)
      {
          echo '<p class="text-danger hidden-print">Não foi possível contar os pagamentos informados.</p>';
          return;
      }
      $outros = array();
      foreach ($avisos_por_nucleo as $n_id => $pn) if ((string)$n_id !== (string)$exceto) $outros[$n_id] = $pn;
      if (!count($outros)) return;
      echo '<p class="pa-nucleos hidden-print">' . h($rotulo);
      foreach ($outros as $n_id => $pn)
          echo ' <a href="conta_pagamentos.php?nuc_id=' . (int)$n_id . '">' . h($pn['nome']) . '</a>'
             . contador_de_avisos($pn['n']);
      echo '</p>';
  };
  if ($tem_lista && $escolhe_nucleo && !$um_so)
      $linha_dos_nucleos("Pagamentos informados esperando aprovação em outros núcleos:", $nuc_id);

  // OS COMPROVANTES QUE NÃO CHEGARAM AO DRIVE, com o escopo do bloco abaixo — o núcleo da tela, ou a
  // pessoa —, e todos os núcleos para a Rede antes de escolher um. Aparece mesmo sem aviso esperando
  // aprovação: são avisos já aprovados, cuja cópia ainda espera no banco.
  $mostra_envios_atrasados = function ($a) {
      if ($a === null)
      {
          echo '<p class="text-danger hidden-print">Não foi possível conferir os envios ao Drive.</p>';
          return;
      }
      if ($a['n'] <= 0) return;
      echo '<div class="alert alert-warning hidden-print">' . (int)$a['n']
         . ' comprovante(s) aprovado(s) ainda não foram para o Drive.'
         . ($a['erro'] !== null ? ' Último erro: ' . h($a['erro']) : '') . '</div>';
  };
  if ($tem_lista) $mostra_envios_atrasados($um_so ? envios_atrasados(null, $usr_id) : envios_atrasados($nuc_id));

  // PAGAMENTOS INFORMADOS PELOS CESTANTES, esperando aprovação: no topo, antes da lista de saldos, e
  // com o escopo dela — o núcleo da tela, ou a pessoa, quando a tela é de uma pessoa só. Núcleo sem
  // aviso vê a tela como antes. Sem destino carregado não há como aprovar, e o bloco não aparece.
  //
  // Cada aviso é um formulário com os campos do Registrar, já preenchidos com o que a pessoa
  // informou; quem aprova corrige o que precisar. O envio padrão é Aprovar.
  $avisos_bloco = ($tem_lista && !$sem_destinos)
                ? ($um_so ? avisos_aguardando(null, $usr_id) : avisos_aguardando($nuc_id)) : array();
  if ($avisos_bloco === null) { ?>

  <div class="alert alert-danger hidden-print">Não foi possível carregar os pagamentos informados.</div>

<?php } else if (count($avisos_bloco)) { ?>

  <div class="panel panel-default pa-bloco hidden-print">
    <div class="panel-heading">
      <strong>Informados pelos cestantes</strong><span id="pa-contador"><?php echo(contador_de_avisos(count($avisos_bloco))); ?></span>
    </div>
    <div class="panel-body">
<?php foreach ($avisos_bloco as $av) {
        $p_av = (int)$av['pin_id'];
        $u_av = (int)$av['usr_id'];
        $n_av = (string)$av['usr_nome_curto']; ?>
      <form class="pa-linha" method="post" action="conta_pagamentos.php" id="aviso-<?php echo($p_av); ?>"
            data-usr="<?php echo($u_av); ?>" autocomplete="off">
        <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
        <input type="hidden" name="nuc_id" value="<?php echo(h($nuc_id)); ?>" />
        <?php if ($um_so) { ?><input type="hidden" name="usr_id" value="<?php echo(h($usr_id)); ?>" /><?php } ?>
        <input type="hidden" name="dt" value="<?php echo(h($dt_ref_br)); ?>" />
        <input type="hidden" name="o_que" value="aprovar" />
        <input type="hidden" name="pin_id" value="<?php echo($p_av); ?>" />
        <input type="hidden" name="pg_usr[]" value="<?php echo($u_av); ?>" />

        <div class="row pa-principal">
          <div class="col-sm-3 col-xs-12 pa-nome">
            <a href="conta_cestante.php?usr_id=<?php echo($u_av); ?>"><?php echo(h($n_av)); ?></a>
          </div>
          <div class="col-sm-3 col-xs-12"><div class="row">
            <div class="col-xs-6">
              <input type="text" name="pg_valor[]" class="form-control input-sm pg-valor" inputmode="decimal"
                     value="<?php echo(h(formata_moeda($av['valor']))); ?>" placeholder="0,00"
                     aria-label="valor que <?php echo(h($n_av)); ?> informou" />
            </div>
            <div class="col-xs-6">
              <input type="text" name="pg_dt[]" class="form-control input-sm data pg-quando"
                     value="<?php echo(h(date('d/m/Y', strtotime($av['dt'])))); ?>"
                     aria-label="quando <?php echo(h($n_av)); ?> pagou" />
            </div>
          </div></div>
          <div class="col-sm-3 col-xs-12">
            <select name="pg_destino[]" class="form-control input-sm pg-destino"
                    aria-label="para onde foi o dinheiro de <?php echo(h($n_av)); ?>"><?php
                    // O DESTINO DO AVISO É O QUE QUEM PAGOU INFORMOU (05/12/2026; antes vinha sem nada marcado): vem
                    // marcado, e quem aprova pode trocar. Aviso de antes, sem destino, ou com destino que saiu da lista,
                    // abre sem nada marcado, e quem aprova escolhe.
                    echo($monta_opcoes($av['destino'] === null ? '' : (string)$av['destino'])); ?></select>
          </div>
          <div class="col-sm-3 col-xs-12 text-right pa-acoes">
            <button type="submit" class="btn btn-success btn-sm pa-aprovar">Aprovar</button>
            <button type="button" class="btn btn-default btn-sm pa-recusar">Recusar</button>
          </div>
        </div>

        <div class="small text-muted pa-info">informou em <?php echo(h(date('d/m', strtotime((string)$av['dt_registro'])))); ?><?php
          if ($av['obs'] !== null && $av['obs'] !== '') { ?> · "<?php echo(h($av['obs'])); ?>"<?php }
          if ($av['destino'] !== null && isset($rotulo_do_destino[(string)$av['destino']])) { ?> · destino informado: <?php echo(h($rotulo_do_destino[(string)$av['destino']])); ?><?php }
          if ($av['despesa'] !== null) { ?> · o que pagou: "<?php echo(h($av['despesa'])); ?>"<?php }
          // O arquivo que a pessoa anexou: a cópia, enquanto espera no banco, ou o link do Drive, quando
          // o aviso voltou de um Desfazer depois do envio.
          if ($av['tem_copia']) { ?> · <a href="comprovante_ver.php?pin=<?php echo($p_av); ?>" target="_blank" rel="noopener">ver comprovante</a><?php }
          else if ($av['drive'] !== null && strpos($av['drive'], 'https://') === 0) { ?> · <a href="<?php echo(h($av['drive'])); ?>" target="_blank" rel="noopener">ver no Drive</a><?php } ?></div>

        <?php
          // O DETALHE VEM SEMPRE ABERTO (13/12/2026, a pedido da coordenação): quem aprova vê o comprovante e a descrição
          // sem clicar. Antes só a despesa da Rede vinha aberta, e os outros abriam por uma setinha, que saiu.
        ?>
        <div class="row pa-detalhes" id="pa-det-<?php echo($p_av); ?>">
          <div class="col-sm-6">
<?php     // Com arquivo, o campo some: o link do Drive entra sozinho no pagamento — na passada da
          // noite, ou já na aprovação, quando o arquivo está no Drive.
          if ($av['tem_copia'] || $av['drive'] !== null) { ?>
            <span class="small">Comprovante</span>
            <p class="small text-muted" style="margin:4px 0 0;"><?php echo $av['tem_copia']
                ? 'o arquivo que ' . h($n_av) . ' anexou, que vai para o Drive na passada da noite'
                : 'o arquivo que ' . h($n_av) . ' anexou, já no Drive'; ?></p>
<?php     } else { ?>
            <label for="pa-comp-<?php echo($p_av); ?>" class="small">Comprovante</label>
            <input type="text" id="pa-comp-<?php echo($p_av); ?>" name="pg_comprovante[]" class="form-control input-sm" maxlength="300" placeholder="link do comprovante, ou como identificá-lo" />
<?php     } ?>
          </div>
          <div class="col-sm-6">
            <label for="pa-desc-<?php echo($p_av); ?>" class="small">Descrição no extrato <small class="text-muted pg-desc-nota"><?php
              // a mesma nota do Registrar, que o script troca com o destino (pede_descricao): opcional, menos na despesa da Rede
              echo($av['despesa'] !== null ? '(obrigatória: o que foi pago)' : '(opcional)'); ?></small></label>
            <input type="text" id="pa-desc-<?php echo($p_av); ?>" name="pg_descricao[]" class="form-control input-sm" maxlength="200" placeholder="pagamento"<?php
              // a despesa da Rede chega com o que foi pago na descrição, que vai para a conta de passagem (quem aprova pode mudar)
              // (data-prefill guarda o texto como veio: o script o tira se o destino deixar de ser a despesa da Rede sem que
              // ninguém o tenha editado, e o devolve ao voltar)
              if ($av['despesa'] !== null) { $pre_av = 'Despesa da Rede: ' . $av['despesa']; ?> value="<?php echo(h($pre_av)); ?>" data-prefill="<?php echo(h($pre_av)); ?>"<?php } ?> />
          </div>
        </div>

        <?php
          // A RECUSA, escondida até o botão. O campo do motivo fica dentro do formulário, cujo envio
          // padrão é Aprovar: por isso Enter nele não faz nada (no script), e só o clique em
          // "Recusar informe" recusa. Sem JavaScript, a área nem abre.
        ?>
        <div class="pa-recusa" hidden>
          <label for="pa-motivo-<?php echo($p_av); ?>" class="small">Motivo da recusa, que <?php echo(h($n_av)); ?> vai ler</label>
          <div>
            <input type="text" id="pa-motivo-<?php echo($p_av); ?>" name="motivo" class="form-control input-sm pa-motivo" maxlength="200" />
            <button type="button" class="btn btn-danger btn-xs pa-recusar-sim">Recusar informe</button>
            <button type="button" class="btn btn-link btn-xs pa-recusar-nao">Não recusar</button>
          </div>
        </div>

        <div class="pa-retorno" aria-live="polite"></div>
      </form>
<?php } ?>
    </div>
  </div>

<?php } ?>

<?php if ($lista_falhou) { ?>

  <br>
  <div class="alert alert-danger">
    <strong>Não foi possível carregar a lista de cestantes.</strong><br>
    Nenhum saldo pode ser mostrado agora. Tente de novo daqui a alguns minutos.
  </div>

<?php } else if (!$tem_lista) { ?>

  <br>
  <div class="alert alert-info">Escolha um núcleo para ver os saldos e registrar pagamentos.</div>
<?php
    // A Rede, antes de escolher o núcleo, vê onde há pagamento informado esperando aprovação, e os
    // comprovantes de todos os núcleos que não chegaram ao Drive.
    if ($escolhe_nucleo)
    {
        $linha_dos_nucleos("Pagamentos informados esperando aprovação:", "");
        $mostra_envios_atrasados(envios_atrasados(null));
    } ?>

<?php } else { ?>

  <div class="form-inline hidden-print pg-ferramentas">
    <label class="checkbox-inline"><input type="checkbox" id="pg-so-devem" /> mostrar só contas com débito</label>
    <span id="pg-contador" class="text-muted" aria-live="polite"></span>
  </div>

  <div class="pg-lista">
    <?php
      // Cabeçalho e total vêm embrulhados como as linhas: a borda fica no embrulho, na
      // largura do conteúdo, e o .row de dentro alinha as colunas com as das pessoas.
    ?>
    <div class="pg-cabecalho hidden-xs"><div class="row">
      <div class="<?php echo($mostra_hoje ? 'col-sm-3' : 'col-sm-6'); ?>">Cestante</div>
      <div class="col-sm-3 text-right">Saldo em <?php echo(h($dt_ref_curta)); ?></div>
<?php if ($mostra_hoje) { ?>
      <div class="col-sm-3 text-right">Saldo hoje</div>
<?php } ?>
      <div class="col-sm-3"></div>
    </div></div>

  <?php
      $total_aberto = 0.0;
      $total_hoje   = 0.0;   // a dívida de hoje, com o dia antes de hoje (a coluna "Saldo hoje")
      $devedores    = 0;
      $sem_saldo    = 0;   // linhas cujo extrato não pôde ser calculado
      $cestantes    = 0;

      foreach ($lista as $row)
      {
          $cestantes++;
          $u = (int)$row['usr_id'];

          // O saldo é o MESMO número da tela de extrato — derivado da entrega mais o que
          // já está gravado no razão —, só que no dia escolhido no topo. Um cálculo só por
          // pessoa: o saldo e o último pagamento saem do MESMO extrato, que é a passada
          // mais cara desta tela.
          $ext_linha = extrato_do_cestante($u);
          $saldo_ref = saldo_na_data($ext_linha, $dt_ref);
          // o saldo de hoje é o do Saldo da pessoa (a última linha do extrato), só com o dia da lista antes de hoje
          $saldo_hoje = $mostra_hoje ? resumo_do_extrato($ext_linha)['saldo'] : null;
          if ($saldo_hoje !== null && $saldo_hoje < -0.005) $total_hoje += -$saldo_hoje;
          $ult_pg    = ultimo_pagamento($ext_linha);
          $deve      = ($saldo_ref !== null && $saldo_ref < -0.005);

          if ($saldo_ref === null) $sem_saldo++;
          else if ($deve) { $total_aberto += -$saldo_ref; $devedores++; }

          // O valor já preenchido é o que a pessoa devia na data. Quem está em dia ou tem
          // crédito começa em branco: sugerir zero seria sugerir um pagamento que não houve.
          $sugerido = $deve ? formata_moeda(-$saldo_ref) : "";
          $nome     = (string)$row['usr_nome_curto'];
  ?>
    <form class="pg-linha" method="post" action="conta_pagamentos.php" id="cestante-<?php echo(h($u)); ?>"
          data-nome="<?php echo(h($nome)); ?>" data-deve="<?php echo($deve ? '1' : '0'); ?>"
          data-saldo="<?php echo(($saldo_ref === null) ? '' : h(number_format($saldo_ref, 2, '.', ''))); ?>"
          data-saldo-hoje="<?php echo(($saldo_hoje === null) ? '' : h(number_format($saldo_hoje, 2, '.', ''))); ?>" autocomplete="off">
      <input type="hidden" name="action" value="<?php echo(h(ACAO_SALVAR)); ?>" />
      <input type="hidden" name="nuc_id" value="<?php echo(h($nuc_id)); ?>" />
      <?php if ($um_so) { ?><input type="hidden" name="usr_id" value="<?php echo(h($usr_id)); ?>" /><?php } ?>
      <input type="hidden" name="dt" value="<?php echo(h($dt_ref_br)); ?>" />
      <input type="hidden" name="pg_usr[]" value="<?php echo(h($u)); ?>" />

      <?php
        // A PESSOA, NUMA LINHA SÓ (05/12/2026): nome, saldo e o botão "Registrar pagamento". Os campos ficam no
        // formulário que o botão abre: valor, data e destino sempre à vista, embaixo de títulos de coluna, confundiam
        // quem registra — e o comprovante, atrás de uma seta, não era achado.
      ?>
      <div class="row pg-resumo">
        <div class="<?php echo($mostra_hoje ? 'col-sm-3' : 'col-sm-6'); ?> col-xs-7 pg-nome">
          <a href="conta_cestante.php?usr_id=<?php echo(h($u)); ?>"><?php echo(h($nome)); ?></a>
          <?php if (!empty($row['arquivado'])) { ?>
          <span class="label label-default" title="O cadastro desta pessoa está arquivado. Ela aparece aqui porque tem saldo ou movimento no mês.">cadastro arquivado</span>
          <?php } ?>
          <?php
            // "último pagamento", e não "pagou": até 05/12/2026 a coluna do valor se chamava "Pagou", e os dois
            // se confundiam. É o último de todos, mesmo depois do dia da lista:
            // é o aviso de que o dinheiro talvez já tenha sido lançado com outra data. O &nbsp;
            // prende o "R$" ao valor e o "em" à data: a coluna é estreita, e a quebra deixava o
            // "R$" sozinho no fim de uma linha e o número na outra.
            if ($ult_pg !== null) { ?>
          <br><small class="text-muted">último pagamento: R$&nbsp;<?php echo(h(formata_moeda($ult_pg['valor']))); ?> em&nbsp;<?php echo(h(date('d/m', strtotime($ult_pg['dt'])))); ?></small>
          <?php } ?>
        </div>
        <div class="col-sm-3 col-xs-5 text-right pg-saldo<?php echo($deve ? ' text-danger' : ''); ?>">
          <?php if ($saldo_ref === null) { ?>
            <span class="label label-danger" title="A consulta deste extrato não rodou">não foi possível calcular</span>
          <?php } else { ?>
            <?php echo(h(texto_do_saldo($saldo_ref))); ?>
          <?php } ?>
        </div>
<?php   if ($mostra_hoje) { ?>
        <div class="col-sm-3 col-xs-5 text-right pg-saldo-hoje<?php echo(($saldo_hoje !== null && $saldo_hoje < -0.005) ? ' text-danger' : ''); ?>"><?php echo(h(texto_do_saldo($saldo_hoje))); ?></div>
<?php   } ?>
        <?php
          // No celular o nome pode ganhar uma segunda linha ("último pagamento ..."), e sem esta quebra o botão
          // poderia flutuar para o lado dele em vez de descer.
        ?>
        <div class="clearfix visible-xs-block"></div>
        <div class="col-sm-3 col-xs-12 text-right pg-acoes">
          <button type="button" class="btn btn-default btn-sm pg-abrir" aria-expanded="false" aria-controls="pg-form-<?php echo(h($u)); ?>">Registrar pagamento</button>
        </div>
      </div>

      <?php
        // O FORMULÁRIO DA PESSOA (05/12/2026), como "Lançar no caixa": o rótulo em cima de cada campo. Fechado até o
        // botão, e um aberto por vez (o script); sem JavaScript, o <noscript> do topo o mostra aberto. Os campos têm os
        // mesmos nomes e classes de antes: o servidor, o envio sem JavaScript e o bloco de avisos (que limpa o valor
        // sugerido da pessoa ao aprovar) dependem deles. "Anexar comprovante" é o rótulo do campo de arquivo, escondido
        // só da vista (sr-only): com display:none, alguns navegadores não o abrem pelo rótulo.
      ?>
      <div class="pg-formulario" id="pg-form-<?php echo(h($u)); ?>" hidden>
        <div class="row">
          <div class="col-sm-2 col-xs-6 form-group">
            <label for="pg-valor-<?php echo(h($u)); ?>">Valor</label>
            <input type="text" id="pg-valor-<?php echo(h($u)); ?>" name="pg_valor[]" class="form-control input-sm pg-valor" inputmode="decimal"
                   value="<?php echo(h($sugerido)); ?>" placeholder="0,00" />
          </div>
          <div class="col-sm-3 col-xs-6 form-group">
            <label for="pg-quando-<?php echo(h($u)); ?>">Data</label>
            <input type="text" id="pg-quando-<?php echo(h($u)); ?>" name="pg_dt[]" class="form-control input-sm data pg-quando"
                   value="<?php echo(h($dt_ref_br)); ?>" />
          </div>
          <div class="col-sm-7 col-xs-12 form-group">
            <label for="pg-destino-<?php echo(h($u)); ?>">Para onde foi o dinheiro</label>
            <select id="pg-destino-<?php echo(h($u)); ?>" name="pg_destino[]" class="form-control input-sm pg-destino"><?php echo($opcoes_destino); ?></select>
          </div>
        </div>
        <div class="row">
          <div class="col-sm-6 col-xs-12 form-group">
            <label for="pg-comp-<?php echo(h($u)); ?>">Comprovante</label>
            <div class="pg-comprovante-campos">
<?php     if ($anexa_registro) {   // sem nome: o script lê o arquivo e o manda em base64, nunca multipart ?>
              <input type="file" id="pg-arq-<?php echo(h($u)); ?>" class="pg-anexo sr-only" accept="image/*,application/pdf" aria-label="anexar o comprovante: foto ou PDF">
              <label for="pg-arq-<?php echo(h($u)); ?>" class="btn btn-default btn-sm pg-anexar" title="foto ou PDF, até 2 MB"><i class="glyphicon glyphicon-paperclip" aria-hidden="true"></i> <span class="pg-anexar-texto">anexar comprovante</span></label>
              <button type="button" class="btn btn-link btn-sm pg-anexo-tirar hidden">tirar</button>
              <span class="text-muted">ou</span>
<?php     } ?>
              <input type="text" id="pg-comp-<?php echo(h($u)); ?>" name="pg_comprovante[]" class="form-control input-sm pg-link" maxlength="300"
                     placeholder="<?php echo($anexa_registro ? 'link do comprovante' : 'link do comprovante, ou como identificá-lo'); ?>" title="link do comprovante, ou como identificá-lo" />
            </div>
          </div>
          <div class="col-sm-6 col-xs-12 form-group">
            <label for="pg-desc-<?php echo(h($u)); ?>">Descrição no extrato <small class="text-muted pg-desc-nota">(opcional)</small></label>
            <input type="text" id="pg-desc-<?php echo(h($u)); ?>" name="pg_descricao[]" class="form-control input-sm" maxlength="200"
                   placeholder="pagamento" data-padrao="pagamento" />
          </div>
        </div>
        <div class="pg-botoes text-right">
          <button type="submit" class="btn btn-success btn-sm pg-registrar">Registrar</button>
          <button type="button" class="btn btn-link btn-sm pg-cancelar">cancelar</button>
        </div>
      </div>

      <div class="pg-retorno" aria-live="polite"></div>
    </form>
  <?php } ?>

  <?php if (!$cestantes) { ?>
    <p class="pg-linha">Nenhum cestante nesta lista.</p>
  <?php } ?>

    <div class="pg-total"><div class="row">
      <div class="col-sm-3 col-xs-7"><strong>Total em aberto em <?php echo(h($dt_ref_curta)); ?><?php if ($sem_saldo) { ?> (parcial)<?php } ?></strong></div>
      <div class="<?php echo($mostra_hoje ? 'col-sm-3' : 'col-sm-2'); ?> col-xs-5 text-right"><strong id="pg-total-valor">R$ <?php echo(h(formata_moeda($total_aberto))); ?></strong></div>
<?php if ($mostra_hoje) { ?>
      <div class="col-sm-3 col-xs-5 text-right"><strong id="pg-total-hoje">R$ <?php echo(h(formata_moeda($total_hoje))); ?></strong></div>
<?php } ?>
      <div class="<?php echo($mostra_hoje ? 'col-sm-3' : 'col-sm-7'); ?> col-xs-12">
        <span class="text-muted" id="pg-total-n"><?php echo(h($devedores)); ?> pessoa(s) em débito</span>
        <?php
          // Total que ignora linha quebrada em silêncio é pior que total nenhum: quem
          // olha para ele acha que está vendo a dívida do núcleo inteira.
          if ($sem_saldo) { ?>
        <br><span class="text-danger"><?php echo(h($sem_saldo)); ?> cestante(s) fora desta soma — o extrato deles não pôde ser calculado.</span>
        <?php } ?>
      </div>
    </div></div>
  </div>

  <?php
    // O que é o saldo e de onde vem o valor sugerido foi para o balão do topo, onde se lê antes de começar; aqui,
    // depois da lista inteira, ninguém via. O rodapé do Enter e do desfazer saiu em 09/12/2026, a pedido da coordenação.
    // Fica só a frase da abertura, a mesma do extrato do cestante e pela mesma regra: some no dia da carga.
    if (!abertura_lancada()) {
  ?>
  <p class="small text-muted">Não inclui o saldo de abertura, que ainda está na planilha.</p>
  <?php } ?>

<?php if ($anexa_registro) script_le_comprovante();   // o leitor do arquivo, o mesmo do informe (comprovante.inc.php) ?>
<script type="text/javascript">
  $(function () {
    var DATA_REF   = <?php echo(json_encode($dt_ref_curta)); ?>;
    var MOSTRA_HOJE = <?php echo($mostra_hoje ? 'true' : 'false'); ?>;   // a coluna "Saldo hoje" (14/12/2026)
    var DATA_LISTA = <?php echo(json_encode($dt_ref_br)); ?>;

    $(".data").datepicker({ format: 'dd/mm/yyyy', language: 'pt-BR', autoclose: true });

    // A DATA DO TOPO REMONTA A LISTA, escolhida no calendário ou digitada: o saldo de cada
    // pessoa e a data de cada pagamento dependem dela. Só data inteira dispara, para não
    // recarregar no meio da digitação.
    $("#dt").on("changeDate change", function () {
      var v = $.trim(this.value);
      if (/^\d{1,2}\/\d{1,2}\/\d{4}$/.test(v) && v !== DATA_LISTA) this.form.submit();
    });

    // O DESTINO LEMBRADO, guardado no navegador e separado por núcleo. Só o caixa do
    // núcleo e as contas da Rede entram (data-lembra): produtor lembrado viraria o destino
    // de todo mundo. Guardar pode falhar (janela anônima, armazenamento bloqueado): aí
    // vale o padrão da tela.
    var chave = "pg_destino_" + <?php echo(json_encode($um_so ? ($nuc_avulso !== "" ? $nuc_avulso : "avulso") : (string)$nuc_id)); ?>;
    function lembra(v) { try { window.localStorage.setItem(chave, v); } catch (e) {} }
    function lembrado() { try { return window.localStorage.getItem(chave); } catch (e) { return null; } }
    function lembravel(s) { return s.find("option:selected").attr("data-lembra") === "1"; }

    function aplicaDestino(v, todas) {
      if (!v || !/^\d+$/.test(v)) return;
      // só a lista de baixo: o aviso não recebe destino lembrado — vem com o que o cestante informou, e quem aprova troca
      $(".pg-linha").not(".pg-feito").each(function () {
        var s = $(this).find(".pg-destino");
        // linha em que a pessoa já escolheu outro destino não é sobrescrita
        if (!todas && s.data("mexido")) return;
        var op = s.find('option[value="' + v + '"]');
        if (op.length && op.attr("data-lembra") === "1") s.val(v);
      });
    }
    aplicaDestino(lembrado(), true);
    $(document).on("change", ".pg-destino", function () { $(this).data("mexido", true); });

    // O FORMULÁRIO DA PESSOA (05/12/2026): "Registrar pagamento" o abre embaixo dela, com o cursor no valor; um aberto
    // por vez — abrir outro fecha o atual, e o que já se digitou fica nele. "cancelar" fecha e devolve o cursor ao botão.
    // O cursor vai para o valor DEPOIS do evento da tecla: o Enter que abriu o formulário pelo botão não pode chegar ao
    // campo de valor e registrar na mesma batida.
    function abreFormulario(f, foca) {
      $(".pg-linha").not(f).each(function () { fechaFormulario($(this), false); });
      f.find(".pg-formulario").prop("hidden", false);
      f.find(".pg-abrir").attr("aria-expanded", "true").addClass("hidden");
      if (foca) setTimeout(function () { f.find(".pg-valor").focus(); }, 0);
    }
    function fechaFormulario(f, foca) {
      var form = f.find(".pg-formulario");
      if (!form.length || form.prop("hidden")) return;
      form.prop("hidden", true);
      f.find(".pg-abrir").attr("aria-expanded", "false").removeClass("hidden");
      if (foca) f.find(".pg-abrir").focus();
    }
    $(document).on("click", ".pg-abrir", function () { abreFormulario($(this).closest(".pg-linha"), true); });
    $(document).on("click", ".pg-cancelar", function () { fechaFormulario($(this).closest(".pg-linha"), true); });
    // DIGITAR NO BOTÃO ABRE O FORMULÁRIO COM O QUE SE DIGITOU: o ritmo de antes — digitar o valor e dar Enter, pessoa
    // após pessoa — continua levando cada valor para a pessoa certa. Depois de registrar, o cursor está no "Registrar
    // pagamento" da próxima; sem isto, o número digitado ali se perdia, o Enter abria o formulário com o valor
    // sugerido, e o valor da pessoa seguinte entrava nele e era registrado na pessoa errada. A tecla é cancelada e o
    // número posto à mão: assim ela não cai duas vezes no campo.
    $(document).on("keydown", ".pg-abrir", function (ev) {
      var oe = ev.originalEvent || {}, k = oe.key;
      if (oe.ctrlKey || oe.metaKey || oe.altKey || typeof k !== "string" || !/^[0-9,.]$/.test(k)) return;
      ev.preventDefault();
      var f = $(this).closest(".pg-linha"), v = f.find(".pg-valor");
      abreFormulario(f, false);
      v.data("digitando", true).val(k).focus();
      try { v[0].setSelectionRange(k.length, k.length); } catch (e) { /* campo sem seleção: fica como está */ }
    });
    // Na página de uma pessoa só (o "registrar pagamento deste cestante" do extrato dela), o formulário já abre.
    (function () {
      var so = $("form.pg-linha").not(".pg-feito");
      if (so.length === 1) abreFormulario(so, true);
    })();

    // DESPESA DA REDE PEDE DESCRIÇÃO (05/12/2026): escolhida "Pagamento de despesa da Rede", o detalhe da linha abre e a
    // descrição fica obrigatória, com o pedido no lugar do exemplo; trocando o destino, volta a ser opcional. Roda
    // também ao abrir a tela, para os avisos que já chegam com a despesa da Rede. O servidor recusa sem ela.
    // O CAMPO NÃO LEVA "required": no Registrar, o formulário da pessoa pode estar fechado, e o navegador então bloquearia
    // o envio sem mostrar nada. Quem exige é o servidor, e a recusa dele ("descricao": true) leva o cursor ao campo
    // (abre_descricao).
    function abre_descricao(linha, foca) {
      // No Registrar, o formulário da pessoa abre só para a recusa do servidor, com o cursor na descrição: a troca de
      // destino acontece com ele já aberto, e ao carregar a página nada deve abrir sozinho.
      if (linha.hasClass("pg-linha")) {
        if (foca) { abreFormulario(linha, false); linha.find("input[name='pg_descricao[]']").focus(); }
        return;
      }
      // No informe, o detalhe vem sempre aberto (13/12/2026): basta o cursor.
      if (foca) linha.find(".pa-detalhes input[name='pg_descricao[]']").focus();
    }
    function pede_descricao(sel) {
      var linha = $(sel).closest(".pg-linha, .pa-linha");
      var despesa = $(sel).find("option:selected").attr("data-despesa") === "1";
      var campo = linha.find("input[name='pg_descricao[]']");   // um por linha: no formulário do Registrar ou no detalhe do aviso
      campo.attr("placeholder", despesa ? "o que foi pago (obrigatório)" : (campo.attr("data-padrao") || "pagamento"));
      linha.find(".pg-desc-nota").text(despesa ? "(obrigatória: o que foi pago)" : "(opcional)");
      // A descrição que veio do cestante acompanha o destino enquanto ninguém a edita: sai ao trocar a despesa da Rede
      // por outro destino (senão "Despesa da Rede: ..." iria parar no extrato de um pagamento ao caixa), e volta ao
      // escolher a despesa da Rede de novo.
      var pre = campo.attr("data-prefill");
      if (pre && !despesa && campo.val() === pre) campo.val("");
      if (pre && despesa && campo.val() === "") campo.val(pre);
      if (despesa) abre_descricao(linha, false);
    }
    $(document).on("change", ".pg-destino", function () { pede_descricao(this); });
    $(".pg-destino").each(function () { if ($(this).find("option:selected").attr("data-despesa") === "1") pede_descricao(this); });

    // O valor inteiro fica selecionado ao entrar no campo: digitar substitui o sugerido.
    // Vale para a data também.
    $(document).on("focus", ".pg-valor, .pg-quando", function () {
      var campo = this;
      if ($(campo).data("digitando")) { $(campo).removeData("digitando"); return; }   // aberto digitando: segue digitando
      setTimeout(function () { campo.select(); }, 0);
    });

    // O filtro das contas com débito. A busca pelo nome saiu em 03/12/2026: a lista de um
    // núcleo costuma ter menos de 30 pessoas, e a caixa só ocupava a linha.
    function filtra() {
      var so = $("#pg-so-devem").prop("checked");
      $(".pg-linha").each(function () {
        var f = $(this);
        f.toggle(!so || f.attr("data-deve") === "1" || f.hasClass("pg-feito"));
      });
    }
    $("#pg-so-devem").on("change", filtra);
    // E também ao abrir e ao voltar para a página: o navegador repõe a caixa marcada quando
    // se volta do extrato de alguém, mas não dispara o evento — e a lista viria inteira.
    filtra();
    $(window).on("pageshow", filtra);

    // Quantos e quanto nesta sessão de digitação, para conferir contra a planilha.
    var feitos = 0, soma = 0;
    function moeda(v) { return v.toLocaleString("pt-BR", { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function conta(n, v) {
      feitos += n; soma = Math.round((soma + v) * 100) / 100;
      $("#pg-contador").text(feitos ? ("registrados agora: " + feitos + " · R$ " + moeda(soma)) : "");
    }

    // O total em aberto acompanha o que se registra e o que se desfaz: um total parado
    // depois de três pagamentos diria que ninguém pagou nada. Linha sem saldo calculado
    // continua fora da soma, como no servidor.
    function recalculaTotal() {
      var total = 0, n = 0, hoje = 0;
      $(".pg-linha").each(function () {
        var s = parseFloat($(this).attr("data-saldo"));
        if (!isNaN(s) && s < -0.005) { total += -s; n++; }
        var sh = parseFloat($(this).attr("data-saldo-hoje"));
        if (!isNaN(sh) && sh < -0.005) hoje += -sh;
      });
      $("#pg-total-valor").text("R$ " + moeda(Math.round(total * 100) / 100));
      $("#pg-total-n").text(n + " pessoa(s) em débito");
      $("#pg-total-hoje").text("R$ " + moeda(Math.round(hoje * 100) / 100));
    }
    // O SALDO DE HOJE DA LINHA DA PESSOA (14/12/2026): aprovar um informe, e desfazer a aprovação, mudam o saldo de hoje, e a
    // coluna acompanha; o do dia da lista segue como estava (o informe pode ser de outro dia).
    function guardaHoje(lf, r) {
      if (!MOSTRA_HOJE || !lf.length || r.saldo_hoje === undefined) return;
      lf.attr("data-saldo-hoje", r.saldo_hoje === null ? "" : String(r.saldo_hoje));
      lf.find(".pg-saldo-hoje").text(r.saldo_hoje_txt || "").toggleClass("text-danger", r.saldo_hoje !== null && r.saldo_hoje < -0.005);
      recalculaTotal();
    }
    function guardaSaldo(f, r) {
      f.attr("data-saldo", (r.saldo === null || r.saldo === undefined) ? "" : String(r.saldo));
      if (r.saldo_hoje !== undefined) f.attr("data-saldo-hoje", r.saldo_hoje === null ? "" : String(r.saldo_hoje));
      recalculaTotal();
    }

    function retorno(f, texto, classe) {
      f.find(".pg-retorno").attr("class", "pg-retorno " + (classe || "")).text(texto || "");
    }

    // ENTER QUE NÃO FOI DE PROPÓSITO NÃO REGISTRA. Tecla segurada repete o keydown e
    // atravessaria a lista pagando a dívida inteira de cada pessoa; um segundo Enter por
    // hábito, logo depois de o cursor pular de linha, pagaria a próxima. Os dois são
    // barrados aqui, antes de o formulário ser enviado. Valem também para o botão "Registrar pagamento", para onde o
    // cursor pula depois de registrar: o Enter segurado não abre a próxima pessoa e emenda no valor dela.
    var enterLiberadoEm = 0;
    $(document).on("keydown", ".pg-linha input, .pa-linha input, .pg-abrir", function (ev) {
      var oe = ev.originalEvent || {};
      if (oe.key !== "Enter" && ev.which !== 13) return;
      if (oe.repeat || Date.now() < enterLiberadoEm) ev.preventDefault();
    });

    // Enquanto uma linha grava, a pessoa pode já estar digitando a próxima. Se ela mexeu
    // em qualquer coisa DEPOIS de mandar a linha, o cursor fica onde ela o deixou: pular
    // de linha agora levaria o resto da digitação para a pessoa errada. Cada envio compara
    // com a sua própria hora, e não com uma marca compartilhada: duas linhas gravando ao
    // mesmo tempo não se confundem.
    var ultimaAcao = 0;
    $(document).on("keydown mousedown touchstart", function () { ultimaAcao = Date.now(); });

    function proxima(f) {
      var prox = f.nextAll(".pg-linha:visible").not(".pg-feito").first();
      if (!prox.length) return;
      enterLiberadoEm = Date.now() + 700;
      prox.find(".pg-abrir").focus();   // um Enter abre o formulário da próxima pessoa
    }

    // A linha que está gravando não aceita digitação nem um segundo clique.
    function trava(f, sim) {
      f.find("input[type=text]").prop("readonly", sim);
      f.find("select, button, input[type=file]").prop("disabled", sim);
    }

    // O que foi gravado, dito na própria linha: nome, valor, destino e data. Montado
    // com .text(), nunca com HTML: nome de cestante é texto digitado por gente.
    function marcaFeito(f, r) {
      f.addClass("pg-feito").attr("data-deve", r.deve ? "1" : "0");
      f.children(".pg-resumo, .pg-formulario").prop("hidden", true);
      var caixa = f.find(".pg-retorno").attr("class", "pg-retorno pg-confirmacao").empty();
      $("<i>").addClass("glyphicon glyphicon-ok text-success").attr("aria-hidden", "true").appendTo(caixa);
      caixa.append(" ");
      $("<strong>").text(f.find(".pg-nome a").first().text()).appendTo(caixa);
      caixa.append(document.createTextNode(": registrado R$ " + r.valor_txt + " para " + r.destino_txt
        + ", em " + r.dt_txt + ". Saldo em " + (r.saldo_dt || DATA_REF) + ": " + r.saldo_txt + ". "
        + (MOSTRA_HOJE && r.saldo_hoje_txt ? "Saldo hoje: " + r.saldo_hoje_txt + ". " : "")));
      if (r.comprovante_pin) {   // o comprovante anexado: a cópia espera a passada de madrugada
        caixa.append(document.createTextNode("Comprovante: vai para o Drive automaticamente de madrugada · "));
        $("<a>").attr("href", "comprovante_ver.php?pin=" + encodeURIComponent(r.comprovante_pin)).attr("target", "_blank")
          .attr("rel", "noopener").text("ver comprovante").appendTo(caixa);
        caixa.append(". ");
      }
      var desfazer = $("<button>").attr("type", "button").addClass("btn btn-link btn-sm pg-desfazer")
        .attr("data-tra", r.tra_id).attr("data-valor", r.valor).text("Desfazer");
      caixa.append(desfazer);
      // Some um pouco antes do prazo do servidor: clicar no último segundo e ouvir
      // "passou do prazo" é pior do que não ver o botão.
      setTimeout(function () { desfazer.remove(); }, Math.max(0, r.desfazer_em - 10) * 1000);
    }

    // PAGAMENTO IGUAL JÁ REGISTRADO: a pergunta fica na linha, e o botão que confirma não
    // é o padrão do formulário — nenhum Enter o aperta. Uma caixa de confirmação do
    // navegador viria com "OK" já escolhido, e o mesmo Enter confirmaria a repetição.
    function perguntaRepetido(f, msg) {
      var caixa = f.find(".pg-retorno").attr("class", "pg-retorno text-warning").empty();
      caixa.append(document.createTextNode(msg + " "));
      $("<button>").attr("type", "button").addClass("btn btn-warning btn-xs pg-repetido-sim")
        .text("Registrar mesmo assim").appendTo(caixa);
      caixa.append(" ");
      $("<button>").attr("type", "button").addClass("btn btn-link btn-xs pg-repetido-nao")
        .text("Não registrar").appendTo(caixa);
    }
    $(document).on("click", ".pg-repetido-sim", function () { envia($(this).closest(".pg-linha"), true); });
    $(document).on("click", ".pg-repetido-nao", function () {
      var f = $(this).closest(".pg-linha");
      retorno(f, "", "");
      f.find(".pg-valor").focus();
    });

    // ESCOLHIDO UM ARQUIVO, o link fica de lado (o do Drive entra sozinho de madrugada); trocar o arquivo faz ler de novo.
    // O rótulo "anexar comprovante" passa a mostrar o nome do arquivo (clicar nele troca), e "tirar" o solta.
    $(document).on("change", ".pg-anexo", function () {
      var f = $(this).closest(".pg-linha"), arq = this.files.length ? this.files[0] : null;
      f.removeData("anexo");
      f.find("input[name='pg_comprovante[]']").prop("disabled", !!arq);
      f.find(".pg-anexar-texto").text(arq ? arq.name : "anexar comprovante");   // .text(): nome de arquivo é texto qualquer
      f.find(".pg-anexar").attr("title", arq ? arq.name : "foto ou PDF, até 2 MB");
      f.find(".pg-anexo-tirar").toggleClass("hidden", !arq);
    });
    $(document).on("click", ".pg-anexo-tirar", function () { soltaAnexo($(this).closest(".pg-linha")); });

    // O ARQUIVO RECUSADO, pelo leitor ou pelo servidor, sai da linha: o campo de link volta, e o próximo Enter não manda
    // o mesmo arquivo de novo. A mensagem do porquê fica na linha. (Firefox e Safari guardam a escolha quando se cancela
    // a janela de arquivos: sem isto, só recarregando a página.)
    function soltaAnexo(f) {
      f.find(".pg-anexo").val("").trigger("change");
    }

    // REGISTRAR: um Enter no valor, ou o botão.
    $(document).on("submit", ".pg-linha", function (ev) {
      ev.preventDefault();
      envia($(this), false);
    });

    function envia(f, confirmar) {
      if (f.data("gravando")) return;   // dois envios da mesma linha não registram duas vezes

      // A lista é de um dia. Se a data do topo mudou e a lista não foi remontada, a linha
      // gravaria com a data velha e o valor sugerido de outro dia.
      if ($.trim($("#dt").val()) !== DATA_LISTA) {
        retorno(f, "O dia do topo mudou, mas a lista ainda é de " + DATA_LISTA
          + ". Clique em \"atualizar lista\" antes de registrar.", "text-danger");
        return;
      }

      // serialize ANTES de travar: campo desabilitado não vai no envio
      var dados = f.serialize() + "&formato=json" + (confirmar ? "&confirmar_repetido=1" : "");
      f.data("gravando", true);
      trava(f, true);
      f.find(".pg-registrar").text("Registrando…");
      retorno(f, "", "");
      var inicio = Date.now(), gravou = false;

      // O COMPROVANTE ANEXADO (05/12/2026): o arquivo é lido aqui, pelo mesmo leitor do informe, e vai junto em base64.
      // Lido uma vez, fica na linha: o "Registrar mesmo assim" da pergunta do repetido manda o mesmo, sem ler de novo.
      var campo_arq = f.find(".pg-anexo")[0];
      var arquivo = (campo_arq && campo_arq.files && campo_arq.files.length) ? campo_arq.files[0] : null;
      var com_anexo = function (a) { manda("&anexo_tipo=" + encodeURIComponent(a.tipo) + "&anexo=" + encodeURIComponent(a.conteudo)); };
      if (!arquivo) manda("");
      else if (f.data("anexo")) com_anexo(f.data("anexo"));
      else window.leComprovante(arquivo, function (erro, a) {
        if (erro) {
          retorno(f, erro, "text-danger");
          f.data("gravando", false);
          trava(f, false);
          f.find(".pg-registrar").text("Registrar");
          soltaAnexo(f);
          return;
        }
        f.data("anexo", a);
        com_anexo(a);
      });

      function manda(extra) {
      $.ajax({ url: "conta_pagamentos.php", type: "POST", dataType: "json", data: dados + extra })
        .done(function (r) {
          if (r && r.repetido) { perguntaRepetido(f, r.mensagem); return; }
          if (!r || !r.ok) {
            retorno(f, (r && r.mensagem) || "Não registrado.", "text-danger");
            if (r && r.anexo) soltaAnexo(f);   // o arquivo que o servidor recusou sai da linha
            if (r && r.descricao) { abre_descricao(f, true); return; }   // a despesa da Rede pede o que foi pago
            if (ultimaAcao <= inicio) f.find(".pg-valor").focus();
            return;
          }
          gravou = true;
          var s = f.find(".pg-destino");
          if (lembravel(s)) { lembra(s.val()); aplicaDestino(s.val(), false); }
          marcaFeito(f, r);
          guardaSaldo(f, r);
          conta(1, r.valor);
          // A LINHA GRAVADA SAI DE VISTA E CONTINUA TRAVADA até um eventual Desfazer, e o
          // cursor não pode ficar num campo escondido dela: o que se digitasse ali viraria
          // um segundo pagamento para a mesma pessoa.
          if (f[0].contains(document.activeElement)) document.activeElement.blur();
          if (ultimaAcao <= inicio) proxima(f);
        })
        .fail(function () {
          // A resposta não chegou, e isso não quer dizer que nada foi gravado.
          retorno(f, "Não deu para confirmar o registro: a conexão caiu ou a sessão expirou. "
            + "Recarregue a página e confira o saldo desta pessoa antes de registrar de novo.", "text-danger");
        })
        .always(function () {
          f.data("gravando", false);
          if (!gravou) trava(f, false);   // a gravada só destrava no Desfazer
          f.find(".pg-registrar").text("Registrar");
        });
      }
    }

    // DESFAZER: só nos primeiros minutos, e o servidor confere de novo.
    $(document).on("click", ".pg-desfazer", function () {
      var b = $(this), f = b.closest(".pg-linha");
      if (b.prop("disabled")) return;
      b.prop("disabled", true).text("Desfazendo…");

      var dados = f.find("input[name=action], input[name=nuc_id], input[name=usr_id], input[name=dt]").serialize()
                + "&o_que=desfazer&formato=json&tra_id=" + encodeURIComponent(b.attr("data-tra"));

      $.ajax({ url: "conta_pagamentos.php", type: "POST", dataType: "json", data: dados })
        .done(function (r) {
          if (!r || !r.ok) {
            b.remove();
            f.find(".pg-retorno").append($("<span>").addClass("text-danger")
              .text(" " + ((r && r.mensagem) || "Não foi possível desfazer.")));
            return;
          }
          f.removeClass("pg-feito").attr("data-deve", r.deve ? "1" : "0");
          f.find(".pg-saldo").text(r.saldo_txt).toggleClass("text-danger", !!r.deve);
          f.find(".pg-saldo-hoje").text(r.saldo_hoje_txt || "")
           .toggleClass("text-danger", r.saldo_hoje !== null && r.saldo_hoje !== undefined && r.saldo_hoje < -0.005);
          trava(f, false);
          f.children(".pg-resumo").prop("hidden", false);
          abreFormulario(f, false);   // com os valores, para corrigir e registrar de novo
          retorno(f, "Pagamento desfeito: nada ficou registrado nesta linha.", "text-muted");
          guardaSaldo(f, r);
          conta(-1, -parseFloat(b.attr("data-valor")));
          f.find(".pg-valor").focus();
        })
        .fail(function () {
          b.prop("disabled", false).text("Desfazer");
          f.find(".pg-retorno").append($("<span>").addClass("text-danger")
            .text(" Não deu para confirmar. Recarregue a página e confira o saldo."));
        });
    });

    // ---- O BLOCO DOS PAGAMENTOS INFORMADOS ----
    // Cada aviso se aprova como uma linha se registra: um Enter no valor, ou o botão. O envio
    // padrão do formulário é Aprovar; por isso o campo do motivo da recusa não aceita Enter, e só o
    // clique em "Recusar informe" recusa. Tudo montado com .text(): nome e motivo são texto digitado.
    function retornoAviso(f, texto, classe) {
      f.find(".pa-retorno").attr("class", "pa-retorno " + (classe || "")).text(texto || "");
    }
    // O número do título acompanha o que se aprova, recusa e desfaz. O do menu e o da aba se
    // atualizam na próxima página.
    function contaBloco() {
      var n = $(".pa-linha").not(".pa-feito").length;
      $("#pa-contador .badge").text(n).toggle(n > 0);
    }
    function linhaDaLista(f) { return $("#cestante-" + f.attr("data-usr")).not(".pg-feito"); }

    $(document).on("keydown", ".pa-motivo", function (ev) {
      var oe = ev.originalEvent || {};
      if (oe.key === "Enter" || ev.which === 13) ev.preventDefault();
    });

    $(document).on("submit", ".pa-linha", function (ev) {
      ev.preventDefault();
      var f = $(this);
      // COM A RECUSA ABERTA, O ENVIO NÃO APROVA. Teclado de celular pode enviar o formulário sem um
      // Enter que o keydown acima consiga barrar, e o envio padrão aqui é Aprovar: aprovaria o que a
      // pessoa estava recusando. Para aprovar, fecha-se a recusa antes.
      if (!f.find(".pa-recusa").prop("hidden")) {
        retornoAviso(f, "A recusa está aberta: clique em \"Recusar informe\" para recusar, "
          + "ou em \"Não recusar\" para poder aprovar.", "text-warning");
        return;
      }
      aprova(f, false);
    });

    function aprova(f, confirmar) {
      if (f.data("gravando")) return;   // dois envios do mesmo aviso não aprovam duas vezes
      // o destino é pedido explicitamente: o aviso de antes do destino informado, ou com conta que saiu da lista, abre sem ele
      var destino = f.find(".pg-destino");
      if (!destino.val()) {
        retornoAviso(f, "Escolha para onde foi o dinheiro antes de aprovar.", "text-danger");
        destino.focus();
        return;
      }

      // serialize ANTES de travar: campo desabilitado não vai no envio
      var dados = f.serialize() + "&formato=json" + (confirmar ? "&confirmar_repetido=1" : "");
      f.data("gravando", true);
      trava(f, true);
      f.find(".pa-aprovar").text("Aprovando…");
      retornoAviso(f, "", "");
      var aprovou = false;

      $.ajax({ url: "conta_pagamentos.php", type: "POST", dataType: "json", data: dados })
        .done(function (r) {
          if (r && r.repetido) { perguntaAviso(f, r.mensagem); return; }
          if (!r || !r.ok) {
            retornoAviso(f, (r && r.mensagem) || "Não aprovado.", "text-danger");
            if (r && r.descricao) abre_descricao(f, true);   // a despesa da Rede pede o que foi pago
            return;
          }
          aprovou = true;
          var s = f.find(".pg-destino");
          // SÓ VIRA LEMBRADO O DESTINO QUE QUEM APROVA ESCOLHEU (05/12/2026): o que o cestante informou, e ninguém mudou,
          // não troca o padrão das linhas do Registrar — senão um Enter numa delas registraria na conta que o cestante
          // marcou para o pagamento dele.
          if (lembravel(s) && s.data("mexido")) { lembra(s.val()); aplicaDestino(s.val(), false); }
          marcaAprovado(f, r);
          if (f[0].contains(document.activeElement)) document.activeElement.blur();
        })
        .fail(function () {
          retornoAviso(f, "Não deu para confirmar a aprovação: a conexão caiu ou a sessão expirou. "
            + "Recarregue a página e confira antes de aprovar de novo.", "text-danger");
        })
        .always(function () {
          f.data("gravando", false);
          if (!aprovou) trava(f, false);   // o aprovado só destrava no Desfazer
          f.find(".pa-aprovar").text("Aprovar");
        });
    }

    // A pergunta do repetido fica na linha, como no Registrar, e o botão que confirma não é o
    // padrão do formulário: nenhum Enter o aperta.
    function perguntaAviso(f, msg) {
      var caixa = f.find(".pa-retorno").attr("class", "pa-retorno text-warning").empty();
      caixa.append(document.createTextNode(msg + " "));
      $("<button>").attr("type", "button").addClass("btn btn-warning btn-xs pa-repetido-sim")
        .text("Aprovar mesmo assim").appendTo(caixa);
      caixa.append(" ");
      $("<button>").attr("type", "button").addClass("btn btn-link btn-xs pa-repetido-nao")
        .text("Não aprovar").appendTo(caixa);
    }
    $(document).on("click", ".pa-repetido-sim", function () { aprova($(this).closest(".pa-linha"), true); });
    $(document).on("click", ".pa-repetido-nao", function () {
      var f = $(this).closest(".pa-linha");
      retornoAviso(f, "", "");
      f.find(".pg-valor").focus();
    });

    // APROVADO: a linha do aviso diz o que foi gravado, com o Desfazer. A linha da pessoa na lista
    // perde o valor sugerido — um Enter ali registraria de novo a dívida que o aviso acabou de
    // pagar — e ganha uma nota. O saldo da lista é o do dia do topo, e não muda.
    function marcaAprovado(f, r) {
      f.addClass("pa-feito");
      f.children(".pa-principal, .pa-info, .pa-detalhes, .pa-recusa").prop("hidden", true);
      var caixa = f.find(".pa-retorno").attr("class", "pa-retorno pg-confirmacao").empty();
      $("<i>").addClass("glyphicon glyphicon-ok text-success").attr("aria-hidden", "true").appendTo(caixa);
      caixa.append(" ");
      $("<strong>").text(f.find(".pa-nome a").first().text()).appendTo(caixa);
      caixa.append(document.createTextNode(": aprovado R$ " + r.valor_txt + " para " + r.destino_txt
        + ", em " + String(r.dt_txt).slice(0, 5) + ". "));
      var desfazer = $("<button>").attr("type", "button").addClass("btn btn-link btn-sm pa-desfazer")
        .attr("data-tra", r.tra_id).text("Desfazer");
      caixa.append(desfazer);
      setTimeout(function () { desfazer.remove(); }, Math.max(0, r.desfazer_em - 10) * 1000);

      var lf = linhaDaLista(f);
      guardaHoje(lf, r);
      if (lf.length) {
        lf.attr("data-sugerido", lf.find(".pg-valor").val());
        lf.find(".pg-valor").val("");
        retorno(lf, "pagamento informado aprovado no bloco acima", "text-success");
      }
      contaBloco();
    }

    // DESFAZER A APROVAÇÃO: o mesmo Desfazer do Registrar, no mesmo prazo. O servidor devolve o
    // aviso a esperar; aqui voltam a linha dele, o valor sugerido da lista e o número do título.
    $(document).on("click", ".pa-desfazer", function () {
      var b = $(this), f = b.closest(".pa-linha");
      if (b.prop("disabled")) return;
      b.prop("disabled", true).text("Desfazendo…");

      var dados = f.find("input[name=action], input[name=nuc_id], input[name=usr_id], input[name=dt]").serialize()
                + "&o_que=desfazer&formato=json&tra_id=" + encodeURIComponent(b.attr("data-tra"));

      $.ajax({ url: "conta_pagamentos.php", type: "POST", dataType: "json", data: dados })
        .done(function (r) {
          if (!r || !r.ok) {
            b.remove();
            f.find(".pa-retorno").append($("<span>").addClass("text-danger")
              .text(" " + ((r && r.mensagem) || "Não foi possível desfazer.")));
            return;
          }
          f.removeClass("pa-feito");
          trava(f, false);
          f.children(".pa-principal, .pa-info, .pa-detalhes").prop("hidden", false);
          retornoAviso(f, "Aprovação desfeita: o informe voltou a esperar, e nada ficou registrado.", "text-muted");
          var lf = linhaDaLista(f);
          guardaHoje(lf, r);
          if (lf.length && lf.attr("data-sugerido") !== undefined) {
            lf.find(".pg-valor").val(lf.attr("data-sugerido"));
            lf.removeAttr("data-sugerido");
            retorno(lf, "", "");
          }
          contaBloco();
          f.find(".pg-valor").focus();
        })
        .fail(function () {
          b.prop("disabled", false).text("Desfazer");
          f.find(".pa-retorno").append($("<span>").addClass("text-danger")
            .text(" Não deu para confirmar. Recarregue a página e confira."));
        });
    });

    // RECUSAR: o botão abre o motivo; só "Recusar informe" envia.
    $(document).on("click", ".pa-recusar", function () {
      var f = $(this).closest(".pa-linha");
      f.find(".pa-recusa").prop("hidden", false);
      f.find(".pa-motivo").focus();
    });
    $(document).on("click", ".pa-recusar-nao", function () {
      var f = $(this).closest(".pa-linha");
      f.find(".pa-recusa").prop("hidden", true);
      f.find(".pa-motivo").val("");
      retornoAviso(f, "", "");
    });
    $(document).on("click", ".pa-recusar-sim", function () {
      var f = $(this).closest(".pa-linha");
      if (f.data("gravando")) return;
      var dados = f.find("input[name=action], input[name=nuc_id], input[name=usr_id], input[name=dt], "
                + "input[name=pin_id], input[name=motivo]").serialize() + "&o_que=recusar&formato=json";
      f.data("gravando", true);
      trava(f, true);
      retornoAviso(f, "", "");
      var recusou = false;

      $.ajax({ url: "conta_pagamentos.php", type: "POST", dataType: "json", data: dados })
        .done(function (r) {
          if (!r || !r.ok) { retornoAviso(f, (r && r.mensagem) || "Não recusado.", "text-danger"); return; }
          recusou = true;
          f.addClass("pa-feito pa-recusado");
          f.children(".pa-principal, .pa-info, .pa-detalhes, .pa-recusa").prop("hidden", true);
          var caixa = f.find(".pa-retorno").attr("class", "pa-retorno text-muted").empty();
          $("<strong>").text(f.find(".pa-nome a").first().text()).appendTo(caixa);
          caixa.append(document.createTextNode(": informe recusado. Motivo: " + (r.motivo || "") + "."));
          contaBloco();
          if (f[0].contains(document.activeElement)) document.activeElement.blur();
        })
        .fail(function () {
          retornoAviso(f, "Não deu para confirmar a recusa: a conexão caiu ou a sessão expirou. "
            + "Recarregue a página e confira.", "text-danger");
        })
        .always(function () {
          f.data("gravando", false);
          if (!recusou) trava(f, false);
        });
    });
  });
</script>

<?php } ?>

<?php script_confirma_destino();   // a pergunta antes de enviar para a conta que se confunde (09/12/2026) ?>
<?php footer(); ?>
