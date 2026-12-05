<?php
// TAXA DO NÚCLEO: o acréscimo que cada núcleo põe sobre a taxa da chamada.
//
// A Rede cobra a anuidade (chamada de Associação) e a taxa da chamada, um percentual sobre
// o pedido de quem é associado. Cada núcleo pode somar a ela um acréscimo próprio, inteiro,
// de 0 a 10%, para fechar o próprio equilíbrio: chamada de 5% num núcleo com +2% cobra 7%
// dos associados daquele núcleo. Desenho em docs/superpowers/specs/2026-11-28-taxa-do-nucleo-design.md.
//
// A REGRA MORA AQUI, E SÓ AQUI. Débito, equilíbrio, resultado da Rede, Conferência em R$ e
// as telas do pedido e dos relatórios chamam estas funções em vez de refazer a conta. Duas
// contas para o mesmo dinheiro divergem no primeiro centavo, e o núcleo cobra pelo
// relatório o que o débito diz outra coisa.
//
// DE QUE ACRÉSCIMO É UM PEDIDO: do núcleo do pedido (ped_nuc), no momento em que a chamada
// ABRIU para pedidos (cha_dt_min). Quem pediu viu uma taxa; a mudança registrada depois vale
// para as chamadas que abrirem depois. O histórico (nucleotaxas) nunca se edita: vale a
// linha de maior vigência até a abertura, e no empate a registrada por último.
//
// Este arquivo não depende do módulo financeiro nem do papel Beta Tester: a taxa do núcleo
// vale para todos desde o primeiro dia, e as telas antigas o carregam direto.


// Os valores em reais de uma taxa sobre uma base. A taxa INTEIRA arredonda uma vez — é o
// que o cestante paga, e "7%" tem de ser 7% no centavo. A parte da Rede é a conta de hoje,
// e a do núcleo é a diferença: assim a Rede não perde nem ganha um centavo quando um núcleo
// põe acréscimo. Arredondar não inverte a ordem de dois valores, então a diferença nunca é
// negativa.
//
// Exemplo: R$ 1,30 a 5% + 2% dá 0,09 no total, 0,07 da Rede e 0,02 do núcleo. Arredondar as
// partes separadas daria 0,07 + 0,03 = 0,10, um centavo acima de 7%.
function valores_da_taxa($valor, $taxas)
{
	$v = round((float)$valor, 2);
	$r = (float)$taxas['rede'];
	$n = (float)$taxas['nucleo'];

	$total = round($v * ($r + $n), 2);
	$rede  = round($v * $r, 2);

	return array('rede' => $rede, 'nucleo' => round($total - $rede, 2), 'total' => $total);
}


// A linha do histórico em vigor num momento: a de maior vigência até ele, e no empate a de
// maior id (a registrada por último — é assim que se desfaz uma mudança agendada). As datas
// vêm no formato do banco, 'Y-m-d H:i:s', que se compara como texto.
//
// CONTRATO: a linha (array), ou null quando nenhuma começou até o momento.
function linha_em_vigor($linhas, $momento)
{
	$momento   = (string)$momento;
	$escolhida = null;

	foreach ($linhas as $l)
	{
		$vig = (string)$l['vigencia'];
		if (strcmp($vig, $momento) > 0) continue;

		if ($escolhida === null) { $escolhida = $l; continue; }

		$cmp = strcmp($vig, (string)$escolhida['vigencia']);
		if ($cmp > 0 || ($cmp === 0 && (int)$l['id'] > (int)$escolhida['id']))
			$escolhida = $l;
	}

	return $escolhida;
}


// O histórico inteiro, por núcleo. A tabela é pequena — uma linha por mudança de cada
// núcleo —, então quem soma muitos pedidos lê uma vez e resolve cada par (chamada, núcleo)
// em memória, sem uma consulta por linha de pedidoprodutos.
//
// CONTRATO: array(nuc_id => lista de linhas em vigência e id crescentes); tabela vazia
// devolve array(). Consulta recusada devolve null — e quem chama mostra erro, nunca zero:
// "nenhum acréscimo" seria cobrar a menos sem avisar ninguém.
function historico_de_taxas_dos_nucleos()
{
	$sql = "SELECT nuctx_id, nuctx_nuc, nuctx_vigencia, nuctx_percentual FROM nucleotaxas ";
	$sql.= "ORDER BY nuctx_nuc, nuctx_vigencia, nuctx_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$historico = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$historico[(int)$r['nuctx_nuc']][] = array(
			'id'         => (int)$r['nuctx_id'],
			'vigencia'   => (string)$r['nuctx_vigencia'],
			'percentual' => (float)$r['nuctx_percentual'],
		);

	return $historico;
}


