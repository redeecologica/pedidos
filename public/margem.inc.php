<?php
// MARGEM RECOMENDADA DO PRODUTOR (10/12/2026, a pedido da coordenação).
//
// Quando a Rede paga um custo à parte por um produtor — o frete de cada entrega, por exemplo —, o costume é pôr uma
// margem no preço de venda sobre o de compra: venda = compra × (1 + margem/100). Quem edita o produto esquece. A
// recomendação mora no produtor (fornecedores.forn_margem_recomendada, em PORCENTO, com o motivo ao lado), e as telas
// usam o que está aqui: a do produto SUGERE a venda e pergunta quando se salva outra (nunca força); a do produtor lista
// os produtos abaixo da margem e aplica de uma vez.
//
// É margem sobre a COMPRA. Não tem nada com prod_valor_venda_margem — o preço de quem não é associado —, que nenhum
// caminho daqui muda.
//
// A CONTA É EM CENTAVOS, com metade para cima e sem ponto flutuante no meio: 3,15 + 10% = 3,465 → 3,47. A mesma conta
// existe em js/margem.js, para a tela; as duas têm de dar o mesmo número, e a suíte confere os mesmos casos nas duas.
//
// Este arquivo só depende de common.inc.php: a tela do produto não carrega o financeiro.

define('MARGEM_ERRO_FORMULARIO', 'A margem recomendada precisa ser um número de 0 a 100, com vírgula nos decimais '
     . '(ex.: 10 ou 9,5). Ela não foi salva.');


// Id positivo vindo de qualquer lugar (formulário, banco, teste); 0 quando não é.
function margem_id($valor)
{
	$t = trim((string)$valor);
	return preg_match('/^[0-9]{1,9}$/', $t) && (int)$t > 0 ? (int)$t : 0;
}


// O decimal do banco ("3.15", ou 3.15) em centavos. O round absorve o 314,999… do ponto flutuante.
function centavos_de($valor)
{
	return (int) round(((float)$valor) * 100);
}


// O PREÇO SUGERIDO, em centavos: compra × (1 + margem/100), arredondado para o centavo com metade para cima.
// A margem vira pontos-base (12,34% = 1234) e a conta é toda inteira.
//
// CONTRATO: int; null quando a compra não é positiva (sem compra não há o que sugerir — as taxas da Associação têm
// compra 0) ou quando a margem não é um número de 0 a 100.
function preco_sugerido_centavos($compra_centavos, $margem)
{
	if (!is_numeric($compra_centavos) || (int)$compra_centavos <= 0) return null;
	if (!is_numeric($margem)) return null;
	$m = (float)$margem;
	if ($m < 0 || $m > 100) return null;
	$pontos_base = (int) round($m * 100);
	return intdiv((int)$compra_centavos * (10000 + $pontos_base) + 5000, 10000);
}


// O NÚMERO DO FORMULÁRIO, lido como o resto do sistema grava (formata_numero_para_mysql): a vírgula é o decimal e o
// ponto é separador de milhar. Por isso "10.5" é recusado em vez de virar 10 calado no banco.
//
// CONTRATO: float de 0 a 100 (até duas casas); 0.0 para o campo vazio (o padrão: sem margem); null quando inválido.
function margem_do_formulario($texto)
{
	$t = trim((string)$texto);
	if ($t === '') return 0.0;
	$n = formata_numero_para_mysql($t);
	if (!preg_match('/^[0-9]{1,3}(\.[0-9]{1,2})?$/', $n)) return null;
	$v = (float)$n;
	return ($v >= 0 && $v <= 100) ? $v : null;
}


// A margem na tela: "10", "9,5", "9,75" — sem os zeros que sobram.
function formata_margem($m)
{
	return rtrim(rtrim(number_format((float)$m, 2, ',', ''), '0'), ',');
}


// CONTRATO: array('margem' => float, 'motivo' => string); null quando o produtor não existe ou a consulta não roda.
function margem_recomendada_do_produtor($forn_id)
{
	$id = margem_id($forn_id);
	if (!$id) return null;
	$res = executa_sql("SELECT forn_margem_recomendada, forn_margem_motivo FROM fornecedores WHERE forn_id = " . $id);
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$row) return null;
	return array('margem' => (float)$row['forn_margem_recomendada'], 'motivo' => (string)$row['forn_margem_motivo']);
}


