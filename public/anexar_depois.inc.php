<?php
// ANEXAR O COMPROVANTE DEPOIS, NUMA DESPESA JÁ LANÇADA (09/12/2026, a pedido da coordenação). O clipe na linha de cada despesa da
// Rede (despesas_rede.php) e do núcleo (conta_nucleo.php). A foto ou o PDF espera no banco (comprovantes_de_lancamentos), e a
// passada da noite — que NÃO muda — o leva ao Drive e põe o link no campo comprovante, como faz com o lançamento novo.
//
// A REGRA, por linha, na ordem (o primeiro que valer decide) — acoes_de_anexo():
//   1. Drive desligado: nada.
//   2. Tipo que não é despesa nem despesa_rede, ou quem não pode (Finanças da Rede, na despesa da Rede; quem lança no caixa,
//      na despesa do núcleo): nada.
//   3. Link do Drive no histórico do lançamento: nada. O arquivo novo teria o mesmo nome do antigo, e o script do Drive
//      devolveria o link DO ANTIGO — a troca do que já está no Drive espera o nome com versão (fila do Drive, entrega 2).
//   4. Link no campo comprovante: nada ("já tem comprovante").
//   5. Cópia esperando que já tentou ir ao Drive: nada — ela pode ter chegado lá, e cairia no mesmo problema do nome.
//   6. Cópia esperando, com 0 tentativas, fora do prazo de edição: nada.
//   6a. Cópia esperando durante a passada da madrugada (PASSADA_JANELA_INICIO a PASSADA_JANELA_FIM), ou registrada antes do
//      fim da última janela: nada. A passada lê a cópia, sobe o arquivo e só DEPOIS trava a linha para pôr o link e apagar
//      a cópia; uma troca no meio deixaria no Drive, e no link, o arquivo antigo. E uma passada que morreu depois de subir
//      deixa a cópia com 0 tentativas — por isso conta a madrugada, e não só as tentativas (revisão final, 09/12/2026).
//   7. Cópia esperando, com 0 tentativas, no prazo, que ainda não passou por uma madrugada: 'trocar'.
//   8. O resto: 'anexar' — sem prazo, porque anexar o recibo não mexe em dinheiro.
// Texto solto no campo ("recibo na pasta") não conta como anexo: o arquivo o substitui, e o texto fica no histórico.
//
// Todo anexo deixa no histórico a ação 'anexado' — quem, quando e o retrato do antes —, que não vira a marca de "corrigido".
// Spec: docs/superpowers/specs/2026-12-09-anexar-depois-design.md
require_once __DIR__ . "/financeiro.inc.php";
require_once __DIR__ . "/comprovante.inc.php";

// A JANELA DA PASSADA DA MADRUGADA, no relógio do banco (o mesmo do servidor). A Locaweb só agenda o cron entre 02:00 e
// 03:00 (hoje, 02:01 e 02:30); a hora a mais é folga para a passada que demora.
if (!defined('PASSADA_JANELA_INICIO')) define('PASSADA_JANELA_INICIO', '02:00:00');
if (!defined('PASSADA_JANELA_FIM'))    define('PASSADA_JANELA_FIM', '04:00:00');


