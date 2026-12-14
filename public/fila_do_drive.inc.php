<?php
// A FILA DO DRIVE (09/12/2026): as cópias de comprovante guardadas no banco até a passada da madrugada levá-las ao
// Drive, para a página de Administração (comprovantes_drive.php). Só lê.
//
// São duas tabelas de cópias: comprovantes_temporarios (a do cestante, presa ao aviso) e comprovantes_de_lancamentos (a
// do lançamento do núcleo ou da Rede). Cada cópia cai em exatamente um grupo — esperando o Drive, esperando a aprovação
// do núcleo, ou fora da regra —, e nenhuma some da página. O conteúdo dos arquivos nunca é lido aqui: numa noite de
// Secos a fila pode ter centenas de cópias de até 2 MB.
//
// ESTA ENTREGA NÃO TOCA NOS ARQUIVOS DA PASSADA (comprovante.inc.php, financeiro.inc.php, cron_comprovantes.php). Por
// isso o "o que foi" do lançamento e a regra de atraso estão aqui em segunda cópia, de poucas linhas, com as mesmas
// listas de rótulos e os mesmos limites: nome_do_comprovante_do_lancamento() dá nome ao primeiro anexo real de núcleo ou
// da Rede, e não muda antes de esse arquivo ser conferido no Drive. A entrega 2 junta tudo numa função só.
// Spec: docs/superpowers/specs/2026-12-09-fila-do-drive-design.md
require_once __DIR__ . "/financeiro.inc.php";
require_once __DIR__ . "/comprovante.inc.php";


// O "O QUE FOI" DE UM LANÇAMENTO, como no nome do arquivo no Drive (nome_do_comprovante_do_lancamento()): o rótulo — a
// categoria da despesa do núcleo, a área da despesa da Rede, ou o texto padrão do tipo — e um detalhe: o produtor, o
// favorecido, ou a descrição que não só repete o rótulo. Sem a limpeza de barras e sem o corte a 150 caracteres do Drive:
// a página escapa o texto e não tem limite.
//
// CONTRATO: array('rotulo' => string, 'detalhe' => string), com detalhe '' quando não há. $l traz 'tra_tipo',
// 'categoria', 'favorecido', 'historico' e 'produtor', como um item de comprovantes_de_lancamentos_a_enviar().
function o_que_foi_do_lancamento($l)
{
	$texto = function ($t) {
		if (!is_string($t) && !is_int($t)) return '';
		$t = (string)$t;
		if (!mb_check_encoding($t, 'UTF-8')) return '';
		return trim(preg_replace('/\s+/u', ' ', $t));
	};
	$tipo = (isset($l['tra_tipo']) && is_string($l['tra_tipo'])) ? $l['tra_tipo'] : '';
	$cat  = (isset($l['categoria']) && is_string($l['categoria'])) ? $l['categoria'] : '';

	if ($tipo === 'despesa')
		{ $cats = categorias_de_despesa(); $rotulo = isset($cats[$cat]) ? $cats[$cat] : 'despesa'; }
	else if ($tipo === 'despesa_rede')
		{ $cats = categorias_de_despesa_da_rede(); $rotulo = isset($cats[$cat]) ? $cats[$cat] : 'despesa da Rede'; }
	else
		{ $rots = rotulos_padrao_do_caixa(); $rotulo = isset($rots[$tipo]) ? $rots[$tipo] : $tipo; }
	$rotulo = $texto($rotulo);
	if ($rotulo === '') $rotulo = 'lançamento';

	$detalhe = '';
	foreach (array('produtor', 'favorecido') as $chave)
		if ($detalhe === '' && isset($l[$chave])) $detalhe = $texto($l[$chave]);
	$hist = isset($l['historico']) ? $texto($l['historico']) : '';
	if ($detalhe === '' && $hist !== '' && mb_strtolower($hist, 'UTF-8') !== mb_strtolower($rotulo, 'UTF-8')
	    && !historico_so_repete_o_rotulo($tipo, $hist, $rotulo)) $detalhe = $hist;

	return array('rotulo' => $rotulo, 'detalhe' => $detalhe);
}