// GRAVAR A MARGEM DO PRODUTOR, com o motivo. Valor inválido não grava nada — nem o motivo — e diz por quê. Motivo
// vazio vira NULL.
//
// CONTRATO: array('ok' => bool, 'mensagem' => string); a mensagem é vazia quando deu certo.
function salva_margem_do_produtor($forn_id, $texto_margem, $motivo)
{
	$id = margem_id($forn_id);
	$res = $id ? executa_sql("SELECT forn_id FROM fornecedores WHERE forn_id = " . $id) : false;
	if (!$res || !mysqli_fetch_array($res, MYSQLI_ASSOC)) return array('ok' => false, 'mensagem' => 'Produtor não encontrado.');

	$m = margem_do_formulario($texto_margem);
	if ($m === null) return array('ok' => false, 'mensagem' => MARGEM_ERRO_FORMULARIO);

	$mot = trim((string)$motivo);
	$sql = "UPDATE fornecedores SET forn_margem_recomendada = " . sprintf('%.2F', $m) . ", ";
	$sql.= "forn_margem_motivo = " . ($mot === '' ? "NULL" : prep_para_bd($mot)) . " ";
	$sql.= "WHERE forn_id = " . $id;
	$ok = executa_sql($sql) === true;
	return array('ok' => $ok, 'mensagem' => $ok ? '' : 'Não foi possível salvar a margem recomendada.');
}


// OS PRODUTOS ABAIXO DA MARGEM: os do produtor, com compra, cuja venda está abaixo da sugerida. Decide a versão MAIS
// NOVA do produto (maior prod_auto_inc), de qualquer produtor: ela tem de ser deste produtor e estar aberta agora. Assim
// um produto que passou a outro produtor não aparece no antigo, o que já ganhou versão nova não aparece pela velha, e o
// dado antigo com duas versões abertas aparece uma vez só — a mesma regra da aplicação.
//
// CONTRATO: lista de array('prod_id' => int, 'nome' => string, 'unidade' => string, 'compra' => float,
// 'venda' => float, 'margem_atual' => float (porcento, uma casa), 'sugerido' => float), em ordem de nome;
// array() quando a margem é 0; null quando o produtor não existe ou a consulta não roda.
function produtos_abaixo_da_margem($forn_id)
{
	$mg = margem_recomendada_do_produtor($forn_id);
	if ($mg === null) return null;
	if ($mg['margem'] <= 0) return array();
	$id = margem_id($forn_id);

	$sql = "SELECT p.prod_id, p.prod_nome, p.prod_unidade, p.prod_valor_compra, p.prod_valor_venda FROM produtos p ";
	$sql.= "JOIN (SELECT prod_id, MAX(prod_auto_inc) mais_nova FROM produtos ";
	$sql.= "      WHERE prod_id IN (SELECT prod_id FROM produtos WHERE prod_forn = " . $id . ") GROUP BY prod_id) v ";
	$sql.= "  ON v.mais_nova = p.prod_auto_inc ";
	$sql.= "WHERE p.prod_forn = " . $id . " AND p.prod_ini_validade <= NOW() AND p.prod_fim_validade > NOW() ";
	$sql.= "ORDER BY p.prod_nome, p.prod_id";
	$res = executa_sql($sql);
	if (!$res) return null;

	$saida = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$compra = centavos_de($r['prod_valor_compra']);
		$venda  = centavos_de($r['prod_valor_venda']);
		$sug    = preco_sugerido_centavos($compra, $mg['margem']);
		if ($sug === null || $venda >= $sug) continue;
		$saida[] = array('prod_id' => (int)$r['prod_id'], 'nome' => (string)$r['prod_nome'], 'unidade' => (string)$r['prod_unidade'],
		                 'compra' => $compra / 100.0, 'venda' => $venda / 100.0,
		                 'margem_atual' => round(($venda - $compra) * 100 / $compra, 1), 'sugerido' => $sug / 100.0);
	}
	return $saida;
}