// O QUE CADA LANÇAMENTO PODE, numa consulta para a página inteira: a tela mostra o clipe por ela, e anexa_depois() confere de
// novo por ela, no POST. O histórico só conta quando é POSTERIOR ao registro do lançamento — a mesma guarda de
// ids_corrigidos(): depois de um reinício do MySQL 5.6, um id apagado pode renascer noutro lançamento.
//
// CONTRATO: array((int)tra_id => array('acao' => 'anexar'|'trocar'|null, 'motivo' => string|null (com acao null), 'texto' =>
// o texto de hoje do campo comprovante, aparado)), um item por lançamento achado — id que não é inteiro positivo, ou que não
// existe, fica de fora; null quando a consulta não roda. $hoje ('Y-m-d'), $ligado e $agora ('Y-m-d H:i:s') existem para os
// testes: null pergunta ao relógio, a comprovantes_ligados() e ao NOW() do banco.
function acoes_de_anexo($tra_ids, $hoje = null, $ligado = null, $agora = null)
{
	if (!is_array($tra_ids)) return array();
	$ids = array();
	foreach ($tra_ids as $t)
	{
		$i = id_informado($t);
		if ($i) $ids[(int)$i] = true;
	}
	if (!$ids) return array();
	if ($ligado === null) $ligado = comprovantes_ligados();

	$sql = "SELECT t.tra_id, t.tra_tipo, t.tra_dt, t.tra_comprovante, ";
	$sql.= "(SELECT co.con_nuc FROM lancamentos l JOIN contas co ON co.con_id = l.lan_con AND co.con_tipo = 'nucleo' ";
	$sql.= "WHERE l.lan_tra = t.tra_id LIMIT 1) AS nuc, ";
	$sql.= "(SELECT c.cdl_tentativas FROM comprovantes_de_lancamentos c WHERE c.cdl_tra = t.tra_id) AS copia, ";
	$sql.= "(SELECT c.cdl_dt_registro FROM comprovantes_de_lancamentos c WHERE c.cdl_tra = t.tra_id) AS copia_dt, NOW() AS agora_bd, ";
	$sql.= "EXISTS(SELECT 1 FROM transacoes_historico h WHERE h.trh_tra = t.tra_id AND h.trh_dt >= t.tra_dt_registro ";
	$sql.= "AND h.trh_antes LIKE '%drive.google.com%') AS teve_drive ";
	$sql.= "FROM transacoes t WHERE t.tra_id IN (" . implode(',', array_keys($ids)) . ")";
	$res = executa_sql($sql);
	if (!$res) return null;

	$saida = array();
	$janela = null;   // calculada uma vez, com o relógio do banco (ou o $agora dos testes)
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		if ($janela === null)
		{
			$t_agora = strtotime($agora !== null ? (string)$agora : (string)$r['agora_bd']);
			$hora    = date('H:i:s', $t_agora);
			$janela  = array(
				'dentro'     => ($hora >= PASSADA_JANELA_INICIO && $hora < PASSADA_JANELA_FIM),
				// o fim da última janela: hoje, se já passou da hora; senão, ontem
				'fim_ultima' => strtotime(date('Y-m-d', $t_agora) . ' ' . PASSADA_JANELA_FIM . ($hora < PASSADA_JANELA_FIM ? ' -1 day' : '')),
			);
		}
		$tra   = (int)$r['tra_id'];
		$texto = trim((string)$r['tra_comprovante']);
		$tipo  = (string)$r['tra_tipo'];
		$nao   = array('acao' => null, 'motivo' => null, 'texto' => $texto);

		if (!$ligado) { $saida[$tra] = array('motivo' => 'O envio de comprovantes ao Drive está desligado.') + $nao; continue; }

		if ($tipo === 'despesa_rede')
			$pode = financas_da_rede_na_sessao();
		else if ($tipo === 'despesa')
			$pode = ($r['nuc'] !== null && pode_lancar_no_caixa((int)$r['nuc']));
		else
			$pode = false;
		if (!$pode) { $saida[$tra] = array('motivo' => 'Você não pode anexar comprovante nesta despesa.') + $nao; continue; }

		if ((int)$r['teve_drive'])
			{ $saida[$tra] = array('motivo' => 'Esta despesa já teve um arquivo no Drive, que ainda não se troca por aqui.') + $nao; continue; }
		if (comprovante_como_link($texto) !== '')
			{ $saida[$tra] = array('motivo' => 'Esta despesa já tem comprovante.') + $nao; continue; }

		if ($r['copia'] !== null)
		{
			if ((int)$r['copia'] > 0)
				{ $saida[$tra] = array('motivo' => 'O arquivo anexado já tentou ir ao Drive e não se troca mais por aqui.') + $nao; continue; }
			$editavel = ($tipo === 'despesa_rede') ? despesa_da_rede_editavel($r['tra_dt'], $hoje)
			                                       : despesa_do_nucleo_editavel($r['tra_dt'], $hoje);
			if (!$editavel)
				{ $saida[$tra] = array('motivo' => 'Fora do prazo de edição, o arquivo que espera a noite não se troca.') + $nao; continue; }
			if ($janela['dentro'])
				{ $saida[$tra] = array('motivo' => 'Durante a passada da madrugada (das 02:00 às 04:00), o arquivo que espera não se troca.') + $nao; continue; }
			if (strtotime((string)$r['copia_dt']) < $janela['fim_ultima'])
				{ $saida[$tra] = array('motivo' => 'O arquivo anexado já passou por uma madrugada e pode estar no Drive; não se troca mais por aqui.') + $nao; continue; }
			$saida[$tra] = array('acao' => 'trocar') + $nao;
			continue;
		}

		$saida[$tra] = array('acao' => 'anexar') + $nao;
	}

	return $saida;
}