// O acréscimo de um núcleo num momento, como fração (0.02 = 2%). Sem linha, 0.
function taxa_no_historico($historico, $nuc_id, $momento)
{
	$k = (int)$nuc_id;
	if (!isset($historico[$k])) return 0.0;

	$l = linha_em_vigor($historico[$k], $momento);
	return ($l === null) ? 0.0 : (float)$l['percentual'];
}


// As duas frações que valem para um pedido: a da chamada e a do núcleo.
//
// $cha traz cha_taxa_percentual, cha_aplica_taxa_nucleo e cha_dt_min. $associado é o
// ped_usr_associado CRU: não associado quando vira '0' ou '' — cobre 0, false e null, que
// em PHP 8 não são iguais a '0' por ==. Quem não é associado paga o preço com margem e
// nenhuma das duas taxas. Chamada que não aplica o acréscimo (Associação, Campanha) fica só
// com a taxa dela.
function taxas_do_pedido($cha, $nuc_id, $associado, $historico)
{
	$a = (string)$associado;
	if ($a === '0' || $a === '') return array('rede' => 0.0, 'nucleo' => 0.0);

	$nucleo = ((string)$cha['cha_aplica_taxa_nucleo'] === '1')
	        ? taxa_no_historico($historico, $nuc_id, (string)$cha['cha_dt_min'])
	        : 0.0;

	return array('rede' => (float)$cha['cha_taxa_percentual'], 'nucleo' => $nucleo);
}


// A fração como percentual inteiro, para a tela: 0.07 vira 7. O acréscimo é inteiro e a
// taxa da chamada também, então o arredondamento só tira o ruído do ponto flutuante.
function percentual_inteiro($fracao)
{
	return (int)round((float)$fracao * 100);
}


// Quem pode definir — e ver — o acréscimo de um núcleo.
//
// SEM BETA TESTER desde o primeiro dia: quando as checagens do módulo financeiro ainda começavam
// pelo Beta (até 05/12/2026, quando a Rede saiu dele), esta não podia, porque a taxa do núcleo
// vale para todos. Administrador e Responsável Finanças alcançam qualquer núcleo; quem é
// Responsável Finanças do Núcleo, só o da própria sessão. Responsável por Núcleo e Responsável
// Entrega não definem: a taxa é dinheiro do núcleo, e fica com quem cuida dele.
//
// Falha fechada sozinha: sem usuário na sessão, ou nuc_id que não é inteiro positivo, é não.
function pode_definir_taxa_do_nucleo($nuc_id)
{
	if (empty($_SESSION['usr.id'])) return false;
	if (!is_string($nuc_id) && !is_int($nuc_id)) return false;
	if (!ctype_digit((string)$nuc_id) || (int)$nuc_id <= 0) return false;

	if (!empty($_SESSION[PAP_ADM]) || !empty($_SESSION[PAP_RESP_FINANCAS])) return true;

	$nuc_fin = nucleo_das_financas_da_sessao();   // 0 quando a sessão não cuida de núcleo nenhum
	return $nuc_fin > 0 && $nuc_fin === (int)$nuc_id;
}


// Registra uma mudança no acréscimo do núcleo.
//
// $percentual é o texto digitado: inteiro de 0 a 10, com ou sem espaço e zero à esquerda.
// "2,0" e "1.5" são recusados — fração não existe nesta taxa. $inicio é 'agora' ou um dia
// 'Y-m-d' a partir de amanhã. Hoje com data seria a meia-noite de hoje, e pegaria a chamada
// que abriu de manhã; para hoje existe "agora". O relógio é sempre o do banco, o mesmo que
// cestante.php usa para saber se a chamada ainda está aberta.
//
// CONTRATO: o id da linha gravada (int), a mensagem de recusa (string) para a tela mostrar,
// ou null quando o banco recusa — e aí a tela diz que não gravou.
function registra_taxa_do_nucleo($nuc_id, $percentual, $inicio)
{
	if (!pode_definir_taxa_do_nucleo($nuc_id)) return "Sem permissão para mudar a taxa deste núcleo.";

	$res = executa_sql("SELECT nuc_archive FROM nucleos WHERE nuc_id = " . prep_para_bd((int)$nuc_id));
	if (!$res) return null;
	$nuc = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$nuc) return "Núcleo não encontrado.";
	if ((int)$nuc['nuc_archive'] !== 0) return "Este núcleo está arquivado.";

	$p = (is_string($percentual) || is_int($percentual)) ? trim((string)$percentual) : '';
	if (!preg_match('/^[0-9]{1,2}$/', $p) || (int)$p > 10)
		return "A taxa do núcleo vai de 0% a 10%, em números inteiros.";

	$msg_data = "Escolha agora, ou um dia a partir de amanhã: a taxa só vale para chamadas que ainda vão abrir.";
	if ($inicio === 'agora')
		$vigencia = "NOW()";
	else
	{
		if (!is_string($inicio) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $inicio, $m)
		    || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))
			return $msg_data;

		$res = executa_sql("SELECT (" . prep_para_bd($inicio) . " > CURDATE()) futuro");
		if (!$res) return null;
		$r = mysqli_fetch_array($res, MYSQLI_ASSOC);
		if (!$r || (int)$r['futuro'] !== 1) return $msg_data;

		$vigencia = prep_para_bd($inicio . " 00:00:00");
	}

	$sql = "INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro) VALUES (";
	$sql.= prep_para_bd((int)$nuc_id) . ", " . prep_para_bd(sprintf('%.2f', (int)$p / 100)) . ", ";
	$sql.= $vigencia . ", " . prep_para_bd((int)$_SESSION['usr.id']) . ", NOW())";

	if (executa_sql($sql) !== true) return null;
	return (int)id_inserido();
}


