<?php
// O COMPROVANTE DO PAGAMENTO INFORMADO (etapa 2). Quem pagou anexa a foto ou o PDF da transferência ao
// informar; o arquivo espera numa cópia no banco (comprovantes_temporarios) até a decisão, e à noite os
// dos avisos aprovados vão para uma pasta do Drive da conta de finanças, por um script do Google
// (scripts/google/comprovantes.gs). O link fica no tra_comprovante do pagamento.
//
// Depende do financeiro.inc.php, que quem inclui este arquivo carrega antes.
// Spec: docs/superpowers/specs/2026-11-30-pagamento-informado-design.md (seções 6 a 9).


// O TAMANHO MÁXIMO DO ARQUIVO, já decodificado. O servidor, o Google e o banco aceitam bem mais; quem
// limita é quem sobe pelo celular: a foto sai do navegador regravada em JPEG de até 1600 px, com algumas
// centenas de KB, e 2 MB cobrem o PDF de comprovante de qualquer banco.
if (!defined('LIMITE_COMPROVANTE_BYTES')) define('LIMITE_COMPROVANTE_BYTES', 2097152);


// A ETAPA 2 LIGA pelas duas constantes do settings.php, DRIVE_SCRIPT_URL e DRIVE_SCRIPT_SEGREDO. As duas
// preenchidas: a tela de quem informa pede o comprovante, e a passada da noite o leva ao Drive. Uma
// vazia, ou ausente: tudo fica como na etapa 1. Assim o código vai ao ar antes de o script existir.
//
// CONTRATO: bool. Os parâmetros existem para o teste; null lê as constantes.
function comprovantes_ligados($url = null, $segredo = null)
{
	if ($url === null)     $url     = defined('DRIVE_SCRIPT_URL')     ? DRIVE_SCRIPT_URL     : '';
	if ($segredo === null) $segredo = defined('DRIVE_SCRIPT_SEGREDO') ? DRIVE_SCRIPT_SEGREDO : '';
	if (!is_string($url) || !is_string($segredo)) return false;

	return trim($url) !== '' && trim($segredo) !== '';
}


// O TIPO DO ARQUIVO PELOS PRIMEIROS BYTES, e não pelo que o navegador declara: o declarado vem de fora e
// pode ser qualquer coisa. Só os três que um comprovante usa. SVG e HTML, que o navegador executaria
// ao abrir, nunca passam.
//
// CONTRATO: 'image/jpeg' | 'image/png' | 'application/pdf'; null para o resto.
function tipo_pelo_conteudo($bytes)
{
	if (!is_string($bytes)) return null;
	if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0)           return 'image/jpeg';
	if (strncmp($bytes, "\x89PNG\r\n\x1A\n", 8) === 0)      return 'image/png';
	if (strncmp($bytes, "%PDF-", 5) === 0)                  return 'application/pdf';

	return null;
}


// O ARQUIVO QUE CHEGA NO ENVIO de quem informa: o tipo declarado e o conteúdo em base64, como o navegador
// manda.
//
// A LEITURA É ESTRITA. base64_decode(…, true) sozinho ainda aceita espaço, quebra de linha e o '='
// faltando no fim; por isso o decodificado tem de voltar exatamente ao mesmo texto. O navegador sempre
// manda essa forma exata, e qualquer outra veio de outro lugar.
//
// O tamanho é conferido antes de decodificar, pelo comprimento do texto, para um envio grande não
// custar memória à toa; e de novo depois, já em bytes.
//
// CONTRATO: array('ok' => bool, 'erro' => string, 'tipo' => string|null, 'bytes' => string|null). Com
// 'ok' false, 'erro' é a mensagem para a tela, e 'tipo' e 'bytes' vêm null.
function comprovante_do_envio($tipo_declarado, $base64)
{
	$recusa = function ($erro) { return array('ok' => false, 'erro' => $erro, 'tipo' => null, 'bytes' => null); };

	if (!is_string($base64) || $base64 === '')
		return $recusa("Anexe o comprovante: uma foto ou o PDF da transferência.");
	if (strlen($base64) > 4 * (int)ceil(LIMITE_COMPROVANTE_BYTES / 3)) return $recusa("O arquivo passa de 2 MB.");

	$bytes = base64_decode($base64, true);
	if ($bytes === false || $bytes === '' || base64_encode($bytes) !== $base64)
		return $recusa("Mande uma foto ou o PDF do comprovante.");
	if (strlen($bytes) > LIMITE_COMPROVANTE_BYTES) return $recusa("O arquivo passa de 2 MB.");

	$tipo = tipo_pelo_conteudo($bytes);
	if ($tipo === null || $tipo_declarado !== $tipo) return $recusa("Mande uma foto ou o PDF do comprovante.");

	return array('ok' => true, 'erro' => '', 'tipo' => $tipo, 'bytes' => $bytes);
}