// ANEXA O COMPROVANTE DEPOIS, ou troca o arquivo que espera a noite — numa transação, ou nada. Dentro da transação, a linha do
// lançamento é travada (SELECT … FOR UPDATE) ANTES de conferir a regra: a volta do link (grava_envio_do_lancamento()) também
// trava, e assim a troca não se cruza com o momento em que a passada põe o link e apaga a cópia. A trava NÃO cobre um envio
// já em curso — a passada lê a cópia e sobe o arquivo antes de travar —, e é por isso que a regra (6a) não deixa trocar a
// cópia durante a madrugada nem a que já passou por uma. Sobra uma passada rodada à mão durante o dia, que não existe na
// rotina. Na transação de outro (a suíte), um SAVEPOINT faz o papel do rollback, como em lanca_com_comprovante().
//   'anexar': o 'anexado' no histórico, o campo comprovante zerado se tinha texto, e a cópia — na base 'rede' (despesa da Rede)
//             ou em 'nucleos', com o núcleo da perna de caixa (despesa do núcleo);
//   'trocar': o 'anexado' no histórico, e a cópia que espera (com 0 tentativas) com o arquivo novo e a hora nova.
// $anexo é o que anexo_do_post() devolveu: null quando não veio arquivo; o retorno de comprovante_do_envio() quando veio.
//
// CONTRATO: array('ok' => bool, 'mensagem' => string) — a mensagem é a da tela, de sucesso ou da recusa; com ok false, nada
// fica gravado.
function anexa_depois($tra_id, $anexo, $hoje = null, $ligado = null, $agora = null)
{
	$saida = function ($ok, $mensagem) { return array('ok' => (bool)$ok, 'mensagem' => (string)$mensagem); };
	$falhou = 'Não foi possível anexar o comprovante.';

	if ($anexo === null) return $saida(false, 'Escolha a foto ou o PDF do comprovante.');
	if (!is_array($anexo) || empty($anexo['ok']))
		return $saida(false, (is_array($anexo) && isset($anexo['erro']) && is_string($anexo['erro']) && $anexo['erro'] !== '')
		                     ? $anexo['erro'] : $falhou);
	if (!isset($anexo['tipo'], $anexo['bytes']) || !is_string($anexo['tipo']) || !is_string($anexo['bytes'])) return $saida(false, $falhou);
	$tra = id_informado($tra_id);
	if (!$tra) return $saida(false, 'Despesa não encontrada.');
	$tra = (int)$tra;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }
	else if (executa_sql("SAVEPOINT anexa_depois") !== true) return $saida(false, $falhou);

	$desfaz = function () use ($nossa) {
		global $conn_link, $financeiro_em_transacao;
		if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
		else executa_sql("ROLLBACK TO SAVEPOINT anexa_depois");
	};
	$confirma = function () use ($nossa) {
		global $conn_link, $financeiro_em_transacao;
		if ($nossa)
		{
			$ok = mysqli_commit($conn_link);
			if (!$ok) mysqli_rollback($conn_link);
			$financeiro_em_transacao = false;
			return (bool)$ok;
		}
		$ok = executa_sql("RELEASE SAVEPOINT anexa_depois") === true;
		if (!$ok) executa_sql("ROLLBACK TO SAVEPOINT anexa_depois");
		return $ok;
	};

	// a trava, antes da regra
	$res = executa_sql("SELECT tra_id FROM transacoes WHERE tra_id = " . prep_para_bd($tra) . " FOR UPDATE");
	if (!$res) { $desfaz(); return $saida(false, $falhou); }
	if (!mysqli_fetch_array($res, MYSQLI_NUM)) { $desfaz(); return $saida(false, 'Despesa não encontrada.'); }

	$acoes = acoes_de_anexo(array($tra), $hoje, $ligado, $agora);
	if ($acoes === null) { $desfaz(); return $saida(false, $falhou); }
	if (!isset($acoes[$tra])) { $desfaz(); return $saida(false, 'Despesa não encontrada.'); }
	$a = $acoes[$tra];
	if ($a['acao'] === null) { $desfaz(); return $saida(false, (string)$a['motivo']); }

	$retrato = retrato_da_transacao($tra);
	$ok = ($retrato !== null)
	   && grava_historico($tra, 'anexado', $retrato, ($a['acao'] === 'trocar') ? 'arquivo do comprovante trocado' : 'comprovante anexado depois');

	if ($ok && $a['acao'] === 'anexar')
	{
		if ($a['texto'] !== '')
			$ok = executa_sql("UPDATE transacoes SET tra_comprovante = NULL WHERE tra_id = " . prep_para_bd($tra)) === true;
		if ($ok && (string)$retrato['transacao']['tra_tipo'] === 'despesa_rede')
			$ok = guarda_comprovante_do_lancamento($tra, 'rede', null, $anexo);
		else if ($ok)
		{
			$rn = executa_sql("SELECT co.con_nuc FROM lancamentos l JOIN contas co ON co.con_id = l.lan_con AND co.con_tipo = 'nucleo' "
			                . "WHERE l.lan_tra = " . prep_para_bd($tra) . " LIMIT 1");
			$xn = $rn ? mysqli_fetch_array($rn, MYSQLI_NUM) : null;
			$ok = $xn && guarda_comprovante_do_lancamento($tra, 'nucleos', (int)$xn[0], $anexo);
		}
	}
	else if ($ok)   // 'trocar'
	{
		$sql = "UPDATE comprovantes_de_lancamentos SET cdl_tipo = " . prep_para_bd($anexo['tipo']) . ", ";
		$sql.= "cdl_bytes = " . prep_para_bd(strlen($anexo['bytes'])) . ", cdl_conteudo = _binary" . prep_para_bd($anexo['bytes']) . ", ";
		$sql.= "cdl_dt_registro = NOW(), cdl_erro = NULL WHERE cdl_tra = " . prep_para_bd($tra) . " AND cdl_tentativas = 0";
		$ok = executa_sql($sql) === true && registros_afetados() === 1;
	}

	if (!$ok) { $desfaz(); return $saida(false, $falhou); }
	if (!$confirma()) return $saida(false, $falhou);

	return $saida(true, ($a['acao'] === 'trocar') ? 'Arquivo trocado. O novo vai ao Drive esta noite.'
	                                               : 'Comprovante anexado. Vai ao Drive esta noite.');
}