// A FILA, lida das duas tabelas de cópias, cada cópia num grupo só:
//   - de cestante, com aviso 'aprovado' e sem link: esperando o Drive, na pasta 'cestantes';
//   - de cestante, com aviso 'aguardando': esperando a aprovação do núcleo, contada por núcleo (o de hoje do cestante);
//   - de lançamento: esperando o Drive, na pasta da base ('nucleos' ou 'rede') — inclusive a do lançamento que já tem
//     texto no campo comprovante, que falha toda noite com o link no erro: é aqui que ela aparece;
//   - o resto — sem aviso, aviso recusado, cancelado, aprovado que já tem link, lançamento que não existe — é "fora da
//     regra": não devia existir (recusar, cancelar e gravar o link apagam a cópia; excluir o lançamento a leva junto), e por
//     isso aparece em vermelho, em vez de sumir.
// Sem o filtro de MINUTOS_PARA_DESFAZER: o recém-aprovado e o recém-registrado já aparecem, e vão na próxima passada.
// Atrasado é a regra dos avisos das telas (envios_atrasados(), lancamentos_com_envio_atrasado()): 2 tentativas ou mais, ou
// espera de mais de DIAS_PARA_O_ENVIO dias, no relógio do banco, como lá.
//
// CONTRATO: array('esperando' => lista de array('origem' => 'cestante'|'lancamento', 'id' => int (aviso ou lançamento),
// 'pasta' => 'cestantes'|'nucleos'|'rede', 'nucleo' => string|null, 'quem' => string, 'anexado_pelo_nucleo' => bool,
// 'valor' => float, 'pago_em' => 'Y-m-d', 'desde' => 'Y-m-d H:i:s', 'tentativas' => int, 'erro' => string|null,
// 'atrasado' => bool), da espera mais antiga para a mais nova, empate pelo id; 'aprovacao' => lista de array('nucleo' =>
// string|null, 'n' => int, 'desde' => 'Y-m-d H:i:s' (o aviso mais antigo)), o mais antigo primeiro; 'fora' => lista de
// array('origem', 'id', 'motivo' => string)). null quando uma das consultas não roda — nunca uma fila vazia.
function fila_do_drive()
{
	$dias = (int)DIAS_PARA_O_ENVIO;

	$sql = "SELECT c.cpt_pin, p.pin_id, p.pin_situacao, p.pin_origem, p.pin_drive, p.pin_drive_tentativas, p.pin_drive_erro, ";
	$sql.= "p.pin_dt_decisao, p.pin_dt_registro, p.pin_dt, p.pin_valor, u.usr_nome_completo, u.usr_nome_curto, n.nuc_nome_curto, ";
	$sql.= "DATE(t.tra_dt) AS tra_dia, ";
	$sql.= "(SELECT ABS(l.lan_valor) FROM lancamentos l JOIN contas co ON co.con_id = l.lan_con AND co.con_tipo = 'cestante' ";
	$sql.= "WHERE l.lan_tra = p.pin_tra LIMIT 1) AS valor_pago, ";
	$sql.= "(p.pin_drive_tentativas >= 2 OR p.pin_dt_decisao < NOW() - INTERVAL " . $dias . " DAY) AS atrasado ";
	$sql.= "FROM comprovantes_temporarios c LEFT JOIN pagamentos_informados p ON p.pin_id = c.cpt_pin ";
	$sql.= "LEFT JOIN usuarios u ON u.usr_id = p.pin_usr LEFT JOIN nucleos n ON n.nuc_id = u.usr_nuc ";
	$sql.= "LEFT JOIN transacoes t ON t.tra_id = p.pin_tra";
	$res = executa_sql($sql);
	if (!$res) return null;
	$cestantes = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC)) $cestantes[] = $r;

	$sql = "SELECT c.cdl_tra, c.cdl_base, c.cdl_tentativas, c.cdl_erro, c.cdl_dt_registro, t.tra_id, DATE(t.tra_dt) AS tra_dia, ";
	$sql.= "t.tra_tipo, t.tra_categoria, t.tra_favorecido, t.tra_historico, n.nuc_nome_curto, ";
	$sql.= "(SELECT MAX(ABS(l.lan_valor)) FROM lancamentos l WHERE l.lan_tra = c.cdl_tra) AS valor, ";
	$sql.= "(SELECT f.forn_nome_curto FROM lancamentos l JOIN contas co ON co.con_id = l.lan_con AND co.con_tipo = 'produtor' ";
	$sql.= "JOIN fornecedores f ON f.forn_id = co.con_forn WHERE l.lan_tra = c.cdl_tra LIMIT 1) AS produtor, ";
	$sql.= "(c.cdl_tentativas >= 2 OR c.cdl_dt_registro < NOW() - INTERVAL " . $dias . " DAY) AS atrasado ";
	$sql.= "FROM comprovantes_de_lancamentos c LEFT JOIN transacoes t ON t.tra_id = c.cdl_tra ";
	$sql.= "LEFT JOIN nucleos n ON n.nuc_id = c.cdl_nuc";
	$res = executa_sql($sql);
	if (!$res) return null;
	$lancamentos = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC)) $lancamentos[] = $r;

	$erro_de = function ($e) { return ($e !== null && $e !== '') ? (string)$e : null; };
	$esperando = array();
	$aprovacao = array();
	$fora      = array();

	foreach ($cestantes as $r)
	{
		$pin = (int)$r['cpt_pin'];
		if ($r['pin_id'] === null) { $fora[] = array('origem' => 'cestante', 'id' => $pin, 'motivo' => 'sem informe'); continue; }
		$situacao = (string)$r['pin_situacao'];
		$tem_link = ($r['pin_drive'] !== null && $r['pin_drive'] !== '');

		if ($situacao === 'aguardando')
		{
			$k = ($r['nuc_nome_curto'] === null) ? '-' : 'n:' . $r['nuc_nome_curto'];
			if (!isset($aprovacao[$k])) $aprovacao[$k] = array('nucleo' => $r['nuc_nome_curto'], 'n' => 0, 'desde' => (string)$r['pin_dt_registro']);
			$aprovacao[$k]['n']++;
			if (strcmp((string)$r['pin_dt_registro'], $aprovacao[$k]['desde']) < 0) $aprovacao[$k]['desde'] = (string)$r['pin_dt_registro'];
			continue;
		}
		if ($situacao === 'aprovado' && !$tem_link)
		{
			$nome = ($r['usr_nome_completo'] !== null && trim($r['usr_nome_completo']) !== '') ? $r['usr_nome_completo'] : $r['usr_nome_curto'];
			$esperando[] = array(
				'origem'              => 'cestante',
				'id'                  => $pin,
				'pasta'               => 'cestantes',
				'nucleo'              => $r['nuc_nome_curto'],
				'quem'                => (string)$nome,
				'anexado_pelo_nucleo' => ($r['pin_origem'] === 'nucleo'),
				'valor'               => (float)($r['valor_pago'] !== null ? $r['valor_pago'] : $r['pin_valor']),
				'pago_em'             => (string)($r['tra_dia'] !== null ? $r['tra_dia'] : $r['pin_dt']),
				'desde'               => (string)$r['pin_dt_decisao'],
				'tentativas'          => (int)$r['pin_drive_tentativas'],
				'erro'                => $erro_de($r['pin_drive_erro']),
				'atrasado'            => (bool)(int)$r['atrasado'],
			);
			continue;
		}
		if ($situacao === 'aprovado')       $motivo = 'informe aprovado que já tem link';
		else if ($situacao === 'recusado')  $motivo = 'informe recusado';
		else if ($situacao === 'cancelado') $motivo = 'informe cancelado';
		else                                $motivo = 'situação desconhecida: ' . $situacao;
		$fora[] = array('origem' => 'cestante', 'id' => $pin, 'motivo' => $motivo);
	}

	foreach ($lancamentos as $r)
	{
		$tra = (int)$r['cdl_tra'];
		if ($r['tra_id'] === null) { $fora[] = array('origem' => 'lancamento', 'id' => $tra, 'motivo' => 'lançamento não existe'); continue; }
		$o = o_que_foi_do_lancamento(array('tra_tipo' => $r['tra_tipo'], 'categoria' => $r['tra_categoria'],
		                                   'favorecido' => $r['tra_favorecido'], 'historico' => $r['tra_historico'],
		                                   'produtor' => $r['produtor']));
		$esperando[] = array(
			'origem'              => 'lancamento',
			'id'                  => $tra,
			'pasta'               => (string)$r['cdl_base'],
			'nucleo'              => $r['nuc_nome_curto'],
			'quem'                => $o['rotulo'] . ($o['detalhe'] !== '' ? ' · ' . $o['detalhe'] : ''),
			'anexado_pelo_nucleo' => false,
			'valor'               => (float)$r['valor'],
			'pago_em'             => (string)$r['tra_dia'],
			'desde'               => (string)$r['cdl_dt_registro'],
			'tentativas'          => (int)$r['cdl_tentativas'],
			'erro'                => $erro_de($r['cdl_erro']),
			'atrasado'            => (bool)(int)$r['atrasado'],
		);
	}

	usort($esperando, function ($a, $b) {
		if ($a['desde'] !== $b['desde']) return strcmp($a['desde'], $b['desde']);
		if ($a['id'] !== $b['id']) return ($a['id'] < $b['id']) ? -1 : 1;
		return strcmp($a['origem'], $b['origem']);
	});
	$aprovacao = array_values($aprovacao);
	usort($aprovacao, function ($a, $b) { return strcmp($a['desde'], $b['desde']); });

	return array('esperando' => $esperando, 'aprovacao' => $aprovacao, 'fora' => $fora);
}