// A CÓPIA DO COMPROVANTE, para comprovante_ver.php. Quem informou vê a sua; quem aprova vê a de quem
// alcança: pode_lancar_pagamento() e pode_ver_conta_de() da pessoa do aviso, lida no banco. O arquivo só
// é lido depois da permissão — a primeira consulta traz o dono e se há cópia, sem o conteúdo.
//
// O tipo é conferido de novo pelo conteúdo, e é ele que vira o Content-Type: a página nunca serve um
// tipo que não seja um dos três.
//
// CONTRATO: array('tipo', 'conteudo') quando pode e há cópia; false quando não pode, quando não há cópia
// ou quando o id não serve; null quando uma consulta não roda.
function copia_para_ver($pin_id)
{
	$pin = id_informado($pin_id);
	if (!$pin) return false;

	$res = executa_sql("SELECT p.pin_usr FROM pagamentos_informados p JOIN comprovantes_temporarios c ON c.cpt_pin = p.pin_id "
	                 . "WHERE p.pin_id = " . prep_para_bd($pin));
	if (!$res) return null;
	$r = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$r) return false;

	$dono   = (int)$r['pin_usr'];
	$sessao = id_informado(isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null);
	if ($sessao === null) return false;
	if ($sessao !== $dono && !(pode_lancar_pagamento() && pode_ver_conta_de($dono))) return false;

	$res = executa_sql("SELECT cpt_tipo, cpt_conteudo FROM comprovantes_temporarios WHERE cpt_pin = " . prep_para_bd($pin));
	if (!$res) return null;
	$r = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$r) return false;                                    // a cópia saiu entre as duas consultas
	if (tipo_pelo_conteudo($r['cpt_conteudo']) !== $r['cpt_tipo']) return false;

	return array('tipo' => (string)$r['cpt_tipo'], 'conteudo' => (string)$r['cpt_conteudo']);
}


// OS COMPROVANTES QUE NÃO CHEGAM AO DRIVE: avisos aprovados que ainda têm a cópia e já falharam em duas
// passadas da noite ou mais. É o aviso no topo do bloco de aprovação — a cópia espera no banco, e quem
// aprova fica sabendo antes que alguém sinta falta do arquivo. O escopo é o do bloco
// (avisos_aguardando()): o núcleo de hoje de quem pagou, ou uma pessoa só; sem os dois, todos os núcleos,
// para a Rede antes de escolher um. O erro é o do aviso aprovado mais recente.
//
// CONTRATO: array('n' => int, 'erro' => string|null); null quando a entrada não é id ou a consulta não
// roda.
function envios_atrasados($nuc_id, $usr_id = null)
{
	$sql = "SELECT p.pin_drive_erro FROM pagamentos_informados p JOIN usuarios u ON u.usr_id = p.pin_usr ";
	$sql.= "WHERE p.pin_situacao = 'aprovado' AND p.pin_drive_tentativas >= 2 ";
	$sql.= "AND EXISTS(SELECT 1 FROM comprovantes_temporarios c WHERE c.cpt_pin = p.pin_id) ";
	if ($usr_id !== null)
	{
		$usr = id_informado($usr_id);
		if (!$usr) return null;
		$sql .= "AND p.pin_usr = " . prep_para_bd($usr) . " ";
	}
	else if ($nuc_id !== null)
	{
		$nuc = id_informado($nuc_id);
		if (!$nuc) return null;
		$sql .= "AND u.usr_nuc = " . prep_para_bd($nuc) . " ";
	}
	$sql.= "ORDER BY p.pin_dt_decisao DESC, p.pin_id DESC";

	$res = executa_sql($sql);
	if (!$res) return null;

	$n = 0;
	$erro = null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		if ($n === 0 && $r['pin_drive_erro'] !== null && $r['pin_drive_erro'] !== '') $erro = (string)$r['pin_drive_erro'];
		$n++;
	}

	return array('n' => $n, 'erro' => $erro);
}