// AS CHAMADAS QUE PASSAM A COBRAR O PREÇO NOVO: o preço de uma entrega é o vigente na data dela, então aplicar a
// margem agora muda o que se cobra em toda chamada com entrega depois de agora que oferece produto do produtor —
// inclusive em pedido já feito. A tela mostra a lista antes de aplicar.
//
// CONTRATO: lista de array('cha_id' => int, 'tipo' => string, 'entrega' => 'AAAA-MM-DD HH:MM:SS',
// 'situacao' => 'pedidos abertos' | 'pedidos fechados' | 'ainda não abriu'), por data de entrega; null quando o
// produtor não é um id ou a consulta não roda.
function chamadas_afetadas_pela_margem($forn_id)
{
	$id = margem_id($forn_id);
	if (!$id) return null;

	$sql = "SELECT c.cha_id, COALESCE(pt.prodt_nome, '') tipo, c.cha_dt_entrega, c.cha_dt_min, c.cha_dt_max, NOW() agora ";
	$sql.= "FROM chamadas c LEFT JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt ";
	$sql.= "WHERE c.cha_dt_entrega >= NOW() AND EXISTS (SELECT 1 FROM chamadaprodutos cp ";
	$sql.= "  JOIN produtos p ON p.prod_id = cp.chaprod_prod AND p.prod_forn = " . $id . " ";
	$sql.= "  WHERE cp.chaprod_cha = c.cha_id AND cp.chaprod_disponibilidade <> '0') ";
	$sql.= "ORDER BY c.cha_dt_entrega, c.cha_id";
	$res = executa_sql($sql);
	if (!$res) return null;

	$saida = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		if ($r['cha_dt_min'] !== null && $r['agora'] < $r['cha_dt_min'])      $situacao = 'ainda não abriu';
		else if ($r['cha_dt_max'] === null || $r['agora'] <= $r['cha_dt_max']) $situacao = 'pedidos abertos';
		else                                                                    $situacao = 'pedidos fechados';
		$saida[] = array('cha_id' => (int)$r['cha_id'], 'tipo' => (string)$r['tipo'], 'entrega' => (string)$r['cha_dt_entrega'],
		                 'situacao' => $situacao);
	}
	return $saida;
}


