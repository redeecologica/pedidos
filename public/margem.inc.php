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
