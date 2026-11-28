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