// APLICAR A MARGEM DE UMA VEZ aos produtos escolhidos. Para cada um, numa transação só e com uma hora só para o lote:
// relê com trava a versão MAIS NOVA do produto, de qualquer produtor, e só segue se ela é deste produtor e está aberta
// agora; se ainda está abaixo da margem, fecha as versões vigentes (como a tela do produto faz ao salvar) e abre outra
// igual, com a venda sugerida e o mesmo fim que estava planejado. O preço de
// quem não é associado é copiado como está. Produto que mudou desde a lista e não está mais abaixo, de outro produtor
// ou sem compra é pulado — nunca rebaixado. Qualquer falha desfaz o lote inteiro.
//
// Na transação de outro (a suíte), um SAVEPOINT faz o papel do rollback, como em anexa_depois().
//
// CONTRATO: array('ok' => bool, 'aplicados' => int, 'pulados' => int, 'mensagem' => string).
function aplica_margem_recomendada($forn_id, $prod_ids)
{
	$saida = function ($ok, $aplicados, $pulados, $mensagem) {
		return array('ok' => $ok, 'aplicados' => $aplicados, 'pulados' => $pulados, 'mensagem' => $mensagem);
	};
	$falhou = 'Não foi possível aplicar a margem.';

	$mg = margem_recomendada_do_produtor($forn_id);
	if ($mg === null || $mg['margem'] <= 0) return $saida(false, 0, 0, 'Este produtor não tem margem recomendada.');
	$forn = margem_id($forn_id);

	$ids = array();
	foreach (is_array($prod_ids) ? $prod_ids : array() as $p)
	{
		$n = margem_id($p);
		if ($n) $ids[$n] = $n;
	}
	if (!$ids) return $saida(false, 0, 0, 'Escolha ao menos um produto.');

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }
	else if (executa_sql("SAVEPOINT aplica_margem") !== true) return $saida(false, 0, 0, $falhou);

	$desfaz = function () use ($nossa) {
		global $conn_link, $financeiro_em_transacao;
		if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
		else executa_sql("ROLLBACK TO SAVEPOINT aplica_margem");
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
		$ok = executa_sql("RELEASE SAVEPOINT aplica_margem") === true;
		if (!$ok) executa_sql("ROLLBACK TO SAVEPOINT aplica_margem");
		return $ok;
	};

	$res = executa_sql("SELECT NOW() agora");
	$row = $res ? mysqli_fetch_array($res, MYSQLI_ASSOC) : null;
	if (!$row) { $desfaz(); return $saida(false, 0, 0, $falhou); }
	$hora  = (string)$row['agora'];
	$agora = prep_para_bd($hora);

	$aplicados = 0; $pulados = 0;
	foreach ($ids as $pid)
	{
		// A versão mais nova decide. Pula o produto que passou a outro produtor, o que alguém salvou depois da hora do
		// lote (a versão nova começa depois) e o que está sendo salvo neste segundo (a mais nova já fechou): sem isso,
		// entraria uma cópia velha com o preço sugerido, contada como aplicada.
		$sql = "SELECT prod_auto_inc, prod_forn, prod_valor_compra, prod_valor_venda, prod_ini_validade, prod_fim_validade ";
		$sql.= "FROM produtos WHERE prod_id = " . $pid . " ORDER BY prod_auto_inc DESC LIMIT 1 FOR UPDATE";
		$res = executa_sql($sql);
		if (!$res) { $desfaz(); return $saida(false, 0, 0, $falhou); }
		$v = mysqli_fetch_array($res, MYSQLI_ASSOC);
		$aberta = $v && (int)$v['prod_forn'] === $forn && $v['prod_ini_validade'] <= $hora && $v['prod_fim_validade'] > $hora;
		$sug = $aberta ? preco_sugerido_centavos(centavos_de($v['prod_valor_compra']), $mg['margem']) : null;
		if ($sug === null || centavos_de($v['prod_valor_venda']) >= $sug) { $pulados++; continue; }

		$fecha = "UPDATE produtos SET prod_fim_validade = " . $agora . " WHERE prod_id = " . $pid . " ";
		$fecha.= "AND prod_ini_validade <= " . $agora . " AND prod_fim_validade >= " . $agora;
		$abre = "INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade, prod_valor_compra, ";
		$abre.= "prod_valor_venda, prod_valor_venda_margem, prod_descricao, prod_ini_validade, prod_fim_validade, ";
		$abre.= "prod_multiplo_venda, prod_peso_bruto, prod_retornavel) ";
		$abre.= "SELECT prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade, prod_valor_compra, ";
		$abre.= sprintf('%d.%02d', intdiv($sug, 100), $sug % 100) . ", prod_valor_venda_margem, prod_descricao, ";
		$abre.= $agora . ", " . prep_para_bd($v['prod_fim_validade']) . ", prod_multiplo_venda, prod_peso_bruto, prod_retornavel ";
		$abre.= "FROM produtos WHERE prod_auto_inc = " . (int)$v['prod_auto_inc'];
		// a mais nova está aberta, então o fechamento muda ao menos uma linha
		if (executa_sql($fecha) !== true || mysqli_affected_rows($conn_link) < 1 || executa_sql($abre) !== true)
		{ $desfaz(); return $saida(false, 0, 0, $falhou); }
		$aplicados++;
	}

	if (!$confirma()) return $saida(false, 0, 0, $falhou);
	if (!$aplicados) return $saida(true, 0, $pulados, 'Nenhum produto precisou de ajuste.');
	$msg = 'Margem aplicada a ' . $aplicados . ' produto(s).';
	if ($pulados == 1) $msg .= ' 1 não precisou de ajuste.';
	else if ($pulados > 1) $msg .= ' ' . $pulados . ' não precisaram de ajuste.';
	return $saida(true, $aplicados, $pulados, $msg);
}