// O retrato do acréscimo de um núcleo, para a tela: o que vale agora, o que está agendado e
// o histórico inteiro, com quem registrou cada mudança.
//
// 'agendadas' traz, para cada vigência futura, só a linha que vai valer (a de maior id):
// uma mudança desfeita por outra com a mesma data não aparece como duas. 'historico' traz
// todas, da mais nova para a mais velha, porque é a lista que se audita.
//
// CONTRATO: array, ou null quando alguma consulta não roda.
function situacao_da_taxa_do_nucleo($nuc_id)
{
	$res = executa_sql("SELECT NOW() agora");
	if (!$res) return null;
	$r = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$r) return null;
	$agora = (string)$r['agora'];

	$sql = "SELECT t.nuctx_id, t.nuctx_vigencia, t.nuctx_percentual, t.nuctx_dt_registro, u.usr_nome_curto ";
	$sql.= "FROM nucleotaxas t LEFT JOIN usuarios u ON u.usr_id = t.nuctx_usr ";
	$sql.= "WHERE t.nuctx_nuc = " . prep_para_bd((int)$nuc_id) . " ";
	$sql.= "ORDER BY t.nuctx_vigencia, t.nuctx_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$linhas = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$linhas[] = array(
			'id'             => (int)$r['nuctx_id'],
			'vigencia'       => (string)$r['nuctx_vigencia'],
			'percentual'     => (float)$r['nuctx_percentual'],
			'usr_nome_curto' => (string)$r['usr_nome_curto'],
			'dt_registro'    => (string)$r['nuctx_dt_registro'],
		);

	// As linhas vêm em vigência e id crescentes: a chave por vigência guarda a ordem das datas,
	// e a última linha de cada data — a de maior id — fica no lugar.
	$futuras = array();
	foreach ($linhas as $l)
		if (strcmp($l['vigencia'], $agora) > 0) $futuras[$l['vigencia']] = $l;

	return array(
		'agora'     => $agora,
		'em_vigor'  => linha_em_vigor($linhas, $agora),
		'agendadas' => array_values($futuras),
		'historico' => array_reverse($linhas),
	);
}


// O texto da taxa para o cabeçalho de um relatório do núcleo, que tem uma coluna de taxa só.
// Sem acréscimo é o texto de hoje; com acréscimo, o total e de onde ele vem.
function rotulo_da_taxa($taxas)
{
	$r = percentual_inteiro($taxas['rede']);
	$n = percentual_inteiro($taxas['nucleo']);

	if ($n === 0) return "taxa de " . $r . "% para associado";

	return "taxa de " . ($r + $n) . "% para associado (" . $r . "% da Rede + " . $n . "% do núcleo)";
}


// As linhas de taxa que o pedido do cestante imprime, sobre uma base.
//
// Sem acréscimo, uma linha com o texto de hoje. Com acréscimo, duas — a da Rede e a do
// núcleo —, mesmo quando a do núcleo arredonda para 0,00: quem lê vê que o acréscimo existe
// e que, naquele pedido, não deu um centavo. Quem decide é a FRAÇÃO, não o valor.
//
// CONTRATO: lista de array('texto' => string, 'valor' => float).
function linhas_da_taxa($valor, $taxas)
{
	$v = valores_da_taxa($valor, $taxas);
	$r = percentual_inteiro($taxas['rede']);
	$n = percentual_inteiro($taxas['nucleo']);

	if ($n === 0)
		return array(array('texto' => "taxa de " . $r . "% para associado", 'valor' => $v['rede']));

	return array(
		array('texto' => "taxa da Rede de " . $r . "% para associado",  'valor' => $v['rede']),
		array('texto' => "taxa do núcleo de " . $n . "% para associado", 'valor' => $v['nucleo']),
	);
}