// A PÁGINA DA FILA (comprovantes_drive.php), abaixo do título: o resumo, os que esperam a aprovação do núcleo, os fora da
// regra e a tabela dos que esperam o Drive, da espera mais antiga para a mais nova. Só mostra: sem botão e sem link para
// o arquivo. Todo texto que vem do banco ou do Google sai por h().
//
// A FILA QUE NÃO FOI LIDA (null) diz só isso, sem número nenhum: uma lista vazia por erro pareceria "nada pendente".
//
// CONTRATO: imprime. $fila é o que fila_do_drive() devolve.
function mostra_fila_do_drive($fila)
{
	if (!is_array($fila) || !isset($fila['esperando'], $fila['aprovacao'], $fila['fora']))
	{
		echo '<div class="alert alert-danger">Não foi possível ler a fila do Drive.</div>';
		return;
	}
	$esperando = $fila['esperando'];
	$aprovacao = $fila['aprovacao'];
	$fora      = $fila['fora'];
	$data_hora = function ($dt) { $t = strtotime((string)$dt); return $t ? date('d/m H:i', $t) : ''; };
	$dia       = function ($dt) { $t = strtotime((string)$dt); return $t ? date('d/m', $t) : ''; };
	$numero    = function ($origem, $id) { return ($origem === 'lancamento' ? 'lançamento ' : 'informe ') . (int)$id; };

	echo '<p class="text-muted">Cópias guardadas no banco até a passada da madrugada levá-las ao Drive. Em destaque, as '
	   . 'atrasadas: 2 falhas ou mais de ' . (int)DIAS_PARA_O_ENVIO . ' dias.</p>';

	if (count($esperando))
	{
		$com_falha = 0;
		$mais_antigo = null;
		foreach ($esperando as $i)
		{
			if ((int)$i['tentativas'] > 0) $com_falha++;
			if ($mais_antigo === null || strcmp((string)$i['desde'], $mais_antigo) < 0) $mais_antigo = (string)$i['desde'];
		}
		echo '<p><strong>' . h(count($esperando) . ' esperando o Drive · o mais antigo desde ' . $data_hora($mais_antigo)
		   . ' · ' . $com_falha . ' com falha') . '</strong></p>';
	}
	else echo '<p><strong>Nenhum comprovante esperando o Drive.</strong></p>';

	// Os de cestante que ainda dependem da aprovação do núcleo: não são atraso do Drive, e ficam à parte, por núcleo.
	if (count($aprovacao))
	{
		$m = 0;
		$partes = array();
		foreach ($aprovacao as $a)
		{
			$m += (int)$a['n'];
			$partes[] = ($a['nucleo'] === null ? 'sem núcleo' : $a['nucleo']) . ' ' . (int)$a['n'] . ' (desde ' . $dia($a['desde']) . ')';
		}
		echo '<p class="text-muted">' . h($m . ' de cestante ' . ($m === 1 ? 'espera' : 'esperam') . ' a aprovação do núcleo: '
		   . implode(', ', $partes) . '.') . '</p>';
	}

	if (count($fora))
	{
		echo '<div class="alert alert-danger"><p>' . count($fora) . ' cópia(s) fora da regra:</p><ul>';
		foreach ($fora as $f) echo '<li>' . h($numero($f['origem'], $f['id']) . ': ' . $f['motivo']) . '</li>';
		echo '</ul><p class="small">Não deviam existir: recusar, cancelar e gravar o link apagam a cópia, e excluir o '
		   . 'lançamento a leva junto.</p></div>';
	}

	if (!count($esperando)) return;

	$pastas = array('cestantes' => 'cestantes', 'nucleos' => 'núcleos', 'rede' => 'Rede');
	echo '<div class="table-responsive"><table class="table table-condensed table-striped">';
	echo '<thead><tr><th>Pasta</th><th>Núcleo</th><th>Quem / o que foi</th><th class="text-right">Valor</th><th>Pago em</th>'
	   . '<th>Espera desde</th><th class="text-right">Tent.</th><th>Último erro</th><th>Número</th></tr></thead><tbody>';
	foreach ($esperando as $i)
	{
		echo !empty($i['atrasado']) ? '<tr class="warning">' : '<tr>';
		echo '<td>' . h(isset($pastas[$i['pasta']]) ? $pastas[$i['pasta']] : $i['pasta']) . '</td>';
		echo '<td>' . ($i['nucleo'] === null ? '—' : h($i['nucleo'])) . '</td>';
		echo '<td>' . h($i['quem']) . (!empty($i['anexado_pelo_nucleo']) ? '<br><small class="text-muted">anexado pelo núcleo</small>' : '') . '</td>';
		echo '<td class="text-right" style="white-space:nowrap;">R$ ' . h(formata_moeda((float)$i['valor'])) . '</td>';
		echo '<td>' . h($dia($i['pago_em'])) . '</td>';
		echo '<td style="white-space:nowrap;">' . h($data_hora($i['desde'])) . '</td>';
		echo '<td class="text-right">' . (int)$i['tentativas'] . '</td>';
		echo '<td>' . ($i['erro'] !== null ? '<small>' . h($i['erro']) . '</small>' : '') . '</td>';
		echo '<td style="white-space:nowrap;">' . h($numero($i['origem'], $i['id'])) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table></div>';
}