// O QUADRO DA TELA DO PRODUTOR: os produtos abaixo da margem, cada um com a sua caixa (todas marcadas: dá para tirar,
// por exemplo, um item em promoção), a venda atual com a margem atual e a sugerida; o aviso das chamadas que passam a
// cobrar o preço novo; o botão que envia por POST, com a confirmação do navegador contando os marcados.
//
// CONTRATO: o HTML do quadro; '' quando o produtor não tem margem recomendada; um aviso quando a leitura não roda.
function quadro_da_margem_do_produtor($forn_id)
{
	$mg = margem_recomendada_do_produtor($forn_id);
	if ($mg !== null && $mg['margem'] <= 0) return '';
	$lista = ($mg === null) ? null : produtos_abaixo_da_margem($forn_id);
	if ($lista === null) return '<p class="text-danger">Não foi possível ler os produtos.</p>';

	$h = '<div class="panel panel-default" id="margem-quadro">';
	$h.= '<div class="panel-heading"><strong>Produtos abaixo da margem recomendada</strong></div>';
	$h.= '<div class="panel-body">';
	$h.= '<p>Margem recomendada sobre a compra: <strong>' . h(formata_margem($mg['margem'])) . '%</strong>';
	if ($mg['motivo'] !== '') $h.= ' — ' . prep_para_html($mg['motivo']);
	$h.= '</p>';
	if (!$lista) return $h . '<p>Nenhum produto abaixo da margem recomendada.</p></div></div>';

	$h.= '<form method="post" action="produtor.php" id="margem-form">';
	$h.= '<input type="hidden" name="action" value="' . ACAO_EXIBIR_LEITURA . '">';
	$h.= '<input type="hidden" name="forn_id" value="' . margem_id($forn_id) . '">';
	$h.= '<input type="hidden" name="o_que" value="aplicar_margem">';
	$h.= '<div class="table-responsive"><table class="table table-condensed table-striped">';
	$h.= '<thead><tr><th></th><th>Produto</th><th>Unidade</th><th class="text-right">Compra (R$)</th>';
	$h.= '<th class="text-right">Venda atual (R$)</th><th class="text-right">Venda sugerida (R$)</th></tr></thead><tbody>';
	foreach ($lista as $p)
	{
		$h.= '<tr><td><input type="checkbox" name="prod_ids[]" value="' . (int)$p['prod_id'] . '" checked aria-label="' . h($p['nome']) . '"></td>';
		$h.= '<td>' . h($p['nome']) . '</td><td>' . h($p['unidade']) . '</td>';
		$h.= '<td class="text-right">' . formata_moeda($p['compra']) . '</td>';
		$h.= '<td class="text-right">' . formata_moeda($p['venda']) . ' <small class="text-muted">(' . h(formata_margem($p['margem_atual'])) . '%)</small></td>';
		$h.= '<td class="text-right"><strong>' . formata_moeda($p['sugerido']) . '</strong></td></tr>';
	}
	$h.= '</tbody></table></div>';

	$chamadas = chamadas_afetadas_pela_margem($forn_id);
	if ($chamadas === null) $h.= '<p class="text-danger">Não foi possível ler as chamadas com entrega futura.</p>';
	else if (!$chamadas)    $h.= '<p>Nenhuma chamada com entrega futura oferece produtos deste produtor.</p>';
	else
	{
		$h.= '<p class="text-warning">O preço novo vale a partir de agora. Estas chamadas, com entrega depois de agora, passam a cobrar o preço novo:</p><ul>';
		foreach ($chamadas as $c)
			$h.= '<li>' . h($c['tipo'] !== '' ? $c['tipo'] : 'Chamada') . ' — entrega ' . date('d/m/Y', strtotime($c['entrega'])) . ' (' . h($c['situacao']) . ')</li>';
		$h.= '</ul>';
	}

	$h.= '<button type="submit" class="btn btn-primary"><i class="glyphicon glyphicon-ok"></i> Aplicar a margem aos selecionados</button>';
	$h.= '</form>';
	$h.= '<script>document.getElementById("margem-form").addEventListener("submit", function (ev) {'
	   . 'var n = this.querySelectorAll(\'input[name="prod_ids[]"]:checked\').length;'
	   . 'if (!n) { ev.preventDefault(); alert("Escolha ao menos um produto."); return; }'
	   . 'if (!window.confirm("Aplicar a margem recomendada a " + n + " produto(s)? O preço novo vale a partir de agora.")) ev.preventDefault();'
	   . '});</script>';
	$h.= '</div></div>';
	return $h;
}


