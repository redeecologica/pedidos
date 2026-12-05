<?php
// Os comprovantes dos pagamentos informados vão para o Drive, à noite (etapa 2 do pagamento informado).
//
// Agendamento (painel da Locaweb; em hospedagem compartilhada o cron só roda das 02:00 às 03:00):
//
//   30 2 * * * /usr/bin/php8.4 <DOCROOT>/cron_comprovantes.php >/dev/null
//
// (<DOCROOT> = caminho absoluto do docroot no servidor; a linha pronta está no runbook de deploy, fora do
// repositório.) Use /usr/bin/php8.4, pelo mesmo motivo do cron_lembrete.php: é a versão que a produção
// serve.
//
// Cada passada leva até COMPROVANTES_POR_PASSADA comprovantes de avisos aprovados há mais de
// MINUTOS_PARA_DESFAZER minutos, ao script do Google (scripts/google/comprovantes.gs). Três falhas
// seguidas encerram a passada; o resto fica para a noite seguinte.
//
// Conferir a lista sem enviar nada:
//   /usr/bin/php8.4 cron_comprovantes.php --simulacao
//
// Silencioso quando dá certo: o crontab tem MAILTO, então qualquer saída vira e-mail. Só fala em caso de
// problema (STDERR) ou em simulação. As linhas de erro levam o número do aviso, e não o nome de ninguém.
// O arquivo mora no docroot: por HTTP ele não existe.
if (PHP_SAPI !== 'cli') {
	header('HTTP/1.1 404 Not Found');
	exit;
}

// Erro do PHP vai para o STDERR, que vira e-mail: na saída normal ele sumiria no >/dev/null do crontab,
// e com display_errors desligado não sairia em lugar nenhum.
ini_set('display_errors', 'stderr');

require __DIR__ . "/common.inc.php";
require_once __DIR__ . "/financeiro.inc.php";
require_once __DIR__ . "/comprovante.inc.php";

$simulacao = isset($argv) && in_array('--simulacao', $argv);
$ligado    = comprovantes_ligados();

// Simulação, ou a etapa desligada: só a lista. Desligada com comprovante esperando, avisa — a cópia fica
// no banco até alguém pôr o endereço e o segredo do script no settings.php.
if ($simulacao || !$ligado)
{
	$lista = comprovantes_a_enviar();
	if ($lista === null) {
		fwrite(STDERR, "cron_comprovantes: não foi possível ler a lista dos comprovantes.\n");
		exit(1);
	}
	if ($simulacao) {
		if (!$ligado) echo "(DRIVE_SCRIPT_URL ou DRIVE_SCRIPT_SEGREDO vazias no settings.php: a passada de verdade não enviaria nada)\n";
		foreach ($lista as $a) {
			$n = nome_do_comprovante($a);
			echo "enviaria o aviso " . $a['pin_id'] . " (" . $a['tipo'] . ", " . $a['bytes'] . " bytes): "
			   . $n['nucleo'] . "/" . $n['mes'] . "/" . $n['nome'] . "\n";
		}
		echo count($lista) . " comprovante(s) nesta passada.\n";
		exit(0);
	}
	if (count($lista)) {
		fwrite(STDERR, "cron_comprovantes: DRIVE_SCRIPT_URL ou DRIVE_SCRIPT_SEGREDO vazias no settings.php, e "
		             . count($lista) . " comprovante(s) aprovado(s) esperam o envio ao Drive.\n");
		exit(1);
	}
	exit(0);
}

$r = processa_comprovantes();
if ($r === null) {
	fwrite(STDERR, "cron_comprovantes: não foi possível ler a lista dos comprovantes.\n");
	exit(1);
}
foreach ($r['falhas'] as $f)
	fwrite(STDERR, "cron_comprovantes: o comprovante do aviso " . $f['pin_id'] . " não foi para o Drive: " . $f['erro'] . "\n");
if ($r['parou'])
	fwrite(STDERR, "cron_comprovantes: " . FALHAS_SEGUIDAS_PARA_PARAR . " falhas seguidas; a passada parou, e o resto fica para a noite seguinte.\n");

exit(count($r['falhas']) ? 1 : 0);