// AS MARGENS DOS PRODUTORES, para a tela do produto: só as maiores que 0 (sem margem, a sugestão é a própria compra,
// e a tela não precisa de dado nenhum para isso). Inclui os produtores arquivados, que o formulário também lista.
//
// CONTRATO: array(forn_id => array('margem' => float, 'motivo' => string)); null quando a consulta não roda.
function margens_dos_produtores()
{
	$res = executa_sql("SELECT forn_id, forn_margem_recomendada, forn_margem_motivo FROM fornecedores WHERE forn_margem_recomendada > 0");
	if (!$res) return null;
	$saida = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$saida[(int)$r['forn_id']] = array('margem' => (float)$r['forn_margem_recomendada'], 'motivo' => (string)$r['forn_margem_motivo']);
	return $saida;
}


// A VENDA SUGERIDA NA TELA DO PRODUTO: debaixo da Venda, "Sugerido: R$ X (compra + M%, …)", com o motivo, e o botão
// "usar o sugerido", que preenche só a Venda (o preço de quem não é associado não muda). A sugestão acompanha a compra
// digitada e o produtor escolhido; sem produtor ou sem compra, nada aparece. Ao salvar com outra venda, a tela
// pergunta, mostrando a margem que o preço digitado dá; Cancelar volta ao formulário. Nada é forçado.
//
// O submit novo é ligado depois de validaProduto (este script vem depois do da página) e sai quieto quando o envio já
// foi barrado. As margens vão num JSON com < > & ' " escapados: um motivo não fecha o <script>. Sem as margens (a
// consulta não rodou), a página fica sem sugestão e sem pergunta, melhor do que perguntar com a margem errada.
function script_da_margem_no_produto()
{
	$margens = margens_dos_produtores();
	if ($margens === null) return;
	$dados = array();
	foreach ($margens as $forn => $m)
		$dados[(string)$forn] = array('margem' => $m['margem'], 'rotulo' => formata_margem($m['margem']), 'motivo' => $m['motivo']);
	$json = json_encode($dados, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_FORCE_OBJECT);
	if ($json === false) return;
?>
<script src="js/margem.js"></script>
<script>
var MARGENS = <?php echo($json); ?>;
$(function () {
	var M = window.MargemProduto;
	if (!M) return;
	var $forn = $("#prod_forn"), $compra = $("#prod_valor_compra"), $venda = $("#prod_valor_venda");
	var $sug = $("#margem-sugestao"), $usar = $("#margem-usar");
	var atual = null;

	function atualiza() {
		atual = null;
		var forn = String($forn.val() || "");
		var compra = M.centavosComoGravado($compra.val());
		var info = Object.prototype.hasOwnProperty.call(MARGENS, forn) ? MARGENS[forn] : { margem: 0, rotulo: "0", motivo: "" };
		var s = (forn === "" || forn === "-1" || compra === null) ? null : M.sugeridoCentavos(compra, info.margem);
		if (s === null) { $sug.hide().empty(); $usar.hide(); return; }
		atual = { sugerido: s, compra: compra, rotulo: info.rotulo };
		$sug.empty().append(document.createTextNode("Sugerido: R$ " + M.formataCentavos(s)
			+ (info.margem > 0 ? " (compra + " + info.rotulo + "%, margem recomendada do produtor)" : " (igual à compra)")));
		if (info.motivo) $sug.append(document.createElement("br"), document.createTextNode(info.motivo));
		$sug.show();
		$usar.show();
	}

	$compra.on("input change", atualiza);
	$forn.on("change", atualiza);
	$usar.on("click", function () {
		if (atual) $venda.val(M.formataCentavos(atual.sugerido)).trigger("change");
	});
	$("#form_produto").on("submit", function (ev) {
		if (ev.isDefaultPrevented()) return;
		atualiza();
		if (!atual) return;
		var venda = M.centavosComoGravado($venda.val());
		if (venda === null || venda === atual.sugerido) return;
		var msg = "A venda (R$ " + M.formataCentavos(venda) + ") dá margem de " + M.margemPercentual(venda, atual.compra)
			+ "% sobre a compra; a recomendada para este produtor é " + atual.rotulo + "% (sugerido R$ "
			+ M.formataCentavos(atual.sugerido) + "). Salvar mesmo assim?";
		if (!window.confirm(msg)) ev.preventDefault();
	});
	atualiza();
});
</script>
<?php
}
