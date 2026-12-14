<?php
// Razão do módulo financeiro: contas, transações e saldo.
//
// Regra de sinal: saldo de uma conta é a soma de lan_valor.
//   negativo = deve ao sistema · positivo = tem a receber
// É a mesma convenção da planilha que este módulo substitui.

// O BALANÇO DA CHAMADA MORA EM OUTRO ARQUIVO, e subiu para produção antes deste
// módulo — ele só lê o que Entregas já registra, e por isso não precisou de tabela
// nova. As funções que os dois usam (abas_entregas, o balanço da chamada e o detalhe
// por núcleo) vivem lá, e aqui só se carrega.
//
// require_once, e não require: menu.inc.php carrega este arquivo em toda página, e as
// telas de Entregas carregam o balanco.inc.php por conta própria. Sem o _once, as duas
// vias juntas redeclarariam as funções e derrubariam a página.
require_once(__DIR__ . "/balanco.inc.php");

// A taxa do núcleo (o acréscimo de cada núcleo sobre a taxa da chamada) também mora fora:
// as telas antigas de pedido e de entrega a carregam sem o módulo, e o débito daqui usa a
// mesma regra que elas.
require_once(__DIR__ . "/taxa_nucleo.inc.php");


// Grava uma transação com as duas pernas. A conta debitada recebe -valor, a
// creditada +valor, de modo que toda transação soma zero.
//
// $extras aceita: cha (chamada de procedência), comprovante, obs.
// Devolve o tra_id, ou null se algo falhar — nesse caso nada é gravado.
function lanca_transacao($dt, $tipo, $con_debitada, $con_creditada, $valor, $historico, $extras = array())
{
	$valor = round((float)$valor, 2);
	if ($valor <= 0) return null;                       // valor sempre positivo; o sinal vem das pernas
	if ($con_debitada == $con_creditada) return null;   // transferir para si mesmo não é movimento

	$cha          = isset($extras['cha'])          ? prep_para_bd($extras['cha'])          : "NULL";
	$comprovante  = isset($extras['comprovante'])  ? prep_para_bd($extras['comprovante'])  : "NULL";
	$obs          = isset($extras['obs'])          ? prep_para_bd($extras['obs'])          : "NULL";
	// só o caixa do núcleo usa categoria, e só em despesa; nas demais fica NULL, que é
	// a verdade — pagamento e repasse não têm o que classificar
	$categoria    = isset($extras['categoria'])    ? prep_para_bd($extras['categoria'])    : "NULL";
	// quem recebeu, quando o outro lado não tem conta — o motorista, quem levou a carga
	$favorecido   = isset($extras['favorecido'])   ? prep_para_bd($extras['favorecido'])   : "NULL";
	// valor que ainda poderá ser alterado (correção na avaliação). Quem decide se o tipo aceita a
	// marca é quem chama: só despesa a repassa.
	$provisorio   = !empty($extras['provisorio']) ? "1" : "0";
	$usr          = isset($_SESSION['usr.id'])     ? prep_para_bd($_SESSION['usr.id'])     : "0";

	// MySQL não aninha transação: um BEGIN dentro de outra faz COMMIT implícito
	// da externa. Os testes envolvem o fixture numa transação para desfazer no
	// fim, então só abrimos a nossa quando não há uma aberta — em produção
	// ninguém envolve, e as duas pernas seguem atômicas.
	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$sql = "INSERT INTO transacoes (tra_dt, tra_tipo, tra_cha, tra_historico, tra_comprovante, tra_obs, tra_categoria, tra_favorecido, tra_provisorio, tra_usr_registro) ";
	$sql.= "VALUES (" . prep_para_bd($dt) . ", " . prep_para_bd($tipo) . ", $cha, ";
	$sql.= prep_para_bd($historico) . ", $comprovante, $obs, $categoria, $favorecido, $provisorio, $usr)";

	if (!executa_sql($sql)) { if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; } return null; }
	$tra_id = id_inserido();

	// as duas pernas: quem é debitada perde, quem é creditada ganha
	$pernas = array(
		array($con_debitada,  -$valor),
		array($con_creditada,  $valor),
	);
	foreach ($pernas as $perna)
	{
		$sql = "INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES (";
		$sql.= prep_para_bd($tra_id) . ", " . prep_para_bd($perna[0]) . ", " . prep_para_bd($perna[1]) . ")";
		if (!executa_sql($sql)) { if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; } return null; }
	}

	if ($nossa) { mysqli_commit($conn_link); $financeiro_em_transacao = false; }

	return $tra_id;
}


// A CARGA DE ABERTURA JÁ FOI FEITA? Duas telas dizem que o saldo de abertura "ainda está
// na planilha", e isso deixa de ser verdade no dia da carga. A frase passa a depender
// desta pergunta, e some nas duas ao mesmo tempo.
//
// CONTRATO: bool. Consulta que não roda devolve false, e aí a tela mostra a frase a mais
// — que é o erro barato. Dizer que falta abertura quando ela já entrou incomoda; dizer
// que entrou quando não entrou faz alguém confiar num saldo pela metade.
function abertura_lancada()
{
	$res = executa_sql("SELECT 1 FROM transacoes WHERE tra_tipo = 'abertura' LIMIT 1");
	if (!$res) return false;
	return (bool)mysqli_fetch_array($res, MYSQLI_NUM);
}


// A PALAVRA DA TELA VIRA SINAL AQUI, num lugar só.
//
// No razão, a conta que SEGURA dinheiro tem saldo negativo, e a de quem DEVE também.
// Então "entrou dinheiro" e "deve mais" andam para o mesmo lado — para baixo —, e é
// justamente isso que ninguém acerta de cabeça na hora de escrever a tela. Três telas
// lançam ajuste; com a conta feita em cada uma, a primeira correção faria as três
// divergirem, e o erro apareceria como dinheiro trocado de lado.
//
// CONTRATO: float com o movimento do saldo, ou null quando o sentido não é um dos que a
// tela oferece, ou quando o valor é zero.
function delta_do_ajuste($tipo_conta, $sentido, $valor)
{
	$valor = abs(round((float)$valor, 2));
	if ($valor < 0.005) return null;

	if ((string)$tipo_conta === 'cestante')
	{
		if ($sentido === 'deve_mais')  return -$valor;
		if ($sentido === 'deve_menos') return  $valor;
		return null;
	}

	// rede, núcleo, estoque: contas que seguram dinheiro
	if ($sentido === 'entrou') return -$valor;
	if ($sentido === 'saiu')   return  $valor;
	return null;
}


// O AJUSTE: a correção de saldo cuja origem ninguém conhece.
//
// MOVIMENTO QUE ACONTECEU NÃO SE CORRIGE POR AQUI — se registra pela tela dele, mesmo
// atrasado. Pagamento de cestante lançado como ajuste abateria a dívida e deixaria o
// caixa do núcleo curto, o que puxaria um segundo ajuste, e o Equilíbrio nunca veria a
// receita. Ajuste é para o resto: o saldo de abertura que veio errado, a diferença que
// sobrou no fim do mês e ninguém sabe de onde veio.
//
// A contrapartida é a conta de Sistema, a mesma da despesa paga ao motorista: do outro
// lado não há conta, porque não há de quem.
//
// $delta é o movimento do SALDO da conta — delta_do_ajuste() o produz a partir da palavra
// que a tela mostra.
//
// A DATA TEM PISO E TETO. Ajuste no futuro não existe. Antes da data de corte mora a
// abertura, que tem função própria: deixar o ajuste cair ali daria dois nomes à mesma
// correção, e o extrato perderia a linha do tempo que o explica.
//
// CONTRATO: tra_id, ou null quando algo não passa — e aí nada é gravado.
function lanca_ajuste($con_id, $dt, $delta, $motivo, $extras = array())
{
	$delta  = round((float)$delta, 2);
	$motivo = trim((string)$motivo);

	if (abs($delta) < 0.005) return null;
	if ($motivo === '') return null;          // ajuste sem motivo é buraco na história

	$ts = strtotime((string)$dt);
	if ($ts === false) return null;
	if ($ts > time()) return null;
	if ($ts < strtotime(DATA_CORTE_FINANCEIRO)) return null;

	// conta que a tela não confirmou existir não recebe lançamento: o id vem da URL
	$res = executa_sql("SELECT con_id FROM contas WHERE con_id = " . prep_para_bd($con_id));
	if (!$res) return null;
	if (!mysqli_fetch_array($res, MYSQLI_ASSOC)) return null;

	$contra = conta_de_contrapartida();
	if (!$contra) return null;

	// saldo para baixo: a conta é a debitada, que é a perna negativa
	$debitada  = ($delta < 0) ? $con_id : $contra;
	$creditada = ($delta < 0) ? $contra : $con_id;

	return lanca_transacao($dt, 'ajuste', $debitada, $creditada, abs($delta), $motivo, $extras);
}


// A DATA E O TEXTO DA ABERTURA moram aqui, e não no script de uma passada: é por eles
// que a tela explica o primeiro lançamento de cada conta, e é sobre eles que a suíte
// afirma. No script, ficariam fora do alcance do teste.
if (!defined('DT_ABERTURA_FINANCEIRO')) define('DT_ABERTURA_FINANCEIRO', '2026-08-31 23:59:00');
if (!defined('HISTORICO_ABERTURA'))    define('HISTORICO_ABERTURA', 'saldo de abertura em 31/08/2026 (aproximado)');


// O SALDO QUE A CONTA JÁ TINHA quando o módulo começou, lançado uma vez por conta.
//
// $delta é o movimento do saldo, como em lanca_ajuste(): negativo para a conta que segura
// dinheiro e para quem deve.
//
// IDEMPOTENTE POR CONTA. A carga vai ser ensaiada, corrigida e repetida, e uma segunda
// passada dobrando saldo só apareceria semanas depois, na conciliação — quando ninguém
// mais lembra que a carga rodou duas vezes. A pergunta é sempre do lado da conta que
// recebe o saldo, nunca da contrapartida: a conta de Sistema vai ter, por construção, uma
// abertura para cada conta carregada.
//
// Conta zerada não recebe lançamento: linha de zero no extrato não diz nada e ainda
// sugere que alguém conferiu aquele zero.
//
// CONTRATO: tra_id quando lançou; a string 'ja_tinha' quando a conta já tinha abertura;
// null quando o valor é zero ou algo falhou.
function lanca_abertura_da_conta($con_id, $delta)
{
	$delta = round((float)$delta, 2);
	if (abs($delta) < 0.005) return null;

	$sql = "SELECT 1 FROM transacoes t JOIN lancamentos l ON l.lan_tra = t.tra_id ";
	$sql.= "WHERE t.tra_tipo = 'abertura' AND l.lan_con = " . prep_para_bd($con_id) . " LIMIT 1";
	$res = executa_sql($sql);
	if (!$res) return null;
	if (mysqli_fetch_array($res, MYSQLI_NUM)) return 'ja_tinha';

	$contra = conta_de_contrapartida();
	if (!$contra) return null;

	$debitada  = ($delta < 0) ? $con_id : $contra;
	$creditada = ($delta < 0) ? $contra : $con_id;

	// A ABERTURA DE PRODUTOR tem a data do corte (01/09), e não 31/08 23:59 como a das outras contas (decisão de
	// 05/12/2026): assim ela cai no primeiro mês de A Pagar Produtores, e a visão desse mês desconta o crédito (ou soma a
	// dívida) que a entrega dele usou. A descrição diz a mesma data.
	$res = executa_sql("SELECT con_tipo FROM contas WHERE con_id = " . prep_para_bd($con_id));
	$tipo = $res ? mysqli_fetch_array($res, MYSQLI_NUM) : null;
	if (!$tipo) return null;
	if ($tipo[0] === 'produtor')
		return lanca_transacao(DATA_CORTE_FINANCEIRO, 'abertura', $debitada, $creditada, abs($delta),
		                       'saldo de abertura em ' . date('d/m/Y', strtotime(DATA_CORTE_FINANCEIRO)));

	return lanca_transacao(DT_ABERTURA_FINANCEIRO, 'abertura', $debitada, $creditada,
	                       abs($delta), HISTORICO_ABERTURA);
}


// O NOME DA PLANILHA VIRA CESTANTE. As planilhas dos núcleos trazem nome curto, muitas
// vezes um apelido, e o cadastro tem nome curto e nome completo.
//
// CASA DENTRO DO NÚCLEO: nome curto se repete entre núcleos, e lançar a dívida de uma
// pessoa na conta de outra é o pior erro que a carga pode cometer. Empate devolve null de
// propósito — quem desempata é gente, olhando a lista que o script imprime antes de
// gravar.
//
// Sem mb_*, pela mesma razão de compara_nome_de_nucleo(): não há evidência de mbstring
// ligado na Locaweb, e a ausência dela é fatal, não aviso.
//
// CONTRATO: usr_id, ou null quando não casa, casa mais de um, ou a consulta não roda.
function casa_cestante_por_nome($nuc_id, $nome)
{
	$nome = trim((string)$nome);
	if ($nome === '') return null;

	$sql = "SELECT usr_id, usr_nome_curto, usr_nome_completo FROM usuarios ";
	$sql.= "WHERE usr_archive = 0 AND usr_nuc = " . prep_para_bd($nuc_id);
	$res = executa_sql($sql);
	if (!$res) return null;

	static $acentos = array(
		'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
		'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o',
		'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n',
		'Á'=>'a','À'=>'a','Ã'=>'a','Â'=>'a','Ä'=>'a','É'=>'e','È'=>'e','Ê'=>'e','Ë'=>'e',
		'Í'=>'i','Ì'=>'i','Î'=>'i','Ï'=>'i','Ó'=>'o','Ò'=>'o','Õ'=>'o','Ô'=>'o','Ö'=>'o',
		'Ú'=>'u','Ù'=>'u','Û'=>'u','Ü'=>'u','Ç'=>'c','Ñ'=>'n');

	// PONTO E ESPAÇO DOBRADO SÃO DIGITAÇÃO, NÃO PESSOA. Numa das planilhas o cadastro
	// "Beltrano B" aparece como "Beltrano B.", e nomes com dois espaços no meio são comuns nas
	// três planilhas. Tirar os dois antes de comparar casa quem é a mesma pessoa sem
	// afrouxar a regra: continua sendo igualdade, e empate continua devolvendo null.
	$limpa = function ($t) use ($acentos) {
		$t = strtolower(strtr(trim((string)$t), $acentos));
		$t = str_replace(array('.', ','), '', $t);
		return trim(preg_replace('/\s+/', ' ', $t));
	};

	$alvo = $limpa($nome);
	$achados = array();

	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$curto    = $limpa($r['usr_nome_curto']);
		$completo = $limpa($r['usr_nome_completo']);

		if ($curto === $alvo || $completo === $alvo || strpos($completo, $alvo) === 0)
			$achados[] = (int)$r['usr_id'];
	}

	return (count($achados) === 1) ? $achados[0] : null;
}


// Saldo é sempre somado, nunca guardado: o núcleo lança na segunda um pagamento
// feito na sexta, e saldo gravado obrigaria a reescrever tudo que veio depois.
//
// CONTRATO — null e 0.0 NÃO são a mesma coisa, como no resto do módulo:
//   float  a consulta rodou; este é o saldo, e 0.0 quer dizer conta zerada
//   null   a consulta NÃO rodou (servidor recusou, ou não há conexão)
// Esta função era a última da família ainda devolvendo 0.0 no erro — o mesmo
// anti-padrão que debitos_derivados(), extrato_do_cestante() e contas_de_destino() já
// tinham perdido. Num módulo de dinheiro, "não deu para perguntar" respondido como
// "está zerado" é a mentira mais cara que existe: numa tela de caixa ela vira
// "não deve nada".
//
// Trocado agora porque agora é barato: conferido em 2026-08-28, a função NÃO tem
// chamador vivo fora da suíte — a única menção em public/ é o comentário do
// conta_pagamentos.php explicando por que ela não é usada lá (o saldo daquela tela
// precisa do débito derivado, que não está em `lancamentos`). As telas de caixa do
// plano seguinte serão as primeiras chamadoras, e elas já nascem tendo de tratar o
// null. Depois delas, mudar o contrato custaria reescrever consumidor.
//
// Quem chamar precisa distinguir os dois: `if (!$saldo)` trata null e 0.0 igual e
// devolve o defeito por outra porta. A guarda tem teste, com a consulta quebrada de
// propósito pela mesma sombra de TEMPORARY TABLE que o resto da suíte usa.
function saldo_da_conta($con_id)
{
	$sql = "SELECT COALESCE(SUM(lan_valor),0) saldo FROM lancamentos WHERE lan_con = " . prep_para_bd($con_id);
	$res = executa_sql($sql);
	if (!$res) return null;              // ver o CONTRATO acima
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);

	return (float)$row['saldo'];
}


// Invariante do razão: toda transação tem exatamente DUAS pernas E elas somam
// zero. Devolve os tra_id que violam. Uma perna só, três pernas ou nenhuma são
// tão quebradas quanto um par que não fecha — por isso a contagem entra junto
// com a soma.
//
// A varredura parte de transacoes, não de lancamentos: agrupando as pernas, uma
// transação sem perna nenhuma não formaria grupo e escaparia calada — e esse
// estado é alcançável de verdade (INSERT da transação que comita antes de a perna
// falhar). O LEFT JOIN faz ela aparecer com COUNT 0 e SUM NULL, daí o COALESCE.
//
// O caminho contrário — perna apontando para transação inexistente — não precisa
// de varredura: a FK lan_tra -> transacoes já o impede.
//
// Se esta lista não estiver vazia, dinheiro vazou em algum lugar.
function transacoes_desbalanceadas()
{
	$sql = "SELECT t.tra_id FROM transacoes t LEFT JOIN lancamentos l ON l.lan_tra = t.tra_id ";
	$sql.= "GROUP BY t.tra_id ";
	$sql.= "HAVING COUNT(l.lan_id) <> 2 OR ROUND(COALESCE(SUM(l.lan_valor),0),2) <> 0";
	$fora = array();
	$res = executa_sql($sql);
	if ($res) while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) $fora[] = $row['tra_id'];

	return $fora;
}


// Identidade estável da conta principal da Rede. Constante para o literal viver
// num lugar só: o mapa de reservadas abaixo e conta_da_rede() têm de falar da
// MESMA chave — separados, a reserva passaria a proteger uma string que ninguém
// usa, e em silêncio.
if (!defined('CONTA_CHAVE_REDE')) define('CONTA_CHAVE_REDE', 'rede_principal');

// A conta que recebe a OUTRA perna dos movimentos cujo outro lado não tem conta no
// sistema — a despesa que sai para o motorista, a doação que entra de um cestante.
// Toda transação soma zero e precisa de duas pernas; esta é a segunda quando não há
// ninguém cadastrado do outro lado. É encanamento: ninguém escolhe esta conta numa
// tela, e ela não é destino de pagamento (contas_de_destino filtra por tipo).
if (!defined('CONTA_CHAVE_CONTRAPARTIDA')) define('CONTA_CHAVE_CONTRAPARTIDA', 'contrapartida');

// O estoque de secos que a Rede guarda entre uma chamada e outra. Produto parado é
// ATIVO — a Rede pagou o produtor por ele e ainda não vendeu —, e não prejuízo.
if (!defined('CONTA_CHAVE_ESTOQUE')) define('CONTA_CHAVE_ESTOQUE', 'estoque');

// A CONTA DE PASSAGEM: custo da Rede pago por um núcleo ou por um cestante a quem não é
// produtor (a Urca paga o apoio logístico, por exemplo). Quem pagou registra para ela, e as
// finanças da Rede lançam a despesa com rateio saindo dela; casada, fica em zero. Antes isso
// passava pelas contas 1 e 2 como um par que não existe no extrato do banco.
if (!defined('CONTA_CHAVE_PASSAGEM')) define('CONTA_CHAVE_PASSAGEM', 'rede_passagem');
// Como a conta de passagem aparece nas telas do pagamento de cestante (a lista de destinos, a
// confirmação do salvar, o extrato do cestante): o caso dessas telas é o custo da Rede que o
// cestante pagou. O nome da conta cita também o núcleo, e fica para as telas da Rede.
if (!defined('ROTULO_PASSAGEM_CESTANTE')) define('ROTULO_PASSAGEM_CESTANTE', 'Custo da Rede pago pelo cestante');

// O TIPO DE PRODUTO DA COTA DE ASSOCIAÇÃO (05/12/2026). O fornecedor desse tipo ("A Associação") é por onde a cota
// entra nos pedidos, e não um produtor a quem se paga: ele fica fora de toda lista de destino de pagamento
// (contas_de_destino_por_grupo()).
if (!defined('TIPO_PRODUTO_ASSOCIACAO')) define('TIPO_PRODUTO_ASSOCIACAO', 'Associação');

// Data em que o módulo entra em operação. Entrega anterior a ela NÃO vira débito
// derivado: fica na planilha e entra depois como uma linha de reconciliação por
// cestante, com o saldo que o núcleo informar.
//
// Sem esse piso o extrato mostra a dívida desde 2013 e a soma não quer dizer nada:
// um cestante aparece devendo uma fortuna, e o painel de um núcleo, um negativo enorme.
// Números certos pelo contrato do módulo e falsos como frase sobre a vida de alguém.
//
// DECIDIDA PELA REDE e em produção desde 12/09/2026: 01/09/2026, a data que a planilha
// da implantação já usava. O que veio antes dela fica fora do razão e entra pela carga
// de abertura, uma linha por conta — ver
// docs/superpowers/specs/2026-09-27-carga-abertura-e-ajuste-design.md.
//
// Trocar a data é livre enquanto a reconciliação não for lançada: o débito é
// derivado, nada fica gravado, e o número se refaz sozinho. Depois de lançada, mover
// o piso abre buraco ou sobreposição.
if (!defined('DATA_CORTE_FINANCEIRO')) define('DATA_CORTE_FINANCEIRO', '2026-09-01 00:00:00');


// Chaves estáveis reservadas: chave => único con_tipo que pode carregá-la.
//
// A busca de conta_da_rede() é por con_chave e NÃO filtra con_tipo — de
// propósito, para o tipo, que é editável, não virar identidade. O preço disso é
// que a coluna de identidade precisa da sua própria regra de coerência, senão
// 'rede_principal' cabe numa conta de núcleo e conta_da_rede() passa a devolver
// essa linha como a conta principal da Rede. É esta a regra.
//
// ATENÇÃO: esta guarda compara em PHP, byte a byte. Ela só vale se o `=` do SQL
// e a UNIQUE KEY concordarem com esse critério — por isso con_chave é
// `COLLATE utf8_bin` na DDL. Enquanto a coluna era utf8_general_ci, que dobra
// caixa E acento, as duas comparações discordavam sobre o que é "a mesma
// chave", e o exploit passava pela fresta: 'REDE_PRINCIPAL' numa conta de
// núcleo escapava desta guarda e mesmo assim era achado pela busca. strtolower()
// não resolveria — o acento também dobra. Trocar a colação da coluna faz as três
// comparações concordarem por construção, e não por convenção.
//
// O trim() abaixo cobre a única folga que sobra no utf8_bin: em MySQL 5.6 a
// comparação de VARCHAR ignora espaço no fim (PAD SPACE), então 'rede_principal '
// ainda casaria na busca. Trimando antes de comparar, a guarda recusa a mais,
// nunca a menos.
function chaves_reservadas()
{
	return array(CONTA_CHAVE_REDE => 'rede', CONTA_CHAVE_CONTRAPARTIDA => 'sistema',
	             CONTA_CHAVE_ESTOQUE => 'estoque', CONTA_CHAVE_PASSAGEM => 'rede');
}


// A conta de passagem, achada pela chave e NUNCA criada aqui: quem cria é a migração. Devolve o
// con_id; 0 quando não há (instalação sem a migração); null quando a consulta não roda. Quem
// recusa algo por ela recusa também no null, porque aí não dá para saber.
function conta_de_passagem()
{
	$res = executa_sql("SELECT con_id FROM contas WHERE con_chave = " . prep_para_bd(CONTA_CHAVE_PASSAGEM));
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	return $row ? (int)$row['con_id'] : 0;
}


// Toda conta nasce por aqui. A coerência entre con_tipo e o campo de vínculo é
// regra que o banco não consegue impor: o MySQL 5.6 aceita CHECK na DDL e o
// ignora em silêncio, e com sql_mode vazio um '' vira 0 sem reclamar. Porta
// única, então, em vez da mesma checagem repetida em cada chamador.
//
// Cada tipo exige o seu vínculo — e 'rede' exige con_nome porque, sem rótulo,
// duas contas da Rede ficam indistinguíveis, e são justamente as contas
// pessoais que consolidam a Rede.
//
// Exigir não é excluir só para os campos livres. con_nome (rótulo de exibição) e
// con_chave (identidade estável) servem a qualquer tipo, então um núcleo com
// con_nome é legítimo. Já con_usr/con_nuc/con_forn dizem o que a conta é —
// vínculo de outro tipo é recusado, e todo campo informado passa pelo mesmo
// crivo, não apenas o exigido.
//
// Devolve o con_id, ou null se o tipo for desconhecido, o vínculo faltar ou o
// INSERT falhar — nunca o id_inserido() de um INSERT que não aconteceu.
function cria_conta($tipo, $campos = array())
{
	$vinculo = array(
		'cestante' => 'con_usr',
		'nucleo'   => 'con_nuc',
		'produtor' => 'con_forn',
		'rede'     => 'con_nome',
		// 'sistema' é conta de encanamento, não de gente: contas_de_destino_por_grupo
		// filtra por tipo e nunca a oferece como destino de pagamento.
		'sistema'  => 'con_nome',
		// 'estoque' é ativo da Rede, não encanamento — merece tipo próprio para se
		// distinguir na lista de contas. Fica fora dos destinos pelo mesmo filtro.
		'estoque'  => 'con_nome',
	);

	if (!isset($vinculo[$tipo])) return null;

	$campo = $vinculo[$tipo];
	if (!isset($campos[$campo])) return null;

	// Chave reservada só nasce no tipo dono dela. con_chave é campo livre quanto
	// à forma — qualquer tipo pode ter uma chave —, mas não quanto ao conteúdo:
	// uma chave reservada carrega a identidade de uma conta específica, e quem a
	// busca não filtra con_tipo.
	$reservadas = chaves_reservadas();
	$chave_pedida = isset($campos['con_chave']) ? trim((string)$campos['con_chave']) : '';
	if (isset($reservadas[$chave_pedida]) && $reservadas[$chave_pedida] !== $tipo) return null;

	// Texto que qualquer tipo pode ter: con_nome rotula, con_chave identifica.
	$livres = array('con_nome', 'con_chave');

	$colunas = array('con_tipo');
	$valores = array(prep_para_bd($tipo));
	foreach (array('con_usr', 'con_nuc', 'con_forn', 'con_nome', 'con_chave') as $col)
	{
		if (!isset($campos[$col])) continue;

		// Vínculo de OUTRO tipo não entra. Os campos livres servem a qualquer
		// tipo, mas con_usr/con_nuc/con_forn dizem o que a conta é — um cestante
		// com con_forn mentiria sobre isso e ainda queimaria a UNIQUE KEY
		// conta_fornecedor, estourando depois num INSERT alheio.
		if (!in_array($col, $livres) && $col !== $campo) return null;

		// O mesmo crivo para TODO campo informado, não só o exigido: sem
		// sql_mode estrito, um '' em con_nuc viraria 0 e queimaria a UNIQUE
		// KEY conta_nucleo do mesmo jeito.
		if (in_array($col, $livres)) { if (trim((string)$campos[$col]) === '') return null; }
		else if (!is_numeric($campos[$col]) || $campos[$col] <= 0)  return null;

		$colunas[] = $col;
		$valores[] = prep_para_bd($campos[$col]);
	}

	$sql = "INSERT INTO contas (" . implode(", ", $colunas) . ") VALUES (" . implode(", ", $valores) . ")";
	if (!executa_sql($sql)) return null;

	return id_inserido();
}


// A conta nasce no primeiro lançamento, não ao abrir a tela: assim a tabela não
// enche de contas vazias de gente que nunca movimentou. As telas listam todos os
// cestantes do núcleo, tenham conta ou não — quem não tem aparece com saldo zero.
//
// A busca é só por con_usr: nem con_archive, nem con_tipo. A UNIQUE KEY
// conta_usuario é sobre con_usr sozinho, então a linha que tiver aquele con_usr
// É a conta daquele cestante — não existe segunda para desempatar.
//
// Filtrar por qualquer coluna editável reintroduz o defeito que a conta da Rede
// já teve: arquivada ou com o con_tipo trocado, a conta deixaria de ser achada,
// o INSERT seguinte bateria na UNIQUE, e conta_do_cestante devolveria null — o
// cestante ficaria SEM CONTA para sempre, com lanca_transacao recebendo null e
// deixando de gravar calado. Achar a linha, qualquer que seja o estado dela, é o
// comportamento certo.
//
// Consulta que FALHA sai por null e NÃO passa pelo cria_conta: não saber se a
// conta existe é diferente de saber que ela não existe, e criar por cima de uma
// pergunta sem resposta é pedir uma segunda conta para quem já tem uma. Hoje a
// UNIQUE KEY conta_usuario recusaria esse INSERT, mas contar com uma rede que o
// código não sabe que tem é o defeito, não a proteção.
//
// A guarda tem teste, e ele quebra o SELECT de propósito: a suíte sombreia
// `contas` com uma TEMPORARY TABLE sem a coluna con_id, o que faz o servidor
// recusar esta busca (ERROR 1054) e deixa de pé o INSERT do cria_conta, que não
// menciona con_id. CREATE e DROP TEMPORARY TABLE não fazem COMMIT implícito
// (ALTER numa temporária faz — só estes dois é que são exceção), então a
// transação da suíte sobrevive. A mesma sombra cobre conta_da_rede().
//
// Sem esta guarda o INSERT entra e a função devolve 0, não null — id_inserido()
// numa tabela sem AUTO_INCREMENT devolve 0. Por isso a asserção lá é `=== null`:
// escrita como `!$conta` ela passaria também na versão defeituosa.
function conta_do_cestante($usr_id, $criar = false)
{
	$res = executa_sql("SELECT con_id FROM contas WHERE con_usr = " . prep_para_bd($usr_id));
	if (!$res) return null;              // a consulta não rodou: não dá para concluir nada
	if ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) return (int)$row['con_id'];

	if (!$criar) return null;

	return cria_conta('cestante', array('con_usr' => $usr_id));
}


// A Rede tem uma conta principal, que é a contraparte dos débitos de entrega.
// Contas pessoais que consolidam a Rede (con_tipo='rede' com con_nome próprio)
// são outras linhas, criadas pela administração.
//
// A busca é por con_chave, NÃO por con_nome. Rótulo é para ler na tela e a
// administração pode mudar; se a identidade dependesse dele, renomear a conta
// faria a chamada seguinte não achar nada e criar uma SEGUNDA conta principal —
// e aí os débitos de entrega passariam a ter duas contrapartes, sem nada no
// banco reclamando. A UNIQUE KEY conta_chave é o que garante que só existe uma.
//
// Pelo mesmo motivo a busca não filtra con_tipo: o tipo também é editável, e
// amarrar a identidade a ele traria de volta o defeito por outra porta. A chave
// é única na tabela inteira e basta sozinha.
//
// A consulta que falha sai por null sem passar pelo cria_conta, pelo mesmo motivo
// detalhado em conta_do_cestante — aqui quem seguraria o estrago seria a UNIQUE
// KEY conta_chave, e o ponto é justamente não depender dela. A sombra sem con_id
// descrita lá recusa esta busca também, e o teste confere as duas de uma vez.
function conta_da_rede()
{
	$chave = CONTA_CHAVE_REDE;
	$nome  = 'Rede Ecológica';

	$res = executa_sql("SELECT con_id FROM contas WHERE con_chave = " . prep_para_bd($chave));
	if (!$res) return null;              // idem conta_do_cestante, e coberta pelo mesmo teste
	if ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) return (int)$row['con_id'];

	return cria_conta('rede', array('con_nome' => $nome, 'con_chave' => $chave));
}

// A conta de contrapartida. Mesma forma de conta_da_rede(): busca por con_chave, cria
// se não houver, e a UNIQUE da chave garante que só existe uma.
//
// Ela existe porque o razão exige duas pernas somando zero, e metade dos movimentos do
// caixa do núcleo não tem ninguém cadastrado do outro lado: quem recebe a despesa é o
// motorista, quem faz a doação é alguém sem conta. Antes, essas pernas iam para a conta
// da Rede — o que dizia que a Rede assumira aquele custo, e deixou de ser verdade
// quando a despesa virou custo do próprio núcleo, medido no resultado.
//
// NINGUÉM ESCOLHE ESTA CONTA numa tela, e é de propósito: ela não carrega informação. O
// que interessa — qual núcleo, que tipo, que categoria, quanto, quando — está todo na
// perna do CAIXA, que é a que o resultado e o fluxo de caixa leem.
function conta_de_contrapartida()
{
	$chave = CONTA_CHAVE_CONTRAPARTIDA;

	$res = executa_sql("SELECT con_id FROM contas WHERE con_chave = " . prep_para_bd($chave));
	if (!$res) return null;
	if ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) return (int)$row['con_id'];

	return cria_conta('sistema', array(
		'con_nome'  => 'Contrapartida (despesas e receitas fora do sistema)',
		'con_chave' => $chave,
	));
}


// O débito é derivado enquanto a chamada pode mudar — é a mesma conta que o
// Quadro de Cestantes já faz (cestantes_quadro.php:356-369 monta o valor,
// :496-506 aplica a taxa). Não existe cópia gravada que possa divergir da
// entrega.
//
// O preço vem casado pela janela de validade do produto com a data da ENTREGA:
// produtos tem prod_auto_inc como chave e prod_id como chave NÃO única, ou seja,
// editar um produto cria linha nova e a antiga guarda o preço da época. Cobrar
// pelo preço de hoje uma entrega de 2014 seria cobrar outro valor.
//
// A passagem por chamadaprodutos não é decoração: o Quadro exige
// chaprod_disponibilidade <> '0' e a base de produção tem 75 linhas entregues
// sobre produto marcado indisponível na chamada. Sem este filtro o débito
// derivado divergiria da tela para esses cestantes — e a tela é a conferência
// que a Rede já faz. O JOIN aqui é interno onde o Quadro usa LEFT: nenhuma linha
// entregue da base está sem par em chamadaprodutos, e o próprio filtro de
// disponibilidade no WHERE já reduz o LEFT do Quadro a interno.
//
// GROUP BY cha_id agrupa por pedido sem precisar dizê-lo: a UNIQUE KEY
// (ped_usr, ped_cha) garante um pedido por cestante em cada chamada, então
// ped_usr_associado é constante dentro do grupo.
//
// 'congelavel' diz se o prazo contábil já passou. Quando passa, os insumos estão
// travados (entrega_cestante.php:22 e :44 recusam gravação fora do prazo) e o
// número pode virar lançamento sem risco de divergir depois.
//
// CONTRATO — null e array() NÃO são a mesma coisa aqui:
//   array()  a consulta rodou e o cestante não deve nada
//   null     a consulta NÃO rodou (servidor recusou, ou não há conexão)
// Quem chama tem de tratar os dois diferente. Vazio é uma afirmação sobre a
// dívida; null é a ausência de resposta. Num módulo de dinheiro, responder "não
// deve nada" a uma pergunta que não chegou a ser feita é a resposta mais perigosa
// que existe — a tela diria ao cestante que ele está quite. Diante de null a tela
// mostra erro, nunca zero. (Prova em test-financeiro.php: com ONLY_FULL_GROUP_BY
// esta consulta é recusada e a função devolve null.)
function debitos_derivados($usr_id)
{
	$usr_bd = prep_para_bd($usr_id);

	// cha_dt_min, cha_aplica_taxa_nucleo e ped_nuc decidem o acréscimo do núcleo
	// (taxa_nucleo.inc.php). Entram no SELECT e NÃO no GROUP BY: há um pedido só por
	// cestante e chamada (chave única em pedidos), e o teste de consulta recusada
	// (test-financeiro.php) depende de ONLY_FULL_GROUP_BY recusar esta consulta.
	$sql = "SELECT c.cha_id, pt.prodt_nome, c.cha_dt_entrega, c.cha_taxa_percentual, p.ped_usr_associado, ";
	$sql.= "c.cha_dt_min, c.cha_aplica_taxa_nucleo, p.ped_nuc, ";
	$sql.= "SUM(IF(p.ped_usr_associado = '0', pr.prod_valor_venda_margem, pr.prod_valor_venda) * pp.pedprod_entregue) valor_entregue, ";
	$sql.= "((c.cha_dt_prazo_contabil IS NOT NULL) AND (c.cha_dt_prazo_contabil <= NOW())) congelavel ";
	$sql.= "FROM pedidos p ";
	$sql.= "JOIN chamadas c ON c.cha_id = p.ped_cha ";
	$sql.= "JOIN pedidoprodutos pp ON pp.pedprod_ped = p.ped_id ";
	$sql.= "JOIN chamadaprodutos cp ON cp.chaprod_cha = c.cha_id AND cp.chaprod_prod = pp.pedprod_prod ";
	$sql.= "JOIN produtos pr ON pr.prod_id = pp.pedprod_prod ";
	$sql.= "  AND pr.prod_ini_validade <= c.cha_dt_entrega AND pr.prod_fim_validade >= c.cha_dt_entrega ";
	$sql.= "LEFT JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt ";
	$sql.= "WHERE p.ped_usr = $usr_bd AND p.ped_fechado = 1 ";
	$sql.= "AND cp.chaprod_disponibilidade <> '0' ";
	$sql.= "AND pp.pedprod_entregue > 0 ";
	$sql.= "AND c.cha_dt_entrega >= " . prep_para_bd(DATA_CORTE_FINANCEIRO) . " ";
	$sql.= "GROUP BY c.cha_id ";
	// O desempate por cha_id não é enfeite. Sem ele o servidor devolve os empates de
	// data na ordem que quiser, e ele exerce essa liberdade: na cópia de produção o
	// cestante 379 tem 411 linhas derivadas com 88 datas empatadas, e a mesma consulta
	// devolveu três ordens diferentes em três corridas sobre dados que não mudaram.
	// Quem lê isso no extrato vê a coluna de saldo mudar entre um carregamento e outro,
	// para o mesmo cestante e os mesmos dados. O saldo final comuta, então não é erro
	// de dinheiro — é um extrato que não se repete, e vai para uma tela.
	//
	// O conserto mora AQUI, e não no comparador de extrato_do_cestante(): assim vale
	// para todo chamador de uma vez, e a estabilidade do usort de lá carrega o extrato
	// de graça. cha_id é a PK, então o desempate é total.
	$sql.= "ORDER BY c.cha_dt_entrega, c.cha_id";

	$res = executa_sql($sql);
	if (!$res) return null;              // consulta não rodou — ver o CONTRATO acima

	// O histórico dos acréscimos, lido uma vez. Ilegível é o mesmo null do CONTRATO: sem
	// ele o débito sairia sem o acréscimo, e a tela diria que o cestante deve menos.
	$historico = historico_de_taxas_dos_nucleos();
	if ($historico === null) return null;

	$linhas = array();

	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$entregue = round((float)$row['valor_entregue'], 2);
		// Não associado já paga o preço com margem embutido e nenhuma taxa; o associado
		// paga a da chamada e o acréscimo do núcleo do pedido. 'taxa' é o total das duas.
		$v = valores_da_taxa($entregue,
			taxas_do_pedido($row, $row['ped_nuc'], $row['ped_usr_associado'], $historico));

		$linhas[] = array(
			'cha_id'         => $row['cha_id'],
			'prodt_nome'     => $row['prodt_nome'],
			'cha_dt_entrega' => $row['cha_dt_entrega'],
			'valor_entregue' => $entregue,
			'taxa'           => $v['total'],
			'taxa_rede'      => $v['rede'],
			'taxa_nucleo'    => $v['nucleo'],
			'valor'          => round($entregue + $v['total'], 2),
			'congelavel'     => ((int)$row['congelavel'] === 1),
		);
	}

	return $linhas;
}

// Rótulo da conta que está do OUTRO lado de um lançamento, a partir de uma linha que já
// trouxe con_tipo, con_nome e os nomes de núcleo e fornecedor.
//
// Mora numa função porque o extrato do cestante e o do núcleo montam o mesmo rótulo, e
// duas cópias divergiriam no primeiro dia em que uma mudasse. O prefixo é o mesmo de
// contas_de_destino_por_grupo(), para "Núcleo Urca" não se ler como uma conta da Rede
// chamada "Urca".
function rotulo_de_contraparte($row)
{
	// Cada consulta traz só as colunas de que precisa — o extrato do cestante nunca tem
	// outro cestante do outro lado, e não seleciona usr_nome_curto. Ler chave ausente é
	// warning na tela, então cada leitura passa por isset.
	$campo = function ($nome) use ($row) {
		return isset($row[$nome]) ? trim((string)$row[$nome]) : '';
	};

	switch ($campo('contra_tipo'))
	{
		case 'nucleo':   return 'Núcleo '   . $campo('nuc_nome_curto');
		case 'produtor': return 'Produtor ' . $campo('forn_nome_curto');
		case 'cestante': return $campo('usr_nome_curto');
	}

	return $campo('contra_nome');   // conta da Rede, e o que não se reconhecer
}


// O DESTINO DE UM PAGAMENTO na linha do extrato do cestante: para onde foi o dinheiro — "Produtor Fulano",
// "Núcleo Santa" —, ao lado da descrição. É o mesmo rótulo do campo Destino do lápis
// (rotulo_de_contraparte()). Só em pagamento: entrega e ajuste não têm "para onde".
//
// CONTRATO: string, texto puro (quem imprime escapa); '' quando a linha não é pagamento ou o outro lado não se lê.
function destino_do_pagamento_no_extrato($linha)
{
	if (!is_array($linha) || !isset($linha['tipo']) || $linha['tipo'] !== 'pagamento') return '';
	return isset($linha['contraparte']) ? trim((string)$linha['contraparte']) : '';
}


// O TEXTO DE UMA ENTREGA no extrato do cestante: o tipo da chamada e a data, como o
// núcleo fala dela — "entrega Frescos de 05/09". Num lugar só porque o débito derivado e
// o congelado têm de dizer a mesma coisa. Tipo em branco não deixa espaço solto.
function rotulo_da_entrega($tipo, $dt)
{
	$tipo = trim((string)$tipo);
	$t    = ($dt === null || $dt === '') ? false : strtotime((string)$dt);

	return 'entrega' . ($tipo === '' ? '' : ' ' . $tipo) . ($t ? ' de ' . date('d/m', $t) : '');
}


// Extrato do cestante: uma lista só, com o débito que ainda é DERIVADO da entrega
// e o lançamento que já está GRAVADO no razão, em ordem de data e com o saldo
// somado linha a linha.
//
// Cada linha traz:
//   dt         data do fato (cha_dt_entrega no derivado, tra_dt no gravado)
//   historico  o texto que o cestante lê
//   valor      com sinal, na regra do módulo: negativo deve, positivo tem a receber
//   saldo      o acumulado até esta linha, inclusive
//   situacao   'derivado' ou 'gravado'
//   tra_id     a transação, null quando derivado
//   cha        a chamada de procedência, null quando não há
//
// O SALDO É SOMADO AQUI, na leitura, e nunca gravado. O núcleo lança na segunda um
// pagamento feito na sexta; com saldo gravado, cada lançamento retroativo obrigaria
// a reescrever todas as linhas seguintes — e uma reescrita que falhasse no meio
// deixaria o extrato mentindo em silêncio, que é pior do que não ter extrato. O
// caso do lançamento retroativo tem teste.
//
// CONTRATO — null e array() NÃO são a mesma coisa, pelo mesmo motivo de
// debitos_derivados():
//   array()  as consultas rodaram e não há nada a mostrar
//   null     alguma consulta NÃO rodou
// São DUAS consultas, e as DUAS saem por null: a do débito derivado e a de
// lançamentos. Cada uma tem a sua alavanca na suíte, porque uma guarda sem teste é
// uma guarda que alguém apaga. Diante de null a tela diz "não deu para carregar";
// extrato vazio diria ao cestante que ele está quite, e um extrato só com os
// derivados — se a segunda consulta falhasse calada — cobraria dele o que já foi
// pago. Nenhuma das duas mentiras é aceitável num módulo de dinheiro.
function extrato_do_cestante($usr_id)
{
	$derivados = debitos_derivados($usr_id);
	if ($derivados === null) return null;        // a consulta não rodou — ver o CONTRATO

	// Lançamento gravado e débito já materializado saem da MESMA varredura. Separá-las
	// em duas consultas abriria a chance de as duas discordarem sobre o que já virou
	// lançamento — e a que perdesse a discussão duplicaria ou sumiria com uma linha.
	//
	// O recorte é por c.con_usr, com JOIN em contas, e não por um con_id vindo de
	// conta_do_cestante(): o null daquela função junta "não tem conta" com "a
	// consulta foi recusada", e é exatamente essa diferença que o extrato precisa
	// preservar. Cestante sem conta não tem lançamento nenhum e sai daqui com zero
	// linhas, sem erro. A regra de busca é a MESMA de conta_do_cestante() — só
	// con_usr, sem con_tipo e sem con_archive, que são editáveis — e quem garante
	// uma conta só por cestante é a UNIQUE KEY conta_usuario. Se aquela regra mudar,
	// esta tem de mudar junto.
	//
	// O recorte por cestante é o que mantém a consulta barata: conta_usuario resolve
	// contas numa linha, lancamento_conta traz só os lançamentos dela e a PK de
	// transacoes fecha o par.
	// A CONTRAPARTE sai da OUTRA perna da mesma transação. Sem ela o extrato diz que
	// houve um pagamento de 1.500 e não diz para onde o dinheiro foi — e é justamente
	// isso que a tela de edição precisa mostrar, já que a conta não se edita: quem
	// corrige a descrição tem de poder conferir se o destino está certo antes de
	// decidir se o caso é de ajuste.
	$sql = "SELECT t.tra_id, t.tra_dt, t.tra_tipo, t.tra_cha, t.tra_historico, t.tra_comprovante, t.tra_dt_alteracao, l.lan_valor, ";
	$sql.= "co.con_tipo contra_tipo, co.con_nome contra_nome, co.con_chave contra_chave, n.nuc_nome_curto, f.forn_nome_curto, ";
	$sql.= "ch.cha_dt_entrega cha_dt, ptc.prodt_nome cha_tipo ";
	$sql.= "FROM contas c ";
	$sql.= "JOIN lancamentos l ON l.lan_con = c.con_id ";
	$sql.= "JOIN transacoes t ON t.tra_id = l.lan_tra ";
	$sql.= "LEFT JOIN lancamentos l2 ON l2.lan_tra = t.tra_id AND l2.lan_con <> l.lan_con ";
	$sql.= "LEFT JOIN contas co       ON co.con_id  = l2.lan_con ";
	$sql.= "LEFT JOIN nucleos n       ON n.nuc_id   = co.con_nuc ";
	$sql.= "LEFT JOIN fornecedores f  ON f.forn_id  = co.con_forn ";
	$sql.= "LEFT JOIN chamadas ch     ON ch.cha_id  = t.tra_cha ";
	$sql.= "LEFT JOIN produtotipos ptc ON ptc.prodt_id = ch.cha_prodt ";
	$sql.= "WHERE c.con_usr = " . prep_para_bd($usr_id) . " ";
	$sql.= "ORDER BY t.tra_dt, t.tra_id";

	$res = executa_sql($sql);
	if (!$res) return null;                      // idem — ver o CONTRATO

	$gravadas       = array();
	$materializadas = array();

	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		// A entrega que já virou lançamento sai da lista de derivados: senão o
		// cestante veria a MESMA entrega duas vezes e o saldo dobraria a dívida.
		if ($row['tra_tipo'] === 'debito_entrega' && $row['tra_cha'] !== null)
			$materializadas[(string)$row['tra_cha']] = true;

		$gravadas[] = array(
			'dt'        => $row['tra_dt'],
			// tra_historico é NULLABLE, e o lado derivado sempre monta uma string: sem o
			// cast, o mesmo campo sairia com dois tipos diferentes na mesma lista e quem
			// descobriria seria a tela.
			//
			// O DÉBITO CONGELADO diz o mesmo que o derivado dizia, montado pela chamada: no
			// banco ele guarda só "entrega". Congelar não pode mudar o nome da linha — e ele
			// não se edita (descricao_se_edita), então não há texto próprio a preservar.
			'historico' => ($row['tra_tipo'] === 'debito_entrega' && $row['tra_cha'] !== null)
			               ? rotulo_da_entrega($row['cha_tipo'], $row['cha_dt'])
			               : (string)$row['tra_historico'],
			'editavel'  => descricao_se_edita($row['tra_tipo']),
			'valor'     => (float)$row['lan_valor'],
			'situacao'  => 'gravado',
			// linha já lançada não tem nada pendente de fechamento
			'congelavel' => true,
			// tra_comprovante é nullable; string vazia e null viram a mesma coisa aqui,
			// porque para quem lê a tela "não tem comprovante" é um estado só
			'comprovante' => trim((string)$row['tra_comprovante']),
			// null enquanto ninguém editou a descrição — a tela usa isso para dizer
			// que o texto mudou depois do lançamento
			'editado_em' => $row['tra_dt_alteracao'],
			'tra_id'    => (int)$row['tra_id'],
			'cha'       => ($row['tra_cha'] === null) ? null : (int)$row['tra_cha'],
			// Rótulo da conta do outro lado, com o mesmo prefixo da lista de destinos,
			// para "Núcleo Urca" não se confundir com uma conta da Rede chamada "Urca".
			// '' quando a transação não tem outra perna legível — a tela mostra "—" em
			// vez de afirmar um destino que não conferiu.
			// a conta de passagem, aqui, é o custo da Rede que o cestante pagou
			'contraparte' => ((string)$row['contra_chave'] === CONTA_CHAVE_PASSAGEM)
			                 ? ROTULO_PASSAGEM_CESTANTE : rotulo_de_contraparte($row),
			'tipo'        => (string)$row['tra_tipo'],
		);
	}

	$linhas = array();

	foreach ($derivados as $d)
	{
		if (isset($materializadas[(string)$d['cha_id']])) continue;   // já é lançamento

		// debitos_derivados() devolve o valor POSITIVO — é quanto a entrega custou.
		// Quem o põe na regra de sinal do razão é o extrato: entrega recebida é
		// dívida, logo negativa. Sem a inversão, entrega e pagamento somariam no
		// mesmo sentido e o saldo cresceria a cada entrega.
		//
		// prodt_nome vem de um LEFT JOIN, mas NULL não chega aqui: cha_prodt é NOT
		// NULL com FK para produtotipos, então o par sempre casa. O que chega é nome
		// EM BRANCO — a coluna é NOT NULL e, com sql_mode vazio, um '' entra sem
		// reclamação. Concatenado seco viraria 'entrega ' com espaço solto e sem
		// dizer de quê; sem nome o extrato diz só 'entrega', e a identidade da
		// chamada fica no campo 'cha', que é onde ela é útil para quem for lançar.
		$nome = trim((string)$d['prodt_nome']);

		$linhas[] = array(
			'dt'        => $d['cha_dt_entrega'],
			'historico' => rotulo_da_entrega($nome, $d['cha_dt_entrega']),
			'editavel'  => false,     // linha derivada não é lançamento: não há o que editar
			'valor'     => -$d['valor'],
			'situacao'  => 'derivado',
			'tra_id'    => null,
			// entrega não é lançamento e não tem comprovante — a chave existe para quem
			// consome não precisar testar a situação antes de ler
			'comprovante' => '',
			// idem: entrega derivada ainda não tem contraparte, porque ainda não é
			// lançamento. Quando a materialização chegar, ela passa a ter.
			'contraparte' => '',
			'tipo'        => '',
			'cha'       => (int)$d['cha_id'],
			// Derivado quer dizer "ainda não virou lançamento", NÃO "ainda pode mudar".
			// Quem responde a segunda pergunta é o prazo contábil, e a tela precisa dos
			// dois para não avisar sobre valor que já está fechado.
			'congelavel' => $d['congelavel'],
		);
	}

	$linhas = array_merge($linhas, $gravadas);

	// Ordena pelo DIA, e no mesmo dia a entrega vem antes de todo o resto: a entrega
	// acontece, depois o pagamento. Dia e entrega primeiro são a regra de
	// extrato_do_produtor(); dentro do dia, este extrato ainda segue a hora, e aquele só
	// o tra_id. Unificar os dois sem olhar isso tira a ordem pela hora daqui.
	//
	// Por que o dia, e não a data e hora: a entrega, congelada ou a confirmar, leva a hora
	// de cha_dt_entrega, que é gravada às 23:59:59; o pagamento leva a data do fato, às
	// 00:00. Pela hora, o pagamento feito no dia da entrega saía primeiro, e o saldo
	// corrido mostrava um crédito que nunca existiu (retorno da equipe em 28/11/2026).
	//
	// Dentro de cada grupo do dia fica a ordem de antes: data e hora; no empate exato, a
	// derivada antes da gravada — e esse empate acontece de verdade, entre a entrega a
	// confirmar e a já congelada do mesmo dia, as duas às 23:59:59; e empate entre linhas
	// da MESMA situação devolve 0, de propósito. usort é estável desde o PHP 8.0, então o empate preserva a ordem de
	// inserção — que para as gravadas é o `ORDER BY t.tra_dt, t.tra_id` da consulta
	// acima, ou seja, os pagamentos do dia na ordem em que foram registrados. Devolver 1
	// diria que cada uma das duas linhas é maior que a outra: comparador não
	// antissimétrico, que o PHP não confere e que embaralha justamente a ordem que o SQL
	// acabou de estabelecer.
	usort($linhas, function($a, $b) {
		$dia_a = substr($a['dt'], 0, 10); $dia_b = substr($b['dt'], 0, 10);
		if ($dia_a !== $dia_b) return ($dia_a < $dia_b) ? -1 : 1;

		$entrega_a = ($a['situacao'] === 'derivado' || $a['tipo'] === 'debito_entrega') ? 0 : 1;
		$entrega_b = ($b['situacao'] === 'derivado' || $b['tipo'] === 'debito_entrega') ? 0 : 1;
		if ($entrega_a !== $entrega_b) return $entrega_a - $entrega_b;

		if ($a['dt'] !== $b['dt'])             return ($a['dt'] < $b['dt']) ? -1 : 1;
		if ($a['situacao'] === $b['situacao']) return 0;
		return ($a['situacao'] === 'derivado') ? -1 : 1;
	});

	// O acumulado é arredondado a cada passo, e não só na exibição. Isso mantém o saldo
	// de toda linha na grade de centavos, que é o número que a tela mostra.
	//
	// NÃO é guarda contra deriva de ponto flutuante: medido, as duas políticas dão o
	// mesmo resultado. lan_valor é decimal(10,2), prod_valor_venda é decimal(6,2) e o
	// valor derivado já sai de dois round(...,2) — toda parcela entra na soma com no
	// máximo duas casas, e o round de cada passo reencaixa na grade antes que sobre
	// deriva para acumular. Divergência exatamente 0,0 somando 411 parcelas (o cestante
	// a cópia de produção tem) e também um teto folgado, com magnitude até 99.999.999,99.
	//
	// Como nenhuma entrada alcançável distingue as duas, nenhum teste desta suíte as
	// distingue. Fica registrado como escolha deliberada e SEM guarda automática, em vez
	// de fingir que há teste segurando — ou de inventar dado impossível para fabricar um.
	$saldo = 0.0;
	foreach ($linhas as $i => $linha)
	{
		$saldo = round($saldo + $linha['valor'], 2);
		$linhas[$i]['saldo'] = $saldo;
	}

	return $linhas;
}


// O PAPEL BETA TESTER, hoje, abre só o que ainda chega aos poucos: o próprio Saldo num núcleo
// que não está na lista do Saldo aberto (pode_ver_o_proprio_saldo(), logo abaixo) e, com a chave
// INFORMAR_PAGAMENTO em 'beta', o informar (pode_informar_pagamento(), que lê o papel direto).
// As finanças da Rede saíram do beta em 05/12/2026: quem tem Responsável Finanças ou
// Administrador alcança o módulo sem ele, pela regra de financas_da_rede_na_sessao(). As finanças
// do próprio núcleo nunca dependeram dele (papel Responsável Finanças do Núcleo). A trava vale
// por TELA, não só no menu: item escondido é conveniência, não impedimento — quem digita o
// endereço chega igual.
//
// A condição diz o que a função IMPÕE, e nada além: papel Beta Tester mais sessão logada. Papel
// de negócio não entra: o Beta não é atalho para a Rede, nem a Rede atalho para o Beta. A função
// se chamava pode_ver_financeiro(), do tempo em que guardava o módulo inteiro; com a Rede fora
// dela, o nome antigo convidava a usá-la como trava de tela da Rede, e ela recusaria quem tem o
// papel de finanças sem o Beta.
//
// Quem discrimina por papel é pode_ver_conta_de(), logo abaixo, onde a distinção morde.
function beta_tester_na_sessao()
{
	return !empty($_SESSION[PAP_BETA_TESTER]) && !empty($_SESSION['usr.id']);
}


// OS NÚCLEOS QUE JÁ VEEM O PRÓPRIO SALDO SEM BETA TESTER. A abertura foi gradual, núcleo a núcleo, conforme quem cuida
// das finanças de cada um confirmava que os números estavam bons para mostrar. A lista mora no settings.php do servidor
// — SALDO_NUCLEOS, ids separados por vírgula —, e não no banco: abrir um núcleo é uma linha de configuração. Ausente ou
// vazia, ninguém além do Beta Tester vê. O valor "todos" abre para todo núcleo (saldo_aberto_para_todos(), logo
// abaixo), e não é lista: aqui ele dá array(). $lista é injetável para a suíte (constante não se redefine).
//
// CONTRATO: array de ids (int), sem repetição; o que não é inteiro positivo é ignorado.
function nucleos_com_saldo_aberto($lista = null)
{
	if ($lista === null) $lista = defined('SALDO_NUCLEOS') ? SALDO_NUCLEOS : '';
	return ids_da_lista($lista);
}


// A LEITURA DE UMA LISTA DE NÚCLEOS do settings.php (SALDO_NUCLEOS): ids separados por vírgula, ponto e
// vírgula ou espaço.
//
// CONTRATO: array de ids (int), sem repetição; o que não é inteiro positivo é ignorado.
function ids_da_lista($lista)
{
	if (!is_string($lista) && !is_int($lista)) return array();

	$ids = array();
	foreach (preg_split('/[\s,;]+/', (string)$lista, -1, PREG_SPLIT_NO_EMPTY) as $p)
		if (ctype_digit($p) && (int)$p > 0) $ids[(int)$p] = (int)$p;

	return array_values($ids);
}


// O SALDO ABERTO PARA TODOS (09/12/2026): SALDO_NUCLEOS = 'todos' abre o próprio Saldo a todo cestante, de qualquer
// núcleo — dezembro é o teste real com todos. Aparado e sem diferença de maiúsculas; qualquer outra coisa, inclusive
// uma lista que contenha "todos" no meio de ids, não é "todos". O "Informar pagamento" não acompanha: ele tem lista
// própria. $lista é injetável como em nucleos_com_saldo_aberto().
//
// CONTRATO: bool.
function saldo_aberto_para_todos($lista = null)
{
	if ($lista === null) $lista = defined('SALDO_NUCLEOS') ? SALDO_NUCLEOS : '';
	if (!is_string($lista)) return false;
	return strtolower(trim($lista)) === 'todos';
}


// QUEM VÊ O PRÓPRIO SALDO (a tela Saldo, o extrato da própria conta): quem tem Beta Tester, como sempre, e todo cestante
// de um núcleo de nucleos_com_saldo_aberto() — ou de qualquer núcleo, com a lista em 'todos' (saldo_aberto_para_todos(),
// 09/12/2026). SÓ ISSO: a conta de outra pessoa segue as regras de pode_ver_conta_de(),
// e as telas da Rede seguem financas_da_rede_na_sessao() — abrir o Saldo de um núcleo não abre tela da Rede a ninguém.
// O contrário também vale: o papel de finanças da Rede alcança qualquer extrato pelas telas dela, mas não ganha o
// item Saldo num núcleo que ainda não abriu.
//
// O núcleo é o da sessão, o do cadastro no login: a pergunta é feita em toda página, pelo menu, e ler o banco a cada
// página custaria uma consulta a todo mundo. Quem muda de núcleo passa a valer no próximo login.
function pode_ver_o_proprio_saldo($lista = null)
{
	if (beta_tester_na_sessao()) return true;
	if (empty($_SESSION['usr.id'])) return false;

	$nuc = isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : null;
	if (!is_string($nuc) && !is_int($nuc)) return false;
	if (!ctype_digit((string)$nuc) || (int)$nuc <= 0) return false;
	if (saldo_aberto_para_todos($lista)) return true;

	return in_array((int)$nuc, nucleos_com_saldo_aberto($lista), true);
}


// AS ABAS DO SALDO PARA TODOS NUMA DATA E HORA (13/12/2026, a pedido da coordenação), sem deploy no dia:
// ABAS_DO_SALDO_TODOS_DESDE, no settings.php, é o momento ('AAAA-MM-DD HH:MM', horário de Brasília) a partir do qual a
// chave das abas vale 'todos'; antes dele, vale ABAS_DO_SALDO como está (por exemplo 'beta'). O horário é lido no fuso de
// São Paulo, qualquer que seja o do PHP. Data vazia, ausente ou que não se lê exatamente nesse formato não abre nada a mais
// (vale ABAS_DO_SALDO). $agora, $chave e $desde são injetáveis para a suíte (constante não se redefine).
//
// CONTRATO: a chave em vigor, 'todos' ou o valor de ABAS_DO_SALDO ('' quando ausente).
function chave_das_abas_do_saldo($agora = null, $chave = null, $desde = null)
{
	if ($chave === null) $chave = defined('ABAS_DO_SALDO') ? ABAS_DO_SALDO : '';
	if ($desde === null) $desde = defined('ABAS_DO_SALDO_TODOS_DESDE') ? ABAS_DO_SALDO_TODOS_DESDE : '';
	if ($agora === null) $agora = time();
	$desde = trim((string)$desde);
	if ($desde === '') return $chave;

	$momento = DateTime::createFromFormat('!Y-m-d H:i', $desde, new DateTimeZone('America/Sao_Paulo'));
	$erros   = DateTime::getLastErrors();   // false quando não houve erro nem aviso (PHP 8.2+)
	if (!$momento || ($erros !== false && ($erros['warning_count'] > 0 || $erros['error_count'] > 0))) return $chave;
	if ($momento->format('Y-m-d H:i') !== $desde) return $chave;   // dia ou hora que "transbordam" não valem

	return ((int)$agora >= $momento->getTimestamp()) ? 'todos' : $chave;
}


// AS ABAS DO SALDO (12/12/2026, a pedido da coordenação): Equilíbrio do núcleo e Caixa da Rede, só leitura, ao lado do
// próprio extrato. A CHAVE é a constante ABAS_DO_SALDO, no settings.php, no padrão de INFORMAR_PAGAMENTO: 'beta' abre só
// para quem tem Beta Tester, 'todos' para todos — sempre só para quem já vê o próprio Saldo —, e qualquer outro valor,
// inclusive a constante ausente, deixa desligado. Ausente é desligado de propósito: o código sobe sem a constante, e as
// abas só aparecem quando alguém a escreve no servidor. Aparada e sem diferença de maiúsculas, como o 'todos' do Saldo.
//
// É UMA PORTA SÓ DE LEITURA, separada das de Finanças: pode_lancar_no_caixa() e nucleo_do_caixa_em_foco() também
// autorizam lançar, e alargá-las para o cestante abriria o caixa dos núcleos. A barra do Saldo e as duas páginas das abas
// perguntam aqui. $chave e $lista_saldo são injetáveis para a suíte (constante não se redefine).
//
// A CHAVE DA HORA vem de chave_das_abas_do_saldo(): passado o momento de ABAS_DO_SALDO_TODOS_DESDE, é 'todos'.
//
// CONTRATO: bool. Sem login, ou sem ver o próprio Saldo, nega.
function pode_ver_abas_do_saldo($chave = null, $lista_saldo = null)
{
	if ($chave === null) $chave = chave_das_abas_do_saldo();
	if (!is_string($chave)) return false;
	$chave = strtolower(trim($chave));

	if ($chave === 'beta')
	{
		if (!beta_tester_na_sessao()) return false;
	}
	else if ($chave !== 'todos') return false;

	return pode_ver_o_proprio_saldo($lista_saldo);
}


// O aviso de novidade das duas abas, como o do Saldo (conta_cestante.php): em teste, e a quem avisar.
function aviso_das_abas_do_saldo()
{
	echo('<div class="alert alert-info hidden-print"><strong>Novidade em teste:</strong> o Equilíbrio do núcleo e o Caixa da '
	   . 'Rede abriram para todos os cestantes, em teste e validação. Se algum valor parecer errado, avise quem cuida das '
	   . 'finanças do seu núcleo.</div>' . "\n");
}


// Quem alcança a conta de quem. Escopo por núcleo IMPOSTO, não sugerido: em
// cestantes.php:18 o núcleo é um padrão vindo de request_get, que outro núcleo na URL
// contorna. Numa tela de dinheiro isso não serve, então o vínculo é conferido no banco.
//
// A POLARIDADE DA FALHA AQUI É A INVERSA da do resto do módulo, e é de propósito.
// debitos_derivados() e extrato_do_cestante() devolvem null quando a consulta não
// roda, porque responder "não deve nada" a uma pergunta que não chegou a ser feita
// engana o cestante. Aqui a consulta que não roda cai no `return false` do fim: acesso
// NEGADO. Falhar para o lado fechado numa checagem de permissão protege; falhar para o
// valor vazio num cálculo de dinheiro mente. As duas regras não se unificam — e a
// desta função tem teste próprio, com a consulta quebrada de propósito.
// QUEM ALCANÇA O DINHEIRO DE TODO NÚCLEO, e não só o do próprio. É a mesma pergunta
// que quatro telas e três funções de permissão faziam cada uma por conta própria, com
// a lista de papéis copiada em sete lugares. Sete cópias de uma regra de acesso é uma
// regra que vai divergir — e a divergência aparece como alguém alcançando o caixa de
// um núcleo que não é dele, que é o erro que este módulo não pode cometer.
//
// Responsável Entrega NÃO entra aqui. Já entrou, para consertar o dinheiro que a entrega gera;
// com o papel Responsável Finanças do Núcleo, o dinheiro de cada núcleo é de quem tem o papel, e
// corrigir entrega não é corrigir dinheiro.
//
// HOJE A RÉGUA É A DE financas_da_rede_na_sessao() — sessão logada E Responsável Finanças ou
// Administrador, sem Beta Tester desde 05/12/2026 —, e esta função pergunta a ela em vez de
// guardar uma cópia. São duas perguntas de nome diferente (alcançar todo núcleo; conciliar a
// Rede) com a mesma resposta; se um dia esta ganhar papel que não concilia nada (ver
// pode_lancar_ajuste()), é aqui que se separa. Falha fechada sozinha porque aquela falha: sem
// usuário na sessão, nega.
function alcanca_todo_nucleo()
{
	return financas_da_rede_na_sessao();
}


function pode_ver_conta_de($usr_id)
{
	// usr_id chega da URL. Inteiro positivo ou nada: o que não é id não vira consulta.
	// Não é zelo abstrato — com o sql_mode vazio deste servidor o banco NÃO recusa
	// texto colado num id. Medido nesta cópia de produção: `usr_id = '1 abc'` devolve a
	// linha do usr_id 1, com warning 1292 e mais nada.
	// Só string e int passam: ?usr_id[]=1 entrega array a request_get, e converter
	// array em string emitiria warning na tela.
	if (!is_string($usr_id) && !is_int($usr_id)) return false;
	if (!ctype_digit((string)$usr_id) || (int)$usr_id <= 0) return false;

	// Antes da consulta por núcleo, e não dentro dela: quem alcança todo núcleo não pode
	// depender de uma busca que falha FECHADA (ver a nota de polaridade acima), senão a
	// recusa viraria intermitente para quem deveria passar sempre.
	if (alcanca_todo_nucleo()) return true;

	// Quem cuida das finanças de um núcleo alcança os cestantes dele, SEM Beta Tester: o papel
	// Responsável Finanças do Núcleo abre sozinho as finanças do próprio núcleo. O vínculo é
	// conferido no banco, e não no que veio na URL; consulta que não roda não concede.
	$nuc_fin = nucleo_das_financas_da_sessao();
	if ($nuc_fin)
	{
		$sql = "SELECT usr_id FROM usuarios WHERE usr_id = " . prep_para_bd($usr_id);
		$sql.= " AND usr_nuc = " . prep_para_bd($nuc_fin);
		$res = executa_sql($sql);
		if ($res && mysqli_num_rows($res)) return true;
	}

	// O PRÓPRIO extrato (Saldo): quem tem Beta Tester e, desde 04/12/2026, os cestantes dos núcleos com o Saldo aberto
	// (pode_ver_o_proprio_saldo()). Só a própria conta; a de outra pessoa não passa por aqui.
	$sessao = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null;
	if ((is_string($sessao) || is_int($sessao)) && ctype_digit((string)$sessao)
	    && (int)$sessao === (int)$usr_id && pode_ver_o_proprio_saldo()) return true;   // o próprio

	return false;
}


// QUEM CORRIGE O DINHEIRO DE QUEM. Finanças e Administrador alcançam qualquer conta; quem
// cuida das finanças de um núcleo (papel Responsável Finanças do Núcleo) alcança o caixa dele e
// os cestantes dele, que é onde enxerga a diferença antes de qualquer outra pessoa. Ninguém mais.
//
// As contas da Rede ficam com Finanças e Administrador: quem cuida do caixa da Rede é
// quem o concilia contra o extrato do banco.
//
// Falha fechada sozinha, mesmo onde quem chama já perguntou: sem o papel da Rede e sem o
// papel do núcleo, nega antes de consultar.
//
// Consulta que não roda NEGA — a polaridade das checagens de permissão deste módulo, a
// mesma de pode_ver_conta_de(): falhar para o lado fechado protege.
function pode_lancar_ajuste($con_id)
{
	// Finanças e Administrador (com sessão logada), ou o papel do núcleo. Sem nenhum dos dois,
	// nega antes de consultar.
	$da_rede = financas_da_rede_na_sessao();
	$nuc_fin = nucleo_das_financas_da_sessao();
	if (!$da_rede && !$nuc_fin) return false;

	$res = executa_sql("SELECT con_tipo, con_nuc, con_usr FROM contas WHERE con_id = " . prep_para_bd($con_id));
	if (!$res) return false;
	$con = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$con) return false;

	// Finanças e Administrador, e NÃO alcanca_todo_nucleo(): ajuste é de quem concilia o
	// dinheiro, e aquela régua pode um dia ganhar papel que não concilia nada.
	if ($da_rede) return true;

	if ((string)$con['con_tipo'] === 'nucleo')
		return (int)$con['con_nuc'] === $nuc_fin;

	if ((string)$con['con_tipo'] === 'cestante')
		return pode_ver_conta_de($con['con_usr']);

	// conta da Rede, estoque e contrapartida: só Finanças e Administrador
	return false;
}


// Quem pode LANÇAR pagamento — pergunta diferente de quem pode VER extrato. O cestante
// vê o próprio e não lança nada; quem lança é quem cuida das finanças do núcleo (papel
// Responsável Finanças do Núcleo), o de finanças da Rede ou a administração.
// pode_ver_conta_de() continua sendo quem decide PARA QUEM se lança.
//
// A regra mora numa função por dois motivos. O primeiro é que a mesma pergunta é feita
// em dois lugares — o item do menu e a tela de pagamentos — e duas cópias dela é uma a
// mais do que dá para manter de acordo; é a mesma decisão que o menu.inc.php já registra
// para pode_ver_o_proprio_saldo(). O segundo é que condição escrita solta dentro da
// tela não tem alavanca automática nenhuma: esta tem, no bloco "pagamento" da suíte.
//
// PAP_ADM aqui dentro NÃO reabre a porta que a tarefa anterior fechou. O que ficou para
// trás lá foi `verifica_seguranca(<condição>)`, que valida QUALQUER chamada vinda de
// PAP_ADM sem sequer olhar o parâmetro (common.inc.php:103-110) — para o administrador
// a condição inteira era decorativa. Aqui ela é lida de verdade, dentro de
// alcanca_todo_nucleo(): sessão logada e o papel. Desde 05/12/2026 nenhum dos caminhos passa
// pelo Beta Tester — a Rede saiu do beta, e o papel do núcleo nunca esteve nele.
// O administrador é a primeira asserção do bloco, justamente porque é o caso que decide isso.
function pode_lancar_pagamento()
{
	return alcanca_todo_nucleo() || nucleo_das_financas_da_sessao() > 0;
}


// Traduz o extrato no que a TELA pode afirmar. Devolve um ESTADO, e não um saldo que
// possa vir nulo: em PHP `null < -0.005` e `null > 0.005` são os dois falsos, então um
// saldo nulo descendo a cadeia de comparações sairia pelo ramo final e a tela
// imprimiria "em dia" para um cestante endividado — exatamente o desastre que o
// contrato de null de extrato_do_cestante() existe para impedir. Com estado, esse ramo
// não é alcançável a partir de null.
//
//   indisponivel  a consulta não rodou; não há o que afirmar, e o saldo vem null
//   devedor       deve
//   credor        tem a receber
//   em_dia        a consulta rodou e o saldo é zero — inclusive com extrato vazio
//
// Lista vazia e null são entradas diferentes e saem por estados diferentes: é a
// distinção que debitos_derivados() e extrato_do_cestante() preservam, chegando
// inteira até a tela, que é onde ela vira palavra lida por gente.
// O comprovante vira link, ou não. Devolve a URL quando ela é http/https, e "" para
// qualquer outra coisa — inclusive texto comum, que a tela mostra escapado.
//
// A validação de ESQUEMA é o ponto. O comprovante é texto que alguém digitou, e virar
// href sem conferir aceitaria javascript:… — um clique executando script escolhido por
// quem lançou o pagamento. Lista de permissão, não de bloqueio: o que não é http nem
// https não é link, sem exceção.
function comprovante_como_link($comprovante)
{
	$url = trim((string)$comprovante);
	if ($url === '') return '';
	if (!preg_match('#^https?://[^\s<>"\']+$#i', $url)) return '';

	return $url;
}


function resumo_do_extrato($extrato)
{
	if ($extrato === null) return array('estado' => 'indisponivel', 'saldo' => null);

	// o acumulado da última linha é o saldo; extrato_do_cestante() já o deixa somado
	$saldo = count($extrato) ? end($extrato)['saldo'] : 0.0;

	// Meio centavo em torno de zero conta como em dia. O saldo chega de round(...,2),
	// então nenhuma linha alcançável cai dentro da faixa: ela cobre o zero, e não
	// arredondamento.
	if ($saldo < -0.005) return array('estado' => 'devedor', 'saldo' => $saldo);
	if ($saldo >  0.005) return array('estado' => 'credor',  'saldo' => $saldo);

	return array('estado' => 'em_dia', 'saldo' => $saldo);
}


// A FRASE DO SALDO DO DIA EM MEUS PEDIDOS (09/12/2026): as mesmas palavras do topo da tela do Saldo (#situacao-conta),
// para a pessoa reconhecer o número quando clicar no caminho. Consulta que não rodou não vira número: null, e a tela
// mostra só o caminho, pelo mesmo motivo do contrato de null de extrato_do_cestante().
//
// CONTRATO: string (texto puro; quem imprime escapa), ou null para 'indisponivel' e para o que não é um resumo.
function texto_do_saldo_do_dia($resumo)
{
	if (!is_array($resumo) || !isset($resumo['estado'])) return null;
	$saldo = isset($resumo['saldo']) ? $resumo['saldo'] : null;
	if ($resumo['estado'] === 'credor'  && is_numeric($saldo)) return 'Crédito: R$ ' . formata_moeda($saldo);
	if ($resumo['estado'] === 'devedor' && is_numeric($saldo)) return 'Débito em aberto: R$ ' . formata_moeda(-$saldo);
	if ($resumo['estado'] === 'em_dia') return 'Em dia';
	return null;
}


// Confirma que o cestante existe e devolve o rótulo que a tela mostra. Três estados, e
// nenhum par deles pode se confundir:
//
//   ok            a linha existe; 'nome' é o rótulo, sempre string. A coluna é NULLABLE
//                 (SHOW COLUMNS: Null=YES) e aceita '', então o cast existe para o nome
//                 chegar à tela com um tipo só — hoje nenhuma das 1210 linhas da cópia
//                 de produção está nula ou vazia, o que torna o caso raro, não impossível
//   inexistente   a consulta rodou e não há linha com esse usr_id
//   indisponivel  a consulta não rodou
//
// Existe porque a tela precisa das três, e o `?:` que ela tinha antes fundia as três num
// nome vazio: com ?usr_id=9999999 a página respondia HTTP 200 e o rótulo "em dia" —
// saldo zero porque não há lançamento de um id que não existe, o que não é a mesma coisa
// que alguém estar quite. É a família do contrato de null de debitos_derivados(), por
// outra porta: lá "a pergunta foi recusada", aqui "a pergunta foi feita e não achou nada".
//
// A busca é só por usr_id — sem usr_archive e sem papel. Quem responde "existe" aqui não
// é quem decide quem pode ver: isso já passou pelo pode_ver_conta_de().
function cestante_da_conta($usr_id)
{
	// LEFT JOIN no núcleo por precaução, não por necessidade: usr_nuc é NOT NULL com
	// FK para nucleos, então hoje ele sempre casa. O LEFT mantém a identificação do
	// cestante de pé se essa garantia mudar — mas ninguém deve contar com o ramo
	// 'nucleo' => null, porque não há como alcançá-lo (o UPDATE que tentaria criá-lo
	// é recusado pela FK).
	$sql = "SELECT u.usr_nome_curto, u.usr_nuc, n.nuc_nome_curto FROM usuarios u ";
	$sql.= "LEFT JOIN nucleos n ON n.nuc_id = u.usr_nuc ";
	$sql.= "WHERE u.usr_id = " . prep_para_bd($usr_id);

	$res = executa_sql($sql);
	if (!$res) return array('estado' => 'indisponivel', 'nome' => null, 'nucleo' => null, 'nuc_id' => null);

	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$row) return array('estado' => 'inexistente', 'nome' => null, 'nucleo' => null, 'nuc_id' => null);

	$nucleo = trim((string)$row['nuc_nome_curto']);

	return array(
		'estado' => 'ok',
		'nome'   => (string)$row['usr_nome_curto'],
		// null, e não "", para a tela distinguir "sem núcleo" de núcleo com nome vazio
		'nucleo' => ($nucleo === '') ? null : $nucleo,
		// o id, para o "voltar para Pagamentos Cestantes" abrir a lista do núcleo da pessoa
		'nuc_id' => ((int)$row['usr_nuc'] > 0) ? (int)$row['usr_nuc'] : null,
	);
}


// Destinos possíveis de um pagamento: o caixa do núcleo, uma conta da Rede ou um
// produtor — quando o cestante paga direto para ele.
//
// A lista não é só apresentação: ela é a REGRA, e registra_pagamento() confere contra
// ela o destino que veio do POST. É por isso que conta de CESTANTE fica de fora. Aceita
// como destino, um con_id forjado debitaria a conta de outro cestante, fazendo parecer
// que ele deve mais — e as duas pernas continuariam somando zero. O razão ficaria
// íntegro e errado, que é o único estado que transacoes_desbalanceadas() não pega.
//
// Pela mesma razão a função não cria conta nenhuma, nem a da Rede: validação que grava
// não é validação. Quem cria é conta_do_cestante()/conta_da_rede(), no lançamento.
//
// CONTRATO — null e array() NÃO são a mesma coisa, como no resto do módulo:
//   array()  a consulta rodou e não há destino cadastrado
//   null     a consulta NÃO rodou
// A distinção não é hipotética: hoje, na cópia de produção, `contas` está zerada, e o
// certo é a tela dizer "nenhuma conta de destino cadastrada" — não "não deu para
// carregar". As contas de caixa de núcleo e da Rede são do plano seguinte.
//
// RECORTE: é a única consulta do módulo que não é por cestante nem por núcleo, e é de
// propósito — produtor e conta da Rede não pertencem a núcleo nenhum, e o destino é
// conferido antes de se saber de quem é o pagamento. O que a mantém barata é o tamanho
// da tabela, não o filtro: `contas` é dimensão, com teto de uma linha por cestante
// (1210 hoje) mais 30 núcleos e 205 produtores, e o WHERE já entra pelo índice
// conta_tipo. Medido nesta cópia em 2026-08-28, média de 30 corridas por rodada, cinco
// rodadas: com a tabela como está hoje, zerada, 0,12 a 0,15 ms; com o TETO carregado —
// 1446 contas, sendo 1210 de cestante, 30 de núcleo, 205 de produtor e a da Rede —, 236
// destinos em 0,92 a 1,09 ms, mediana 0,94. Com o buffer pool FRIO, logo depois de o
// container subir, o mesmo teto sai em 1,70 a 1,97 ms: mesmo código, e a diferença é
// disco, não CPU.
// $nuc_prioritario: o núcleo que a tela está mostrando. A ordem da lista é a ordem
// em que a pessoa procura — contas da Rede primeiro, depois o caixa DAQUELE núcleo,
// depois os outros núcleos, e produtores por último. Numa lista de quinze destinos,
// o certo estar em terceiro ou em décimo é a diferença entre conferir e rolar.
//
// $nuc_prioritario muda só a ORDEM, nunca o conteúdo. É condição de a lista exibida
// ser a MESMA que valida: registra_pagamento() chama esta função sem núcleo nenhum,
// e uma tela que oferecesse destino que a fronteira recusa seria pior que destino de
// menos. Por isso caixa de núcleo arquivado sai para todo mundo — quem está num
// núcleo assim paga para a Rede ou direto ao produtor.
// Edita a DESCRIÇÃO de uma transação: histórico e comprovante. Devolve true quando
// gravou, false quando não.
//
// O que NÃO se edita aqui: valor, contas e data. Esses estão na aritmética — o saldo
// é SUM(lan_valor) e o invariante conta pernas — e em partidas dobradas o certo é
// lançar um ajuste, não reescrever o passado. Histórico e comprovante são
// descritivos: nenhuma conta os lê, então mudá-los não move um centavo.
//
// O rastro é obrigatório, e é a razão de esta função existir em vez de um UPDATE na
// tela. transacoes guarda quem CRIOU e quando; sem carimbar quem alterou, a edição
// ficaria invisível e a linha continuaria dizendo que foi registrada por quem a
// criou, na data original.
//
// Autorização é do CHAMADOR: esta função não sabe qual tela a invocou. Quem chama
// tem de ter passado por pode_ver_conta_de() do dono da conta — conta_cestante.php
// faz isso antes de qualquer saída.
// O que se edita pelo lápis. A ENTREGA CONGELADA NÃO: é a entrega já conferida e
// fechada, e o texto dela vem da chamada (rotulo_da_entrega), não de alguém. Sem
// descrição nem comprovante próprios, não há o que corrigir ali — e dinheiro errado
// se corrige com ajuste, como em todo lançamento.
function descricao_se_edita($tra_tipo)
{
	return $tra_tipo !== 'debito_entrega';
}


function edita_descricao_transacao($tra_id, $historico, $comprovante)
{
	if (!is_numeric($tra_id) || (int)$tra_id <= 0) return false;

	// A tela esconde o lápis da entrega congelada, mas o POST chega igual: a regra
	// mora aqui. Consulta que falha também recusa — na dúvida, não grava.
	$res = executa_sql("SELECT tra_tipo FROM transacoes WHERE tra_id = " . prep_para_bd((int)$tra_id));
	$row = $res ? mysqli_fetch_array($res, MYSQLI_ASSOC) : null;
	if (!$row || !descricao_se_edita($row['tra_tipo'])) return false;

	$usr = isset($_SESSION['usr.id']) ? prep_para_bd($_SESSION['usr.id']) : "0";

	$sql = "UPDATE transacoes SET ";
	$sql.= "tra_historico = "     . prep_para_bd(trim((string)$historico))   . ", ";
	$sql.= "tra_comprovante = "   . prep_para_bd(trim((string)$comprovante)) . ", ";
	$sql.= "tra_usr_alteracao = " . $usr . ", ";
	$sql.= "tra_dt_alteracao = NOW() ";
	$sql.= "WHERE tra_id = " . prep_para_bd((int)$tra_id);

	// `=== true`, e não `!== false`. São coisas diferentes aqui: executa_sql()
	// (common.inc.php:389-390) devolve o INTEIRO 0 quando não há conexão, e `0 !== false`
	// é verdadeiro — a função relataria sucesso com nada gravado, e a tela diria
	// "Descrição atualizada" sobre um UPDATE que nunca rodou.
	//
	// mysqli_query devolve exatamente true para UPDATE que deu certo, então é isso que
	// se exige. Sucesso relatado sem gravação é a mesma família de "consulta que falha
	// vira não deve nada" que este módulo já corrigiu em quatro funções.
	return executa_sql($sql) === true;
}


// De quem é a conta que esta transação movimenta, para o chamador poder aplicar
// pode_ver_conta_de(). Devolve o usr_id, ou null quando a transação não toca conta de
// cestante nenhuma (transferência entre núcleo e Rede, por exemplo) ou não existe.
function cestante_da_transacao($tra_id)
{
	$sql = "SELECT c.con_usr FROM lancamentos l ";
	$sql.= "JOIN contas c ON c.con_id = l.lan_con AND c.con_tipo = 'cestante' ";
	$sql.= "WHERE l.lan_tra = " . prep_para_bd($tra_id) . " AND c.con_usr IS NOT NULL ";
	$sql.= "LIMIT 1";

	$res = executa_sql($sql);
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);

	return $row ? (int)$row['con_usr'] : null;
}


// Cria a conta que falta para cada núcleo e cada produtor ATIVO. Devolve quantas
// criou, ou null se a consulta não rodou.
//
// Existe porque conta de núcleo e de produtor não deve ser digitada uma a uma: o
// vínculo já está no cadastro, e o nome sai dele. Só a conta da Rede é criada à mão,
// porque é a única cujo rótulo é uma decisão ("Rede (conta Fulana)").
//
// É idempotente por construção: cria_conta() esbarra na UNIQUE de con_nuc/con_forn
// quando a conta já existe, então rodar de novo não duplica nada. Arquivadas ficam de
// fora — não são destino válido, e criar conta para elas seria criar lixo.
function cria_contas_que_faltam()
{
	$criadas = 0;

	$res = executa_sql("SELECT nuc_id, nuc_nome_curto FROM nucleos WHERE nuc_archive = 0 "
	                 . "AND nuc_id NOT IN (SELECT COALESCE(con_nuc,0) FROM contas WHERE con_tipo = 'nucleo') "
	                 . "ORDER BY nuc_nome_curto");
	if (!$res) return null;
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
		if (cria_conta('nucleo', array('con_nuc' => $row['nuc_id'],
		                               'con_nome' => 'Caixa ' . $row['nuc_nome_curto']))) $criadas++;

	$res = executa_sql("SELECT forn_id, forn_nome_curto FROM fornecedores WHERE forn_archive = 0 "
	                 . "AND forn_id NOT IN (SELECT COALESCE(con_forn,0) FROM contas WHERE con_tipo = 'produtor') "
	                 . "ORDER BY forn_nome_curto");
	if (!$res) return null;
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
		if (cria_conta('produtor', array('con_forn' => $row['forn_id'],
		                                 'con_nome' => $row['forn_nome_curto']))) $criadas++;

	return $criadas;
}


// Renomeia uma conta. Só o rótulo: tipo, vínculo e chave não se editam.
//
// O tipo e o vínculo dizem o que a conta É; trocá-los numa conta que já tem
// lançamento mudaria, em silêncio, de quem é aquele dinheiro. A chave é identidade —
// foi a lição da Task 3, e amarrar identidade a algo editável faz renomear criar uma
// segunda conta sem ninguém perceber.
function renomeia_conta($con_id, $nome)
{
	$nome = trim((string)$nome);
	if (!is_numeric($con_id) || (int)$con_id <= 0) return false;
	if ($nome === '') return false;                 // rótulo em branco vira <option> invisível

	return executa_sql("UPDATE contas SET con_nome = " . prep_para_bd($nome)
	                 . " WHERE con_id = " . prep_para_bd((int)$con_id)) === true;
}


// Arquiva ou desarquiva. Arquivar tira a conta de contas_de_destino() sem apagar
// nada: conta com lançamento não pode ser apagada, e o histórico dela continua
// valendo no extrato de quem movimentou.
function arquiva_conta($con_id, $arquivada)
{
	if (!is_numeric($con_id) || (int)$con_id <= 0) return false;

	return executa_sql("UPDATE contas SET con_archive = " . ($arquivada ? "1" : "0")
	                 . " WHERE con_id = " . prep_para_bd((int)$con_id)) === true;
}


// A lista PLANA, que é o contrato que registra_pagamento() valida. Derivada da
// agrupada de propósito: uma segunda consulta seria uma segunda cópia da regra, e as
// duas poderiam discordar sobre o que é destino válido — a tela oferecendo o que a
// fronteira recusa, ou o contrário.
function contas_de_destino($nuc_prioritario = null)
{
	$grupos = contas_de_destino_por_grupo($nuc_prioritario);
	if ($grupos === null) return null;

	$plana = array();
	foreach ($grupos as $grupo)
		foreach ($grupo['contas'] as $con_id => $rotulo) $plana[$con_id] = $rotulo;

	return $plana;
}


// A mesma lista, repartida para a tela: array de grupos, cada um com 'titulo' e
// 'contas'. Grupo vazio não entra. Mesmos contrato de erro e mesmas regras de
// filtragem da versão plana, porque é ela quem chama esta.
function contas_de_destino_por_grupo($nuc_prioritario = null)
{
	$nuc_bd = (is_numeric($nuc_prioritario) && (int)$nuc_prioritario > 0)
	        ? (int)$nuc_prioritario : 0;

	$sql = "SELECT c.con_id, c.con_tipo, c.con_nome, n.nuc_nome_curto, f.forn_nome_curto, pt.prodt_nome, ";
	// a ordem vive no SQL para o desempate de rótulo, abaixo, receber a lista já pronta
	$sql.= "CASE c.con_tipo ";
	// O NÚCLEO DA PESSOA VEM PRIMEIRO, quando há um em foco. É para onde o cestante
	// paga na esmagadora maioria das vezes — entrega o dinheiro a quem responde pelo
	// núcleo dele —, e deixar as contas da Rede no topo punha a opção mais rara acima
	// da mais comum. Sem núcleo em foco a lista começa pelas contas da Rede, que aí é
	// o destino mais provável.
	$sql.= "  WHEN 'nucleo' THEN IF(c.con_nuc = $nuc_bd, " . ($nuc_bd ? "0" : "2") . ", 2) ";
	// A conta de passagem é da Rede, mas não é caixa: vai para um bloco próprio, "Pagamento de despesa
	// da Rede", logo antes dos produtores (05/12/2026; era o último, "Outro destino"). No informe do
	// cestante a ordem é outra, de propósito: lá os produtores viram uma opção só ("Diretamente a um
	// produtor") e vêm antes da despesa da Rede; aqui eles são a lista inteira, por tipo, e a despesa da
	// Rede fica antes deles. No bloco "Contas da Rede" ela viraria o destino padrão (a primeira pelo
	// nome) e, escolhida uma vez, o destino lembrado de todo pagamento seguinte.
	$sql.= "  WHEN 'rede' THEN IF(c.con_chave = " . prep_para_bd(CONTA_CHAVE_PASSAGEM) . ", 3, 1) ";
	$sql.= "  ELSE 4 END grupo ";
	$sql.= "FROM contas c ";
	$sql.= "LEFT JOIN nucleos n ON n.nuc_id = c.con_nuc ";
	$sql.= "LEFT JOIN fornecedores f ON f.forn_id = c.con_forn ";
	$sql.= "LEFT JOIN produtotipos pt ON pt.prodt_id = f.forn_prodt ";
	// A CONTA DE RESULTADO DA REDE NÃO É DESTINO DE NADA. Ela é do tipo 'rede', então
	// entrava na lista — e vinha PRIMEIRO, o que a tornava a opção pré-selecionada de
	// todo pagamento de cestante e de todo repasse de núcleo. Ela não é um lugar onde
	// dinheiro fica: é a contraparte que acumula o que a Rede absorveu de custo e o que
	// os cestantes lhe devem. Dinheiro registrado ali entraria no resultado sem passar
	// por caixa nenhum, e o saldo de quem de fato está com o dinheiro nunca fecharia.
	//
	// Excluída pela CHAVE, e não chamando conta_da_rede(): aquela função CRIA a conta
	// quando não existe, e uma lista não pode gravar nada por ser aberta.
	//
	// As contas de contrapartida e de estoque já ficavam de fora por serem de outro
	// tipo — esta era a única a vazar.
	$sql.= "WHERE c.con_archive = 0 AND c.con_tipo IN ('nucleo','rede','produtor') ";
	$sql.= "AND (c.con_chave IS NULL OR c.con_chave <> " . prep_para_bd(CONTA_CHAVE_REDE) . ") ";
	$sql.= "AND (c.con_tipo <> 'nucleo' OR n.nuc_archive = 0) ";
	$sql.= "AND (c.con_tipo <> 'produtor' OR f.forn_archive = 0) ";
	// A cota de associação não é destino (05/12/2026): o fornecedor do tipo "Associação" sai das listas do
	// cestante, de Pagamentos e do caixa — e, por elas, também da conferência do servidor.
	$sql.= "AND (c.con_tipo <> 'produtor' OR pt.prodt_nome IS NULL OR TRIM(pt.prodt_nome) <> "
	     . prep_para_bd(TIPO_PRODUTO_ASSOCIACAO) . ") ";
	// Produtores por tipo (o sem tipo por último) e depois pelo nome: a ordem alfabética do
	// tipo é a do banco, que sabe ordenar com acento. Nas outras contas o tipo é sempre nulo,
	// e a ordem delas não muda.
	$sql.= "ORDER BY grupo, (NULLIF(TRIM(pt.prodt_nome), '') IS NULL), pt.prodt_nome, ";
	$sql.= "c.con_nome, n.nuc_nome_curto, f.forn_nome_curto";

	$res = executa_sql($sql);
	if (!$res) return null;              // ver o CONTRATO acima

	$prefixo  = array('nucleo' => 'Núcleo ', 'produtor' => 'Produtor ', 'rede' => '');
	$rotulos  = array();
	$grupo_de = array();
	$tipo_de  = array();

	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$nome = trim((string)$row['con_nome']);
		if ($row['con_tipo'] === 'nucleo')   $nome = trim((string)$row['nuc_nome_curto']);
		if ($row['con_tipo'] === 'produtor') $nome = trim((string)$row['forn_nome_curto']);

		// Rótulo em branco vira <option> invisível, e escolher para onde vai dinheiro
		// não pode virar sorteio. con_nome é NULLABLE, e nuc_nome_curto/forn_nome_curto
		// aceitam '' com o sql_mode vazio deste servidor. O con_id é feio e serve: a
		// linha continua distinguível das outras.
		if ($nome === '') $nome = '#' . (int)$row['con_id'];

		$rotulos[(int)$row['con_id']] = $prefixo[$row['con_tipo']] . $nome;
		$grupo_de[(int)$row['con_id']] = (int)$row['grupo'];
		if ($row['con_tipo'] === 'produtor') $tipo_de[(int)$row['con_id']] = trim((string)$row['prodt_nome']);
	}

	// Rótulo REPETIDO é tão ruim quanto rótulo em branco, e ganha o mesmo desempate.
	// Duas contas com o mesmo texto viram dois <option> idênticos numa tela que move
	// dinheiro: quem escolhe não tem como saber qual é qual, e escolher a errada credita
	// uma conta que não é a contraparte dos débitos de entrega.
	//
	// Não é hipótese. Medido em 2026-08-28, em transação, nesta cópia de produção:
	// conta_da_rede() cria a conta principal com con_chave, e
	// cria_conta('rede', array('con_nome' => 'Rede Ecológica')) logo depois é ACEITA —
	// as duas convivem e saíam daqui com texto idêntico e con_id diferentes. É o minor
	// que a Task 1 adiou dizendo "vira regra em PHP"; a Task 3 fechou a IDENTIDADE
	// (con_chave, utf8_bin) e ninguém tinha fechado o RÓTULO.
	//
	// O desempate é aqui, e não em cria_conta(): con_nome é editável, então proibir nome
	// repetido na criação só empurraria o mesmo estado para o UPDATE seguinte. Aqui a
	// regra vale para toda lista montada, venha a duplicata de onde vier.
	//
	// TODAS as repetidas recebem o sufixo, não só da segunda em diante: marcar uma só
	// deixaria a outra com o texto limpo, e o leitor continuaria sem saber qual das duas
	// é "a" conta.
	//
	// Custo da passada extra, medido em 2026-08-28 alternando as duas versões na mesma
	// máquina quente, com o teto carregado (1446 contas, 236 destinos), 30 corridas por
	// medição e 5 medições de cada lado: mediana 0,94 ms COM o desempate e 0,95 ms SEM.
	// A diferença é −0,01 ms, ou seja não se separa do ruído.
	$quantos  = array_count_values($rotulos);
	$destinos = array();

	foreach ($rotulos as $con_id => $rotulo)
		$destinos[$con_id] = ($quantos[$rotulo] > 1) ? $rotulo . ' #' . $con_id : $rotulo;

	// Reparte na ordem em que já vieram do SQL. Sem núcleo em foco os grupos 1 e 2 são
	// a mesma coisa — "o núcleo desta tela" não existe — e viram um bloco só.
	$em_foco = (is_numeric($nuc_prioritario) && (int)$nuc_prioritario > 0);
	$titulos = array(
		0 => 'Núcleo deste painel',
		1 => 'Contas da Rede',
		2 => $em_foco ? 'Outros núcleos' : 'Núcleos',
		3 => 'Pagamento de despesa da Rede',
		4 => 'Produtores',
	);

	// A CHAVE é para o código, e o título para a tela: a tela de pagamentos decide pelo
	// grupo o que pode virar destino lembrado, e não pode depender da redação do título.
	$chaves = array(0 => 'nucleo_em_foco', 1 => 'rede', 2 => 'nucleos', 3 => 'passagem', 4 => 'produtores');

	// PRODUTORES POR TIPO: um bloco para cada tipo de produto do cadastro do fornecedor
	// ("Produtores · Secos"), na ordem que o SQL deu. Eram 85 nomes num bloco só, e quem
	// registra o pagamento procura pelo tipo. A chave continua 'produtores' em todos: é por
	// ela que a tela de pagamentos decide que produtor não vira destino lembrado.
	$grupos = array();
	foreach ($destinos as $con_id => $rotulo)
	{
		$g = isset($grupo_de[$con_id]) ? $grupo_de[$con_id] : 4;
		$k = (string)$g;
		$titulo = $titulos[$g];
		if ($g === 4)
		{
			$tipo = isset($tipo_de[$con_id]) ? $tipo_de[$con_id] : '';
			$k = '4|' . $tipo;
			$titulo = 'Produtores · ' . ($tipo !== '' ? $tipo : 'sem tipo');
		}
		if (!isset($grupos[$k])) $grupos[$k] = array('titulo' => $titulo, 'chave' => $chaves[$g], 'contas' => array());
		$grupos[$k]['contas'][$con_id] = $rotulo;
	}

	// Grupo vazio não entra: um <optgroup> sem opção vira um rótulo solto na lista.
	return array_values($grupos);
}


// Só os blocos de produtor de contas_de_destino_por_grupo(), para o seletor de produtor
// do caixa do núcleo: as mesmas contas, os mesmos rótulos e a mesma ordem por tipo da tela
// de pagamentos. Mesmo contrato: null quando a consulta não rodou, array() sem produtor.
function produtores_por_tipo()
{
	$grupos = contas_de_destino_por_grupo();
	if ($grupos === null) return null;

	$so_produtores = array();
	foreach ($grupos as $grupo) if ($grupo['chave'] === 'produtores') $so_produtores[] = $grupo;
	return $so_produtores;
}


// DESPESA DA REDE PEDE DESCRIÇÃO (05/12/2026): o pagamento que vai para a conta de passagem é uma despesa da Rede paga
// por alguém (núcleo ou cestante), e a Rede só o casa com a despesa se souber o que foi pago. Verdadeiro quando o
// destino é a passagem e a descrição está vazia (ou só espaços, ou não é texto). Sem a passagem — ou sem conseguir
// lê-la —, falso: quem confere se o destino existe é a lista de destinos de cada caminho.
function falta_descricao_da_despesa_da_rede($destino, $descricao)
{
	if (!is_numeric($destino)) return false;
	$pas = conta_de_passagem();
	if (!$pas || (int)$destino !== (int)$pas) return false;
	return !(is_string($descricao) || is_int($descricao)) || trim((string)$descricao) === '';
}

// O pagamento credita o cestante e debita quem recebeu o dinheiro. Não se amarra a
// chamada nenhuma: uma entrega pode reunir três chamadas, e o que importa é que o
// crédito cubra o saldo.
//
// O DESTINO É CONFERIDO AQUI, e não só no <select> da tela. O <select> oferece apenas
// os destinos legítimos, mas um POST carrega qualquer con_id — e o efeito de um destino
// forjado está descrito em contas_de_destino(). A função é a fronteira; a tela é
// conveniência.
//
// Lista indisponível recusa: não se confere destino contra uma lista que não veio. A
// polaridade aqui é a de pode_ver_conta_de(), e não a de debitos_derivados() — diante
// da dúvida, uma checagem fecha. O caminho tem teste, com a consulta quebrada de
// propósito, e a alavanca é a versão que "conserta" a tela deixando passar.
//
// O que esta função NÃO faz é autorizar. Quem alcança a conta de quem é
// pode_ver_conta_de(), chamada linha a linha pela tela. Fundir as duas trocaria uma
// consulta de permissão recusada no meio do lote por um null indistinguível de destino
// inválido, e amarraria a $_SESSION uma função que o script agendado do plano seguinte
// vai querer chamar sem sessão nenhuma.
//
// A conferência do destino vem ANTES de conta_do_cestante($usr_id, true), e a ordem
// importa: o `true` cria conta, e destino forjado não pode fazer nascer conta vazia.
//
// A frase acima vale para o DESTINO, e só. Passada esta linha a conta do cestante já
// nasceu, e um lançamento que falhe depois — valor inválido, INSERT recusado — deixa
// essa conta comitada, vazia, com saldo zero. Conferido em 2026-08-28: a função devolve
// null e a conta fica na tabela.
//
// Fica assim de propósito. Conta de cestante vazia é o mesmo estado que a próxima
// chamada de conta_do_cestante($usr_id, true) criaria de qualquer jeito, e conta sem
// lançamento soma zero — não move o razão nem aparece como destino, porque
// contas_de_destino() não lista cestante. Já mover a criação para dentro da transação
// de lanca_transacao() mexeria justamente na ordem que garante a recusa do destino
// forjado, que é a propriedade cara deste bloco. Artefato benigno preferido a risco na
// fronteira.
//
// A DESCRIÇÃO ($historico) é o texto que o cestante lê no extrato. Sem ela, "pagamento",
// como sempre foi. É cortada no tamanho da coluna (varchar 200) por CARACTERE, e não por
// byte: cortar por byte partiria um acento ao meio.
//
// Devolve o tra_id, ou null — e no null nenhuma perna é gravada.
function registra_pagamento($usr_id, $dt, $valor, $con_destino, $comprovante, $obs, $historico = null)
{
	// pg_destino[0][] entrega ARRAY onde se espera escalar, e no PHP 8 `isset($a[$k])`
	// com $k array é TypeError — a tela cairia inteira por causa de um nome de campo
	// no POST. Só string e int passam, como em pode_ver_conta_de().
	if (!is_string($con_destino) && !is_int($con_destino)) return null;

	$destinos = contas_de_destino();
	if ($destinos === null)              return null;   // sem lista não há o que conferir
	if (!isset($destinos[$con_destino])) return null;   // destino que a lista não oferece

	$con_cestante = conta_do_cestante($usr_id, true);
	if (!$con_cestante) return null;

	if (falta_descricao_da_despesa_da_rede($con_destino, $historico)) return null;   // a despesa da Rede pede o que foi pago
	$historico = (is_string($historico) || is_int($historico)) ? trim((string)$historico) : '';
	if ($historico === '') $historico = 'pagamento';
	$historico = mb_substr($historico, 0, 200, 'UTF-8');

	return lanca_transacao($dt, 'pagamento', $con_destino, $con_cestante, $valor,
		$historico, array('comprovante' => $comprovante, 'obs' => $obs));
}


// Lê o formulário de lançamento em lote e devolve só as linhas que podem virar
// lançamento, já normalizadas.
//
// Mora aqui, e não solta dentro da tela, porque tela não tem alavanca automática:
// escrita no meio do conta_pagamentos.php nenhuma asserção desta suíte a alcançaria, e
// é justamente esta leitura que transforma texto de POST em dinheiro.
//
// O POST não é fonte de verdade nem sobre a própria forma. sizeof() sobre string é
// TypeError no PHP 8 — um POST com `pg_usr=1`, escalar em vez de array, derrubaria a
// página —, os arrays paralelos podem chegar com tamanhos diferentes, e a data pode não
// ser data: date_format(false, ...) é TypeError pelo mesmo caminho. Linha malformada se
// PULA, não se adivinha.
//
// Devolve array('linhas' => array(...), 'ignoradas' => int). Separar "em branco" de
// "ignorada" é o que deixa a tela dizer a verdade: no painel de 35 cestantes, 34 linhas
// em branco são o caso normal e não são recusa nenhuma, enquanto uma linha PREENCHIDA
// que não pôde ser lida é recusa, e quem lançou precisa saber. Um "3 pagamentos
// registrados" que engole as outras duas é a mesma mentira que o módulo inteiro existe
// para não contar.
//
// O que NÃO passa por aqui: autorização (é pode_ver_conta_de(), chamada linha a linha
// pela tela) e a legitimidade do destino (é registra_pagamento). Os dois campos saem
// daqui como vieram, de propósito — cada guarda confere o seu.
function linhas_de_pagamento($campos)
{
	$vazio = array('linhas' => array(), 'ignoradas' => 0);

	// POST que não tem a forma de lote não tem linha para ignorar: não é formulário
	// meio preenchido, é outra coisa.
	foreach (array('pg_usr', 'pg_dt', 'pg_valor', 'pg_destino') as $c)
		if (!isset($campos[$c]) || !is_array($campos[$c])) return $vazio;

	$linhas    = array();
	$ignoradas = 0;

	// As chaves saem de pg_usr, que é a coluna que identifica a linha; as outras são
	// consultadas por essa chave em vez de por posição, porque um POST forjado não
	// precisa numerar de 0 a n-1.
	foreach (array_keys($campos['pg_usr']) as $i)
	{
		$bruto = array();
		$falta = false;

		foreach (array('pg_usr' => 'usr', 'pg_dt' => 'dt', 'pg_valor' => 'valor',
		               'pg_destino' => 'destino') as $campo => $nome)
		{
			$v = isset($campos[$campo][$i]) ? $campos[$campo][$i] : null;
			if (!is_string($v) && !is_int($v)) { $falta = true; break; }
			$bruto[$nome] = $v;
		}

		if ($falta) { $ignoradas++; continue; }

		// Linha em branco é o caso normal do painel, e não é recusa.
		$txt = trim((string)$bruto['valor']);
		if ($txt === '') continue;

		// '1.234,56' é como a Rede escreve dinheiro: quem lê é valor_digitado_em_reais().
		$valor = valor_digitado_em_reais($txt);
		if ($valor === null) { $ignoradas++; continue; }

		// Data impossível não pode escorregar para outro dia, calada: quem confere é
		// data_digitada(). E a data tem de cair entre o corte e hoje.
		$data = data_digitada($bruto['dt']);
		if ($data === null || !data_aceita_para_pagamento($data))
		{
			$ignoradas++;
			continue;
		}

		$comprovante = '';
		if (isset($campos['pg_comprovante'][$i]) && is_string($campos['pg_comprovante'][$i]))
			$comprovante = trim($campos['pg_comprovante'][$i]);

		// A descrição é opcional e não recusa a linha: o que não for texto vira vazio, e
		// vazio vira "pagamento" em registra_pagamento(). O is_array() vem antes porque,
		// num texto solto, $campos['pg_descricao'][$i] leria uma LETRA do texto.
		$descricao = '';
		if (isset($campos['pg_descricao']) && is_array($campos['pg_descricao'])
		    && isset($campos['pg_descricao'][$i]) && is_string($campos['pg_descricao'][$i]))
			$descricao = trim($campos['pg_descricao'][$i]);

		$linhas[] = array(
			'usr'         => $bruto['usr'],
			'dt'          => $data,
			'valor'       => (float)$valor,
			'destino'     => $bruto['destino'],
			'comprovante' => $comprovante,
			'descricao'   => $descricao,
		);
	}

	return array('linhas' => $linhas, 'ignoradas' => $ignoradas);
}


// A DATA COMO A REDE DIGITA, dd/mm/aaaa, virando a do banco.
//
// Mora aqui porque duas portas leem data digitada — o lote de pagamentos e a data
// escolhida no topo da tela de pagamentos —, e as duas precisam da mesma recusa.
// '30/02/2026' PARSEIA e escorrega para 02/03 sem devolver false: por isso a conferência
// olha os avisos, e não só o retorno. date_get_last_errors() devolve false quando não há
// nada a relatar (PHP 8.2+), daí o is_array().
//
// O ANO TEM QUATRO DÍGITOS, e a forma é conferida antes: 'Y' aceita '26', e um
// '05/09/26' gravaria o pagamento no ano 0026, que nenhuma tela mostraria perto de
// setembro de 2026.
//
// CONTRATO: 'Y-m-d', ou null quando o texto não é uma data que exista.
function data_digitada($txt)
{
	if (!is_string($txt) && !is_int($txt)) return null;
	$txt = trim((string)$txt);
	if (!preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', $txt)) return null;

	$data  = date_create_from_format('!d/m/Y', $txt);
	$erros = date_get_last_errors();
	if (!$data || (is_array($erros) && ($erros['warning_count'] > 0 || $erros['error_count'] > 0)))
		return null;

	return date_format($data, 'Y-m-d');
}


// A DATA DE UM PAGAMENTO VALE DO CORTE ATÉ HOJE.
//
// Antes do corte mora a abertura, que já conta o que foi pago até ali: um pagamento de
// agosto lançado agora seria contado duas vezes, e o certo é corrigir a abertura com um
// ajuste. Depois de hoje, é dedo — 2062 no lugar de 2026. Ano digitado para trás (2025)
// cai na primeira trava. É o mesmo piso e teto de lanca_ajuste().
//
// CONTRATO: bool. Recebe 'Y-m-d', como sai de data_digitada().
function data_aceita_para_pagamento($dt)
{
	if (!is_string($dt) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) return false;

	return $dt >= substr(DATA_CORTE_FINANCEIRO, 0, 10) && $dt <= date('Y-m-d');
}


// O SALDO NUM DIA DO PASSADO, a partir do extrato que a tela já tem na mão.
//
// É o que a tela de pagamentos mostra e o valor que ela sugere: quanto a pessoa devia ao
// fim do dia escolhido. Sem isso, quem registra hoje os pagamentos de setembro veria o
// saldo de hoje — que já soma as entregas de outubro e novembro —, e o valor sugerido
// cobraria o que ainda não tinha acontecido.
//
// O DIA INTEIRO CONTA. O débito derivado vem datado pela entrega e o pagamento pela data
// digitada, mas há lançamento com hora, e o que entrou às 15h do dia 8 é do dia 8. Por
// isso a comparação é pelos dez primeiros caracteres da data.
//
// SOMA, e não o acumulado da última linha antes da data: a soma não depende de o extrato
// vir ordenado.
//
// CONTRATO: float; null quando o extrato não veio (a consulta não rodou — virar zero
// diria que a pessoa está em dia) ou quando a data não é 'Y-m-d'.
function saldo_na_data($extrato, $dt)
{
	if (!is_array($extrato)) return null;
	if (!is_string($dt) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) return null;

	$saldo = 0.0;
	foreach ($extrato as $linha)
	{
		if (!isset($linha['dt'], $linha['valor'])) continue;
		if (substr((string)$linha['dt'], 0, 10) > $dt) continue;
		$saldo += (float)$linha['valor'];
	}

	return round($saldo, 2);
}


// O ÚLTIMO PAGAMENTO, e não o último lançamento. Com as chamadas fechadas, o débito
// congelado também é linha gravada, e "último: entrega de 12/09" responderia outra
// pergunta. A tela mostra este embaixo do nome, para quem registra ver antes de digitar
// que aquele pagamento talvez já esteja lá.
//
// CONTRATO: a linha do extrato, ou null quando não há pagamento ou o extrato não veio.
function ultimo_pagamento($extrato)
{
	if (!is_array($extrato)) return null;

	$ultimo = null;
	foreach ($extrato as $linha)
	{
		if (!isset($linha['tipo'], $linha['dt']) || $linha['tipo'] !== 'pagamento') continue;
		if ($ultimo === null || (string)$linha['dt'] >= (string)$ultimo['dt']) $ultimo = $linha;
	}

	return $ultimo;
}


// O SALDO DITO EM PALAVRAS, na tela de Pagamentos Cestantes. No razão o sinal é negativo para
// quem deve, e um número com sinal obriga quem lê a lembrar a regra; "débito R$ 87,50" não
// obriga. "Débito" no lugar de "deve" desde 03/12/2026, a pedido de Finanças.
//
// CONTRATO: string sempre. Saldo que não se calculou (null) diz isso, e nunca "em dia".
function texto_do_saldo($saldo)
{
	if ($saldo === null) return "não foi possível calcular";
	if ($saldo < -0.005) return "débito R$ " . formata_moeda(-$saldo);
	if ($saldo >  0.005) return "crédito R$ " . formata_moeda($saldo);
	return "em dia";
}


// QUEM APARECE EM PAGAMENTOS CESTANTES: os cestantes ATIVOS do núcleo, tenham conta ou não,
// e os ARQUIVADOS que ainda têm o que resolver — saldo diferente de zero no dia da tela, ou
// alguma linha do extrato no mês desse dia.
//
// O arquivado sumia da lista, e com ele o que devia: na revisão de um núcleo apareceram uma
// cestante arquivada que pedia e pagava, sem que ninguém a visse na tela, e cinco que deviam
// associação cobrada depois de saírem. Mostrar TODO arquivado com lançamento entupiria a
// lista com quem saiu de conta zerada; o saldo e o movimento do mês são o que pede alguém olhar.
//
// Candidato arquivado é quem tem conta de cestante ou pedido fechado numa chamada com entrega
// desde o corte do financeiro — sem um dos dois, o extrato é vazio. Só para esses o extrato é
// calculado aqui; a lista de ativos não custa nada a mais.
//
// CONTRATO: array de array('usr_id' => int, 'usr_nome_curto' => string, 'arquivado' => bool),
// na ordem do nome; null quando a entrada não serve ou alguma consulta não roda — a tela diz
// que a lista não carregou, em vez de mostrar uma lista mais curta como se fosse a inteira.
function cestantes_para_pagamentos($nuc_id, $dt_ref)
{
	if (!is_string($nuc_id) && !is_int($nuc_id)) return null;
	if (!ctype_digit((string)$nuc_id) || (int)$nuc_id <= 0) return null;
	if (!is_string($dt_ref) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt_ref)) return null;
	$mes = substr($dt_ref, 0, 7);

	$sql = "SELECT u.usr_id, u.usr_nome_curto, u.usr_archive FROM usuarios u ";
	$sql.= "WHERE u.usr_nuc = " . prep_para_bd((int)$nuc_id) . " AND (u.usr_archive = 0 ";
	$sql.= "OR EXISTS (SELECT 1 FROM contas c WHERE c.con_usr = u.usr_id) ";
	$sql.= "OR EXISTS (SELECT 1 FROM pedidos p JOIN chamadas ch ON ch.cha_id = p.ped_cha ";
	$sql.= "WHERE p.ped_usr = u.usr_id AND p.ped_fechado = 1 ";
	$sql.= "AND ch.cha_dt_entrega >= " . prep_para_bd(DATA_CORTE_FINANCEIRO) . ")) ";
	$sql.= "ORDER BY u.usr_nome_curto";

	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$arquivado = ((int)$r['usr_archive'] !== 0);
		if ($arquivado)
		{
			$ext = extrato_do_cestante($r['usr_id']);
			if ($ext === null) return null;
			$mexeu = false;
			foreach ($ext as $l)
				if (isset($l['dt']) && substr((string)$l['dt'], 0, 7) === $mes) { $mexeu = true; break; }
			if (abs((float)saldo_na_data($ext, $dt_ref)) < 0.005 && !$mexeu) continue;
		}
		$lista[] = array('usr_id' => (int)$r['usr_id'], 'usr_nome_curto' => (string)$r['usr_nome_curto'],
						 'arquivado' => $arquivado);
	}

	return $lista;
}


// Quantos dias, para cada lado, um pagamento igual ainda parece o mesmo.
//
// SEIS, e não sete: no histórico real (367 pagamentos de setembro a novembro de 2026,
// inclusive os apagados), todo par legítimo de pagamentos iguais do mesmo cestante estava
// a exatamente 7 dias — quem paga o mesmo valor toda semana. Com 6 dias, o único aviso
// teria sido uma duplicata de verdade (o mesmo pagamento lançado com um dia de
// diferença); com 7, mais dez alarmes falsos, e um aviso que toca toda semana deixa de
// ser lido. A duplicata de exatamente uma semana não se distingue do pagamento semanal
// pelos dados do sistema (nem pelo saldo); quem a pega é a conferência com a planilha.
if (!defined('JANELA_PAGAMENTO_REPETIDO_DIAS')) define('JANELA_PAGAMENTO_REPETIDO_DIAS', 6);


// JÁ HÁ UM PAGAMENTO IGUAL POR PERTO? Mesmo cestante, mesmo valor, até
// JANELA_PAGAMENTO_REPETIDO_DIAS dias antes ou depois.
//
// A tela registra com um Enter, e duas pessoas recuperando o mesmo mês — ou a mesma
// pessoa depois de recarregar a página, ou com a data trocada por um dia — lançariam
// o mesmo pagamento duas vezes.
//
// NÃO RECUSA NADA. Devolve a suspeita, e quem decide é a pessoa, na tela. Só o TIPO
// pagamento conta: crédito por ajuste soma do mesmo lado na conta do cestante, e não é
// o mesmo fato. Pagamento apagado também não: ele sai de transacoes.
//
// CONTRATO: o dia ('Y-m-d') do pagamento igual mais próximo — no empate, o mais
// antigo —, para a pergunta dizer qual é; false quando não há nenhum ou a entrada não
// serve; null quando a consulta não roda (e a tela registra sem perguntar, como antes).
function pagamento_repetido($usr_id, $dt, $valor)
{
	if (!is_string($usr_id) && !is_int($usr_id)) return false;
	if (!ctype_digit((string)$usr_id) || (int)$usr_id <= 0) return false;
	if (!is_string($dt) || !preg_match('/^\d{4}-\d{2}-\d{2}/', $dt)) return false;
	$valor = round((float)$valor, 2);
	if ($valor <= 0) return false;

	$dia = substr($dt, 0, 10);
	$t   = strtotime($dia);
	if ($t === false) return false;
	$de  = date('Y-m-d', strtotime('-' . JANELA_PAGAMENTO_REPETIDO_DIAS . ' days', $t));
	$ate = date('Y-m-d', strtotime('+' . JANELA_PAGAMENTO_REPETIDO_DIAS . ' days', $t));

	// a perna do cestante num pagamento é +valor: ele passa a dever menos
	$sql = "SELECT DATE(t.tra_dt) FROM transacoes t ";
	$sql.= "JOIN lancamentos l ON l.lan_tra = t.tra_id ";
	$sql.= "JOIN contas c ON c.con_id = l.lan_con AND c.con_tipo = 'cestante' ";
	$sql.= "WHERE c.con_usr = " . prep_para_bd((int)$usr_id) . " AND t.tra_tipo = 'pagamento' ";
	$sql.= "AND t.tra_dt >= " . prep_para_bd($de . " 00:00:00") . " ";
	$sql.= "AND t.tra_dt <= " . prep_para_bd($ate . " 23:59:59") . " ";
	$sql.= "AND ABS(l.lan_valor - " . prep_para_bd($valor) . ") < 0.005 ";
	$sql.= "ORDER BY ABS(DATEDIFF(t.tra_dt, " . prep_para_bd($dia) . ")), t.tra_dt ";
	$sql.= "LIMIT 1";

	$res = executa_sql($sql);
	if (!$res) return null;

	$achado = mysqli_fetch_array($res, MYSQLI_NUM);
	return $achado ? (string)$achado[0] : false;
}


// A PERGUNTA da tela quando pagamento_repetido() aponta um dia. Diz o dia do pagamento
// que já existe e, quando não é o mesmo, a distância ("1 dia antes deste"), para a
// pessoa achar o outro no extrato sem fazer conta.
function texto_do_pagamento_repetido($nome, $valor, $dt_existente, $dt_novo)
{
	$quem  = (is_string($nome) && trim($nome) !== '') ? $nome : "Esta pessoa";
	$dia_e = substr((string)$dt_existente, 0, 10);
	$dia_n = substr((string)$dt_novo, 0, 10);

	$txt = $quem . " já tem um pagamento de R$ " . formata_moeda($valor)
		 . " em " . date('d/m/Y', strtotime($dia_e));
	$dif = (int)round((strtotime($dia_n) - strtotime($dia_e)) / 86400);
	if ($dif !== 0)
		$txt .= ", " . abs($dif) . (abs($dif) === 1 ? " dia " : " dias ")
			  . ($dif > 0 ? "antes" : "depois") . " deste";

	return $txt . ". Registrar outro igual?";
}


// Quanto tempo depois de registrar o pagamento ainda pode ser desfeito.
if (!defined('MINUTOS_PARA_DESFAZER')) define('MINUTOS_PARA_DESFAZER', 5);


// DESFAZ UM PAGAMENTO RECÉM-REGISTRADO, por quem o registrou, nos primeiros minutos.
//
// A regra do módulo é que dinheiro lançado não se reescreve: corrige-se com ajuste, que
// aparece. Esta é a exceção, decidida pela coordenação junto com a tela de registro
// rápido. Com um Enter registrando, a linha errada vira dano em um segundo, e o remédio
// de sempre — um ajuste no cestante e outro no destino — deixaria quatro linhas onde
// houve um engano de digitação. Nos primeiros minutos ninguém leu aquele saldo ainda;
// depois deles, vale a regra de sempre.
//
// SÓ QUEM REGISTROU, pelo carimbo tra_usr_registro. Outra pessoa da equipe que apagasse o
// lançamento estaria corrigindo o trabalho alheio sem deixar rastro.
//
// O RELÓGIO É O DO BANCO, que carimbou tra_dt_registro. Comparar com o time() do PHP
// misturaria dois relógios, e minutos de diferença entre eles abririam ou fechariam a
// janela errado.
//
// A CONTA DO CESTANTE FICA, mesmo que tenha nascido neste pagamento: conta vazia soma
// zero, pelo mesmo motivo descrito em registra_pagamento().
//
// CONTRATO: true quando desfez; false quando não pôde — não é pagamento, não foi esta
// pessoa, passou do prazo, já tinha sido desfeito, ou a gravação falhou (e aí nada muda).
function desfaz_pagamento($tra_id)
{
	if (!is_string($tra_id) && !is_int($tra_id)) return false;
	if (!ctype_digit((string)$tra_id) || (int)$tra_id <= 0) return false;
	$tra_id = (int)$tra_id;

	$usr = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null;
	if (!is_string($usr) && !is_int($usr)) return false;
	if (!ctype_digit((string)$usr) || (int)$usr <= 0) return false;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	// A conferência e a remoção na MESMA transação: entre uma e outra, nada pode mudar
	// o que foi conferido.
	$sql = "SELECT t.tra_id FROM transacoes t ";
	$sql.= "WHERE t.tra_id = " . prep_para_bd($tra_id) . " AND t.tra_tipo = 'pagamento' ";
	$sql.= "AND t.tra_usr_registro = " . prep_para_bd((int)$usr) . " ";
	$sql.= "AND t.tra_dt_registro >= NOW() - INTERVAL " . (int)MINUTOS_PARA_DESFAZER . " MINUTE";
	$res = executa_sql($sql);
	$ok  = ($res && mysqli_fetch_array($res, MYSQLI_NUM));

	// EXATAMENTE DUAS PERNAS, o invariante do módulo: apagar uma transação de três
	// deixaria a soma do razão fora de zero.
	if ($ok)
	{
		$res = executa_sql("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = " . prep_para_bd($tra_id));
		$rw  = $res ? mysqli_fetch_array($res, MYSQLI_NUM) : null;
		$ok  = ($rw && (int)$rw[0] === 2);
	}

	// O aviso de quem pagou, se o pagamento veio de um, volta a esperar ANTES de o pagamento sair:
	// se ele não voltar, o pagamento também fica.
	if ($ok) $ok = devolve_aviso_do_pagamento($tra_id);

	if ($ok)
		$ok = executa_sql("DELETE FROM lancamentos WHERE lan_tra = " . prep_para_bd($tra_id)) === true
		   && mysqli_affected_rows($conn_link) === 2;
	if ($ok)
		$ok = executa_sql("DELETE FROM transacoes WHERE tra_id = " . prep_para_bd($tra_id)) === true
		   && mysqli_affected_rows($conn_link) === 1;

	// O COMMIT TAMBÉM PODE FALHAR, e aí o pagamento continua lá. Dizer "desfeito" nesse
	// caso levaria a pessoa a lançar de novo, e o mesmo pagamento ficaria em dobro.
	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}

	return (bool)$ok;
}


// ============================================================================
// PAGAMENTO INFORMADO (etapa 1: informar e aprovar, sem arquivo)
//
// Quem pagou informa o pagamento — valor, dia, observação —, e quem cuida das finanças do núcleo
// confere, corrige se precisar e aprova ou recusa no topo de Pagamentos Cestantes. O aviso mora em
// pagamentos_informados, FORA do razão: nenhuma consulta de saldo o vê. Aprovado, ele vira
// pagamento pelo caminho de sempre, registra_pagamento(), com a checagem de repetido e o Desfazer.
//
// A pessoa do aviso vem SEMPRE da linha do aviso no banco, nunca do que chega no POST.
// Spec: docs/superpowers/specs/2026-11-30-pagamento-informado-design.md
// ============================================================================


// QUEM PODE INFORMAR um pagamento pela tela nova.
//
// A CHAVE DE LIGAR é a constante INFORMAR_PAGAMENTO, no settings.php: 'beta' abre só para quem tem
// Beta Tester, 'todos' abre para todos, e qualquer outro valor — inclusive a constante ausente —
// deixa desligado. Ausente é desligado de propósito: o código sobe sem a constante, e o formulário
// só aparece quando alguém a escreve no servidor. $chave é injetável para a suíte passar pelas
// três posições numa execução só (constante não se redefine); em produção vem vazio.
//
// TODO CESTANTE ATIVO INFORMA, de qualquer núcleo (13/12/2026, a pedido da coordenação). Até aqui o informe só abria nos
// núcleos de uma lista do settings.php e com alguém ativo no papel de finanças do núcleo; as duas regras saíram. O informe
// de um núcleo sem quem cuide das finanças dele espera Finanças da Rede, que vê os de todos os núcleos em Pagamentos
// Cestantes e no contador de quem aprova (avisos_para_quem_aprova()), e confere antes de aprovar. O cadastro é lido no
// banco, e não na sessão: cadastro arquivado, ou que não existe, não informa.
//
// Consulta que não roda NEGA: a polaridade das checagens de permissão deste módulo.
function pode_informar_pagamento($chave = null)
{
	if ($chave === null) $chave = defined('INFORMAR_PAGAMENTO') ? INFORMAR_PAGAMENTO : '';
	if ($chave === 'beta')
	{
		if (empty($_SESSION[PAP_BETA_TESTER])) return false;
	}
	else if ($chave !== 'todos') return false;

	$usr = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null;
	if (!is_string($usr) && !is_int($usr)) return false;
	if (!ctype_digit((string)$usr) || (int)$usr <= 0) return false;

	$res = executa_sql("SELECT 1 FROM usuarios u WHERE u.usr_id = " . prep_para_bd((int)$usr) . " AND u.usr_archive = 0 LIMIT 1");
	if (!$res) return false;

	return (bool)mysqli_fetch_array($res, MYSQLI_NUM);
}


// O ENVIO VEIO DO PRÓPRIO SITE? Junto com o JSON, é o que faz as vezes de proteção contra CSRF na
// tela de informar: um formulário de outro site não manda application/json sem a licença do CORS,
// e o navegador diz de onde veio no Origin.
//
// SÓ O HOST CONTA, nunca o esquema. Na Locaweb o PHP-FPM fica atrás de um proxy: o navegador manda
// Origin https://…, e o PHP vê só o HTTP_HOST. Comparar o esquema recusaria todo envio legítimo em
// produção. A porta conta quando está escrita (localhost:8084 não é localhost:9999).
//
// Sem Origin, vale o Referer; sem os dois, recusa. Origin presente e de fora NÃO é salvo pelo
// Referer, que vem do mesmo navegador. 'null' (página em sandbox, arquivo local) recusa.
//
// CONTRATO: bool. O que não é texto recusa.
function origem_do_proprio_site($origin, $referer, $host)
{
	if (!is_string($host) || trim($host) === '') return false;

	$url = '';
	if (is_string($origin) && trim($origin) !== '')       $url = trim($origin);
	else if (is_string($referer) && trim($referer) !== '') $url = trim($referer);
	if ($url === '' || $url === 'null') return false;

	$partes = parse_url($url);
	if (!is_array($partes) || !isset($partes['host']) || $partes['host'] === '') return false;
	$de = $partes['host'] . (isset($partes['port']) ? ':' . $partes['port'] : '');

	return strcasecmp($de, trim($host)) === 0;
}


// O TEXTO LIVRE de quem informa ou de quem recusa, do jeito que o banco consegue guardar.
//
// O banco é utf8 de 3 bytes (utf8mb3): um caractere de 4 bytes, como o emoji, CORTA o texto ali,
// em silêncio — "paguei 🌱 a taxa" seria gravado "paguei ". Por isso U+10000 a U+10FFFF saem antes.
// Caractere de controle vira espaço, e os espaços se juntam: o celular deixa quebra de linha e
// espaço duplo onde ninguém vê. O corte é por CARACTERE, para não partir um acento ao meio.
//
// CONTRATO: string, possivelmente vazia. O que não é texto, ou não é UTF-8 válido, vira ''.
function texto_informado($txt, $max)
{
	if (!is_string($txt) || !mb_check_encoding($txt, 'UTF-8')) return '';

	$txt = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $txt);
	$txt = preg_replace('/\p{Cc}/u', ' ', $txt);
	$txt = trim(preg_replace('/\s+/u', ' ', $txt));

	return mb_substr($txt, 0, max(0, (int)$max), 'UTF-8');
}


// O VALOR COMO A REDE ESCREVE DINHEIRO, '1.234,56', virando número. Mora aqui porque duas portas
// leem valor digitado — o lote de Pagamentos Cestantes e a tela de quem pagou —, e as duas precisam
// da mesma leitura.
//
// formata_numero_para_mysql() TROCA ponto e vírgula, então sozinho devolveria '1,234.56', que não
// é número, e o valor certo seria recusado. O separador de milhar sai antes, e só quando há vírgula
// decimal para desambiguar.
//
// CONTRATO: float maior que zero, ou null — vazio, zero, negativo, texto que não é número, e o
// que não é texto.
function valor_digitado_em_reais($txt)
{
	if (!is_string($txt) && !is_int($txt)) return null;
	$txt = trim((string)$txt);
	if ($txt === '') return null;

	if (strpos($txt, ',') !== false) $txt = str_replace('.', '', $txt);

	$valor = formata_numero_para_mysql($txt);
	if (!is_numeric($valor) || (float)$valor <= 0) return null;

	return (float)$valor;
}


// O ID QUE CHEGA DE FORA — do JSON, do POST, da sessão —: inteiro positivo, ou null. Com o sql_mode
// vazio deste servidor, '1 abc' acharia a linha 1 (ver pode_ver_conta_de()), e array no lugar de
// texto emitiria aviso na tela.
function id_informado($v)
{
	if (!is_string($v) && !is_int($v)) return null;
	if (!ctype_digit((string)$v) || (int)$v <= 0) return null;

	return (int)$v;
}


// Até quantos avisos uma pessoa pode ter esperando conferência, e quantos já decididos a lista dela
// mostra. O limite segura o envio em série numa tela aberta a todo cestante, sem atrapalhar quem
// paga uma semana por vez. É contado sem trava: dois envios no mesmo instante podem fazer um sexto,
// e isso custa só um aviso a mais para conferir.
if (!defined('LIMITE_AVISOS_AGUARDANDO'))  define('LIMITE_AVISOS_AGUARDANDO', 5);
if (!defined('AVISOS_DECIDIDOS_NA_LISTA')) define('AVISOS_DECIDIDOS_NA_LISTA', 10);


// A CONFIRMAÇÃO DO DESTINO (09/12/2026, a pedido da coordenação): numa conta que se confunde com a do núcleo, a tela
// pergunta antes de enviar um pagamento de cestante. O caso que a criou: a conta de uma pessoa na Rede e a conta do
// núcleo dela estão em nome da mesma titular, e vários pagamentos foram parar na conta da Rede por engano.
//
// QUEM LIGA É UM TEXTO INTERNO, e não o código: 'txt_confirma_destino_<con_id da conta>_<nuc_id do núcleo>'. Existindo e
// não vazio, a pergunta aparece com as palavras dele quando um cestante daquele núcleo escolhe aquela conta (no aviso,
// na aprovação e no Registrar). O texto fica no banco porque leva o nome da titular, e o código vai para um repositório
// público; e quem cuida do sistema muda as palavras sem deploy. Texto em HTML vira texto puro: a pergunta é uma
// janela do navegador.
//
// CONTRATO: array((int)con_id => texto da pergunta); vazio quando o núcleo não é id, não há texto, ou a consulta não
// roda — sem pergunta, como antes.
function confirmacoes_de_destino($nuc_id)
{
	$nuc = id_informado($nuc_id);
	if (!$nuc) return array();

	$sql = "SELECT txt_nome_curto, txt_conteudo_publicado, txt_modo_html FROM textos ";
	$sql.= "WHERE txt_nome_curto REGEXP " . prep_para_bd('^txt_confirma_destino_[0-9]+_' . (int)$nuc . '$');
	$res = executa_sql($sql);
	if (!$res) return array();

	$saida = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		if (!preg_match('/^txt_confirma_destino_(\d+)_\d+$/', (string)$r['txt_nome_curto'], $m)) continue;
		$t = (string)$r['txt_conteudo_publicado'];
		if ((int)$r['txt_modo_html'])
		{
			$t = preg_replace('#<br\s*/?>|</p>|</div>|</li>#i', "\n", $t);
			$t = html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8');
		}
		$t = preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', $t));
		$t = trim(preg_replace("/ *\n */u", "\n", preg_replace("/\n{2,}/u", "\n", $t)));
		if ($t !== '') $saida[(int)$m[1]] = $t;
	}

	return $saida;
}


// O SCRIPT DA PERGUNTA, uma vez por página: na fase de CAPTURA do envio, antes de qualquer outro script da página (o
// Registrar, a aprovação e o aviso enviam por script, e o comprovante é lido antes de enviar). Opção escolhida com
// data-confirma pergunta; "Cancelar" barra o envio inteiro, e nada sai.
function script_confirma_destino()
{
	static $feito = false;
	if ($feito) return;
	$feito = true;
?>
<script>
document.addEventListener("submit", function (ev) {
  var f = ev.target;
  if (!f || !f.querySelectorAll) return;
  var sels = f.querySelectorAll("select");
  for (var i = 0; i < sels.length; i++) {
    var o = sels[i].selectedIndex >= 0 ? sels[i].options[sels[i].selectedIndex] : null;
    var msg = o ? o.getAttribute("data-confirma") : null;
    if (msg && !window.confirm(msg)) { ev.preventDefault(); ev.stopPropagation(); ev.stopImmediatePropagation(); return; }
  }
}, true);
</script>
<?php
}


// O DESTINO DE QUEM INFORMA (05/12/2026): a lista de contas_de_destino_por_grupo() com o núcleo do cadastro da
// pessoa em foco, sem os outros núcleos — o cestante paga ao núcleo dele, à Rede, a um produtor, ou paga uma
// despesa da Rede (a conta de passagem). Mesma ordem da lista de quem aprova.
//
// CONTRATO: array de grupos ('titulo', 'chave', 'contas' => con_id => rótulo), ou null quando a pessoa não existe
// ou uma consulta não roda.
function destinos_do_informe($usr_id)
{
	if (!is_numeric($usr_id) || (int)$usr_id <= 0) return null;
	$res = executa_sql("SELECT usr_nuc FROM usuarios WHERE usr_id = " . prep_para_bd((int)$usr_id));
	$row = $res ? mysqli_fetch_array($res, MYSQLI_NUM) : null;
	if (!$row) return null;
	$grupos = contas_de_destino_por_grupo((int)$row[0]);
	if ($grupos === null) return null;
	return array_values(array_filter($grupos, function ($g) { return $g['chave'] !== 'nucleos'; }));
}

// QUEM PAGOU INFORMA O PAGAMENTO. A pessoa é a da sessão. Cada conferência que falha devolve a sua
// mensagem e não grava nada, na ordem da tela: primeiro se a pessoa pode, depois o que ela digitou.
//
// O aviso não toca no razão: o saldo só muda quando quem cuida das finanças aprova.
//
// O VALOR TEM DE CABER NA COLUNA (decimal 10,2): com o sql_mode vazio deste servidor, o banco
// gravaria 99.999.999,99 no lugar de um valor maior, calado.
//
// O COMPROVANTE (etapa 2). Com a etapa ligada — $exige null pergunta a comprovantes_ligados(), do
// comprovante.inc.php —, ele é obrigatório. $comprovante é o que comprovante_do_envio() leu do envio, e o
// recusado devolve a mensagem dele. Com a etapa desligada, um comprovante que chegue é ignorado.
// O aviso e a cópia gravam juntos ou nenhum dos dois: na transação nossa, o rollback desfaz; dentro da
// transação de outro, que não é nossa para desfazer, o aviso sai por DELETE.
//
// CONTRATO: array('ok' => bool, 'mensagem' => string, 'pin_id' => int|null).
function informa_pagamento($valor_txt, $dia_txt, $obs, $chave = null, $comprovante = null, $exige = null,
                           $destino_txt = null, $despesa_txt = null, $pergunta_outro = false)
{
	$saida = function ($ok, $mensagem, $pin_id = null) {
		return array('ok' => $ok, 'mensagem' => $mensagem, 'pin_id' => $pin_id);
	};
	$nao_guardou = "Não foi possível guardar o informe. Tente de novo daqui a alguns minutos.";

	if (!pode_informar_pagamento($chave))
		return $saida(false, "Você não pode informar pagamento por aqui. Fale com quem cuida das finanças do seu núcleo.");
	$usr = id_informado($_SESSION['usr.id']);   // pode_informar_pagamento() já conferiu

	$valor = valor_digitado_em_reais($valor_txt);
	if ($valor === null || $valor > 99999999.99) return $saida(false, "Digite o valor pago, como 80,00.");

	$dia = data_digitada($dia_txt);
	if ($dia === null || !data_aceita_para_pagamento($dia))
		return $saida(false, "Confira o dia: use dd/mm/aaaa, de "
			. date('d/m/Y', strtotime(substr(DATA_CORTE_FINANCEIRO, 0, 10))) . " até hoje.");

	// O DESTINO (05/12/2026): para onde foi o dinheiro, obrigatório e na lista de quem informa
	// (destinos_do_informe()): o caixa do núcleo dele, as contas da Rede, a despesa da Rede e os produtores. A
	// despesa da Rede é a conta de passagem, e aí a pessoa diz o que pagou; com outro destino, o texto é ignorado.
	$destinos = destinos_do_informe($usr);
	if ($destinos === null) return $saida(false, $nao_guardou);
	$chave_do = array();
	foreach ($destinos as $g) foreach ($g['contas'] as $con_id => $rotulo) $chave_do[(string)$con_id] = $g['chave'];
	$destino = (is_string($destino_txt) || is_int($destino_txt)) ? trim((string)$destino_txt) : '';
	if ($destino === '' || !ctype_digit($destino) || !isset($chave_do[$destino]))
		return $saida(false, "Escolha para onde foi o dinheiro.");
	$despesa = '';
	if ($chave_do[$destino] === 'passagem')
	{
		$despesa = texto_informado($despesa_txt, 200);
		if ($despesa === '') return $saida(false, "Diga o que você pagou pela Rede.");
	}

	if ($exige === null) $exige = comprovantes_ligados();
	$anexo = (is_array($comprovante) && !empty($comprovante['ok']) && isset($comprovante['tipo'], $comprovante['bytes'])
	          && is_string($comprovante['tipo']) && is_string($comprovante['bytes'])) ? $comprovante : null;
	if ($exige && $anexo === null)
		return $saida(false, (is_array($comprovante) && !empty($comprovante['erro']) && is_string($comprovante['erro']))
			? $comprovante['erro'] : "Anexe o comprovante: uma foto ou o PDF da transferência.");

	$res = executa_sql("SELECT COUNT(*) FROM pagamentos_informados WHERE pin_usr = " . prep_para_bd($usr)
		. " AND pin_situacao = 'aguardando'");
	$row = $res ? mysqli_fetch_array($res, MYSQLI_NUM) : null;
	if (!$row) return $saida(false, $nao_guardou);
	if ((int)$row[0] >= LIMITE_AVISOS_AGUARDANDO)
		return $saida(false, "Você já tem " . LIMITE_AVISOS_AGUARDANDO . " informes esperando verificação. "
			. "Espere a conferência ou cancele um deles.");

	// A PERGUNTA ANTES DE UM INFORME QUE PODE SER REPETIDO (14/12/2026, a pedido da coordenação, depois de uma cestante
	// informar duas vezes o mesmo valor): com outro informe dela ainda aguardando, o envio da tela ($pergunta_outro) não
	// grava e devolve a pergunta; o "Sim, é outro" reenvia sem ela. Vem depois das conferências, para quem errou o valor ou
	// o dia corrigir primeiro. Quem chama sem $pergunta_outro (a suíte, outras telas) grava como antes.
	if ($pergunta_outro && (int)$row[0] > 0)
	{
		$res = executa_sql("SELECT pin_valor, pin_dt FROM pagamentos_informados WHERE pin_usr = " . prep_para_bd($usr)
			. " AND pin_situacao = 'aguardando' ORDER BY pin_dt_registro, pin_id");
		if (!$res) return $saida(false, $nao_guardou);
		$pendentes = array();
		while ($x = mysqli_fetch_array($res, MYSQLI_ASSOC))
			$pendentes[] = array('valor' => (float)$x['pin_valor'], 'dt' => (string)$x['pin_dt']);
		$texto = pergunta_do_outro_informe($pendentes);
		if ($texto !== '') return array('ok' => false, 'mensagem' => $texto, 'pin_id' => null, 'pergunta' => true);
	}

	$obs = texto_informado($obs, 400);
	$sql = "INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_obs, pin_destino, pin_despesa) VALUES (";
	$sql.= prep_para_bd($usr) . ", " . prep_para_bd(number_format($valor, 2, '.', '')) . ", " . prep_para_bd($dia) . ", ";
	$sql.= ($obs === '' ? "NULL" : prep_para_bd($obs)) . ", " . prep_para_bd((int)$destino) . ", ";
	$sql.= ($despesa === '' ? "NULL" : prep_para_bd($despesa)) . ")";

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$ok  = executa_sql($sql) === true;
	$pin = $ok ? (int)id_inserido() : null;
	if ($ok && $exige)
	{
		$sql = "INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES (";
		$sql.= prep_para_bd($pin) . ", " . prep_para_bd($anexo['tipo']) . ", " . prep_para_bd(strlen($anexo['bytes'])) . ", ";
		$sql.= "_binary" . prep_para_bd($anexo['bytes']) . ")";
		$ok = executa_sql($sql) === true;
		if (!$ok && !$nossa) executa_sql("DELETE FROM pagamentos_informados WHERE pin_id = " . prep_para_bd($pin));
	}

	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}
	if (!$ok) return $saida(false, $nao_guardou);

	// A mensagem do topo da página depois do envio diz o valor e quem confirma (13/12/2026, o feedback de uma cestante).
	return $saida(true, "Informe de R$ " . formata_moeda($valor) . " enviado com sucesso. Ele aguarda a verificação de quem "
	                  . "cuida das finanças do seu núcleo; o saldo muda depois disso.", $pin);
}


// QUEM INFORMOU CANCELA, enquanto o aviso espera: é o jeito de corrigir um aviso, cancelar e
// informar de novo. A cópia do comprovante sai junto, na mesma transação.
//
// A conferência mora no próprio UPDATE (desta pessoa, e aguardando) e exige uma linha: entre a tela
// abrir e o clique, outra pessoa pode ter aprovado o aviso, e o cancelamento não passa por cima.
//
// CONTRATO: true quando cancelou; false quando não pôde (e aí nada muda).
function cancela_aviso($pin_id)
{
	$pin = id_informado($pin_id);
	$usr = id_informado(isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null);
	if (!$pin || !$usr) return false;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$sql = "UPDATE pagamentos_informados SET pin_situacao = 'cancelado', pin_dt_decisao = NOW(), ";
	$sql.= "pin_usr_decisao = " . prep_para_bd($usr) . " WHERE pin_id = " . prep_para_bd($pin) . " ";
	$sql.= "AND pin_usr = " . prep_para_bd($usr) . " AND pin_situacao = 'aguardando'";
	$ok = executa_sql($sql) === true && mysqli_affected_rows($conn_link) === 1;
	if ($ok) $ok = executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin = " . prep_para_bd($pin)) === true;

	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}

	return (bool)$ok;
}


// A LISTA DE QUEM PAGOU, em "Seus avisos de pagamento": todos os que esperam conferência, o mais recente
// primeiro, e os AVISOS_DECIDIDOS_NA_LISTA decididos mais recentes. São duas consultas, e não uma
// UNION, porque o MySQL não garante a ordem de cada parte dentro dela.
//
// De um aviso aprovado vêm também o valor e o dia do pagamento que ele virou (a perna do cestante é
// +valor), para a linha dizer quando quem aprovou corrigiu o que foi informado.
//
// Do comprovante vêm só a existência da cópia (tem_copia, por EXISTS, sem ler o arquivo) e o link do
// Drive, depois do envio (drive).
//
// CONTRATO: lista de array('pin_id', 'valor', 'dt', 'obs', 'situacao', 'motivo', 'dt_registro',
// 'dt_decisao', 'tra_valor', 'tra_dt', 'tem_copia' => bool, 'drive' => string|null); null quando o id
// não serve ou uma consulta não roda — lista vazia diria que a pessoa não tem aviso nenhum.
function avisos_do_cestante($usr_id)
{
	$usr = id_informado($usr_id);
	if (!$usr) return null;

	$campos = "p.pin_id, p.pin_valor, p.pin_dt, p.pin_obs, p.pin_situacao, p.pin_motivo, p.pin_dt_registro, "
	        . "p.pin_dt_decisao, (SELECT l.lan_valor FROM lancamentos l JOIN contas c ON c.con_id = l.lan_con "
	        . "AND c.con_tipo = 'cestante' WHERE l.lan_tra = p.pin_tra LIMIT 1) AS tra_valor, "
	        . "(SELECT DATE(t.tra_dt) FROM transacoes t WHERE t.tra_id = p.pin_tra) AS tra_dt, "
	        . "EXISTS(SELECT 1 FROM comprovantes_temporarios ct WHERE ct.cpt_pin = p.pin_id) AS tem_copia, p.pin_drive, "
	        . "p.pin_destino, p.pin_despesa";
	// só os que a pessoa informou: o aviso de origem 'nucleo' é o comprovante que quem registrou anexou (05/12/2026)
	$de = "FROM pagamentos_informados p WHERE p.pin_usr = " . prep_para_bd($usr) . " AND p.pin_origem = 'cestante'";

	// O rótulo do destino informado, pela lista plana (uma consulta por chamada). A conta de passagem é "despesa da
	// Rede"; destino que saiu da lista (conta arquivada) ou lista que não carregou fica sem rótulo.
	$plana = contas_de_destino();
	$passagem = conta_de_passagem();
	$rotulo_do_destino = function ($con) use ($plana, $passagem) {
		if ($con === null) return null;
		if ($passagem && (int)$con === (int)$passagem) return 'despesa da Rede';
		return (is_array($plana) && isset($plana[(int)$con])) ? (string)$plana[(int)$con] : null;
	};

	$lista = array();
	foreach (array(
		"SELECT $campos $de AND p.pin_situacao = 'aguardando' ORDER BY p.pin_dt_registro DESC, p.pin_id DESC",
		"SELECT $campos $de AND p.pin_situacao <> 'aguardando' ORDER BY p.pin_dt_decisao DESC, p.pin_id DESC "
			. "LIMIT " . (int)AVISOS_DECIDIDOS_NA_LISTA,
	) as $sql)
	{
		$res = executa_sql($sql);
		if (!$res) return null;
		while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
			$lista[] = array(
				'pin_id'      => (int)$r['pin_id'],
				'valor'       => (float)$r['pin_valor'],
				'dt'          => (string)$r['pin_dt'],
				'obs'         => $r['pin_obs'],
				'situacao'    => (string)$r['pin_situacao'],
				'motivo'      => $r['pin_motivo'],
				'dt_registro' => $r['pin_dt_registro'],
				'dt_decisao'  => $r['pin_dt_decisao'],
				'tra_valor'   => $r['tra_valor'] === null ? null : (float)$r['tra_valor'],
				'tra_dt'      => $r['tra_dt'],
				'tem_copia'   => (int)$r['tem_copia'] === 1,
				'drive'       => ($r['pin_drive'] === null || $r['pin_drive'] === '') ? null : (string)$r['pin_drive'],
				// o destino que a pessoa informou (05/12/2026), o que pagou e o rótulo da lista plana; a conta de
				// passagem aparece como "despesa da Rede". Avisos de antes não têm destino (null).
				'destino'     => $r['pin_destino'] === null ? null : (int)$r['pin_destino'],
				'despesa'     => ($r['pin_despesa'] === null || $r['pin_despesa'] === '') ? null : (string)$r['pin_despesa'],
				'destino_rotulo' => $rotulo_do_destino($r['pin_destino']),
			);
	}

	return $lista;
}


// O AVISO QUE ESPERA CONFERÊNCIA de uma pessoa, o mais recente. É a pergunta do Registrar antes de
// lançar à mão: o mesmo pagamento chegando pelos dois caminhos ficaria em dobro.
//
// CONTRATO: array('pin_id', 'valor', 'dt'); false quando não há aviso (ou o id não serve); null
// quando a consulta não roda.
function aviso_aguardando_de($usr_id)
{
	$usr = id_informado($usr_id);
	if (!$usr) return false;

	$sql = "SELECT pin_id, pin_valor, pin_dt FROM pagamentos_informados ";
	$sql.= "WHERE pin_usr = " . prep_para_bd($usr) . " AND pin_situacao = 'aguardando' ";
	$sql.= "ORDER BY pin_dt_registro DESC, pin_id DESC LIMIT 1";
	$res = executa_sql($sql);
	if (!$res) return null;

	$r = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$r) return false;

	return array('pin_id' => (int)$r['pin_id'], 'valor' => (float)$r['pin_valor'], 'dt' => (string)$r['pin_dt']);
}


// O ESTADO DE UM AVISO na lista de quem pagou, em texto puro: quem mostra escapa. "registrado
// como" só aparece quando quem aprovou mudou o valor ou o dia do que foi informado.
function linha_do_aviso_do_cestante($aviso)
{
	$campo = function ($k) use ($aviso) { return (is_array($aviso) && isset($aviso[$k])) ? $aviso[$k] : null; };
	$em    = function ($d) {
		$t = ($d !== null && $d !== '') ? strtotime(substr((string)$d, 0, 10)) : false;
		return $t ? ' em ' . date('d/m', $t) : '';
	};

	$situacao = (string)$campo('situacao');
	if ($situacao === 'aguardando') return 'aguardando verificação';
	if ($situacao === 'cancelado')  return 'cancelado' . $em($campo('dt_decisao'));
	if ($situacao === 'recusado')
	{
		$motivo = trim((string)$campo('motivo'));
		return 'recusado' . $em($campo('dt_decisao')) . ($motivo !== '' ? ': ' . $motivo : '');
	}
	if ($situacao === 'aprovado')
	{
		$txt = 'confirmado' . $em($campo('dt_decisao'));
		$tv  = $campo('tra_valor');
		$td  = $campo('tra_dt');
		if (aviso_confirmado_diferente($aviso))
			$txt .= ', registrado como R$ ' . formata_moeda((float)$tv) . $em($td);
		return $txt;
	}

	return $situacao;
}


// O AVISO CONFIRMADO COM OUTRO VALOR OU OUTRO DIA do que foi informado: quem aprovou corrigiu. É a regra do
// "registrado como" da linha do aviso e da faixa do Saldo, num lugar só para as duas não divergirem.
//
// CONTRATO: bool; false para o que não é aviso aprovado com o valor e o dia do pagamento lidos.
function aviso_confirmado_diferente($aviso)
{
	if (!is_array($aviso) || !isset($aviso['situacao']) || $aviso['situacao'] !== 'aprovado') return false;
	$tv = isset($aviso['tra_valor']) ? $aviso['tra_valor'] : null;
	$td = isset($aviso['tra_dt']) ? $aviso['tra_dt'] : null;
	if ($tv === null || $td === null) return false;

	return abs((float)$tv - (float)(isset($aviso['valor']) ? $aviso['valor'] : 0)) >= 0.005
	    || substr((string)$td, 0, 10) !== substr((string)(isset($aviso['dt']) ? $aviso['dt'] : ''), 0, 10);
}


// A FAIXA DO SALDO: os avisos que pedem atenção de quem pagou. O que espera conferência, sempre; o recusado e o
// confirmado com outro valor ou outro dia, até DIAS_DE_AVISO_NA_FAIXA dias depois da decisão. O confirmado igual ao
// informado já é a linha de pagamento do extrato, e o cancelado foi a própria pessoa que fez.
//
// CONTRATO: array (os que entram, na ordem da lista); array() para vazio, null ou o que não é lista. $hoje 'Y-m-d'
// (null: hoje) existe para a suíte.
if (!defined('DIAS_DE_AVISO_NA_FAIXA')) define('DIAS_DE_AVISO_NA_FAIXA', 30);
function avisos_que_pedem_atencao($avisos, $hoje = null)
{
	if (!is_array($avisos)) return array();
	if ($hoje === null) $hoje = date('Y-m-d');
	$corte = date('Y-m-d', strtotime($hoje . ' -' . (int)DIAS_DE_AVISO_NA_FAIXA . ' days'));

	$saida = array();
	foreach ($avisos as $a)
	{
		if (!is_array($a) || !isset($a['situacao'])) continue;
		if ($a['situacao'] === 'aguardando') { $saida[] = $a; continue; }
		$decidido = isset($a['dt_decisao']) ? substr((string)$a['dt_decisao'], 0, 10) : '';
		if ($decidido === '' || $decidido < $corte) continue;
		if ($a['situacao'] === 'recusado' || aviso_confirmado_diferente($a)) $saida[] = $a;
	}
	return $saida;
}


// OS INFORMES AGUARDANDO DE UMA PESSOA, para o aviso do saldo em "Meus Pedidos" (13/12/2026, o feedback de uma cestante:
// depois de informar, a página de entrada seguia mostrando só o débito, como se nada tivesse sido enviado). Uma consulta,
// pelo índice de pin_usr.
//
// CONTRATO: array('n' => int, 'total' => float); null quando o id não serve ou a consulta não roda.
function informes_aguardando_do_cestante($usr_id)
{
	$usr = id_informado($usr_id);
	if (!$usr) return null;

	$res = executa_sql("SELECT COUNT(*), COALESCE(SUM(pin_valor), 0) FROM pagamentos_informados WHERE pin_usr = "
	                 . prep_para_bd($usr) . " AND pin_situacao = 'aguardando'");
	if (!$res) return null;
	$r = mysqli_fetch_array($res, MYSQLI_NUM);
	if (!$r) return null;
	return array('n' => (int)$r[0], 'total' => round((float)$r[1], 2));
}

// A FRASE DOS INFORMES AGUARDANDO, em texto puro (quem mostra escapa): "Pagamento de R$ 72,50 informado, aguardando
// verificação"; com mais de um, "3 pagamentos (R$ 1.234,50) informados, aguardando verificação". Nenhum, ou a consulta que
// não rodou: ''. "Verificação", e não "confirmação" (14/12/2026): confirmação deixava dúvida se quem pagou precisava confirmar.
function texto_dos_informes_aguardando($r)
{
	if (!is_array($r) || !isset($r['n'], $r['total'])) return '';
	$n = (int)$r['n'];
	if ($n <= 0) return '';
	$total = 'R$ ' . formata_moeda((float)$r['total']);
	if ($n === 1) return 'Pagamento de ' . $total . ' informado, aguardando verificação';
	return $n . ' pagamentos (' . $total . ') informados, aguardando verificação';
}

// A PERGUNTA DO INFORME QUE PODE SER REPETIDO, em texto puro (informa_pagamento()): com um aguardando, "Você já informou
// R$ 45,50 em 03/11, que aguarda verificação. Este é outro pagamento?"; com mais, "Você já informou 2 pagamentos
// (R$ 75,50), que aguardam verificação. Este é outro pagamento?". $pendentes: lista de array('valor', 'dt' 'Y-m-d').
// Nenhum, ou o que não é lista: '' (não pergunta).
function pergunta_do_outro_informe($pendentes)
{
	if (!is_array($pendentes) || !count($pendentes)) return '';
	$n = count($pendentes);
	if ($n === 1)
	{
		$p = reset($pendentes);
		return 'Você já informou R$ ' . formata_moeda((float)$p['valor']) . ' em ' . date('d/m', strtotime((string)$p['dt']))
		     . ', que aguarda verificação. Este é outro pagamento?';
	}
	$total = 0.0;
	foreach ($pendentes as $p) $total += (float)$p['valor'];
	return 'Você já informou ' . $n . ' pagamentos (R$ ' . formata_moeda(round($total, 2)) . '), que aguardam verificação. '
	     . 'Este é outro pagamento?';
}


// O QUE APROVAR E RECUSAR CONFEREM ANTES DA TRANSAÇÃO: o id serve, o aviso existe, e quem decide
// lança pagamento e alcança a pessoa DO AVISO, lida aqui no banco. A leitura é sem trava; quem
// impede a decisão em dobro é o SELECT … FOR UPDATE que vem depois, dentro da transação.
//
// CONTRATO: array('estado' => 'ok'|'invalido'|'negado'|'falhou', 'pin', 'usr', 'obs', 'drive'); os
// quatro últimos só com 'ok' — 'drive' é o link do comprovante já enviado ao Drive, ou null.
function aviso_a_decidir($pin_id)
{
	$pin = id_informado($pin_id);
	if (!$pin) return array('estado' => 'invalido');

	$res = executa_sql("SELECT pin_usr, pin_obs, pin_drive FROM pagamentos_informados WHERE pin_id = " . prep_para_bd($pin));
	if (!$res) return array('estado' => 'falhou');
	$r = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$r) return array('estado' => 'invalido');

	if (!pode_lancar_pagamento() || !pode_ver_conta_de((int)$r['pin_usr'])) return array('estado' => 'negado');

	return array('estado' => 'ok', 'pin' => $pin, 'usr' => (int)$r['pin_usr'], 'obs' => $r['pin_obs'],
	             'drive' => ($r['pin_drive'] === null || $r['pin_drive'] === '') ? null : (string)$r['pin_drive']);
}


// A trava do aviso, dentro da transação de quem decide: null quando ele ainda espera conferência,
// senão o estado a devolver — 'decidido' (outra pessoa decidiu antes) ou 'falhou' (a consulta não
// rodou).
function trava_aviso_aguardando($pin)
{
	$res = executa_sql("SELECT pin_situacao FROM pagamentos_informados WHERE pin_id = " . prep_para_bd($pin) . " FOR UPDATE");
	if (!$res) return 'falhou';
	$r = mysqli_fetch_array($res, MYSQLI_ASSOC);

	return ($r && (string)$r['pin_situacao'] === 'aguardando') ? null : 'decidido';
}


// APROVAR UM AVISO: ele vira pagamento pelo caminho de sempre, registra_pagamento(), na mesma
// transação que marca o aviso como aprovado.
//
// A PESSOA VEM DO AVISO. $linha é um item de linhas_de_pagamento()['linhas'] — a mesma leitura do
// Registrar, com valor, dia, destino, comprovante e descrição que quem aprova pode corrigir —, e o
// 'usr' dela é ignorado: um POST que nomeasse outra pessoa creditaria o pagamento a ela.
//
// O REPETIDO usa a janela de pagamento_repetido(), ±6 dias, e não os 7 do spec: quem paga o mesmo
// valor toda semana tem pagamentos a exatamente 7 dias, e um aviso que toca toda semana deixa de ser
// lido. Consulta do repetido que não roda segue em frente, como no Registrar.
//
// Toda saída antes de registra_pagamento() não grava nada. Qualquer falha com a transação nossa faz
// rollback, inclusive depois dele: lanca_transacao() entra na transação de fora e não desfaz o que
// não abriu. O UPDATE do aviso leva `AND pin_situacao = 'aguardando'` e exige uma linha.
//
// CONTRATO: array('estado' => 'aprovado'|'repetido'|'decidido'|'negado'|'invalido'|'falhou',
// 'tra_id' => int|null, 'usr_id' => int|null, 'dia_repetido' => 'Y-m-d'|null).
function aprova_aviso($pin_id, $linha, $confirmar_repetido = false)
{
	$a = aviso_a_decidir($pin_id);
	if ($a['estado'] !== 'ok')
		return array('estado' => $a['estado'], 'tra_id' => null, 'usr_id' => null, 'dia_repetido' => null);
	$usr = $a['usr'];

	$campo = function ($k) use ($linha) {
		$v = (is_array($linha) && isset($linha[$k])) ? $linha[$k] : null;
		return (is_string($v) || is_int($v) || is_float($v)) ? $v : null;
	};
	$dt      = $campo('dt');
	$valor   = $campo('valor');
	$destino = $campo('destino');

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$estado  = trava_aviso_aguardando($a['pin']);
	$tra     = null;
	$dia_rep = null;

	if ($estado === null)
	{
		$destinos = contas_de_destino();
		if ($destinos === null) $estado = 'falhou';
		else if (is_float($destino) || $destino === null || !isset($destinos[$destino])
		      || falta_descricao_da_despesa_da_rede($destino, $campo('descricao'))
		      || !is_string($dt) || !data_aceita_para_pagamento($dt)
		      || !is_numeric($valor) || (float)$valor <= 0 || (float)$valor > 99999999.99)
			$estado = 'invalido';
	}

	if ($estado === null && !$confirmar_repetido)
	{
		$dia = pagamento_repetido($usr, $dt, $valor);
		if (is_string($dia)) { $estado = 'repetido'; $dia_rep = $dia; }
	}

	// O aviso que volta de um Desfazer DEPOIS do envio ao Drive não tem mais cópia, só o link: o
	// pagamento novo nasce com ele, sem esperar a passada da noite (seção 5 do spec).
	$comprovante = (string)$campo('comprovante');
	if (trim($comprovante) === '' && $a['drive'] !== null) $comprovante = $a['drive'];

	if ($estado === null)
	{
		$tra = registra_pagamento($usr, $dt, (float)$valor, $destino, $comprovante, $a['obs'],
		                          (string)$campo('descricao'));
		if (!$tra) $estado = 'falhou';
	}

	if ($estado === null)
	{
		$quem = id_informado(isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null);
		$sql  = "UPDATE pagamentos_informados SET pin_situacao = 'aprovado', pin_tra = " . prep_para_bd((int)$tra) . ", ";
		$sql .= "pin_usr_decisao = " . ($quem ? prep_para_bd($quem) : "NULL") . ", pin_dt_decisao = NOW() ";
		$sql .= "WHERE pin_id = " . prep_para_bd($a['pin']) . " AND pin_situacao = 'aguardando'";
		if (!(executa_sql($sql) === true && mysqli_affected_rows($conn_link) === 1)) $estado = 'falhou';
	}

	if ($estado === null) $estado = 'aprovado';

	if ($nossa)
	{
		if ($estado === 'aprovado' && !mysqli_commit($conn_link)) $estado = 'falhou';
		if ($estado !== 'aprovado') mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}

	return array('estado' => $estado, 'tra_id' => $estado === 'aprovado' ? (int)$tra : null,
	             'usr_id' => $usr, 'dia_repetido' => $dia_rep);
}


// RECUSAR UM AVISO, com motivo: quem pagou lê o motivo em "Seus avisos de pagamento". O aviso vira recusado e a
// cópia do comprovante sai, na mesma transação. As conferências de antes são as de aprovar.
//
// CONTRATO: array('estado' => 'recusado'|'decidido'|'negado'|'invalido'|'falhou'). Motivo vazio,
// depois de limpo por texto_informado(), é 'invalido'.
function recusa_aviso($pin_id, $motivo)
{
	$a = aviso_a_decidir($pin_id);
	if ($a['estado'] !== 'ok') return array('estado' => $a['estado']);

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$estado = trava_aviso_aguardando($a['pin']);

	$motivo = texto_informado($motivo, 200);
	if ($estado === null && $motivo === '') $estado = 'invalido';

	if ($estado === null)
	{
		$quem = id_informado(isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null);
		$sql  = "UPDATE pagamentos_informados SET pin_situacao = 'recusado', pin_motivo = " . prep_para_bd($motivo) . ", ";
		$sql .= "pin_usr_decisao = " . ($quem ? prep_para_bd($quem) : "NULL") . ", pin_dt_decisao = NOW() ";
		$sql .= "WHERE pin_id = " . prep_para_bd($a['pin']) . " AND pin_situacao = 'aguardando'";
		if (!(executa_sql($sql) === true && mysqli_affected_rows($conn_link) === 1)) $estado = 'falhou';
	}
	if ($estado === null
	    && executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin = " . prep_para_bd($a['pin'])) !== true)
		$estado = 'falhou';

	if ($estado === null) $estado = 'recusado';

	if ($nossa)
	{
		if ($estado === 'recusado' && !mysqli_commit($conn_link)) $estado = 'falhou';
		if ($estado !== 'recusado') mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}

	return array('estado' => $estado);
}


// A PERGUNTA DO REGISTRAR quando a pessoa da linha tem um aviso esperando no bloco acima: o
// lançamento à mão e o aviso nascem com datas diferentes (o dia do topo e o dia da transferência),
// e por isso o repetido sozinho não pega o mesmo pagamento chegando pelos dois caminhos.
function texto_do_aviso_aguardando($aviso)
{
	$valor = (is_array($aviso) && isset($aviso['valor'])) ? (float)$aviso['valor'] : 0.0;
	$dt    = (is_array($aviso) && isset($aviso['dt'])) ? (string)$aviso['dt'] : '';
	$t     = $dt !== '' ? strtotime(substr($dt, 0, 10)) : false;

	return "Esta pessoa informou um pagamento de R$ " . formata_moeda($valor) . ($t ? " em " . date('d/m', $t) : "")
	     . ", que espera aprovação no bloco acima. Registrar mesmo assim?";
}


// A PERGUNTA ANTES DE REGISTRAR À MÃO: a do aviso que espera no bloco de cima e a do pagamento igual
// por perto (pagamento_repetido()). Um "Registrar mesmo assim" responde às duas, e por isso, quando as
// duas valem, a pergunta traz os dois textos, a do aviso primeiro: mostrando só a primeira, a
// confirmação calaria o repetido sem que a pessoa o visse — e o repetido já existia antes do aviso.
//
// Consulta que não roda não pergunta, como no Registrar de sempre.
//
// CONTRATO: o texto da pergunta, ou null quando nada pede confirmação.
function pergunta_antes_de_registrar($usr_id, $nome, $dt, $valor)
{
	$partes = array();

	$aviso = aviso_aguardando_de($usr_id);
	if (is_array($aviso)) $partes[] = texto_do_aviso_aguardando($aviso);

	$igual = pagamento_repetido($usr_id, $dt, $valor);
	if (is_string($igual)) $partes[] = texto_do_pagamento_repetido($nome, $valor, $igual, $dt);

	return $partes ? implode(" ", $partes) : null;
}


// O QUE A CONFIRMAÇÃO DE EXCLUIR DIZ quando o pagamento veio de um aviso (09/12/2026): o que
// devolve_aviso_do_pagamento(), logo abaixo, vai fazer. O aviso do cestante volta a esperar conferência, com o que a
// pessoa informou, e quem exclui fica sabendo que vai ter de aprovar de novo ou recusar. O do núcleo (o comprovante
// anexado ao registrar) sai junto, e o arquivo que já foi ao Drive fica lá. $aviso é o que apagaveis() devolve.
//
// CONTRATO: o texto, ou null quando $aviso não é um aviso reconhecido ('origem' cestante ou nucleo).
function aviso_ao_excluir($aviso)
{
	if (!is_array($aviso) || !isset($aviso['origem']) || !is_string($aviso['origem'])) return null;
	if ($aviso['origem'] === 'nucleo')
		return "O comprovante anexado sai junto com o pagamento; o que já foi ao Drive fica lá.";
	if ($aviso['origem'] !== 'cestante') return null;

	$valor = (isset($aviso['valor']) && is_numeric($aviso['valor'])) ? (float)$aviso['valor'] : null;
	$t     = (isset($aviso['dt']) && is_string($aviso['dt'])) ? strtotime(substr($aviso['dt'], 0, 10)) : false;
	$informado = ($valor !== null) ? "R$ " . formata_moeda($valor) . ($t ? " em " . date('d/m', $t) : "") : null;

	return "Este pagamento veio de um informe do cestante. Ao excluir, o informe volta a esperar conferência em Pagamentos "
	     . "Cestantes" . ($informado !== null ? ", com o que foi informado (" . $informado . ")" : "")
	     . ": aprove de novo ou recuse com o motivo.";
}


// O PAGAMENTO QUE VEIO DE UM AVISO SAI — pelo Desfazer ou pelo apagar da correção —, e o aviso volta
// a esperar conferência, com o que a pessoa informou (pin_valor e pin_dt não mudam). Sem isso, o
// aviso ficaria aprovado apontando para um pagamento que não existe, e quem pagou leria
// "confirmado" para um dinheiro que saiu do saldo.
//
// Chamada DENTRO da transação de quem apaga, antes dos DELETE.
//
// CONTRATO: true quando o UPDATE rodou — com 1 linha, ou 0 se o pagamento não veio de aviso —;
// false quando não rodou, e aí quem chama não apaga nada.
function devolve_aviso_do_pagamento($tra_id)
{
	$tra = id_informado($tra_id);
	if (!$tra) return false;

	// O aviso de origem 'nucleo' (o comprovante anexado por quem registrou, 05/12/2026) não volta a esperar: ninguém o
	// informou. Ele sai com a cópia — e um arquivo que já foi ao Drive fica lá.
	$do_nucleo = "SELECT pin_id FROM pagamentos_informados WHERE pin_tra = " . prep_para_bd($tra) . " AND pin_origem = 'nucleo'";
	if (executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin IN ($do_nucleo)") !== true) return false;
	if (executa_sql("DELETE FROM pagamentos_informados WHERE pin_tra = " . prep_para_bd($tra) . " AND pin_origem = 'nucleo'") !== true)
		return false;

	$sql = "UPDATE pagamentos_informados SET pin_situacao = 'aguardando', pin_tra = NULL, ";
	$sql.= "pin_usr_decisao = NULL, pin_dt_decisao = NULL ";
	$sql.= "WHERE pin_tra = " . prep_para_bd($tra) . " AND pin_situacao = 'aprovado'";

	return executa_sql($sql) === true;
}


// QUANTOS AVISOS ESPERAM CONFERÊNCIA num núcleo — o núcleo de HOJE de quem informou (usr_nuc), que
// é quem vai aprovar —, ou em todos, quando $nuc_id vem null.
//
// CONTRATO: int; null quando o núcleo não é inteiro positivo ou a consulta não roda — zero diria
// que não há nada esperando.
function conta_avisos_aguardando($nuc_id = null)
{
	$sql = "SELECT COUNT(*) FROM pagamentos_informados p ";
	if ($nuc_id !== null)
	{
		$nuc = id_informado($nuc_id);
		if (!$nuc) return null;
		$sql .= "JOIN usuarios u ON u.usr_id = p.pin_usr AND u.usr_nuc = " . prep_para_bd($nuc) . " ";
	}
	$sql .= "WHERE p.pin_situacao = 'aguardando'";

	$res = executa_sql($sql);
	$r   = $res ? mysqli_fetch_array($res, MYSQLI_NUM) : null;

	return $r ? (int)$r[0] : null;
}


// QUANTOS AVISOS ESPERAM EM CADA NÚCLEO, para a Rede ver por onde começar antes de escolher um.
//
// CONTRATO: array(nuc_id => array('nome' => nuc_nome_curto, 'n' => int)), só os núcleos com aviso,
// na ordem do nome; null quando a consulta não roda.
function avisos_aguardando_por_nucleo()
{
	$sql = "SELECT n.nuc_id, n.nuc_nome_curto, COUNT(*) AS n FROM pagamentos_informados p ";
	$sql.= "JOIN usuarios u ON u.usr_id = p.pin_usr JOIN nucleos n ON n.nuc_id = u.usr_nuc ";
	$sql.= "WHERE p.pin_situacao = 'aguardando' GROUP BY n.nuc_id, n.nuc_nome_curto ";
	$sql.= "ORDER BY n.nuc_nome_curto, n.nuc_id";
	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$lista[(int)$r['nuc_id']] = array('nome' => (string)$r['nuc_nome_curto'], 'n' => (int)$r['n']);

	return $lista;
}


// OS AVISOS DO BLOCO DE APROVAÇÃO, na ordem em que chegaram: os do núcleo (pelo núcleo de HOJE de
// quem informou), ou só os de uma pessoa quando $usr_id vem. Com $usr_id, o núcleo não filtra e
// pode vir null: na tela de uma pessoa só, a Rede pode estar com outro núcleo lembrado, e o bloco
// tem de mostrar os avisos dela.
//
// CONTRATO: lista de array('pin_id', 'usr_id', 'usr_nome_curto', 'valor', 'dt', 'obs',
// 'dt_registro', 'tem_copia' => bool, 'drive' => string|null) — tem_copia e drive como em
// avisos_do_cestante(); null quando a entrada não é id ou a consulta não roda.
function avisos_aguardando($nuc_id, $usr_id = null)
{
	$sql = "SELECT p.pin_id, p.pin_usr, u.usr_nome_curto, p.pin_valor, p.pin_dt, p.pin_obs, p.pin_dt_registro, p.pin_drive, ";
	$sql.= "p.pin_destino, p.pin_despesa, ";
	$sql.= "EXISTS(SELECT 1 FROM comprovantes_temporarios ct WHERE ct.cpt_pin = p.pin_id) AS tem_copia ";
	$sql.= "FROM pagamentos_informados p JOIN usuarios u ON u.usr_id = p.pin_usr ";
	$sql.= "WHERE p.pin_situacao = 'aguardando' ";
	if ($usr_id !== null)
	{
		$usr = id_informado($usr_id);
		if (!$usr) return null;
		$sql .= "AND p.pin_usr = " . prep_para_bd($usr) . " ";
	}
	else
	{
		$nuc = id_informado($nuc_id);
		if (!$nuc) return null;
		$sql .= "AND u.usr_nuc = " . prep_para_bd($nuc) . " ";
	}
	$sql.= "ORDER BY p.pin_dt_registro, p.pin_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$lista[] = array(
			'pin_id'         => (int)$r['pin_id'],
			'usr_id'         => (int)$r['pin_usr'],
			'usr_nome_curto' => (string)$r['usr_nome_curto'],
			'valor'          => (float)$r['pin_valor'],
			'dt'             => (string)$r['pin_dt'],
			'obs'            => $r['pin_obs'],
			'dt_registro'    => $r['pin_dt_registro'],
			'tem_copia'      => (int)$r['tem_copia'] === 1,
			'drive'          => ($r['pin_drive'] === null || $r['pin_drive'] === '') ? null : (string)$r['pin_drive'],
			// o destino que quem pagou informou (05/12/2026) e o que pagou; avisos de antes não têm (null)
			'destino'        => $r['pin_destino'] === null ? null : (int)$r['pin_destino'],
			'despesa'        => ($r['pin_despesa'] === null || $r['pin_despesa'] === '') ? null : (string)$r['pin_despesa'],
		);

	return $lista;
}


// O NÚMERO DO CONTADOR de quem aprova — no "ADM" do menu, em "Finanças do núcleo" e na aba Pagamentos
// Cestantes. O escopo é o da aprovação: todos os núcleos para a Rede (alcanca_todo_nucleo()), o
// núcleo das finanças da sessão para quem tem o papel do núcleo.
//
// Para quem não aprova, devolve 0 SEM CONSULTAR: o menu está em toda página, e a consulta a mais só
// se paga para quem tem o que aprovar. O número fica guardado por escopo durante a requisição, para
// o menu e a aba custarem uma consulta só; $esquece limpa a guarda.
//
// CONTRATO: int; null quando a consulta não roda — o contador some, em vez de dizer zero.
function avisos_para_quem_aprova($esquece = false)
{
	static $guardado = array();
	if ($esquece) $guardado = array();

	if (!pode_lancar_pagamento()) return 0;

	$escopo = alcanca_todo_nucleo() ? null : nucleo_das_financas_da_sessao();
	$chave  = ($escopo === null) ? 'todos' : (string)$escopo;
	if (!array_key_exists($chave, $guardado)) $guardado[$chave] = conta_avisos_aguardando($escopo);

	return $guardado[$chave];
}


// O CONTADOR, como o Bootstrap desenha: ' <span class="badge">N</span>', com o espaço antes, para
// seguir um rótulo. Zero e null não aparecem. É HTML: quem imprime não passa por h().
function contador_de_avisos($n)
{
	if (!is_int($n) || $n <= 0) return '';

	return ' <span class="badge" title="pagamentos informados esperando aprovação">' . $n . '</span>';
}


// ============================================================================
// CORREÇÃO NA AVALIAÇÃO (até 31/12/2026)
//
// A avaliação do piloto reconstrói setembro a novembro com números que chegam incompletos ou
// estimados e só depois se acertam. Até o fim do prazo, quem lança pode corrigir a despesa (do
// núcleo e da Rede) e a abertura no próprio lançamento, e apagar qualquer lançamento que não venha
// do fechamento da chamada. Ajuste não serve para isso: o Fluxo o põe num bloco à parte e o
// Equilíbrio não o soma, então a despesa estimada continuaria com o valor errado na categoria.
//
// A regra de sempre — dinheiro lançado não se reescreve — protege um número que alguém já leu e
// discutiu. Na reconstrução, ninguém leu ainda. Por isso o prazo é uma data, e não uma janela pela
// data do fato: em 1º/01 tudo volta sozinho, sem deploy.
//
// TODA correção e todo apagamento deixam o retrato do antes em transacoes_historico, gravado na
// MESMA transação do banco que muda o lançamento: ou ele muda e o retrato fica, ou nada acontece.
// Spec: docs/superpowers/specs/2026-11-30-correcao-na-avaliacao-design.md
// ============================================================================

if (!defined('CORRECAO_LIVRE_ATE')) define('CORRECAO_LIVRE_ATE', '2026-12-31');


// O prazo vale até o dia, inclusive, no fuso do app (America/Sao_Paulo, em common.inc.php).
// $hoje é injetável para os testes passarem pelos dois lados da virada sem mexer no relógio; em
// produção vem vazio. O que não é 'Y-m-d' nega: prazo que não se lê não abre nada.
function correcao_livre($hoje = null)
{
	if ($hoje === null) $hoje = date('Y-m-d');
	if (!is_string($hoje) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hoje)) return false;

	return $hoje <= CORRECAO_LIVRE_ATE;
}


// Finanças ou Administrador da Rede: quem concilia o dinheiro da Rede. A mesma condição que
// pode_lancar_ajuste() usa para "da Rede", agora num lugar só, porque a correção também precisa
// dela (abertura, despesa da Rede, apagar o que é só da Rede) — e alcanca_todo_nucleo(),
// pode_ver_financas_da_rede() e as telas da Rede perguntam a ela.
//
// SEM BETA TESTER DESDE 05/12/2026: a versão antiga de Finanças saiu, e quem tem um dos dois papéis
// vê a nova. A sessão logada continua sendo condição, e não enfeite: login.php preenche usr.id
// antes de atribuir os papéis, e papel sem usuário é o que sobra de uma sessão meio montada.
//
// verifica_seguranca() não serve aqui: ela valida qualquer chamada vinda de PAP_ADM sem olhar o
// parâmetro (common.inc.php:103-110). Esta lê os dois papéis de verdade.
function financas_da_rede_na_sessao()
{
	if (empty($_SESSION['usr.id'])) return false;

	return !empty($_SESSION[PAP_RESP_FINANCAS]) || !empty($_SESSION[PAP_ADM]);
}


// O RETRATO de um lançamento como ele está: a linha inteira de transacoes, as pernas e, na despesa
// da Rede, o rateio. É o que vai para o histórico antes de corrigir ou apagar, e é com ele que um
// apagamento errado se recoloca exatamente como era.
//
// CONTRATO: array('transacao' => array, 'pernas' => list, 'rateios' => list), ou null quando o
// lançamento não existe, o id não é id, ou uma das consultas não roda.
function retrato_da_transacao($tra_id)
{
	if (!is_string($tra_id) && !is_int($tra_id)) return null;
	if (!ctype_digit((string)$tra_id) || (int)$tra_id <= 0) return null;
	$id = prep_para_bd((int)$tra_id);

	$res = executa_sql("SELECT * FROM transacoes WHERE tra_id = " . $id);
	if (!$res) return null;
	$transacao = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$transacao) return null;

	$res = executa_sql("SELECT lan_con, lan_valor FROM lancamentos WHERE lan_tra = " . $id . " ORDER BY lan_id");
	if (!$res) return null;
	$pernas = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$pernas[] = array('lan_con' => (int)$r['lan_con'], 'lan_valor' => round((float)$r['lan_valor'], 2));

	$res = executa_sql("SELECT rat_nuc, rat_valor FROM rateios WHERE rat_tra = " . $id . " ORDER BY rat_nuc");
	if (!$res) return null;
	$rateios = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$rateios[] = array('rat_nuc' => (int)$r['rat_nuc'], 'rat_valor' => round((float)$r['rat_valor'], 2));

	return array('transacao' => $transacao, 'pernas' => $pernas, 'rateios' => $rateios);
}


// Grava o retrato no histórico. Quem chama abre a transação: o retrato tem de entrar junto com a
// mudança, e não antes nem depois dela.
//
// O JSON sai SEM JSON_UNESCAPED_UNICODE de propósito: o acento vira á, e o texto cabe em
// utf8mb3 sem perda — a coluna é utf8, e caractere de quatro bytes seria cortado em silêncio.
//
// 'ANEXADO' (09/12/2026): o comprovante anexado depois, numa despesa já lançada (anexar_depois.inc.php). Guarda quem anexou,
// quando e o retrato do antes — o texto que estava no campo comprovante fica nele. Não é correção: ids_corrigidos() só
// conta 'corrigido', e a linha não ganha a marca de corrigida.
//
// CONTRATO: true quando gravou; false quando a ação não é uma das três, o retrato não é retrato,
// o JSON não sai ou a gravação falha.
function grava_historico($tra_id, $acao, $retrato, $motivo = null)
{
	if (!is_string($tra_id) && !is_int($tra_id)) return false;
	if (!ctype_digit((string)$tra_id) || (int)$tra_id <= 0) return false;
	if ($acao !== 'corrigido' && $acao !== 'apagado' && $acao !== 'anexado') return false;
	if (!is_array($retrato) || !isset($retrato['transacao'])) return false;

	$json = json_encode($retrato);
	if ($json === false) return false;

	$motivo = (is_string($motivo) || is_int($motivo)) ? trim((string)$motivo) : '';
	$motivo = mb_substr($motivo, 0, 200, 'UTF-8');

	$usr = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : 0;
	if ((!is_string($usr) && !is_int($usr)) || !ctype_digit((string)$usr)) $usr = 0;

	$sql = "INSERT INTO transacoes_historico (trh_tra, trh_acao, trh_usr, trh_motivo, trh_antes) VALUES (";
	$sql.= prep_para_bd((int)$tra_id) . ", " . prep_para_bd($acao) . ", " . prep_para_bd((int)$usr) . ", ";
	$sql.= ($motivo === '' ? "NULL" : prep_para_bd($motivo)) . ", " . prep_para_bd($json) . ")";

	return executa_sql($sql) === true;
}


// QUEM APAGA O QUÊ, para uma lista de lançamentos de uma vez. A tela pergunta por todas as linhas
// numa consulta só, e o endpoint que apaga pergunta pela mesma função (pode_apagar_lancamento):
// regra num lugar só, para o botão e o POST nunca discordarem.
//
//   nunca              debito_entrega, estoque e estoque_abertura: vêm do fechamento da chamada,
//                      que continua sendo o único jeito de mexer neles
//   a Rede             Finanças ou Administrador: todo o resto
//   o núcleo N         quem tem o papel do núcleo N, nos tipos que o núcleo lança (pagamento,
//                      despesa, repasse, pagamento a produtor, receita, ajuste), quando o
//                      lançamento toca o caixa de N ou um cestante de N e não toca caixa nem
//                      cestante de outro núcleo. Abertura e os tipos só da Rede ficam com a Rede.
//
// O núcleo do cestante é o do cadastro hoje (usuarios.usr_nuc), conferido no banco. Conta de
// cestante sem cadastro conta como de outro núcleo: na dúvida, nega.
//
// par_de_passagem avisa que existe o outro lançamento do par (o custo da Rede pago por núcleo
// passa pela conta de passagem): apagar um não apaga o outro.
//
// CONTRATO: array tra_id => array('par_de_passagem' => bool), só com os permitidos. Id que não é
// inteiro positivo é ignorado; consulta que não roda devolve array() — nega tudo.
function apagaveis($tra_ids, $hoje = null)
{
	if (!is_array($tra_ids)) return array();

	$ids = array();
	foreach ($tra_ids as $t)
	{
		if (!is_string($t) && !is_int($t)) continue;
		if (!ctype_digit((string)$t) || (int)$t <= 0) continue;
		$ids[(int)$t] = true;
	}
	if (!$ids) return array();
	if (!correcao_livre($hoje)) return array();

	$da_rede = financas_da_rede_na_sessao();
	$nuc_fin = nucleo_das_financas_da_sessao();
	if (!$da_rede && !$nuc_fin) return array();

	$passagem = conta_de_passagem();   // 0 sem a migração; null se a consulta não roda — aí ninguém tem par

	$sql = "SELECT t.tra_id, t.tra_tipo, l.lan_con, c.con_tipo, c.con_nuc, u.usr_nuc ";
	$sql.= "FROM transacoes t JOIN lancamentos l ON l.lan_tra = t.tra_id ";
	$sql.= "LEFT JOIN contas c ON c.con_id = l.lan_con ";
	$sql.= "LEFT JOIN usuarios u ON c.con_tipo = 'cestante' AND u.usr_id = c.con_usr ";
	$sql.= "WHERE t.tra_id IN (" . implode(',', array_map('intval', array_keys($ids))) . ")";
	$res = executa_sql($sql);
	if (!$res) return array();

	$por = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$id = (int)$r['tra_id'];
		if (!isset($por[$id])) $por[$id] = array('tipo' => (string)$r['tra_tipo'], 'pernas' => array());
		$por[$id]['pernas'][] = $r;
	}

	$congelados = array('debito_entrega', 'estoque', 'estoque_abertura');
	$do_nucleo  = array('pagamento', 'despesa', 'repasse', 'pagamento_produtor', 'receita', 'ajuste');

	$saida = array();
	foreach ($por as $id => $t)
	{
		if (in_array($t['tipo'], $congelados, true)) continue;

		$par = false; $toca = false; $alheio = false;
		foreach ($t['pernas'] as $p)
		{
			if ($passagem && (int)$p['lan_con'] === (int)$passagem) $par = true;

			if ((string)$p['con_tipo'] === 'nucleo')        $nuc_perna = (int)$p['con_nuc'];
			else if ((string)$p['con_tipo'] === 'cestante') $nuc_perna = (int)$p['usr_nuc'];
			else continue;   // Rede, contrapartida, produtor, estoque: não são de núcleo nenhum

			if ($nuc_fin && $nuc_perna === (int)$nuc_fin) $toca = true;
			else $alheio = true;
		}

		$pode = $da_rede
		     || ($nuc_fin && in_array($t['tipo'], $do_nucleo, true) && $toca && !$alheio);
		if ($pode) $saida[$id] = array('par_de_passagem' => $par);
	}

	// O AVISO DE ONDE O PAGAMENTO VEIO (09/12/2026), para a confirmação de excluir dizer o que vai acontecer
	// (aviso_ao_excluir()). Só informa: a regra de quem apaga já decidiu acima. Consulta que não roda deixa a linha
	// sem o texto, e nunca nega. A chave só existe quando há aviso aprovado preso ao lançamento.
	if ($saida)
	{
		$res = executa_sql("SELECT pin_tra, pin_origem, pin_valor, pin_dt FROM pagamentos_informados "
		                 . "WHERE pin_situacao = 'aprovado' AND pin_tra IN (" . implode(',', array_keys($saida)) . ")");
		if ($res)
			while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
			{
				$id = (int)$r['pin_tra'];
				if (isset($saida[$id]))
					$saida[$id]['aviso'] = array('origem' => (string)$r['pin_origem'],
					                             'valor'  => round((float)$r['pin_valor'], 2),
					                             'dt'     => substr((string)$r['pin_dt'], 0, 10));
			}
	}

	return $saida;
}


// OS LANÇAMENTOS COM COMPROVANTE ESPERANDO A NOITE (09/12/2026): a cópia anexada ainda está em
// comprovantes_de_lancamentos (comprovante.inc.php). A lista mostra "anexado, vai ao Drive à noite" no lugar do link, e a
// correção não troca o comprovante por texto enquanto a cópia espera — senão o link, que só entra em campo vazio,
// ficaria de fora. Uma consulta para a página inteira.
//
// CONTRATO: array tra_id => true, só com os que esperam. Id que não é inteiro positivo é ignorado, e lista vazia ou
// que não é lista dá array(). null quando a consulta não roda: quem chama decide — a lista fica sem a marca, e a
// correção segue como se não esperasse (a volta do link anota o conflito, e ele vira aviso de atraso).
function lancamentos_com_comprovante_esperando($tra_ids)
{
	if (!is_array($tra_ids)) return array();

	$ids = array();
	foreach ($tra_ids as $t)
		if ((is_string($t) || is_int($t)) && ctype_digit((string)$t) && (int)$t > 0) $ids[(int)$t] = true;
	if (!$ids) return array();

	$res = executa_sql("SELECT cdl_tra FROM comprovantes_de_lancamentos WHERE cdl_tra IN (" . implode(',', array_keys($ids)) . ")");
	if (!$res) return null;

	$saida = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_NUM)) $saida[(int)$r[0]] = true;
	return $saida;
}


// A MARCA DO COMPROVANTE QUE ESPERA A NOITE (09/12/2026), na linha das listas e no lugar do campo de texto da correção:
// o arquivo foi anexado, e o link entra sozinho depois da passada. Um texto só, para as telas não divergirem.
function marca_de_comprovante_esperando()
{
	return '<small class="text-muted cda-esperando"><i class="glyphicon glyphicon-paperclip" aria-hidden="true"></i>'
	     . ' anexado, vai ao Drive à noite</small>';
}


function pode_apagar_lancamento($tra_id, $hoje = null)
{
	if (!is_string($tra_id) && !is_int($tra_id)) return false;
	$a = apagaveis(array($tra_id), $hoje);

	return isset($a[(int)$tra_id]);
}


// APAGA UM LANÇAMENTO, com o retrato no histórico, no padrão de desfaz_pagamento(): a conferência
// e a remoção na mesma transação, e cada DELETE conferido pelo número de linhas que o retrato
// mostrou — um apagamento pela metade deixaria o razão torto (perna sem transação, ou rateio de
// despesa que não existe mais).
//
// O motivo é opcional; vai para o histórico, cortado em 200 caracteres.
//
// CONTRATO: true quando apagou; false quando não pôde — sem permissão, fora do prazo, tipo
// congelado, já apagado, ou uma gravação falhou (e aí nada muda).
function apaga_lancamento($tra_id, $motivo = null, $hoje = null)
{
	if (!pode_apagar_lancamento($tra_id, $hoje)) return false;
	$tra_id = (int)$tra_id;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	// trava a linha: entre conferir e apagar, ninguém mexe nela
	$res = executa_sql("SELECT tra_id FROM transacoes WHERE tra_id = " . prep_para_bd($tra_id) . " FOR UPDATE");
	$ok  = ($res && mysqli_fetch_array($res, MYSQLI_NUM));

	$retrato = $ok ? retrato_da_transacao($tra_id) : null;
	$ok = $ok && $retrato !== null;

	if ($ok) $ok = grava_historico($tra_id, 'apagado', $retrato, $motivo);
	// como no Desfazer: o aviso de quem pagou volta a esperar antes de o pagamento sair
	if ($ok) $ok = devolve_aviso_do_pagamento($tra_id);
	if ($ok) $ok = executa_sql("DELETE FROM rateios WHERE rat_tra = " . prep_para_bd($tra_id)) === true
	            && mysqli_affected_rows($conn_link) === count($retrato['rateios']);
	if ($ok) $ok = executa_sql("DELETE FROM lancamentos WHERE lan_tra = " . prep_para_bd($tra_id)) === true
	            && mysqli_affected_rows($conn_link) === count($retrato['pernas']);
	if ($ok) $ok = executa_sql("DELETE FROM transacoes WHERE tra_id = " . prep_para_bd($tra_id)) === true
	            && mysqli_affected_rows($conn_link) === 1;

	// O COMMIT TAMBÉM PODE FALHAR, e aí o lançamento continua lá: dizer "apagado" levaria a
	// pessoa a lançar o certo por cima, e ficaria em dobro.
	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}

	return (bool)$ok;
}


// CORRIGE UMA DESPESA DO NÚCLEO NO LUGAR, no prazo de edição: dia, valor, categoria, favorecido,
// descrição, comprovante e a marca de valor que ainda poderá ser alterado. O PRAZO É O DA REDE (09/12/2026, a pedido da
// coordenação): o mês atual e o anterior, para sempre, e até 31/12/2026 qualquer despesa desde o corte — conferido pela data
// GRAVADA (despesa_do_nucleo_editavel()). Antes, a despesa do núcleo só se corrigia até 31/12, e depois nunca mais.
// $provisorio null (depois da correção livre a caixa não aparece) deixa a marca gravada como está, como na Rede. É a despesa estimada
// que a avaliação acerta depois — e ajuste não serve, porque o Fluxo e o Equilíbrio leem a despesa
// pela categoria.
//
// Valida como o lançamento: valor positivo, categoria da lista, dia do corte até hoje ('Y-m-d',
// como sai de data_digitada()). A contraparte não muda: continua a contrapartida.
//
// As DUAS PERNAS mudam juntas, mantendo os sinais de uma despesa (o caixa +valor, a outra
// −valor): mudar uma só deixaria a transação somando fora de zero. O retrato vai para o histórico
// na mesma transação do banco, e quem corrigiu fica carimbado em tra_usr_alteracao.
//
// CONTRATO: true quando corrigiu; false quando não pôde (e aí nada muda).
function edita_despesa_do_nucleo($tra_id, $dt, $valor, $categoria, $favorecido, $historico, $comprovante,
                                 $provisorio, $hoje = null)
{
	if (!is_string($tra_id) && !is_int($tra_id)) return false;
	if (!ctype_digit((string)$tra_id) || (int)$tra_id <= 0) return false;
	$tra_id = (int)$tra_id;
	if (!data_aceita_para_pagamento($dt)) return false;
	$valor = round((float)$valor, 2);
	if ($valor <= 0) return false;
	$categorias = categorias_de_despesa();
	$categoria  = (is_string($categoria) || is_int($categoria)) ? trim((string)$categoria) : '';
	if (!isset($categorias[$categoria])) return false;

	// Despesa de núcleo, com as duas pernas de sempre: o caixa de um núcleo e a contrapartida.
	$sql = "SELECT t.tra_tipo, t.tra_dt, l.lan_con, c.con_tipo, c.con_nuc ";
	$sql.= "FROM transacoes t JOIN lancamentos l ON l.lan_tra = t.tra_id ";
	$sql.= "LEFT JOIN contas c ON c.con_id = l.lan_con ";
	$sql.= "WHERE t.tra_id = " . prep_para_bd($tra_id);
	$res = executa_sql($sql);
	if (!$res) return false;
	$caixa = null; $outra = null; $n = 0;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$n++;
		if ((string)$r['tra_tipo'] !== 'despesa') return false;
		if ((string)$r['con_tipo'] === 'nucleo') $caixa = $r; else $outra = $r;
	}
	if ($n !== 2 || !$caixa || !$outra) return false;
	if (!pode_lancar_no_caixa((int)$caixa['con_nuc'])) return false;
	if (!despesa_do_nucleo_editavel($caixa['tra_dt'], $hoje)) return false;   // o prazo, pela data GRAVADA

	$retrato = retrato_da_transacao($tra_id);
	if ($retrato === null) return false;

	$texto = function ($v, $max) {
		$v = (is_string($v) || is_int($v)) ? trim((string)$v) : '';
		return mb_substr($v, 0, $max, 'UTF-8');
	};
	$mantem_comprovante = ($comprovante === null);
	$favorecido  = $texto($favorecido, 120);
	$historico   = $texto($historico, 200);
	$comprovante = $texto($comprovante, 300);
	if ($historico === '') $historico = $categorias[$categoria];   // o rótulo padrão do lançamento

	// O COMPROVANTE NÃO É TOCADO (09/12/2026) quando a correção não o traz (null: o campo não veio, porque o formulário
	// mostrava a marca do anexado) ou quando a cópia anexada ainda espera a noite. Fica fora do SET, e não regravado com o
	// valor lido antes: assim um formulário aberto antes da passada e salvo depois dela não apaga o link que a noite pôs.
	// Vazio ('') continua apagando. Consulta que não roda segue como se não esperasse — a volta do link anota o conflito,
	// que vira aviso de atraso (lancamentos_com_comprovante_esperando()).
	$esperando = lancamentos_com_comprovante_esperando(array($tra_id));
	if (is_array($esperando) && isset($esperando[$tra_id])) $mantem_comprovante = true;

	$usr = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : 0;
	if ((!is_string($usr) && !is_int($usr)) || !ctype_digit((string)$usr)) $usr = 0;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$ok = grava_historico($tra_id, 'corrigido', $retrato);

	if ($ok)
	{
		$sql = "UPDATE transacoes SET tra_dt = " . prep_para_bd($dt) . ", ";
		$sql.= "tra_categoria = " . prep_para_bd($categoria) . ", ";
		$sql.= "tra_favorecido = " . ($favorecido === '' ? "NULL" : prep_para_bd($favorecido)) . ", ";
		$sql.= "tra_historico = " . prep_para_bd($historico) . ", ";
		if (!$mantem_comprovante) $sql.= "tra_comprovante = " . ($comprovante === '' ? "NULL" : prep_para_bd($comprovante)) . ", ";
		if ($provisorio !== null) $sql.= "tra_provisorio = " . ($provisorio ? "1" : "0") . ", ";   // null: a marca fica
		$sql.= "tra_usr_alteracao = " . prep_para_bd((int)$usr) . ", tra_dt_alteracao = NOW() ";
		$sql.= "WHERE tra_id = " . prep_para_bd($tra_id);
		$ok = executa_sql($sql) === true;
	}
	// UPDATE de valor igual muda zero linhas, e isso não é falha: confere-se só que rodou.
	if ($ok)
		$ok = executa_sql("UPDATE lancamentos SET lan_valor = " . prep_para_bd($valor) . " WHERE lan_tra = "
		                  . prep_para_bd($tra_id) . " AND lan_con = " . prep_para_bd((int)$caixa['lan_con'])) === true;
	if ($ok)
		$ok = executa_sql("UPDATE lancamentos SET lan_valor = " . prep_para_bd(-$valor) . " WHERE lan_tra = "
		                  . prep_para_bd($tra_id) . " AND lan_con = " . prep_para_bd((int)$outra['lan_con'])) === true;

	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}

	return (bool)$ok;
}


// Quais destes lançamentos foram corrigidos no lugar (histórico 'corrigido'): é o que troca, na
// linha, "descrição editada em" por "corrigido em". Uma consulta para a página inteira.
//
// CONTRATO: array tra_id => true. Vazio quando nenhum foi corrigido — e também quando a consulta
// não roda, porque o que depende disto é só um rótulo.
function ids_corrigidos($tra_ids)
{
	if (!is_array($tra_ids)) return array();
	$ids = array();
	foreach ($tra_ids as $t)
		if ((is_string($t) || is_int($t)) && ctype_digit((string)$t) && (int)$t > 0) $ids[(int)$t] = true;
	if (!$ids) return array();

	// O histórico tem de ser POSTERIOR ao lançamento: depois de um reinício do MySQL 5.6 o
	// AUTO_INCREMENT volta a MAX(id)+1, e um id apagado no fim da tabela pode renascer noutro
	// lançamento — que não pode herdar o "corrigido" do antigo.
	$sql = "SELECT DISTINCT h.trh_tra FROM transacoes_historico h ";
	$sql.= "JOIN transacoes t ON t.tra_id = h.trh_tra AND h.trh_dt >= t.tra_dt_registro ";
	$sql.= "WHERE h.trh_acao = 'corrigido' AND h.trh_tra IN (" . implode(',', array_keys($ids)) . ")";
	$res = executa_sql($sql);
	if (!$res) return array();

	$saida = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_NUM)) $saida[(int)$r[0]] = true;
	return $saida;
}


// O texto da marca de valor provisório, que muda com o prazo: "ainda poderá ser alterado" só é
// verdade enquanto a correção está aberta. Depois, a marca que sobrou registra que o número nunca
// foi confirmado.
function marca_provisoria($hoje = null)
{
	if (correcao_livre($hoje))
		return array('selo' => 'pode ser alterado', 'legenda' => 'inclui valor que ainda poderá ser alterado');

	return array('selo' => 'não confirmado', 'legenda' => 'inclui valor não confirmado');
}


// O SINAL COM QUE CADA TELA MOSTRA O SALDO de um tipo de conta. No razão, quem SEGURA dinheiro
// fica negativo (o caixa do núcleo, as contas da Rede); as telas desses dois invertem para ler como
// extrato de banco — conta_nucleo.php faz $valor_visto = -$linha['valor'], e
// extrato_da_conta_da_rede() já devolve invertido. Cestante e produtor aparecem como estão.
// É o que converte "o valor como a tela mostra" no delta do razão, na correção da abertura.
//
// Tipo desconhecido — ou null, quando a consulta do tipo não rodou — devolve null, e quem chama
// recusa: na dúvida, um sinal chutado gravaria a abertura invertida e diria "corrigida".
function sinal_de_exibicao($con_tipo)
{
	if ($con_tipo === 'nucleo' || $con_tipo === 'rede')       return -1;
	if ($con_tipo === 'cestante' || $con_tipo === 'produtor') return 1;
	return null;
}


// A conta de uma abertura: a perna que não é a contrapartida. É dela que o endpoint de correção
// tira o tipo de conta, e do tipo o sinal com que a tela mostrou o valor (sinal_de_exibicao).
//
// CONTRATO: con_id, ou null quando não é abertura, não existe, ou a consulta não roda.
function conta_da_abertura($tra_id)
{
	if (!is_string($tra_id) && !is_int($tra_id)) return null;
	if (!ctype_digit((string)$tra_id) || (int)$tra_id <= 0) return null;

	$contra = conta_de_contrapartida();
	if (!$contra) return null;

	$sql = "SELECT l.lan_con FROM lancamentos l JOIN transacoes t ON t.tra_id = l.lan_tra ";
	$sql.= "WHERE t.tra_id = " . prep_para_bd((int)$tra_id) . " AND t.tra_tipo = 'abertura' ";
	$sql.= "AND l.lan_con <> " . prep_para_bd((int)$contra);
	$res = executa_sql($sql);
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_NUM);

	return $row ? (int)$row[0] : null;
}


// CORRIGE O VALOR DE UMA ABERTURA, só pela Rede e até o fim do prazo. Nenhuma tela lança abertura
// (ela entra pelo scripts/carga-abertura.php), então apagar e lançar de novo não serve: a correção
// é no lugar.
//
// $delta segue a convenção de lanca_abertura_da_conta(): a perna da conta vale $delta, e a da
// contrapartida, -$delta. Zero recusa — abertura zerada é a que não devia existir, e essa se apaga.
//
// CONTRATO: true quando corrigiu; false quando não pôde (e aí nada muda).
function edita_abertura($tra_id, $delta, $hoje = null)
{
	if (!is_string($tra_id) && !is_int($tra_id)) return false;
	if (!ctype_digit((string)$tra_id) || (int)$tra_id <= 0) return false;
	$tra_id = (int)$tra_id;

	if (!financas_da_rede_na_sessao()) return false;
	if (!correcao_livre($hoje)) return false;

	$delta = round((float)$delta, 2);
	if (abs($delta) < 0.005) return false;

	$contra = conta_de_contrapartida();
	if (!$contra) return false;

	$res = executa_sql("SELECT t.tra_tipo, l.lan_con FROM transacoes t JOIN lancamentos l ON l.lan_tra = t.tra_id "
	                   . "WHERE t.tra_id = " . prep_para_bd($tra_id));
	if (!$res) return false;
	$conta = null; $tem_contra = false; $n = 0;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$n++;
		if ((string)$r['tra_tipo'] !== 'abertura') return false;
		if ((int)$r['lan_con'] === (int)$contra) $tem_contra = true; else $conta = (int)$r['lan_con'];
	}
	if ($n !== 2 || !$tem_contra || !$conta) return false;

	$retrato = retrato_da_transacao($tra_id);
	if ($retrato === null) return false;

	$usr = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : 0;
	if ((!is_string($usr) && !is_int($usr)) || !ctype_digit((string)$usr)) $usr = 0;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$ok = grava_historico($tra_id, 'corrigido', $retrato);
	if ($ok)
		$ok = executa_sql("UPDATE lancamentos SET lan_valor = " . prep_para_bd($delta) . " WHERE lan_tra = "
		                  . prep_para_bd($tra_id) . " AND lan_con = " . prep_para_bd($conta)) === true;
	if ($ok)
		$ok = executa_sql("UPDATE lancamentos SET lan_valor = " . prep_para_bd(-$delta) . " WHERE lan_tra = "
		                  . prep_para_bd($tra_id) . " AND lan_con = " . prep_para_bd((int)$contra)) === true;
	if ($ok)
		$ok = executa_sql("UPDATE transacoes SET tra_usr_alteracao = " . prep_para_bd((int)$usr)
		                  . ", tra_dt_alteracao = NOW() WHERE tra_id = " . prep_para_bd($tra_id)) === true;

	if ($nossa)
	{
		if ($ok) $ok = mysqli_commit($conn_link);
		if (!$ok) mysqli_rollback($conn_link);
		$financeiro_em_transacao = false;
	}

	return (bool)$ok;
}


// ============================================================================
// CAIXA DO NÚCLEO (spec §4)
//
// O núcleo recebe dinheiro de cestante e gasta parte dele antes de repassar. Sem
// registrar o que sai, o saldo do caixa afirma que o núcleo deve tudo que recebeu —
// e quem prestou contas de verdade fica devendo no papel.
//
// A REGRA DE SINAL, que vale para o módulo inteiro: negativo = deve, positivo = tem
// a receber. Quando um cestante paga no caixa, o caixa fica NEGATIVO: segura dinheiro
// que não é dele. Os lançamentos daqui empurram esse saldo de volta para zero.
// ============================================================================


// As seis categorias de despesa DO NÚCLEO — motorista, passagens e as demais da folha
// que o núcleo já preenche. Para as áreas da REDE, ver categorias_de_despesa_da_rede().
//
// Chave curta para o banco, rótulo para a tela: o rótulo pode mudar de redação sem
// invalidar o que já foi classificado, e é por isso que não se grava o texto.
function categorias_de_despesa()
{
	return array(
		'passagens'  => 'passagens',
		'expediente' => 'material de expediente e despesas administrativas',
		'motorista'  => 'motorista',
		'entregas'   => 'resp. entregas',
		'bancarias'  => 'despesas bancárias',
		'outros'     => 'outros',
	);
}


// A conta-caixa do núcleo. NÃO cria: contas de núcleo nascem em
// cria_contas_que_faltam(), pelo botão da tela de contas. Criar aqui faria um POST
// inventar caixa para um núcleo que a administração ainda não abriu.
//
// Mesmo contrato de conta_do_cestante(): null tanto para "a consulta não rodou"
// quanto para "não existe". Quem chama trata os dois igual — sem conta não há
// lançamento — e um contrato a mais aqui seria distinção sem consumidor.
function conta_do_nucleo($nuc_id)
{
	if (!is_string($nuc_id) && !is_int($nuc_id)) return null;

	$res = executa_sql("SELECT con_id FROM contas WHERE con_tipo = 'nucleo' AND con_nuc = " . prep_para_bd($nuc_id));
	if (!$res) return null;

	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	return $row ? (int)$row['con_id'] : null;
}


// O tipo de uma conta, para conferir se ela cabe no lançamento pedido.
//
// CONTRATO: null = a consulta não rodou · '' = não existe conta com esse id ·
// senão o tipo. Aqui a distinção MORDE, ao contrário de conta_do_nucleo(): quem
// compara `tipo_de_conta($x) !== 'rede'` trataria null como "tipo errado" e recusaria
// um lançamento legítimo por causa de um servidor fora do ar — recusa, que é o lado
// seguro, mas dita por outra razão que a mensagem de erro esconderia.
function tipo_de_conta($con_id)
{
	if (!is_string($con_id) && !is_int($con_id)) return '';

	$res = executa_sql("SELECT con_tipo FROM contas WHERE con_id = " . prep_para_bd($con_id));
	if (!$res) return null;

	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	return $row ? (string)$row['con_tipo'] : '';
}


// As contas de destino de um tipo só, para a tela do caixa poder oferecer contas da
// Rede num lançamento e produtores noutro.
//
// Filtra a lista de contas_de_destino() em vez de repetir o SELECT dela. Repetir traria
// junto as regras de exclusão — arquivada, núcleo arquivado, produtor arquivado — e
// duas cópias delas ficariam diferentes no primeiro dia em que uma mudasse. Também
// herda de graça o desempate de rótulo repetido, que é o que impede dois <option> com
// texto idêntico numa tela que move dinheiro.
//
// Mesmo contrato: null quando a consulta não rodou, array() quando não há conta daquele
// tipo — e a tela precisa dos dois separados, porque o segundo é "cadastre um produtor"
// e o primeiro é "tente de novo mais tarde".
function contas_de_destino_do_tipo($tipo)
{
	$todas = contas_de_destino();
	if ($todas === null) return null;

	$res = executa_sql("SELECT con_id FROM contas WHERE con_tipo = " . prep_para_bd($tipo));
	if (!$res) return null;

	$do_tipo = array();
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$id = (int)$row['con_id'];
		if (isset($todas[$id])) $do_tipo[$id] = $todas[$id];
	}

	return $do_tipo;
}


// O TEXTO PADRÃO de cada lançamento do caixa, gravado quando ninguém escreve uma descrição (a
// despesa usa a categoria). Mora numa lista só porque o extrato precisa da mesma: é com ela que ele
// sabe que a descrição só repete a etiqueta da linha (historico_so_repete_o_rotulo()).
function rotulos_padrao_do_caixa()
{
	return array(
		'pagamento'          => 'pagamento',
		'repasse'            => 'repasse à Rede',
		'custo_rede'         => 'custo da Rede pago pelo núcleo',
		'pagamento_produtor' => 'pagamento a produtor',
		'receita'            => 'outra receita',
	);
}

// A DESCRIÇÃO QUE SÓ REPETE O RÓTULO não precisa de linha própria no extrato: vazia, igual à
// categoria (na despesa) ou igual ao texto padrão do tipo. Sem diferença de maiúscula ou de espaço
// nas pontas. O que não é texto conta como vazio.
function historico_so_repete_o_rotulo($tipo, $historico, $categoria_rotulo = '')
{
	if (!is_string($historico) && !is_int($historico)) return true;
	$h = mb_strtolower(trim((string)$historico), 'UTF-8');
	if ($h === '') return true;
	if ($tipo === 'despesa')
		return $h === mb_strtolower(trim((string)$categoria_rotulo), 'UTF-8');
	$padrao = rotulos_padrao_do_caixa();
	return isset($padrao[$tipo]) && $h === mb_strtolower($padrao[$tipo], 'UTF-8');
}


// Um lançamento do caixa do núcleo. Devolve tra_id, ou null quando não pôde virar
// lançamento — e recusar em silêncio é de propósito: quem chama é a tela, que sabe
// dizer o que faltou; a função não tem como saber se a recusa é engano de quem digitou
// ou POST forjado, e as duas se tratam igual.
//
// AS QUATRO FORMAS, e por que três delas têm as mesmas pernas:
//
//   despesa             núcleo +X · rede     −X   gastou o dinheiro que segurava
//   repasse             núcleo +X · rede     −X   entregou o dinheiro que segurava
//   pagamento_produtor  núcleo +X · produtor −X   pagou direto, encurtando a transferência
//   receita             núcleo −X · rede     +X   entrou dinheiro que pertence à Rede
//
// Despesa e repasse são o MESMO movimento de dinheiro: em ambos o núcleo se livra do
// que devia. A diferença é para onde o valor foi — consumo ou caixa da Rede — e essa
// diferença não está nas pernas, está no tra_tipo e na categoria. É por isso que
// tra_categoria é coluna: é por ela que o fluxo de caixa mensal (spec §5) agrupa.
//
// A CONTRAPARTE É A FRONTEIRA. contas_de_destino() é a lista do que existe como
// destino legítimo, e o tipo confere se aquela conta cabe NESTE lançamento. Sem a
// segunda guarda, um POST trocando o id lançaria "despesa" contra a conta de um
// cestante, tirando dele dinheiro que ele não gastou — a conta de cestante nem está na
// lista, e é a primeira guarda que a barra; a segunda barra o produtor recebendo
// repasse, que está na lista e mesmo assim não é aquele movimento.
function lanca_movimento_nucleo($nuc_id, $tipo, $dt, $valor, $con_contraparte, $extras = array())
{
	// O QUE ESTÁ DO OUTRO LADO DE CADA LANÇAMENTO — e em metade deles não é conta de
	// ninguém. Quem recebe uma despesa é o motorista; quem faz uma doação é alguém sem
	// cadastro. Essas duas vão para a conta de contrapartida, que é encanamento.
	//
	// As outras duas têm conta de verdade, e ali a escolha decide quem recebeu: existem
	// duas contas da Rede a distinguir, e o produtor pago é um entre muitos.
	//
	// Antes, despesa e receita também pediam conta da Rede. Era coerente enquanto a Rede
	// absorvia o custo do núcleo; deixou de ser quando a despesa virou custo do próprio
	// núcleo, medido no resultado. E na tela pedia uma escolha que não significava nada.
	// CUSTO DA REDE PAGO PELO NÚCLEO (o apoio logístico que a Urca paga, por exemplo) é tipo
	// próprio na tela, e não um repasse para uma conta técnica escolhida numa lista: o nome da
	// conta, com "ou cestante", levou alguém a registrar ali o que um cestante pagou. Por trás é
	// um repasse para a conta de passagem, achada pela chave e nunca pelo formulário.
	// O repasse comum continua aceitando a conta de passagem, de propósito: página aberta antes do
	// tipo existir, os repasses antigos e os testes lançam assim; só a tela deixou de oferecê-la.
	$contraparte_de = array(
		'despesa'            => 'contrapartida',
		'repasse'            => 'rede',
		'custo_rede'         => 'passagem',
		'pagamento_produtor' => 'produtor',
		'receita'            => 'contrapartida',
	);
	if (!isset($contraparte_de[$tipo])) return null;

	// Categoria só existe em despesa. Gravá-la num repasse afirmaria uma classificação
	// que ninguém fez, e o relatório somaria como gasto dinheiro que só mudou de mãos.
	//
	// Fora de despesa a categoria é IGNORADA, não recusada — e a diferença importa. O
	// formulário mostra o campo só quando é despesa, mas esconder com display:none NÃO
	// impede o envio: o navegador manda mv_categoria em todo lançamento. Recusando, um
	// repasse feito pela tela era rejeitado sempre, e a mensagem ainda mandava conferir
	// campos que estavam certos. O que a guarda precisa garantir é que categoria não seja
	// GRAVADA fora de despesa, e zerá-la aqui garante isso melhor do que recusar.
	$categorias = categorias_de_despesa();
	$categoria  = isset($extras['categoria']) && (is_string($extras['categoria']) || is_int($extras['categoria']))
	            ? trim((string)$extras['categoria']) : '';

	if ($tipo === 'despesa') { if (!isset($categorias[$categoria])) return null; }
	else $categoria = '';

	if ($contraparte_de[$tipo] === 'contrapartida')
	{
		// A conta mandada é IGNORADA, não recusada. A tela não oferece o campo nestes
		// dois tipos, mas um POST antigo ou forjado ainda pode trazer um — e recusar
		// repetiria o erro do mv_categoria, em que um campo que a tela escondia
		// derrubava todo lançamento legítimo feito por ela.
		$con_contraparte = conta_de_contrapartida();
		if (!$con_contraparte) return null;
	}
	else if ($contraparte_de[$tipo] === 'passagem')
	{
		// idem: a conta mandada é ignorada; vale a da chave
		$con_contraparte = conta_de_passagem();
		if (!$con_contraparte) return null;   // sem a conta (ou sem a consulta), não há onde lançar

		// E, como nos outros caminhos, ela tem de estar na lista de destinos: arquivada, não recebe.
		// O Caixa da Rede deixa conta arquivada de fora, e o dinheiro sumiria do total sem aparecer
		// no "a casar".
		$destinos = contas_de_destino();
		if ($destinos === null || !isset($destinos[$con_contraparte])) return null;
	}
	else
	{
		// Array onde se espera escalar é TypeError dentro do isset() no PHP 8: a tela
		// inteira cairia por causa de um `con_contraparte[]` no POST. Mesma guarda de
		// registra_pagamento().
		if (!is_string($con_contraparte) && !is_int($con_contraparte)) return null;

		$destinos = contas_de_destino();
		if ($destinos === null)                 return null;   // sem lista não há o que conferir
		if (!isset($destinos[$con_contraparte])) return null;   // conta que a lista não oferece

		if (tipo_de_conta($con_contraparte) !== $contraparte_de[$tipo]) return null;
	}

	$con_caixa = conta_do_nucleo($nuc_id);
	if (!$con_caixa) return null;
	if ((int)$con_caixa === (int)$con_contraparte) return null;   // caixa contra si mesmo

	$rotulo_padrao = rotulos_padrao_do_caixa() + array(
		'despesa' => $categorias[$categoria !== '' ? $categoria : 'outros'],
	);
	$historico = isset($extras['historico']) && (is_string($extras['historico']) || is_int($extras['historico']))
	           ? trim((string)$extras['historico']) : '';
	// O QUE CAI NA CONTA DE PASSAGEM PEDE DESCRIÇÃO (05/12/2026): o custo da Rede pago pelo núcleo (e o repasse feito
	// direto para a passagem) só se casa com a despesa da Rede se disser o que foi pago — a mesma regra do pagamento de
	// cestante, em registra_pagamento(). Antes de a descrição vazia virar o rótulo do tipo.
	if (falta_descricao_da_despesa_da_rede($con_contraparte, $historico)) return null;
	if ($historico === '') $historico = $rotulo_padrao[$tipo];

	$campos = array(
		'comprovante' => isset($extras['comprovante']) ? $extras['comprovante'] : null,
		'obs'         => isset($extras['obs'])         ? $extras['obs']         : null,
	);
	if ($tipo === 'despesa') $campos['categoria'] = $categoria;
	// A marca de valor que ainda poderá ser alterado é só de despesa: é a despesa estimada que a
	// avaliação corrige depois. Nos outros tipos o extra é ignorado.
	if ($tipo === 'despesa' && !empty($extras['provisorio'])) $campos['provisorio'] = true;

	// Quem recebeu, quando o outro lado não tem conta. Só faz sentido nos dois tipos que
	// usam a contrapartida: em repasse e pagamento a produtor o favorecido É a conta, e
	// gravar os dois diria a mesma coisa duas vezes — com risco de divergirem.
	$favorecido = isset($extras['favorecido']) && (is_string($extras['favorecido']) || is_int($extras['favorecido']))
	            ? trim((string)$extras['favorecido']) : '';
	// no custo da Rede, quem recebeu não tem conta: fica gravado como nas despesas
	if ($favorecido !== '' && ($contraparte_de[$tipo] === 'contrapartida' || $tipo === 'custo_rede'))
		$campos['favorecido'] = $favorecido;

	// Só 'receita' inverte: é o único dos quatro em que dinheiro ENTRA no caixa, e
	// portanto o único que aumenta o que o núcleo deve.
	if ($tipo === 'receita')
		return lanca_transacao($dt, $tipo, $con_caixa, $con_contraparte, $valor, $historico, $campos);

	// o custo da Rede pago pelo núcleo grava como repasse: as pernas são as mesmas, e relatórios e
	// fluxo de caixa continuam lendo um tipo que já conhecem
	$tipo_gravado = ($tipo === 'custo_rede') ? 'repasse' : $tipo;
	return lanca_transacao($dt, $tipo_gravado, $con_contraparte, $con_caixa, $valor, $historico, $campos);
}


// As contas da Rede que o REPASSE COMUM oferece: as de banco. A conta de passagem fica de fora,
// porque custo da Rede pago pelo núcleo tem tipo próprio no caixa do núcleo. Mesmo contrato de
// contas_de_destino_do_tipo(): null quando a consulta não roda.
function contas_da_rede_para_repasse()
{
	$contas = contas_de_destino_do_tipo('rede');
	if ($contas === null) return null;
	$pas = conta_de_passagem();
	if ($pas === null) return null;
	if ($pas) unset($contas[$pas]);
	return $contas;
}


// O texto do destino na confirmação do salvar, em Pagamentos Cestantes: o rótulo da lista de
// destinos ($planos, de contas_de_destino()), com a conta de passagem como o custo da Rede que o
// cestante pagou. '' para conta que a lista não tem.
function rotulo_de_destino_do_cestante($con_id, $planos)
{
	$pas = conta_de_passagem();
	if ($pas && (int)$con_id === (int)$pas) return ROTULO_PASSAGEM_CESTANTE;
	return (is_array($planos) && isset($planos[$con_id])) ? $planos[$con_id] : '';
}


// O extrato do caixa, no mesmo formato do extrato do cestante: uma linha por
// lançamento, em ordem cronológica, com o saldo somado linha a linha na exibição —
// nunca gravado, pelo motivo que a spec detalha (lançamento retroativo obrigaria a
// reescrever todas as linhas seguintes).
//
// CONTRATO — null e array() NÃO são a mesma coisa, como no resto do módulo:
//   array  a consulta rodou; array() quer dizer caixa sem movimento
//   null   a consulta NÃO rodou, ou o núcleo não tem conta
// Numa tela de caixa, "não deu para perguntar" mostrado como "não há movimento" é a
// mesma mentira que o módulo existe para não contar.
function extrato_do_nucleo($nuc_id)
{
	$con = conta_do_nucleo($nuc_id);
	if (!$con) return null;

	// A contraparte sai do JOIN com a OUTRA perna da mesma transação. Sem ela a linha
	// diria "despesa 45,00" sem dizer contra quem, e duas contas da Rede tornam isso
	// ambíguo justamente onde a prestação de contas precisa ser específica.
	$sql = "SELECT t.tra_id, t.tra_dt, t.tra_tipo, t.tra_categoria, t.tra_historico, ";
	$sql.= "t.tra_comprovante, t.tra_dt_alteracao, t.tra_favorecido, t.tra_provisorio, l.lan_valor, ";
	$sql.= "co.con_tipo contra_tipo, co.con_nome contra_nome, co.con_chave contra_chave, ";
	$sql.= "n.nuc_nome_curto, f.forn_nome_curto, u.usr_nome_curto ";
	$sql.= "FROM lancamentos l ";
	$sql.= "JOIN transacoes t   ON t.tra_id = l.lan_tra ";
	$sql.= "LEFT JOIN lancamentos l2 ON l2.lan_tra = t.tra_id AND l2.lan_con <> l.lan_con ";
	$sql.= "LEFT JOIN contas co  ON co.con_id  = l2.lan_con ";
	$sql.= "LEFT JOIN nucleos n      ON n.nuc_id  = co.con_nuc ";
	$sql.= "LEFT JOIN fornecedores f ON f.forn_id = co.con_forn ";
	$sql.= "LEFT JOIN usuarios u     ON u.usr_id  = co.con_usr ";
	$sql.= "WHERE l.lan_con = " . prep_para_bd($con) . " ";
	$sql.= "ORDER BY t.tra_dt, t.tra_id";

	$res = executa_sql($sql);
	if (!$res) return null;              // ver o CONTRATO acima

	$categorias = categorias_de_despesa();
	$linhas = array();

	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$cat = trim((string)$row['tra_categoria']);

		$contraparte = rotulo_de_contraparte($row);

		$linhas[] = array(
			'tra_id'      => (int)$row['tra_id'],
			'dt'          => $row['tra_dt'],
			'tipo'        => (string)$row['tra_tipo'],
			// Repasse para a conta de passagem é o "custo da Rede pago pelo núcleo" da tela, tenha
			// sido lançado pelo tipo próprio ou como repasse comum (os de antes do tipo, sem quem
			// recebeu). A marca sai da conta do outro lado; a tela mostra a linha com esse nome e
			// sem o nome da conta, que cita também o cestante.
			'custo_rede'  => ((string)$row['tra_tipo'] === 'repasse'
			                  && (string)$row['contra_chave'] === CONTA_CHAVE_PASSAGEM),
			'categoria'   => $cat,
			// rótulo legível da categoria; '' quando o lançamento não tem categoria,
			// para a tela não precisar consultar o mapa a cada linha
			'categoria_rotulo' => isset($categorias[$cat]) ? $categorias[$cat] : '',
			'historico'   => (string)$row['tra_historico'],
			'contraparte' => $contraparte,
			// Quem recebeu, nos lançamentos cuja contraparte é a conta de encanamento:
			// ali "Contrapartida (despesas e receitas fora do sistema)" não diz nada a
			// ninguém, e o nome do motorista diz tudo.
			'favorecido'  => trim((string)$row['tra_favorecido']),
			'valor'       => round((float)$row['lan_valor'], 2),
			'comprovante' => (string)$row['tra_comprovante'],
			'editado_em'  => $row['tra_dt_alteracao'],
			// valor que ainda poderá ser alterado (correção na avaliação)
			'provisorio'  => !empty($row['tra_provisorio']),
		);
	}

	// Mesma política do extrato do cestante: arredonda a cada passo, para todo saldo
	// exibido cair na grade de centavos.
	$saldo = 0.0;
	foreach ($linhas as $i => $linha)
	{
		$saldo = round($saldo + $linha['valor'], 2);
		$linhas[$i]['saldo'] = $saldo;
	}

	return $linhas;
}


// Quem pode lançar NO CAIXA de um núcleo — pergunta diferente de quem pode lançar
// pagamento. Quem cuida das finanças do núcleo lança no PRÓPRIO núcleo e em nenhum outro, sem
// Beta Tester; finanças e administração, em qualquer um.
//
// A restrição ao próprio núcleo é o que separa esta função de pode_lancar_pagamento(),
// que não tem por onde ser específica — lá quem discrimina por núcleo é
// pode_ver_conta_de(), cestante a cestante. Aqui o alvo É o núcleo, então a regra mora
// junto dele.
function pode_lancar_no_caixa($nuc_id)
{
	if (alcanca_todo_nucleo()) return true;

	$nuc_fin = nucleo_das_financas_da_sessao();   // 0 quando a sessão não cuida de núcleo nenhum
	if (!$nuc_fin)                               return false;
	if (!is_string($nuc_id) && !is_int($nuc_id)) return false;
	if (!ctype_digit((string)$nuc_id) || (int)$nuc_id <= 0) return false;

	return $nuc_fin === (int)$nuc_id;
}


// Os núcleos ativos que já têm caixa aberto. Núcleo sem conta não tem extrato nem
// fluxo, e oferecê-lo no seletor levaria a uma tela que não faz nada.
//
// Devolve array de (nuc_id => nome), ou null quando a consulta não roda.
function nucleos_com_caixa()
{
	$sql = "SELECT n.nuc_id, n.nuc_nome_curto FROM nucleos n ";
	$sql.= "JOIN contas c ON c.con_nuc = n.nuc_id AND c.con_tipo = 'nucleo' AND c.con_archive = 0 ";
	$sql.= "WHERE n.nuc_archive = 0 ORDER BY n.nuc_nome_curto";

	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$lista[(int)$row['nuc_id']] = (string)$row['nuc_nome_curto'];

	return $lista;
}


// O núcleo cujo caixa esta sessão pode operar nesta requisição. Devolve int, ou ""
// quando não há nenhum — e a tela é que decide o que fazer com o "".
//
// A REGRA MORA AQUI, E NUMA FUNÇÃO SÓ, porque a spec a exige IMPOSTA e não sugerida:
// quem responde por um núcleo não lê o pedido da URL, ponto. Com duas telas de caixa
// — o extrato e o fluxo — essa regra passaria a existir em duas cópias, e uma delas
// ficaria para trás no primeiro dia em que a outra mudasse. O padrão que a spec
// rejeita (cestantes.php:18, núcleo vindo de request_get) nasceu assim.
//
// $nuc_pedido é o que veio da URL, cru. Só string e int passam: ?nuc_id[]=1 entrega
// array, e comparar array com int é TypeError no PHP 8.
function nucleo_do_caixa_em_foco($nuc_pedido)
{
	$manda_em_todos = alcanca_todo_nucleo();
	$nuc_sessao     = isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : "";

	if (!is_string($nuc_pedido) && !is_int($nuc_pedido)) $nuc_pedido = "";

	// quem responde por um núcleo só nem olha o pedido. Quem manda em todos e não pediu nada abre no
	// núcleo lembrado entre as abas (como a chamada em Entregas), se ele ainda está na lista; senão,
	// no da própria sessão.
	$lembrado = $manda_em_todos ? nucleo_lembrado_valido() : '';
	$nuc = $manda_em_todos
	     ? (trim((string)$nuc_pedido) !== "" ? $nuc_pedido : ($lembrado !== '' ? $lembrado : $nuc_sessao))
	     : $nuc_sessao;

	if (!is_string($nuc) && !is_int($nuc)) $nuc = "";
	if (!ctype_digit((string)$nuc) || (int)$nuc <= 0) $nuc = "";

	// Finanças e administração sem núcleo próprio na sessão — ou com um arquivado —
	// cairiam numa recusa vinda do item de menu, que se leria como falta de permissão
	// e não é. Para quem responde por um só isto NÃO roda: escolher um núcleo por ela
	// seria abrir o caixa de outro.
	if ($nuc === "" && $manda_em_todos)
	{
		$lista = nucleos_com_caixa();
		if (is_array($lista) && count($lista))
		{
			$ids = array_keys($lista);
			$nuc = (string)$ids[0];
		}
	}

	if ($nuc === "") return "";

	// A escolha ainda passa pela regra de acesso, pode_lancar_no_caixa(): a Rede (Finanças ou
	// Administrador), ou o papel Responsável Finanças do Núcleo no próprio núcleo.
	if (!pode_lancar_no_caixa($nuc)) return "";

	// o núcleo em foco passa a ser o lembrado das outras abas (só de quem escolhe núcleo)
	if ($manda_em_todos) lembra_nucleo($nuc);
	return (int)$nuc;
}


// Fluxo de caixa mensal do núcleo (spec §5): quanto entrou, quanto saiu por categoria
// e o saldo do período, agrupado pela DATA DO FATO (tra_dt) e não pela data de
// registro — o núcleo lança na segunda o que aconteceu na sexta, e um relatório por
// data de registro jogaria o gasto no mês errado.
//
// SINAL. No razão, a perna do caixa é negativa quando dinheiro ENTRA (o núcleo passa a
// segurar dinheiro da Rede) e positiva quando sai. O relatório inverte isso na
// apresentação: quem lê uma prestação de contas lê "entrou 1.000", não "-1.000". Por
// isso 'entradas' e 'saidas' saem os dois positivos, e o sinal reaparece só no saldo.
//
// A classificação NÃO deduz o sentido a partir do tipo: soma entradas e saídas
// separadas no próprio SQL. Assim um 'ajuste' — que pode ir para os dois lados e chega
// na fatia seguinte — já cai no lugar certo, e nenhum lançamento some do relatório por
// não ter sido previsto aqui. Relatório que engole linha é a mentira que este módulo
// existe para não contar.
//
// CONTRATO — array, ou null quando a consulta não rodou ou o núcleo não tem caixa. Ano
// sem movimento devolve doze meses zerados, que é diferente de null.
function fluxo_de_caixa_mensal($nuc_id, $ano)
{
	$con = conta_do_nucleo($nuc_id);
	if (!$con) return null;

	$ano = (int)$ano;
	if ($ano < 2000 || $ano > 2200) return null;

	$de  = sprintf('%04d-01-01 00:00:00', $ano);
	$ate = sprintf('%04d-01-01 00:00:00', $ano + 1);

	// O que sobrou dos anos anteriores. Sem isto o acumulado de janeiro começaria do
	// zero e não bateria com o saldo do caixa — dois números para o mesmo dinheiro.
	$sql = "SELECT SUM(-l.lan_valor) abertura FROM lancamentos l ";
	$sql.= "JOIN transacoes t ON t.tra_id = l.lan_tra ";
	$sql.= "WHERE l.lan_con = " . prep_para_bd($con) . " AND t.tra_dt < " . prep_para_bd($de);

	$res = executa_sql($sql);
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	$abertura = ($row && $row['abertura'] !== null) ? round((float)$row['abertura'], 2) : 0.0;

	// Repasse para a conta de passagem é o custo da Rede pago pelo núcleo: tem linha própria, e
	// "repasse à Rede" fica só com o que foi para banco, que é o que se confere com o extrato do
	// banco. A marca vem da outra perna, por EXISTS: um JOIN nela repetiria o valor numa transação
	// com mais de duas pernas.
	$sql = "SELECT MONTH(t.tra_dt) mes, ";
	$sql.= "CASE WHEN t.tra_tipo = 'repasse' AND EXISTS (SELECT 1 FROM lancamentos o ";
	$sql.= "  JOIN contas oc ON oc.con_id = o.lan_con WHERE o.lan_tra = t.tra_id AND o.lan_con <> l.lan_con ";
	$sql.= "  AND oc.con_chave = " . prep_para_bd(CONTA_CHAVE_PASSAGEM) . ") ";
	$sql.= "THEN 'custo_rede' ELSE t.tra_tipo END tipo, IFNULL(t.tra_categoria,'') categoria, ";
	$sql.= "SUM(CASE WHEN l.lan_valor < 0 THEN -l.lan_valor ELSE 0 END) entrou, ";
	$sql.= "SUM(CASE WHEN l.lan_valor > 0 THEN  l.lan_valor ELSE 0 END) saiu, ";
	// a marca de valor que ainda poderá ser alterado (correção na avaliação): basta uma no grupo
	$sql.= "MAX(t.tra_provisorio) provisorio ";
	$sql.= "FROM lancamentos l JOIN transacoes t ON t.tra_id = l.lan_tra ";
	$sql.= "WHERE l.lan_con = " . prep_para_bd($con) . " ";
	$sql.= "AND t.tra_dt >= " . prep_para_bd($de) . " AND t.tra_dt < " . prep_para_bd($ate) . " ";
	$sql.= "GROUP BY mes, tipo, categoria";

	$res = executa_sql($sql);
	if (!$res) return null;

	$meses = range(1, 12);
	$zeros = array_fill_keys($meses, 0.0);

	// As linhas fixas nascem TODAS, mesmo zeradas: uma categoria que some do relatório
	// no mês em que ninguém gastou faria a tabela mudar de forma mês a mês, e quem
	// compara dois meses lado a lado perderia a referência.
	$categorias = categorias_de_despesa();
	$linhas = array();

	$linhas['pagamento'] = array('bloco' => 'entradas', 'chave' => 'pagamento',
		'rotulo' => 'pagamentos de cestantes', 'lado' => 'entrou', 'meses' => $zeros, 'provisorio' => array());
	$linhas['receita']   = array('bloco' => 'entradas', 'chave' => 'receita',
		'rotulo' => 'outras receitas', 'lado' => 'entrou', 'meses' => $zeros, 'provisorio' => array());

	foreach ($categorias as $chave => $rotulo)
		$linhas['despesa:' . $chave] = array('bloco' => 'despesas', 'chave' => 'despesa:' . $chave,
			'rotulo' => $rotulo, 'lado' => 'saiu', 'meses' => $zeros, 'provisorio' => array());

	$linhas['repasse'] = array('bloco' => 'repasses', 'chave' => 'repasse',
		'rotulo' => 'repasse à Rede', 'lado' => 'saiu', 'meses' => $zeros, 'provisorio' => array());
	$linhas['custo_rede'] = array('bloco' => 'repasses', 'chave' => 'custo_rede',
		'rotulo' => 'custo da Rede pago pelo núcleo', 'lado' => 'saiu', 'meses' => $zeros, 'provisorio' => array());
	$linhas['pagamento_produtor'] = array('bloco' => 'repasses', 'chave' => 'pagamento_produtor',
		'rotulo' => 'pagamento a produtor', 'lado' => 'saiu', 'meses' => $zeros, 'provisorio' => array());

	$entradas       = $zeros;
	$saidas         = $zeros;
	$total_despesas = $zeros;

	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$mes    = (int)$row['mes'];
		$tipo   = (string)$row['tipo'];
		$cat    = (string)$row['categoria'];
		$entrou = round((float)$row['entrou'], 2);
		$saiu   = round((float)$row['saiu'], 2);

		if (!isset($zeros[$mes])) continue;   // MONTH() fora de 1..12 não existe, mas o laço não depende disso

		$entradas[$mes] = round($entradas[$mes] + $entrou, 2);
		$saidas[$mes]   = round($saidas[$mes] + $saiu, 2);

		// despesa com categoria que não existe mais no código não vira "outros" em
		// silêncio: vira linha própria, com o rótulo que está gravado
		$chave = ($tipo === 'despesa') ? 'despesa:' . $cat : $tipo;

		if ($tipo === 'despesa')
			$total_despesas[$mes] = round($total_despesas[$mes] + $saiu, 2);

		// Linha que este código não previu entra assim mesmo — nenhum lançamento some do
		// relatório por não ter sido antecipado aqui. Onde ela entra é que depende:
		//
		//   despesa de categoria APOSENTADA fica no bloco de DESPESAS. A lista de
		//   categorias é do código; a categoria fica gravada no banco. No dia em que
		//   alguém renomear ou remover uma das seis, as despesas antigas passam a ter
		//   categoria desconhecida — e mandá-las para 'outros' deixaria o valor delas
		//   dentro do total de despesas (somado logo acima) e fora das linhas que o
		//   compõem. Detalhe que não soma o próprio total é o defeito que faz um
		//   relatório de dinheiro perder a confiança de quem o lê.
		//
		//   tipo desconhecido — 'ajuste', quando chegar — vai para bloco próprio, para
		//   ficar visível que existe algo fora das linhas fixas.
		if (!isset($linhas[$chave]))
			$linhas[$chave] = array(
				'bloco'  => ($tipo === 'despesa') ? 'despesas' : 'outros',
				'chave'  => $chave,
				'rotulo' => ($tipo === 'despesa') ? ($cat !== '' ? $cat : 'sem categoria') : $chave,
				'lado'   => ($entrou > $saiu) ? 'entrou' : 'saiu',
				'meses'  => $zeros,
				'provisorio' => array());

		$valor = ($linhas[$chave]['lado'] === 'entrou') ? $entrou : $saiu;
		$linhas[$chave]['meses'][$mes] = round($linhas[$chave]['meses'][$mes] + $valor, 2);
		if (!empty($row['provisorio'])) $linhas[$chave]['provisorio'][$mes] = true;
	}

	// totais de linha e saldos, na ordem em que a tela lê
	foreach ($linhas as $k => $linha)
		$linhas[$k]['total'] = round(array_sum($linha['meses']), 2);

	$saldo_mes = array();
	$acumulado = array();
	$corrente  = $abertura;

	foreach ($meses as $m)
	{
		$saldo_mes[$m] = round($entradas[$m] - $saidas[$m], 2);
		$corrente      = round($corrente + $saldo_mes[$m], 2);
		$acumulado[$m] = $corrente;
	}

	return array(
		'ano'             => $ano,
		'meses'           => $meses,
		'saldo_anterior'  => $abertura,
		'linhas'          => array_values($linhas),
		'entradas'        => $entradas,
		'saidas'          => $saidas,
		'total_despesas'  => $total_despesas,
		'saldo_mes'       => $saldo_mes,
		'saldo_acumulado' => $acumulado,
	);
}


// ============================================================================
// RATEIO DAS DESPESAS DA REDE
//
// A Rede tem custos que nenhum núcleo paga sozinho — hospedagem, quem responde por
// pedidos, quem responde por finanças. Para medir se um núcleo se sustenta, uma parte
// desses custos é carimbada nele.
//
// RATEIO É ATRIBUIÇÃO, NÃO DÍVIDA. Ninguém transfere dinheiro por causa dele: é um
// custo apontado ao núcleo para o relatório de resultado poder dizer "este núcleo se
// paga" ou "não se paga". Por isso NÃO é lançamento — mora em `rateios`, tabela
// própria, e o saldo de caixa de núcleo nenhum se mexe. Foi decisão explícita: o caixa
// do núcleo tem de continuar significando "quanto dinheiro está comigo".
//
// A despesa da Rede em si É lançamento, porque ali dinheiro saiu de verdade.
// ============================================================================


// As áreas da Rede. NÃO são as categorias do núcleo — para aquelas, ver
// categorias_de_despesa(). As duas listas têm seis itens e nomes parecidos, e passar uma
// no lugar da outra não daria erro nenhum: a despesa apenas ficaria com uma categoria
// que a tela não sabe rotular.
//
// A categoria aqui não classifica a NATUREZA do gasto (pessoal, infraestrutura,
// serviço) — classifica a ÁREA a que ele pertence, que é como a planilha da Rede já
// organiza: "Resp pedidos" é Pedidos, "Resp financeiro" é Finanças. A pergunta que ela
// responde é "de quem é este custo?". Por isso são diferentes das do núcleo: hospedagem
// não é "passagens".
function categorias_de_despesa_da_rede()
{
	return array(
		'mutirao'   => 'Mutirão',
		'logistica' => 'Logística',
		'pedidos'   => 'Pedidos',
		'financas'  => 'Finanças',
		'sistemas'  => 'Sistemas',
		'admin'     => 'Administrativo',
	);
}


// A ORDEM DAS DESPESAS DA REDE, como fragmento de SQL: por área, na sequência que a
// caixa de seleção oferece, e depois pela descrição.
//
// Numa função porque duas telas ordenam a mesma coisa — a lista de despesas e o rateio
// aberto no equilíbrio do núcleo. Duas cópias divergiriam na primeira área nova, e aí as
// mesmas linhas apareceriam em ordens diferentes em telas que se conferem uma contra a
// outra.
//
// A ordem das áreas é a de categorias_de_despesa_da_rede(), e não a alfabética: é a mesma
// que a caixa de seleção oferece. Categoria gravada que saiu do código cai no FIM —
// FIELD() devolve 0 para quem não está na lista, e sem a primeira cláusula ela viria
// antes de todas. Linha órfã tem de ser visível, não discreta.
function ordem_por_area_e_descricao($col_categoria, $col_historico)
{
	$ordem = array();
	foreach (array_keys(categorias_de_despesa_da_rede()) as $ck) $ordem[] = prep_para_bd($ck);
	$lista = implode(', ', $ordem);

	return "FIELD($col_categoria, $lista) = 0, FIELD($col_categoria, $lista), $col_historico";
}


// Quanto cada núcleo pesa no rateio por entrega. Núcleo semanal entrega 4 vezes ao mês
// e pesa 4; quinzenal 2; mensal 1.
//
// A quota sai de DADO em dois níveis, e não de lista escrita aqui: o padrão vem do tipo
// (`nucleotipos.nuct_quota_rateio`) e a exceção vem do próprio núcleo
// (`nucleos.nuc_quota_rateio`). Quota 0 fica de fora — é como Logística e Mutirão, que
// são núcleos sentinela: existem, recebem entrega e não rateiam. Escrever esses dois no
// código faria o terceiro sentinela nascer sem ninguém lembrar de incluí-lo.
//
// CONTRATO: array nuc_id => quota, ou null quando a consulta não roda.
function quotas_de_rateio()
{
	$sql = "SELECT n.nuc_id, IFNULL(n.nuc_quota_rateio, t.nuct_quota_rateio) quota ";
	$sql.= "FROM nucleos n JOIN nucleotipos t ON t.nuct_id = n.nuc_nuct ";
	$sql.= "WHERE n.nuc_archive = 0 AND IFNULL(n.nuc_quota_rateio, t.nuct_quota_rateio) > 0 ";
	$sql.= "ORDER BY n.nuc_nome_curto";

	$res = executa_sql($sql);
	if (!$res) return null;

	$quotas = array();
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$quotas[(int)$row['nuc_id']] = (float)$row['quota'];

	return $quotas;
}


// A sugestão de rateio. É SUGESTÃO: quem lança confirma linha a linha e pode ajustar —
// foi decisão explícita, e é o que impede o rateio de virar um número que apareceu do
// nada na conta do núcleo.
//
// DUAS REGRAS, e a categoria não escolhe entre elas. Medido na planilha da Rede:
// `Logística` aparece nas duas listas — "retorno das embalagens" é custo fixo, "apoio
// logístico" escala com o número de entregas. Quem escolhe a regra é quem lança, olhando
// o item.
//
//   igual  divide pelo NÚMERO de núcleos; a quota não entra. Hospedagem custa o mesmo
//          tendo o núcleo uma ou quatro entregas por mês.
//   quota  proporcional às entregas: semanal paga 4x o que o mensal paga.
//   fundo  nenhum núcleo paga (Sem Rateio, 05/12/2026): a despesa fica inteira com a Rede e sai do fundo
//          de reserva, os 2 dos 5% da taxa que os núcleos separam. A divisão é vazia, sem consultar quotas.
//
// A SOBRA DE CENTAVOS FICA COM A REDE, por decisão registrada — e é por isso que aqui
// se TRUNCA em vez de arredondar. Arredondando, a soma atribuída poderia ultrapassar o
// que a Rede gastou, e algum núcleo seria cobrado por centavo que a divisão não
// produziu. Truncando, a soma nunca passa do total e a diferença sobra para quem pagou.
//
// CONTRATO: array nuc_id => valor · array() quando não há núcleo que rateie, ou na regra 'fundo' ·
// null quando a regra não existe, o valor não é positivo, ou a consulta não roda.
function sugere_rateio($valor, $regra)
{
	$valor = round((float)$valor, 2);
	if ($valor <= 0) return null;

	if ($regra === 'fundo') return array();   // nenhum núcleo paga: não depende das quotas

	$quotas = quotas_de_rateio();
	if ($quotas === null) return null;
	if (!count($quotas)) return array();

	// 1e-6 antes do truncamento: 2530 * 0.5 / 17 em ponto flutuante pode cair em
	// 74.40999999 em vez de 74.41, e truncar aí tiraria um centavo de quem não devia.
	$trunca = function ($x) { return floor($x * 100 + 1e-6) / 100; };

	$rateio = array();

	if ($regra === 'igual')
	{
		$n = count($quotas);
		foreach ($quotas as $nuc => $q) $rateio[$nuc] = $trunca($valor / $n);
		return $rateio;
	}

	if ($regra === 'quota')
	{
		$soma = array_sum($quotas);
		if ($soma <= 0) return array();
		foreach ($quotas as $nuc => $q) $rateio[$nuc] = $trunca($valor * $q / $soma);
		return $rateio;
	}

	return null;
}


// Lança uma despesa da Rede e grava, na mesma transação, a atribuição já confirmada.
//
// As duas coisas juntas de propósito: despesa gravada sem rateio ficaria invisível para
// os núcleos, e rateio gravado sem despesa seria custo sem origem — e é justamente a
// origem que o núcleo precisa ver para o rateio não parecer imposto.
//
// $rateio é array nuc_id => valor, JÁ CONFIRMADO por quem lança. Pode ser menor que a
// despesa (a sobra fica com a Rede) e pode ser array() (a Rede absorve tudo). O que não
// pode é somar MAIS do que a Rede gastou: isso criaria custo do nada, e o resultado do
// núcleo passaria a acusar prejuízo que ninguém teve.
//
// CONTRATO: tra_id, ou null quando não pôde virar lançamento.
function lanca_despesa_da_rede($dt, $categoria, $valor, $con_origem, $historico, $rateio,
                              $comprovante = null, $provisorio = false)
{
	$categorias = categorias_de_despesa_da_rede();
	$categoria  = (is_string($categoria) || is_int($categoria)) ? trim((string)$categoria) : '';
	if (!isset($categorias[$categoria])) return null;

	$valor = round((float)$valor, 2);
	if ($valor <= 0) return null;

	// A conta de origem é de onde o dinheiro saiu, e tem de ser da Rede: uma despesa da
	// Rede paga da conta de um cestante tiraria dele dinheiro que ele não gastou.
	if (!is_string($con_origem) && !is_int($con_origem)) return null;
	$destinos = contas_de_destino();
	if ($destinos === null)                return null;
	if (!isset($destinos[$con_origem]))    return null;
	if (tipo_de_conta($con_origem) !== 'rede') return null;

	$con_rede = conta_da_rede();
	if (!$con_rede) return null;

	if (!is_array($rateio)) return null;

	// Toda a conferência ANTES de escrever: recusa que já gravou metade deixaria
	// despesa sem rateio, que é pior do que recusa nenhuma.
	$quotas = quotas_de_rateio();
	if ($quotas === null) return null;

	$soma = 0.0;
	$limpo = array();
	foreach ($rateio as $nuc => $v)
	{
		if (!isset($quotas[(int)$nuc])) return null;   // inclusive sentinela e arquivado
		$v = round((float)$v, 2);
		if ($v < 0) return null;
		if ($v == 0) continue;                        // linha zerada não vira registro
		$soma += $v;
		$limpo[(int)$nuc] = $v;
	}
	if ($soma > $valor + 0.0001) return null;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	// A conta de origem entrega o dinheiro; a conta principal da Rede assume o custo.
	// É a mesma forma da despesa de núcleo, e por isso mesmo motivo: quem segurava o
	// dinheiro passa a segurar menos, e quem arca fica com o custo no saldo.
	// COMPROVANTE OPCIONAL, e opcional de verdade: a despesa costuma ser lançada quando
	// se monta o mês, e o extrato aparece depois. Exigir na criação faria a pessoa
	// inventar algo para o campo, ou adiar o lançamento — e lançamento adiado é o que
	// não acontece. Preenche-se depois, pela correção.
	$extras = array('categoria' => $categoria);
	$comprovante = (is_string($comprovante) || is_int($comprovante)) ? trim((string)$comprovante) : '';
	if ($comprovante !== '') $extras['comprovante'] = $comprovante;
	// valor que ainda poderá ser alterado (correção na avaliação)
	if ($provisorio) $extras['provisorio'] = true;

	$tra = lanca_transacao($dt, 'despesa_rede', $con_rede, $con_origem, $valor, $historico, $extras);

	if (!$tra)
	{
		if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
		return null;
	}

	foreach ($limpo as $nuc => $v)
	{
		$sql = "INSERT INTO rateios (rat_tra, rat_nuc, rat_valor) VALUES (";
		$sql.= prep_para_bd($tra) . ", " . prep_para_bd($nuc) . ", " . prep_para_bd($v) . ")";
		if (!executa_sql($sql))
		{
			if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
			return null;
		}
	}

	if ($nossa) { mysqli_commit($conn_link); $financeiro_em_transacao = false; }

	return $tra;
}


// A Rede paga um produtor, direto da conta dela.
//
// NÃO É DESPESA, e por isso não passa por lanca_despesa_da_rede(). Despesa da Rede é
// custo de manter a Rede de pé, e por isso se rateia entre os núcleos. Pagar produtor é
// quitar o que a Rede JÁ DEVE pelo produto que ele entregou — o custo daquele
// produto já foi para quem o recebeu, no débito do cestante. Rateando, cada núcleo
// seria cobrado de novo pelo mesmo produto, agora pela conta do produtor.
//
// Por isso não grava linha em `rateios`, e por isso o tipo continua sendo
// 'pagamento_produtor' — o mesmo do caixa do núcleo. O TIPO diz o que o dinheiro é; as
// CONTAS dizem quem o moveu. despesas_da_rede() filtra por tra_tipo = 'despesa_rede' e
// não o enxerga; rateios_do_nucleo() lê de `rateios` e também não; fluxo_de_caixa_mensal()
// e extrato_do_nucleo() são presos à conta do núcleo. Nada disto precisou mudar.
//
// A POSIÇÃO DO PRODUTOR pega o lançamento de graça: posicao_dos_produtores() soma o que
// caiu na conta dele sem olhar tipo nenhum, então pagamento da Rede e pagamento de núcleo
// abatem o mesmo saldo — que é como o dinheiro se comporta.
//
// AS PERNAS: produtor −X, conta de origem +X. Idênticas às do caixa do núcleo, trocando
// o caixa pela conta da Rede de onde saiu — quem segurava o dinheiro passa a segurar
// menos, e a conta do produtor registra o que ele recebeu.
//
// CONTRATO: tra_id, ou null quando não pôde virar lançamento. A recusa é silenciosa pelo
// mesmo motivo de lanca_movimento_nucleo(): quem sabe dizer o que faltou é a tela.
function lanca_pagamento_a_produtor_da_rede($dt, $con_produtor, $valor, $con_origem, $historico,
                                            $comprovante = null)
{
	$valor = round((float)$valor, 2);
	if ($valor <= 0) return null;

	// Array onde se espera escalar é TypeError dentro do isset() no PHP 8 — a tela
	// inteira cairia por causa de um `origem[]` no POST. Mesma guarda das irmãs.
	if (!is_string($con_origem)   && !is_int($con_origem))   return null;
	if (!is_string($con_produtor) && !is_int($con_produtor)) return null;

	$destinos = contas_de_destino();
	if ($destinos === null) return null;

	// As duas contas têm de estar na lista de destinos, e ser do tipo que se espera. A
	// origem da Rede pelo motivo de lanca_despesa_da_rede(): pagar produtor da conta de
	// um cestante tiraria dele dinheiro que ele não gastou.
	if (!isset($destinos[$con_origem]))   return null;
	if (!isset($destinos[$con_produtor])) return null;
	if (tipo_de_conta($con_origem)   !== 'rede')     return null;
	if (tipo_de_conta($con_produtor) !== 'produtor') return null;

	// a conta de passagem é para custo da Rede pago a quem NÃO é produtor; pagamento a
	// produtor feito por núcleo já tem caminho próprio, direto no caixa do núcleo
	$pas = conta_de_passagem();
	if ($pas === null || ($pas && (int)$con_origem === $pas)) return null;

	$historico = (is_string($historico) || is_int($historico)) ? trim((string)$historico) : '';
	if ($historico === '') $historico = 'pagamento a produtor';

	// COMPROVANTE, como no pagamento de cestante: link do extrato, ou o que baste para
	// achar a transferência depois. É o que transforma "consta que pagamos" em "aqui
	// está" — e quem cobra de novo por engano é justamente quem não achou o registro.
	// Opcional: pagamento em dinheiro não tem link, e exigir um faria inventar.
	$extras = array();
	$comprovante = (is_string($comprovante) || is_int($comprovante)) ? trim((string)$comprovante) : '';
	if ($comprovante !== '') $extras['comprovante'] = $comprovante;

	return lanca_transacao($dt, 'pagamento_produtor', $con_produtor, $con_origem, $valor,
		$historico, $extras);
}


// AS CONTAS QUE GUARDAM O DINHEIRO DA REDE: as do tipo 'rede', menos a de Resultado.
//
// A de Resultado é do mesmo tipo e não guarda dinheiro nenhum: acumula o que a Rede
// absorveu de custo e o que lhe devem (ver posicao_da_rede()). Transferir para ela, ou
// receber rendimento nela, poria dinheiro onde não há banco.
//
// CONTRATO: array con_id => nome, em ordem de nome; null quando a consulta não roda.
function contas_de_caixa_da_rede()
{
	$sql = "SELECT con_id, con_nome FROM contas ";
	$sql.= "WHERE con_tipo = 'rede' AND con_archive = 0 ";
	$sql.= "AND (con_chave IS NULL OR con_chave <> " . prep_para_bd(CONTA_CHAVE_REDE) . ") ";
	$sql.= "ORDER BY con_nome";

	$res = executa_sql($sql);
	if (!$res) return null;

	$contas = array();
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$contas[(int)$row['con_id']] = (string)$row['con_nome'];

	return $contas;
}


// Uma conta vinda da tela, conferida contra a lista de contas de caixa da Rede. Array onde
// se espera escalar é TypeError dentro do isset() no PHP 8, daí a guarda de tipo primeiro.
//
// CONTRATO: o con_id (int), ou null.
function conta_de_caixa_da_rede_valida($con_id, $contas)
{
	if (!is_string($con_id) && !is_int($con_id)) return null;
	if (!ctype_digit((string)$con_id) || (int)$con_id <= 0) return null;
	if (!is_array($contas) || !isset($contas[(int)$con_id])) return null;

	return (int)$con_id;
}


// O texto e o comprovante dos lançamentos das contas da Rede, normalizados num lugar só.
function texto_de_lancamento_da_rede($historico, $padrao)
{
	$historico = (is_string($historico) || is_int($historico)) ? trim((string)$historico) : '';
	if ($historico === '') $historico = $padrao;

	return mb_substr($historico, 0, 200, 'UTF-8');
}

function extras_de_lancamento_da_rede($comprovante)
{
	$comprovante = (is_string($comprovante) || is_int($comprovante)) ? trim((string)$comprovante) : '';

	return ($comprovante === '') ? array() : array('comprovante' => $comprovante);
}


// TRANSFERÊNCIA ENTRE AS CONTAS DA REDE: o dinheiro sai de uma e entra na outra.
//
// Não é despesa nem receita. O dinheiro da Rede continua o mesmo, só muda de banco, e por
// isso não passa pela conta de Resultado nem aparece em resultado_da_rede().
//
// AS PERNAS: destino −X (passa a segurar mais) e origem +X (segura menos), a forma de todo
// dinheiro que anda entre contas que seguram dinheiro.
//
// A DATA vai do corte até hoje, como a do pagamento: antes do corte mora a abertura.
//
// FINAL DEPOIS DE GRAVADA, por decisão da coordenação: transferência errada se desfaz com
// outra de volta, que deixa as duas no extrato.
//
// CONTRATO: tra_id, ou null quando não pôde virar lançamento.
function lanca_transferencia_da_rede($dt, $con_origem, $con_destino, $valor, $historico, $comprovante = null)
{
	if (!data_aceita_para_pagamento($dt)) return null;
	if (!is_numeric($valor)) return null;
	$valor = round((float)$valor, 2);
	if ($valor <= 0) return null;

	$contas = contas_de_caixa_da_rede();
	if ($contas === null) return null;

	$origem  = conta_de_caixa_da_rede_valida($con_origem, $contas);
	$destino = conta_de_caixa_da_rede_valida($con_destino, $contas);
	if ($origem === null || $destino === null || $origem === $destino) return null;

	return lanca_transacao($dt, 'transferencia_rede', $destino, $origem, $valor,
		texto_de_lancamento_da_rede($historico, 'transferência entre contas da Rede'),
		extras_de_lancamento_da_rede($comprovante));
}


// RECEITA DA PRÓPRIA REDE: rendimento, juros, o que entra numa conta da Rede sem vir de
// cestante, núcleo ou produtor.
//
// AS PERNAS: a conta que recebe fica com −X (segura mais) e a de Resultado com +X — o
// espelho da despesa da Rede, que tira da conta e põe o custo no Resultado.
//
// NÃO SE RATEIA: fica com a Rede, e aparece numa linha própria do resultado dela
// (resultado_da_rede(), 'receitas_rede').
//
// CONTRATO: tra_id, ou null quando não pôde virar lançamento.
function lanca_receita_da_rede($dt, $con_destino, $valor, $historico, $comprovante = null)
{
	if (!data_aceita_para_pagamento($dt)) return null;
	if (!is_numeric($valor)) return null;
	$valor = round((float)$valor, 2);
	if ($valor <= 0) return null;

	$contas = contas_de_caixa_da_rede();
	if ($contas === null) return null;

	$destino = conta_de_caixa_da_rede_valida($con_destino, $contas);
	if ($destino === null) return null;

	// rendimento não entra na conta de passagem: ela não é banco
	$pas = conta_de_passagem();
	if ($pas === null || ($pas && (int)$destino === $pas)) return null;

	$con_rede = conta_da_rede();
	if (!$con_rede) return null;

	return lanca_transacao($dt, 'receita_rede', $destino, $con_rede, $valor,
		texto_de_lancamento_da_rede($historico, 'rendimento'),
		extras_de_lancamento_da_rede($comprovante));
}


// DE ONDE VEIO, PARA ONDE FOI — a coluna "Veio de / foi para" do extrato de uma conta da Rede. O
// sentido vem do sinal e fica escrito na célula, para quem vê a tela pela primeira vez não ter de
// perguntar se é de ou para: o que entrou veio DE alguém, o que saiu foi PARA alguém. Na despesa a
// outra perna é o Resultado, e o que informa é a área; na receita, no ajuste e na abertura não há
// de quem.
//
// CONTRATO: array('sentido' => 'de' | 'para' | 'da área' | 'para a área' | '', 'nome' => string).
// Sem o que mostrar, os dois vêm ''; com valor zero, só o nome.
function outra_ponta_no_extrato_da_rede($tipo, $valor, $contraparte, $area)
{
	$vazio = array('sentido' => '', 'nome' => '');
	if (in_array($tipo, array('receita_rede', 'ajuste', 'abertura'), true)) return $vazio;

	$despesa = ($tipo === 'despesa_rede');
	$nome    = (string)($despesa ? $area : $contraparte);
	if ($nome === '') return $vazio;

	if ($valor > 0.005)       $sentido = $despesa ? 'da área' : 'de';
	else if ($valor < -0.005) $sentido = $despesa ? 'para a área' : 'para';
	else                      $sentido = '';
	return array('sentido' => $sentido, 'nome' => $nome);
}


// O EXTRATO DE UMA CONTA DE CAIXA DA REDE num período, com o saldo corrido.
//
// É o que se confere contra o banco no fim do mês: as contas são pessoais, e o saldo do
// banco menos o daqui tem de dar sempre a mesma diferença. Sem este extrato só havia o saldo
// de hoje, no Caixa da Rede, que já soma os meses seguintes.
//
// O SINAL É O DE QUEM FALA: entrada positiva, saída negativa, e o saldo é quanto a conta
// tem — o contrário do razão, onde conta que segura dinheiro fica negativa. É a mesma
// inversão de posicao_da_rede(), e os dois números batem.
//
// A OUTRA PONTA de cada linha vem pelo mesmo rótulo dos outros extratos.
//
// CONTRATO: array('saldo_inicial', 'linhas', 'saldo_final'), com datas 'Y-m-d' ($de
// inclusive, $ate exclusive); null quando a conta não é de caixa da Rede ou uma consulta
// não roda.
function extrato_da_conta_da_rede($con_id, $de, $ate)
{
	$contas = contas_de_caixa_da_rede();
	if ($contas === null) return null;

	$con = conta_de_caixa_da_rede_valida($con_id, $contas);
	if ($con === null) return null;
	if (!is_string($de)  || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $de))  return null;
	if (!is_string($ate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ate)) return null;

	$res = executa_sql("SELECT IFNULL(SUM(l.lan_valor),0) FROM lancamentos l "
	     . "JOIN transacoes t ON t.tra_id = l.lan_tra "
	     . "WHERE l.lan_con = " . prep_para_bd($con) . " AND t.tra_dt < " . prep_para_bd($de . " 00:00:00"));
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_NUM);
	if (!$row) return null;

	$inicial = round(-(float)$row[0], 2);
	$saldo   = $inicial;

	// A contraparte sai do JOIN com a OUTRA perna da mesma transação, como em
	// extrato_do_nucleo().
	$sql = "SELECT t.tra_id, t.tra_dt, t.tra_tipo, t.tra_historico, t.tra_comprovante, t.tra_favorecido, ";
	$sql.= "t.tra_dt_alteracao, ";   // correção na avaliação: o "corrigido em" da abertura
	$sql.= "t.tra_categoria, l.lan_valor, ";
	$sql.= "co.con_tipo contra_tipo, co.con_nome contra_nome, ";
	$sql.= "n.nuc_nome_curto, f.forn_nome_curto, u.usr_nome_curto ";
	$sql.= "FROM lancamentos l ";
	$sql.= "JOIN transacoes t   ON t.tra_id = l.lan_tra ";
	$sql.= "LEFT JOIN lancamentos l2 ON l2.lan_tra = t.tra_id AND l2.lan_con <> l.lan_con ";
	$sql.= "LEFT JOIN contas co ON co.con_id = l2.lan_con ";
	$sql.= "LEFT JOIN nucleos n ON n.nuc_id = co.con_nuc ";
	$sql.= "LEFT JOIN fornecedores f ON f.forn_id = co.con_forn ";
	$sql.= "LEFT JOIN usuarios u ON u.usr_id = co.con_usr ";
	$sql.= "WHERE l.lan_con = " . prep_para_bd($con) . " ";
	$sql.= "AND t.tra_dt >= " . prep_para_bd($de . " 00:00:00") . " ";
	$sql.= "AND t.tra_dt < "  . prep_para_bd($ate . " 00:00:00") . " ";
	$sql.= "ORDER BY t.tra_dt, t.tra_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$linhas = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$valor = round(-(float)$r['lan_valor'], 2);
		$saldo = round($saldo + $valor, 2);

		$linhas[] = array(
			'tra_id'      => (int)$r['tra_id'],
			'dt'          => (string)$r['tra_dt'],
			'tipo'        => (string)$r['tra_tipo'],
			'historico'   => (string)$r['tra_historico'],
			// quem recebeu, quando o lançamento guarda: o custo da Rede pago pelo núcleo guarda, e é
			// o que se confere com a despesa da Rede na hora de casar a conta de passagem
			'favorecido'  => trim((string)$r['tra_favorecido']),
			'comprovante' => trim((string)$r['tra_comprovante']),
			'editado_em'  => $r['tra_dt_alteracao'],
			'categoria'   => (string)$r['tra_categoria'],
			'contraparte' => rotulo_de_contraparte($r),
			'valor'       => $valor,
			'saldo'       => $saldo,
		);
	}

	return array('saldo_inicial' => $inicial, 'linhas' => $linhas, 'saldo_final' => $saldo);
}


// O que foi carimbado num núcleo no período, com a despesa que o originou.
//
// A origem vem junto porque é ela que faz o rateio ser lido como conta e não como
// imposto: o núcleo vê que aquela parcela é hospedagem mais papéis centrais, item por
// item, e não um número que apareceu.
//
// CONTRATO: array (vazio quando não houve rateio), ou null quando a consulta não roda.
function rateios_do_nucleo($nuc_id, $de, $ate)
{
	$con_rede_rat = conta_da_rede();
	if (!$con_rede_rat) return null;

	// O TOTAL DA DESPESA VEM JUNTO. Sem ele o núcleo vê o pedaço que lhe coube e não tem
	// como julgá-lo: "R$ 82,00 de hospedagem" não diz se é a conta inteira ou uma fatia,
	// e é a fatia que faz a conversa ser outra. Sai da perna de custo — a conta principal
	// da Rede —, que é o mesmo lugar de onde despesas_da_rede() lê o valor.
	$sql = "SELECT t.tra_id, t.tra_dt, t.tra_categoria, t.tra_historico, t.tra_provisorio, r.rat_valor, ";
	$sql.= "ABS(l.lan_valor) total ";
	$sql.= "FROM rateios r JOIN transacoes t ON t.tra_id = r.rat_tra ";
	$sql.= "LEFT JOIN lancamentos l ON l.lan_tra = t.tra_id AND l.lan_con = " . prep_para_bd($con_rede_rat) . " ";
	$sql.= "WHERE r.rat_nuc = " . prep_para_bd($nuc_id) . " ";
	$sql.= "AND t.tra_dt >= " . prep_para_bd($de) . " AND t.tra_dt < " . prep_para_bd($ate) . " ";
	// MESMA ORDEM da lista de despesas da Rede: as duas telas se conferem uma contra a
	// outra, e ordens diferentes fariam procurar linha a linha.
	$sql.= "ORDER BY " . ordem_por_area_e_descricao('t.tra_categoria', 't.tra_historico');
	$sql.= ", t.tra_dt, t.tra_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$categorias = categorias_de_despesa_da_rede();
	$linhas = array();

	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$cat = trim((string)$row['tra_categoria']);
		$linhas[] = array(
			'tra_id'    => (int)$row['tra_id'],
			'dt'        => $row['tra_dt'],
			'categoria' => $cat,
			'categoria_rotulo' => isset($categorias[$cat]) ? $categorias[$cat] : $cat,
			'historico' => (string)$row['tra_historico'],
			'valor'     => round((float)$row['rat_valor'], 2),
			// null quando a perna de custo não está lá — transação meia gravada. A tela
			// mostra travessão em vez de inventar um total.
			'total'     => ($row['total'] === null) ? null : round((float)$row['total'], 2),
			// valor que ainda poderá ser alterado (correção na avaliação)
			'provisorio' => !empty($row['tra_provisorio']),
		);
	}

	return $linhas;
}


// A parte do núcleo na taxa, somada pedido a pedido, por mês de entrega — a linha "taxa do
// núcleo" do equilíbrio e a "taxa dos núcleos" do resultado da Rede.
//
// POR PEDIDO, e não somando tudo e aplicando o percentual no fim: o débito do cestante
// arredonda por pedido (valores_da_taxa), e a soma do equilíbrio tem de ser a soma do que
// os cestantes devem. Os filtros são os mesmos da receita: pedido fechado, produto
// disponível, preço na janela da entrega. Só entram pedido de associado e chamada que
// aplica o acréscimo; o resto vale zero e não precisa vir.
//
// $nucs vazio devolve array() sem consultar — é o atalho de quem não tem histórico.
//
// CONTRATO: array(mes => valor), ou null quando a consulta não roda.
function soma_do_acrescimo_dos_nucleos($nucs, $de, $ate, $historico)
{
	if (count($nucs) === 0) return array();

	$lista = array();
	foreach ($nucs as $n) $lista[] = prep_para_bd((int)$n);

	$sql = "SELECT p.ped_id, p.ped_nuc, p.ped_usr_associado, MONTH(c.cha_dt_entrega) m, ";
	$sql.= "c.cha_taxa_percentual, c.cha_aplica_taxa_nucleo, c.cha_dt_min, ";
	$sql.= "SUM(pr.prod_valor_venda * pp.pedprod_entregue) venda ";
	$sql.= "FROM pedidos p ";
	$sql.= "JOIN pedidoprodutos pp  ON pp.pedprod_ped = p.ped_id ";
	$sql.= "JOIN chamadas c         ON c.cha_id = p.ped_cha ";
	$sql.= "JOIN chamadaprodutos cp ON cp.chaprod_cha = p.ped_cha AND cp.chaprod_prod = pp.pedprod_prod ";
	$sql.= "JOIN produtos pr        ON pr.prod_id = pp.pedprod_prod ";
	$sql.= "WHERE p.ped_nuc IN (" . implode(',', $lista) . ") AND p.ped_fechado = 1 ";
	$sql.= "AND p.ped_usr_associado <> '0' AND c.cha_aplica_taxa_nucleo = 1 ";
	$sql.= "AND cp.chaprod_disponibilidade <> '0' ";
	$sql.= "AND pr.prod_ini_validade <= c.cha_dt_entrega AND pr.prod_fim_validade >= c.cha_dt_entrega ";
	$sql.= "AND c.cha_dt_entrega >= " . prep_para_bd($de) . " AND c.cha_dt_entrega < " . prep_para_bd($ate) . " ";
	$sql.= "GROUP BY p.ped_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$por_mes = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$v = valores_da_taxa(round((float)$r['venda'], 2),
			taxas_do_pedido($r, $r['ped_nuc'], $r['ped_usr_associado'], $historico));
		$m = (int)$r['m'];
		$por_mes[$m] = round((isset($por_mes[$m]) ? $por_mes[$m] : 0.0) + $v['nucleo'], 2);
	}

	return $por_mes;
}


// Resultado mensal do núcleo — o "ponto de equilíbrio" da planilha. Responde a única
// pergunta que o caixa não responde: este núcleo se paga?
//
// RECEITA é o que o núcleo gera de próprio. NÃO é o que os cestantes pagam: quase tudo
// que eles pagam é do produtor e passa direto. Sobra o que a Rede cobra a mais —
//
//   associação          a anuidade, que entra como chamada de tipo Associação
//   taxa                o percentual da chamada sobre o pedido do associado
//   taxa do núcleo      o acréscimo que o próprio núcleo põe sobre a taxa da chamada
//                       (taxa_nucleo.inc.php) — receita dele, para fechar o equilíbrio
//   margem não assoc.   prod_valor_venda_margem menos a compra, para quem não é sócio
//   margem no produto   venda menos compra; quase sempre zero, porque a Rede repassa a custo
//
// Medido na base em 12 meses: associação e taxa sustentam o sistema; as duas margens
// de produto somam quase nada no ano inteiro.
//
// CUSTO tem duas metades: as despesas que o próprio núcleo lançou (motorista,
// passagens) e o RATEIO — a parte dos custos fixos da Rede carimbada nele.
//
// A conta é POR ENTREGA, não por pagamento: usa o que foi entregue no mês, e não o que
// foi recebido. Assim o resultado não oscila por causa de quem pagou atrasado, que é
// exatamente o que a aba de ponto de equilíbrio da planilha já faz.
//
// FUNDO DE RESERVA: dos 5% da taxa sobre pedidos de associados, 2 pontos ficam guardados para
// imprevistos da Rede (perda de produto, conserto, equipamento, obra no espaço do mutirão, inadimplência,
// cestas de Natal) e não pagam as despesas do mês; o equilíbrio é medido com os outros 3. A reserva
// nunca passa da taxa da própria chamada (LEAST), e não sai da associação, das margens, das outras
// receitas nem da taxa do núcleo, que fica inteira com o núcleo. Volta à parte em 'fundo_reserva',
// e 'resultado' = receita - fundo de reserva - custo.
//
// CONTRATO: array, ou null quando o núcleo não existe, o mês é inválido, ou a consulta
// não roda. Mês sem movimento devolve zeros — que é diferente de null.
if (!defined('FUNDO_RESERVA_PERCENTUAL')) define('FUNDO_RESERVA_PERCENTUAL', 0.02);
function resultado_do_nucleo($nuc_id, $ano, $mes)
{
	$ano = (int)$ano;
	$mes = (int)$mes;
	if ($mes < 1 || $mes > 12)      return null;
	if ($ano < 2000 || $ano > 2200) return null;

	$res = executa_sql("SELECT nuc_id FROM nucleos WHERE nuc_id = " . prep_para_bd($nuc_id));
	if (!$res) return null;
	if (!mysqli_fetch_array($res, MYSQLI_ASSOC)) return null;

	$de  = sprintf('%04d-%02d-01 00:00:00', $ano, $mes);
	$ate = ($mes == 12) ? sprintf('%04d-01-01 00:00:00', $ano + 1)
	                    : sprintf('%04d-%02d-01 00:00:00', $ano, $mes + 1);

	// ---- receita, da mesma varredura de pedidos que o débito derivado usa ----
	$sql = "SELECT ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome LIKE 'Associa%' ";
	$sql.= "     THEN pr.prod_valor_venda * pp.pedprod_entregue ELSE 0 END) associacao, ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome NOT LIKE 'Associa%' AND p.ped_usr_associado <> '0' ";
	$sql.= "     THEN pr.prod_valor_venda * pp.pedprod_entregue * c.cha_taxa_percentual ELSE 0 END) taxa, ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome NOT LIKE 'Associa%' AND p.ped_usr_associado <> '0' ";
	$sql.= "     THEN pr.prod_valor_venda * pp.pedprod_entregue * LEAST(c.cha_taxa_percentual, "
	     . sprintf('%.4F', FUNDO_RESERVA_PERCENTUAL) . ") ELSE 0 END) fundo_reserva, ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome NOT LIKE 'Associa%' AND p.ped_usr_associado = '0' ";
	$sql.= "     THEN (pr.prod_valor_venda_margem - pr.prod_valor_compra) * pp.pedprod_entregue ELSE 0 END) margem_nao_assoc, ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome NOT LIKE 'Associa%' AND p.ped_usr_associado <> '0' ";
	$sql.= "     THEN (pr.prod_valor_venda - pr.prod_valor_compra) * pp.pedprod_entregue ELSE 0 END) margem_produto ";
	$sql.= "FROM pedidos p ";
	$sql.= "JOIN pedidoprodutos pp  ON pp.pedprod_ped = p.ped_id ";
	$sql.= "JOIN chamadas c         ON c.cha_id = p.ped_cha ";
	$sql.= "JOIN produtotipos pt    ON pt.prodt_id = c.cha_prodt ";
	$sql.= "JOIN chamadaprodutos cp ON cp.chaprod_cha = p.ped_cha AND cp.chaprod_prod = pp.pedprod_prod ";
	$sql.= "JOIN produtos pr        ON pr.prod_id = pp.pedprod_prod ";
	// O recorte é ped_nuc, e NÃO usr_nuc: quem troca de núcleo deixa os pedidos antigos
	// no núcleo antigo, e a receita daquela entrega é de quem a fez. Medido: juntar pelo
	// núcleo atual dá números absurdos — um núcleo apareceu com 95% de quebra.
	$sql.= "WHERE p.ped_nuc = " . prep_para_bd($nuc_id) . " AND p.ped_fechado = 1 ";
	$sql.= "AND cp.chaprod_disponibilidade <> '0' ";
	$sql.= "AND pr.prod_ini_validade <= c.cha_dt_entrega AND pr.prod_fim_validade >= c.cha_dt_entrega ";
	$sql.= "AND c.cha_dt_entrega >= " . prep_para_bd($de) . " AND c.cha_dt_entrega < " . prep_para_bd($ate);

	$res = executa_sql($sql);
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);

	$v = function ($x) { return ($x === null) ? 0.0 : round((float)$x, 2); };

	// ---- o acréscimo do núcleo: receita DELE, que a taxa da Rede não inclui ----
	// Sem histórico para este núcleo a consulta nem roda: é o caso de quase todos, e o
	// equilíbrio de hoje não fica mais lento por causa de quem não usa o acréscimo.
	$historico = historico_de_taxas_dos_nucleos();
	if ($historico === null) return null;
	$acrescimo = isset($historico[(int)$nuc_id])
	           ? soma_do_acrescimo_dos_nucleos(array((int)$nuc_id), $de, $ate, $historico)
	           : array();
	if ($acrescimo === null) return null;

	$receita = array(
		'associacao'           => $v($row ? $row['associacao'] : null),
		'taxa'                 => $v($row ? $row['taxa'] : null),
		'taxa_nucleo'          => round(array_sum($acrescimo), 2),
		'margem_nao_associado' => $v($row ? $row['margem_nao_assoc'] : null),
		'margem_produto'       => $v($row ? $row['margem_produto'] : null),
		// doação, rendimento de conta: receita do PRÓPRIO núcleo, por decisão do time.
		// Preenchida logo abaixo, junto das despesas, porque sai da mesma varredura do
		// caixa — e a chave nasce aqui para a ordem das linhas na tela ser esta.
		'outras'               => 0.0,
	);
	// fora da receita de propósito: a tela soma as linhas de receita, e a reserva não é uma delas
	$fundo_reserva = $v($row ? $row['fundo_reserva'] : null);

	// ---- o que o próprio núcleo lançou no caixa: despesas e outras receitas ----
	$proprias    = array();
	$provisorias = array();   // as categorias com valor que ainda poderá ser alterado
	$con = conta_do_nucleo($nuc_id);

	if ($con)
	{
		// Na conta-caixa a perna da despesa é POSITIVA — o núcleo deixou de segurar
		// aquele dinheiro — e a da receita é NEGATIVA, porque entrou. Aqui as duas viram
		// número positivo: custo e receita, que é o que as palavras querem dizer.
		$sql = "SELECT t.tra_tipo tipo, IFNULL(t.tra_categoria,'') cat, SUM(l.lan_valor) v, MAX(t.tra_provisorio) prov ";
		$sql.= "FROM lancamentos l JOIN transacoes t ON t.tra_id = l.lan_tra ";
		$sql.= "WHERE l.lan_con = " . prep_para_bd($con) . " AND t.tra_tipo IN ('despesa','receita') ";
		$sql.= "AND t.tra_dt >= " . prep_para_bd($de) . " AND t.tra_dt < " . prep_para_bd($ate) . " ";
		$sql.= "GROUP BY tipo, cat";

		$res = executa_sql($sql);
		if (!$res) return null;

		while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		{
			if ((string)$r['tipo'] === 'receita')
				$receita['outras'] = round($receita['outras'] - (float)$r['v'], 2);
			else
			{
				$proprias[(string)$r['cat']] = round((float)$r['v'], 2);
				if (!empty($r['prov'])) $provisorias[(string)$r['cat']] = true;
			}
		}
	}

	$receita['total'] = round(array_sum($receita), 2);

	// ---- rateio: a parte dos custos da Rede carimbada neste núcleo ----
	$rateio = rateios_do_nucleo($nuc_id, $de, $ate);
	if ($rateio === null) return null;

	$total_rateio = 0.0;
	foreach ($rateio as $l) $total_rateio = round($total_rateio + $l['valor'], 2);

	$total_proprias = round(array_sum($proprias), 2);
	$custo_total    = round($total_proprias + $total_rateio, 2);
	$resultado      = round($receita['total'] - $fundo_reserva - $custo_total, 2);

	// Estado, e não só o número: `if ($resultado > 0)` numa tela trataria null como
	// deficitário, e null aqui não acontece — mas o estado deixa a tela dizer a palavra
	// sem refazer a comparação, que é onde os três casos costumam virar dois.
	$situacao = ($resultado < -0.005) ? 'deficitario'
	          : (($resultado > 0.005) ? 'superavitario' : 'equilibrio');

	return array(
		'ano' => $ano, 'mes' => $mes,
		'receita' => $receita,
		'fundo_reserva' => $fundo_reserva,
		'custo'   => array(
			'proprias'       => $proprias,
			'provisorias'    => $provisorias,
			'total_proprias' => $total_proprias,
			'rateio'         => $rateio,
			'total_rateio'   => $total_rateio,
			'total'          => $custo_total,
		),
		'resultado' => $resultado,
		'situacao'  => $situacao,
	);
}


// As despesas da Rede de um período, com quanto de cada uma já foi carimbado nos
// núcleos. A diferença entre o valor e o rateado é o que a Rede absorveu — e ela
// aparece na tela de propósito: rateio silenciosamente incompleto viraria custo que
// ninguém vê e resultado de núcleo bom demais.
//
// CONTRATO: array (vazio quando não houve despesa), ou null quando a consulta não roda.
function despesas_da_rede($de, $ate)
{
	// O valor da despesa é lido da perna da CONTA PRINCIPAL da Rede — a que carrega o
	// custo —, e a junção é por conta e não por sinal.
	//
	// Por sinal funcionaria hoje: lanca_transacao (:50) é o único a escrever em
	// `lancamentos`, e sempre escreve duas pernas, uma negativa e uma positiva. Mas o
	// schema aceita três, e uma transação de três pernas somando zero pode ter DUAS
	// negativas — aí a junção duplicaria a linha e o valor sairia errado. Este número é
	// o TETO de todo rateio (redefine_rateio confere a soma contra ele), então um valor
	// errado aqui deixaria carimbar nos núcleos mais do que a Rede gastou.
	$con_rede = conta_da_rede();
	if (!$con_rede) return null;

	$sql = "SELECT t.tra_id, t.tra_dt, t.tra_categoria, t.tra_historico, t.tra_comprovante, ";
	$sql.= "t.tra_provisorio, t.tra_dt_alteracao, ";   // correção na avaliação: a marca e o "corrigido em"
	$sql.= "ABS(l.lan_valor) valor, ";
	$sql.= "(SELECT IFNULL(SUM(r.rat_valor),0) FROM rateios r WHERE r.rat_tra = t.tra_id) rateado, ";
	// DE ONDE O DINHEIRO SAIU: é a outra perna, a que não é a conta principal da Rede.
	// Quem repete o mês anterior precisa dela — a mesma despesa costuma sair sempre da
	// mesma conta, e reescolher doze vezes é convite a errar numa.
	$sql.= "(SELECT l2.lan_con FROM lancamentos l2 WHERE l2.lan_tra = t.tra_id ";
	$sql.= "  AND l2.lan_con <> " . prep_para_bd($con_rede) . " LIMIT 1) origem, ";
	// e o NOME dessa conta, para a coluna "Conta que pagou" da tela. Vem do cadastro: quem
	// pagou escrito na descrição aparecia no equilíbrio de todos os núcleos.
	$sql.= "(SELECT c2.con_nome FROM lancamentos l2 JOIN contas c2 ON c2.con_id = l2.lan_con ";
	$sql.= "  WHERE l2.lan_tra = t.tra_id AND l2.lan_con <> " . prep_para_bd($con_rede) . " LIMIT 1) origem_nome ";
	$sql.= "FROM transacoes t ";
	$sql.= "JOIN lancamentos l ON l.lan_tra = t.tra_id AND l.lan_con = " . prep_para_bd($con_rede) . " ";
	$sql.= "WHERE t.tra_tipo = 'despesa_rede' ";
	$sql.= "AND t.tra_dt >= " . prep_para_bd($de) . " AND t.tra_dt < " . prep_para_bd($ate) . " ";

	// POR ÁREA, DEPOIS POR DESCRIÇÃO. A lista é conferida contra a planilha da Rede, que
	// agrupa por área — e por data as mesmas catorze linhas apareciam embaralhadas todo
	// mês, obrigando a procurar cada uma. Dentro da área, a descrição põe lado a lado a
	// mesma despesa de meses diferentes quando se olha um período maior.
	//
	// A ordem das áreas é a que categorias_de_despesa_da_rede() define, e não a
	// alfabética: é a mesma que a caixa de seleção oferece, e duas ordens diferentes para
	// a mesma lista fazem quem confere perder o lugar. Categoria gravada que saiu do
	// código cai no fim, em vez de sumir no meio.
	//
	// A TELA de Despesas da Rede mostra a lista do mês por data, a mais recente primeiro, como
	// o extrato do Caixa do núcleo (despesas_mais_recentes_primeiro(), pedido de 02/12/2026).
	// Esta ordem continua valendo dentro de cada dia, e inteira no quadro "Repetir", que se
	// confere contra a planilha.
	$sql.= "ORDER BY " . ordem_por_area_e_descricao('t.tra_categoria', 't.tra_historico');
	$sql.= ", t.tra_dt, t.tra_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$categorias = categorias_de_despesa_da_rede();
	$linhas = array();

	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$cat     = trim((string)$row['tra_categoria']);
		$valor   = round((float)$row['valor'], 2);
		$rateado = round((float)$row['rateado'], 2);

		$linhas[] = array(
			'tra_id'    => (int)$row['tra_id'],
			'dt'        => $row['tra_dt'],
			'categoria' => $cat,
			'categoria_rotulo' => isset($categorias[$cat]) ? $categorias[$cat] : $cat,
			'historico' => (string)$row['tra_historico'],
			'comprovante' => (string)$row['tra_comprovante'],
			'provisorio'  => !empty($row['tra_provisorio']),
			'editado_em'  => $row['tra_dt_alteracao'],
			// null quando a outra perna não existe — transação de três pernas, ou meia
			// gravada. A tela cai no primeiro destino em vez de mostrar campo vazio.
			'origem'    => ($row['origem'] === null) ? null : (int)$row['origem'],
			'origem_nome' => (string)$row['origem_nome'],
			'valor'     => $valor,
			'rateado'   => $rateado,
			// o que a Rede absorveu: sobra de centavos, ou parte que ninguém carimbou
			'sobra'     => round($valor - $rateado, 2),
		);
	}

	return $linhas;
}

// A DESPESA PAGA PELO FUNDO DE RESERVA (Sem Rateio, 05/12/2026): nenhum núcleo com parte — o rateado
// da despesa inteira é zero, e não "este núcleo não paga". É o critério único das três telas: a lista
// do mês em Despesas da Rede (sem o vermelho), a tabela do Equilíbrio e o que o fundo pagou no ano, no
// Caixa da Rede. Uma despesa dividida à mão só para outro núcleo não é do fundo.
//
// CONTRATO: bool; recebe uma linha de despesas_da_rede().
function despesa_paga_pelo_fundo($d)
{
	return is_array($d) && isset($d['rateado']) && abs((float)$d['rateado']) < 0.005;
}

// AS DESPESAS DO MÊS PAGAS PELO FUNDO DE RESERVA, para a tabela própria do Equilíbrio do núcleo: as
// mesmas linhas de despesas_da_rede(), na ordem dela (área e descrição), só as que nenhum núcleo paga; a
// tela as reordena com despesas_mais_recentes_primeiro(), como "De onde vem o rateio". O mês vai do dia 1
// ao dia 1 seguinte, como em resultado_do_nucleo().
//
// CONTRATO: array (vazio quando o mês não tem nenhuma), ou null quando o mês ou o ano não valem, ou a
// consulta não roda — lista que não carregou não pode parecer "o fundo não pagou nada".
function despesas_pagas_pelo_fundo($ano, $mes)
{
	foreach (array($ano, $mes) as $x)
		if (!is_int($x) && !(is_string($x) && ctype_digit($x))) return null;
	$ano = (int)$ano; $mes = (int)$mes;
	if ($ano < 1000 || $ano > 9999 || $mes < 1 || $mes > 12) return null;

	$de  = sprintf('%04d-%02d-01 00:00:00', $ano, $mes);
	$ate = ($mes == 12) ? sprintf('%04d-01-01 00:00:00', $ano + 1)
	                    : sprintf('%04d-%02d-01 00:00:00', $ano, $mes + 1);

	$lista = despesas_da_rede($de, $ate);
	if ($lista === null) return null;
	return array_values(array_filter($lista, 'despesa_paga_pelo_fundo'));
}

// A LISTA DO MÊS NA TELA DE DESPESAS DA REDE, MAIS RECENTE PRIMEIRO, como o extrato do Caixa do
// núcleo (pedido da equipe em 02/12/2026). Recebe a lista de despesas_da_rede(), que vem por área
// e descrição, e a reordena pelo DIA, do mais recente para o mais antigo. As do mesmo dia ficam na
// ordem em que chegaram, por área: o lote do "repetir", todo num dia só, continua como na planilha
// da Rede. Conta só o dia, para uma hora gravada junto não passar uma despesa na frente das outras
// do mesmo dia; e o desempate pela posição de chegada é explícito, sem depender de a ordenação do
// PHP ser estável. null (consulta que não rodou) volta null.
// As duas tabelas do Equilíbrio passam pela mesma função desde 05/12/2026 — o rateio aberto, com as
// linhas de rateios_do_nucleo(), e as pagas pelo fundo de reserva, com as de despesas_pagas_pelo_fundo(),
// as duas na mesma ordem por área e descrição: são as mesmas despesas, e as telas se conferem uma contra
// a outra. Basta que cada linha tenha a data, em 'dt'.
function despesas_mais_recentes_primeiro($despesas)
{
	if (!is_array($despesas) || count($despesas) < 2) return $despesas;
	$lista = array_values($despesas);
	$dias = array(); $chegada = array();
	foreach ($lista as $i => $d) { $dias[] = substr((string)$d['dt'], 0, 10); $chegada[] = $i; }
	array_multisort($dias, SORT_DESC, SORT_STRING, $chegada, SORT_ASC, SORT_NUMERIC, $lista);
	return $lista;
}


// O rateio de uma despesa já lançada, como nuc_id => valor.
function rateio_da_despesa($tra_id)
{
	$res = executa_sql("SELECT rat_nuc, rat_valor FROM rateios WHERE rat_tra = " . prep_para_bd($tra_id));
	if (!$res) return null;

	$r = array();
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$r[(int)$row['rat_nuc']] = round((float)$row['rat_valor'], 2);

	return $r;
}


// O RATEIO GRAVADO, LEVADO AO VALOR NOVO — o padrão da correção de despesa da Rede ("manter a
// divisão gravada"). Refazer pelas quotas de hoje mudaria o Equilíbrio daquele mês de todos os
// núcleos por causa de uma correção de valor, ou até de um comprovante; escalar preserva a decisão
// tomada naquele mês, inclusive a divisão feita à mão.
//
//   mesmo valor   o rateio gravado, intacto
//   valor novo    cada parcela × novo/antigo, em 2 casas; o centavo que sobrar do arredondamento
//                 vai para a maior parcela, para a soma escalada fechar exata
//
// O valor antigo é o da perna do custo (a conta principal da Rede), de onde despesas_da_rede() lê.
//
// CONTRATO: array nuc_id => valor (vazio quando a despesa não foi rateada), ou null quando a
// despesa não existe, o valor novo não é positivo, ou uma consulta não roda.
function rateio_escalado($tra_id, $valor_novo)
{
	if (!is_string($tra_id) && !is_int($tra_id)) return null;
	if (!ctype_digit((string)$tra_id) || (int)$tra_id <= 0) return null;
	$valor_novo = round((float)$valor_novo, 2);
	if ($valor_novo <= 0) return null;

	$con_rede = conta_da_rede();
	if (!$con_rede) return null;

	$res = executa_sql("SELECT ABS(lan_valor) FROM lancamentos WHERE lan_tra = " . prep_para_bd((int)$tra_id)
	                   . " AND lan_con = " . prep_para_bd($con_rede));
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_NUM);
	if (!$row) return null;
	$antigo = round((float)$row[0], 2);
	if ($antigo <= 0) return null;

	$gravado = rateio_da_despesa((int)$tra_id);
	if ($gravado === null) return null;
	if (!$gravado || abs($antigo - $valor_novo) < 0.005) return $gravado;

	$fator = $valor_novo / $antigo;
	$novo  = array();
	foreach ($gravado as $nuc => $v) $novo[$nuc] = round($v * $fator, 2);

	$alvo = round(array_sum($gravado) * $fator, 2);
	$dif  = round($alvo - array_sum($novo), 2);
	if (abs($dif) >= 0.005)
	{
		arsort($gravado);
		$maior = key($gravado);
		$novo[$maior] = round($novo[$maior] + $dif, 2);
	}

	return $novo;
}


// Qual regra de rateio produziu esta atribuição.
//
// A REGRA NÃO FICA GRAVADA — só o resultado dela. Guardá-la exigiria uma coluna nova, e
// não é preciso: sugere_rateio() é determinística, então basta perguntar a ela o que cada
// regra daria para este valor e ver qual bate com o que está gravado.
//
// DEVOLVE '' QUANDO NÃO DÁ PARA SABER, e isso não é falha: acontece quando alguém
// ajustou o rateio à mão ou quando as quotas mudaram desde o lançamento. Nesses casos a
// regra de fato se perdeu, e chutar uma faria a tela afirmar uma escolha que ninguém fez
// — o mesmo defeito da área que vinha pré-selecionada só por ser a primeira da lista.
//
// A DIVISÃO VAZIA É A REGRA DO FUNDO (Sem Rateio, 05/12/2026): nenhum núcleo com parte só
// vem dela, porque o lançamento grava a despesa e o rateio juntos — não sobra despesa
// "esquecida" sem rateio. Já null é a leitura que FALHOU, e continua '': chutar 'fundo'
// ali faria o repetir lançar contra o fundo de reserva uma despesa que era rateada.
//
// Quando as duas regras dão o mesmo resultado — todos os núcleos com a mesma quota — a
// primeira ganha. As duas estariam certas, e a diferença não existe.
function regra_do_rateio($valor, $rateio)
{
	if (!is_array($rateio)) return '';
	if (!count($rateio)) return 'fundo';

	foreach (array('igual', 'quota') as $regra)
	{
		$esperado = sugere_rateio($valor, $regra);
		if (!is_array($esperado)) continue;

		$bate = true;
		foreach ($esperado as $nuc => $v)
		{
			$gravado = isset($rateio[$nuc]) ? (float)$rateio[$nuc] : 0.0;
			if (abs($gravado - (float)$v) > 0.005) { $bate = false; break; }
		}
		// atribuição que carrega núcleo fora da sugestão não veio da sugestão
		if ($bate && count($rateio) === count(array_filter($esperado, function ($v) { return $v > 0; })))
			return $regra;
	}

	return '';
}


// Até quando uma despesa da Rede ainda pode ser corrigida no lugar.
//
// DO PRIMEIRO DIA DO MÊS ANTERIOR EM DIANTE. A janela existe porque as duas situações
// são diferentes de verdade: despesa deste mês ou do passado ainda está sendo trabalhada,
// e um erro de digitação nela se conserta digitando de novo. Despesa velha já entrou em
// resultado que o núcleo leu, e reescrevê-la mudaria em silêncio um número sobre o qual
// alguém já conversou — ali o certo é lançar um ajuste, que aparece.
//
// Dois meses, e não trinta dias: quem fecha o mês trabalha nos primeiros dias do
// seguinte, e uma janela de trinta dias fecharia a porta no dia 1º, justamente quando a
// pessoa senta para conferir o mês que acabou.
//
// CORREÇÃO NA AVALIAÇÃO: até o fim do prazo (correcao_livre), qualquer despesa desde o corte se
// corrige — a avaliação reconstrói setembro a novembro, e uma despesa de setembro lançada hoje
// nasceria fora da janela de dois meses. Depois do prazo, volta a janela de sempre.
//
// $hoje é injetável para os testes; a janela de dois meses conta a partir dele.
function despesa_da_rede_editavel($tra_dt, $hoje = null)
{
	$t = strtotime((string)$tra_dt);
	if ($t === false) return false;

	$base = ($hoje === null) ? time() : strtotime((string)$hoje);
	if ($base === false) return false;

	if (date('Y-m', $t) >= date('Y-m', strtotime('first day of last month', $base))) return true;

	return correcao_livre($hoje) && date('Y-m-d H:i:s', $t) >= DATA_CORTE_FINANCEIRO;
}


// O PRAZO DE EDIÇÃO DA DESPESA DO NÚCLEO é o mesmo da Rede (decisão de 09/12/2026): o mês atual e o anterior, para sempre, e até
// o fim da correção livre qualquer despesa desde o corte. Uma regra só: esta devolve a da Rede. $tra_dt é a data GRAVADA.
function despesa_do_nucleo_editavel($tra_dt, $hoje = null)
{
	return despesa_da_rede_editavel($tra_dt, $hoje);
}


// O "corrigir" de uma linha de despesa no Caixa do Núcleo: quem lança naquele caixa, e a despesa no prazo de edição. É o que
// a tela pergunta por linha; edita_despesa_do_nucleo() confere o mesmo, de novo, no POST.
function pode_corrigir_despesa_do_nucleo($nuc_id, $tra_dt, $hoje = null)
{
	return pode_lancar_no_caixa($nuc_id) && despesa_do_nucleo_editavel($tra_dt, $hoje);
}


// Corrige uma despesa da Rede no lugar: valor, data, área, conta de origem, descrição, e
// o rateio junto.
//
// POR QUE ESTA REESCREVE O QUE redefine_rateio() NÃO REESCREVE. A regra do módulo é que
// dinheiro lançado não se reescreve, e ela continua valendo para o passado — é o que a
// janela de despesa_da_rede_editavel() protege. Dentro da janela a despesa ainda está
// sendo montada, e obrigar um lançamento de ajuste para consertar um zero a mais
// produziria duas linhas onde houve um erro de digitação, mais um rateio de ajuste
// negativo para cada núcleo. O remédio seria pior.
//
// O RATEIO É REFEITO JUNTO, e tem de ser: ele é uma fração do valor, e deixar o antigo
// depois de mudar o valor daria uma despesa cujo rateio não fecha com ela — que é
// exatamente o estado que a coluna "fica com a Rede" existe para denunciar.
//
// CARIMBA QUEM ALTEROU, como edita_descricao_transacao(): sem isso a linha continuaria
// dizendo que foi registrada por quem a criou, com o valor de outra pessoa.
//
// CONTRATO: true, ou false quando não pôde — fora da janela, transação que não é despesa
// da Rede, valor não positivo, conta de origem inválida, rateio maior que o valor.
function edita_despesa_da_rede($tra_id, $dt, $categoria, $valor, $con_origem, $historico, $rateio,
                              $comprovante = null, $provisorio = false, $hoje = null)
{
	if (!is_numeric($tra_id) || (int)$tra_id <= 0) return false;
	$tra_id = (int)$tra_id;

	$categorias = categorias_de_despesa_da_rede();
	$categoria  = (is_string($categoria) || is_int($categoria)) ? trim((string)$categoria) : '';
	if (!isset($categorias[$categoria])) return false;

	$valor = round((float)$valor, 2);
	if ($valor <= 0) return false;

	if (!is_string($con_origem) && !is_int($con_origem)) return false;
	$destinos = contas_de_destino();
	if ($destinos === null)             return false;
	if (!isset($destinos[$con_origem])) return false;
	if (tipo_de_conta($con_origem) !== 'rede') return false;

	$con_rede = conta_da_rede();
	if (!$con_rede) return false;
	if ((int)$con_rede === (int)$con_origem) return false;

	if (!is_array($rateio)) return false;

	// A DESPESA TEM DE SER O QUE SE DIZ QUE É, e estar na janela. Os dois conferidos no
	// banco, e não no que a tela mandou: a tela esconde o botão, o POST não.
	$res = executa_sql("SELECT tra_dt, tra_tipo FROM transacoes WHERE tra_id = " . prep_para_bd($tra_id));
	if (!$res) return false;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$row) return false;
	if ((string)$row['tra_tipo'] !== 'despesa_rede') return false;
	if (!despesa_da_rede_editavel($row['tra_dt'], $hoje)) return false;

	// EXATAMENTE DUAS PERNAS. O invariante do módulo é esse, e reescrever pelo valor uma
	// transação com três deixaria as outras intactas e a soma fora de zero.
	$res = executa_sql("SELECT COUNT(*) n FROM lancamentos WHERE lan_tra = " . prep_para_bd($tra_id));
	if (!$res) return false;
	$rw = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$rw || (int)$rw['n'] !== 2) return false;

	// Toda a conferência do rateio ANTES de escrever, como em lanca_despesa_da_rede().
	$quotas = quotas_de_rateio();
	if ($quotas === null) return false;

	// O NÚCLEO QUE JÁ ESTAVA NO RATEIO GRAVADO continua aceito, mesmo fora das quotas de hoje
	// (arquivado, ou com a quota zerada depois): manter a divisão daquele mês é o padrão da
	// correção, e recusá-la por uma mudança posterior travaria justamente a despesa antiga.
	$gravado = rateio_da_despesa($tra_id);
	if ($gravado === null) return false;

	$soma = 0.0; $limpo = array();
	foreach ($rateio as $nuc => $v)
	{
		if (!isset($quotas[(int)$nuc]) && !isset($gravado[(int)$nuc])) return false;
		$v = round((float)$v, 2);
		if ($v < 0) return false;
		if ($v == 0) continue;
		$soma += $v;
		$limpo[(int)$nuc] = $v;
	}
	if ($soma > $valor + 0.0001) return false;

	// o antes, para o histórico (correção na avaliação)
	$retrato = retrato_da_transacao($tra_id);
	if ($retrato === null) return false;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	$usr = isset($_SESSION['usr.id']) ? prep_para_bd($_SESSION['usr.id']) : "0";

	$falhou = !grava_historico($tra_id, 'corrigido', $retrato);

	// O comprovante costuma chegar DEPOIS da despesa, e é por aqui que ele entra. Vazio
	// grava NULL, e não string vazia: "ainda não veio" e "veio em branco" seriam a mesma
	// coisa na tela, mas só a primeira é verdade.
	$mantem_comprovante = ($comprovante === null);
	$comprovante = (is_string($comprovante) || is_int($comprovante)) ? trim((string)$comprovante) : '';

	// O COMPROVANTE NÃO É TOCADO (09/12/2026) quando a correção não o traz (null: o campo não veio, porque o formulário
	// mostrava a marca do anexado) ou quando a cópia anexada ainda espera a noite. Fica fora do SET, e não regravado com o
	// valor lido antes: assim um formulário aberto antes da passada e salvo depois dela não apaga o link que a noite pôs.
	// Vazio ('') continua apagando. Consulta que não roda segue como se não esperasse — a volta do link anota o conflito,
	// que vira aviso de atraso (lancamentos_com_comprovante_esperando()).
	$esperando = lancamentos_com_comprovante_esperando(array($tra_id));
	if (is_array($esperando) && isset($esperando[$tra_id])) $mantem_comprovante = true;

	$sql = "UPDATE transacoes SET tra_dt = " . prep_para_bd($dt) . ", ";
	$sql.= "tra_historico = " . prep_para_bd(trim((string)$historico)) . ", ";
	if (!$mantem_comprovante) $sql.= "tra_comprovante = " . ($comprovante === '' ? "NULL" : prep_para_bd($comprovante)) . ", ";
	$sql.= "tra_categoria = " . prep_para_bd($categoria) . ", ";
	// null = "deixe a marca como está": depois do prazo a caixa some do formulário, e uma correção
	// que não a mostrou não pode apagar o "não confirmado" que ficou.
	if ($provisorio !== null) $sql.= "tra_provisorio = " . ($provisorio ? "1" : "0") . ", ";
	$sql.= "tra_usr_alteracao = " . $usr . ", tra_dt_alteracao = NOW() ";
	$sql.= "WHERE tra_id = " . prep_para_bd($tra_id);
	if (!$falhou && executa_sql($sql) !== true) $falhou = true;

	// As duas pernas são reescritas por inteiro — conta e valor —, porque a conta de
	// origem também pode ter mudado. A perna do custo é a da conta principal da Rede; a
	// outra é a de onde o dinheiro saiu.
	if (!$falhou)
	{
		if (executa_sql("DELETE FROM lancamentos WHERE lan_tra = " . prep_para_bd($tra_id)) !== true)
			$falhou = true;
	}
	if (!$falhou)
	{
		foreach (array(array($con_rede, -$valor), array($con_origem, $valor)) as $perna)
		{
			$sql = "INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES (";
			$sql.= prep_para_bd($tra_id) . ", " . prep_para_bd($perna[0]) . ", " . prep_para_bd($perna[1]) . ")";
			if (!executa_sql($sql)) { $falhou = true; break; }
		}
	}

	if (!$falhou)
	{
		if (executa_sql("DELETE FROM rateios WHERE rat_tra = " . prep_para_bd($tra_id)) !== true)
			$falhou = true;
	}
	if (!$falhou)
	{
		foreach ($limpo as $nuc => $v)
		{
			$sql = "INSERT INTO rateios (rat_tra, rat_nuc, rat_valor) VALUES (";
			$sql.= prep_para_bd($tra_id) . ", " . prep_para_bd($nuc) . ", " . prep_para_bd($v) . ")";
			if (!executa_sql($sql)) { $falhou = true; break; }
		}
	}

	if ($falhou)
	{
		if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
		return false;
	}

	if ($nossa) { mysqli_commit($conn_link); $financeiro_em_transacao = false; }
	return true;
}


// Refaz a atribuição de uma despesa já lançada. A despesa em si — valor, data, conta —
// NÃO muda por AQUI: quem corrige isso é edita_despesa_da_rede(), e só dentro da janela
// em que a despesa ainda está sendo trabalhada. O que se corrige aqui é para quem o custo
// foi apontado, que é decisão e não fato consumado — e isso vale em qualquer data.
//
// Substitui em bloco em vez de editar linha a linha: o conjunto tem de continuar
// somando no máximo o valor da despesa, e conferir isso linha a linha deixaria estados
// intermediários inválidos gravados.
//
// CONTRATO: true, ou false quando não pôde.
function redefine_rateio($tra_id, $rateio)
{
	if (!is_array($rateio)) return false;

	// Pela CONTA e não pelo sinal, pelo motivo detalhado em despesas_da_rede(): este
	// valor é o teto que a soma do rateio não pode passar, e lê-lo errado deixaria
	// carimbar nos núcleos mais do que a Rede gastou.
	$con_rede_teto = conta_da_rede();
	if (!$con_rede_teto) return false;

	$res = executa_sql("SELECT tra_id, tra_tipo, ABS(lan_valor) valor FROM transacoes "
	     . "JOIN lancamentos ON lan_tra = tra_id AND lan_con = " . prep_para_bd($con_rede_teto) . " "
	     . "WHERE tra_id = " . prep_para_bd($tra_id));
	if (!$res) return false;

	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$row || $row['tra_tipo'] !== 'despesa_rede') return false;

	$valor  = round((float)$row['valor'], 2);
	$quotas = quotas_de_rateio();
	if ($quotas === null) return false;

	$soma  = 0.0;
	$limpo = array();
	foreach ($rateio as $nuc => $v)
	{
		if (!isset($quotas[(int)$nuc])) return false;
		$v = round((float)$v, 2);
		if ($v < 0) return false;
		if ($v == 0) continue;
		$soma += $v;
		$limpo[(int)$nuc] = $v;
	}
	if ($soma > $valor + 0.0001) return false;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	if (!executa_sql("DELETE FROM rateios WHERE rat_tra = " . prep_para_bd($tra_id)))
	{
		if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
		return false;
	}

	foreach ($limpo as $nuc => $v)
	{
		$sql = "INSERT INTO rateios (rat_tra, rat_nuc, rat_valor) VALUES (";
		$sql.= prep_para_bd($tra_id) . ", " . prep_para_bd($nuc) . ", " . prep_para_bd($v) . ")";
		if (!executa_sql($sql))
		{
			if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
			return false;
		}
	}

	if ($nossa) { mysqli_commit($conn_link); $financeiro_em_transacao = false; }

	return true;
}


// Os núcleos e suas quotas, para a tela em que Finanças as edita. Traz os ARQUIVADOS
// também, marcados: um núcleo que volta a ativo precisa reaparecer com a quota que
// tinha, e escondê-lo faria a quota ressurgir sem ninguém ter olhado para ela.
//
// Devolve, por núcleo: o tipo, a quota SUGERIDA pelo tipo e a quota que VALE hoje. As
// duas separadas de propósito — a tela mostra a sugestão ao lado do campo para quem
// edita saber do que está discordando.
//
// CONTRATO: array, ou null quando a consulta não roda.
function nucleos_e_quotas()
{
	$sql = "SELECT n.nuc_id, n.nuc_nome_curto, n.nuc_archive, t.nuct_nome, ";
	$sql.= "t.nuct_quota_rateio sugerida, n.nuc_quota_rateio propria ";
	$sql.= "FROM nucleos n JOIN nucleotipos t ON t.nuct_id = n.nuc_nuct ";
	$sql.= "ORDER BY n.nuc_archive, n.nuc_nome_curto";

	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$sugerida = (float)$row['sugerida'];
		$propria  = ($row['propria'] === null) ? null : (float)$row['propria'];

		$lista[] = array(
			'nuc_id'    => (int)$row['nuc_id'],
			'nome'      => (string)$row['nuc_nome_curto'],
			'tipo'      => (string)$row['nuct_nome'],
			'arquivado' => ((int)$row['nuc_archive'] === 1),
			'sugerida'  => $sugerida,
			// null quando ninguém definiu ainda: aí vale a do tipo, e a tela mostra isso
			'propria'   => $propria,
			'vale'      => ($propria === null) ? $sugerida : $propria,
		);
	}

	return $lista;
}


// Grava a quota de cada núcleo. Recebe nuc_id => quota e escreve TODAS de uma vez.
//
// Depois disto a quota deixa de ser derivada: fica gravada, e é dela que o rateio parte.
// A sugestão do tipo continua valendo só para núcleo que nunca passou por aqui — o que
// nasce amanhã em nucleo.php, onde ninguém pensa em rateio.
//
// Quota 0 não é ausência de quota: é "este núcleo NÃO rateia", que é o caso de
// Logística e Mutirão. Por isso zero é valor válido, e não motivo de recusa.
//
// CONTRATO: true, ou false quando alguma quota é inválida — e aí NENHUMA é gravada.
function define_quotas_de_rateio($quotas)
{
	if (!is_array($quotas)) return false;

	// Lista VAZIA é recusa, não sucesso silencioso. Vinda da tela ela significa que o
	// formulário chegou truncado — e responder "quotas gravadas" a um POST que não
	// gravou nada é a mentira que este módulo existe para não contar. Não há ação
	// legítima de "gravar zero quotas": para tirar um núcleo do rateio grava-se 0.
	if (!count($quotas)) return false;

	// Confere tudo antes de escrever: metade gravada deixaria o rateio partir de uma
	// divisão que ninguém escolheu, e a soma das quotas é o divisor de todo mundo.
	$limpo = array();
	foreach ($quotas as $nuc => $q)
	{
		if (!ctype_digit((string)$nuc) || (int)$nuc <= 0) return false;
		if (!is_numeric($q)) return false;

		$q = round((float)$q, 1);
		if ($q < 0 || $q > 99) return false;

		$limpo[(int)$nuc] = $q;
	}

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	foreach ($limpo as $nuc => $q)
	{
		$sql = "UPDATE nucleos SET nuc_quota_rateio = " . prep_para_bd($q);
		$sql.= " WHERE nuc_id = " . prep_para_bd($nuc);

		if (executa_sql($sql) !== true)
		{
			if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
			return false;
		}
	}

	if ($nossa) { mysqli_commit($conn_link); $financeiro_em_transacao = false; }

	return true;
}


// ============================================================================
// ESTOQUE
//
// Em Secos a Rede guarda produto entre uma chamada e outra — e ao montar o pedido
// seguinte abate da demanda o que já tem. A tabela `estoque` registra isso por chamada
// e produto, com a quantidade ANTES e DEPOIS.
//
// POR QUE ISSO PRECISA ESTAR NO RAZÃO. Produto parado é ATIVO: a Rede pagou o
// produtor por ele e ainda não vendeu. Sem essa conta, o resultado da Rede oscila por
// causa de produto que só mudou de lugar — no mês em que ela estoca, paga ao produtor
// e não cobra de ninguém, e parece prejuízo; no mês em que consome, cobra sem pagar, e
// parece lucro. Nenhuma das duas leituras é verdade.
//
// Medido numa chamada de secos da cópia de produção: sem o estoque a conta acusava uma
// perda alta; com ele, uma fração pequena do recebido. O resto era produto guardado.
//
// A PREÇO DE COMPRA, por decisão da Rede: é o que ela desembolsou, que é o que ativo
// significa. A preço de venda embutiria margem ainda não realizada.
// ============================================================================


// A conta de estoque. Mesma forma de conta_da_rede(): busca por con_chave, cria se não
// houver, e a UNIQUE da chave garante que só existe uma.
function conta_de_estoque()
{
	$chave = CONTA_CHAVE_ESTOQUE;

	$res = executa_sql("SELECT con_id FROM contas WHERE con_chave = " . prep_para_bd($chave));
	if (!$res) return null;
	if ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) return (int)$row['con_id'];

	return cria_conta('estoque', array(
		'con_nome'  => 'Estoque da Rede',
		'con_chave' => $chave,
	));
}


// Quanto valia o estoque desta chamada antes e depois dela, a preço de COMPRA.
//
// CONTRATO: array com 'antes', 'depois' e 'variacao', ou null quando a chamada não
// existe ou a consulta não roda. Chamada sem linha de estoque devolve zeros — é o caso
// normal de Frescos, que não se guarda.
function valor_do_estoque_da_chamada($cha_id)
{
	$res = executa_sql("SELECT cha_id, cha_dt_entrega FROM chamadas WHERE cha_id = " . prep_para_bd($cha_id));
	if (!$res) return null;
	$cha = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$cha) return null;

	// A janela de validade casa pela data de entrega, como no resto do módulo: o preço
	// de um produto muda ao longo do tempo e `produtos` guarda uma linha por janela.
	$sql = "SELECT SUM(IFNULL(e.est_prod_qtde_antes,0)  * p.prod_valor_compra) antes, ";
	$sql.= "SUM(IFNULL(e.est_prod_qtde_depois,0) * p.prod_valor_compra) depois ";
	$sql.= "FROM estoque e ";
	$sql.= "JOIN chamadas c ON c.cha_id = e.est_cha ";
	$sql.= "JOIN produtos p ON p.prod_id = e.est_prod ";
	$sql.= "WHERE e.est_cha = " . prep_para_bd($cha_id) . " ";
	$sql.= "AND p.prod_ini_validade <= c.cha_dt_entrega AND p.prod_fim_validade >= c.cha_dt_entrega";

	$res = executa_sql($sql);
	if (!$res) return null;

	$row    = mysqli_fetch_array($res, MYSQLI_ASSOC);
	$antes  = ($row && $row['antes']  !== null) ? round((float)$row['antes'], 2)  : 0.0;
	$depois = ($row && $row['depois'] !== null) ? round((float)$row['depois'], 2) : 0.0;

	return array(
		'antes'    => $antes,
		'depois'   => $depois,
		'variacao' => round($depois - $antes, 2),
		'dt'       => $cha['cha_dt_entrega'],
	);
}


// Quanto esta chamada abriria de estoque, se alguém mandasse. Zero quando a corrente dela
// já foi aberta, ou quando não havia nada guardado no ponto de partida.
//
// A PERGUNTA É POR CORRENTE, e não pela conta inteira. Secos e Secos Bimestral são duas
// correntes independentes: get_chamada_anterior() (common.inc.php:568) filtra por
// cha_prodt, então o estoque anterior de uma Secos vem da Secos anterior, nunca da
// Bimestral. Perguntando pela conta, abrir a primeira corrente trancava a segunda para
// sempre, e o estoque inicial dela nunca entrava — a conta ficava a menos, em silêncio.
//
// Mora numa função porque a TELA faz a mesma pergunta para decidir se pede a abertura, e
// duas cópias dela divergiriam — foi exatamente o que aconteceu na primeira versão.
//
// CONTRATO: float (0 quando não há o que abrir), ou null quando a chamada não existe ou a
// consulta não roda.
function abertura_pendente_da_chamada($cha_id)
{
	$v = valor_do_estoque_da_chamada($cha_id);
	if ($v === null) return null;
	if ($v['antes'] <= 0) return 0.0;

	$sql = "SELECT COUNT(*) n FROM transacoes t ";
	$sql.= "JOIN chamadas c ON c.cha_id = t.tra_cha ";
	$sql.= "WHERE t.tra_tipo = 'estoque_abertura' ";
	$sql.= "AND c.cha_prodt = (SELECT cha_prodt FROM chamadas WHERE cha_id = " . prep_para_bd($cha_id) . ")";

	$res = executa_sql($sql);
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$row) return null;

	return ((int)$row['n'] > 0) ? 0.0 : $v['antes'];
}


// A ABERTURA do estoque: o que já estava guardado antes de o módulo começar a lançar.
//
// Sem ela a conta guarda só a SOMA DAS VARIAÇÕES, que é o quanto o estoque mudou desde
// que se começou a lançar — não quanto ele vale. As duas coisas só coincidem se o
// estoque partiu de zero, e ele não parte: quando o módulo entrar em operação já haverá
// secos guardados.
//
// É a mesma necessidade que a spec registra para o cestante, com outro nome: alguém
// informa uma vez o ponto de partida, e daí em diante o razão acompanha sozinho.
//
// Lança o `antes` da chamada indicada — normalmente a primeira que se vai lançar.
//
// CONTRATO: tra_id · 0 quando a conta JÁ tem lançamento (abrir duas vezes dobraria o
// estoque, e em silêncio) · null quando a chamada não existe ou a consulta não roda.
function lanca_abertura_do_estoque($cha_id)
{
	$v = valor_do_estoque_da_chamada($cha_id);
	if ($v === null) return null;

	$con_estoque = conta_de_estoque();
	$con_rede    = conta_da_rede();
	if (!$con_estoque || !$con_rede) return null;

	$pend = abertura_pendente_da_chamada($cha_id);
	if ($pend === null) return null;
	if ($pend <= 0)     return 0;                   // já aberta, ou nada a abrir

	// TIPO PRÓPRIO, e não 'estoque'. A abertura carrega o mesmo tra_cha do lançamento de
	// variação daquela chamada — sem tipos distintos, a consulta de idempotência somaria
	// as duas e lançaria a variação a menos, exatamente pelo valor da abertura.
	return lanca_transacao($v['dt'], 'estoque_abertura', $con_estoque, $con_rede, $v['antes'],
		'estoque de abertura', array('cha' => $cha_id));
}


// O que ainda falta lançar de estoque nesta chamada. Existe separado do lançador porque
// a tela de fechamento precisa MOSTRAR o que vai acontecer antes de alguém confirmar —
// ritual em que se aperta um botão sem ver o número é ritual que se aperta no automático.
//
// CONTRATO: array com 'variacao' (o que a chamada mexeu), 'lancado' (o que já foi ao
// razão) e 'falta' (a diferença), ou null quando a chamada não existe ou a consulta não
// roda. falta = 0 quer dizer fechada quanto ao estoque.
function estoque_pendente_da_chamada($cha_id)
{
	$v = valor_do_estoque_da_chamada($cha_id);
	if ($v === null) return null;

	$con_estoque = conta_de_estoque();
	if (!$con_estoque) return null;

	$sql = "SELECT IFNULL(SUM(l.lan_valor),0) ja FROM lancamentos l ";
	$sql.= "JOIN transacoes t ON t.tra_id = l.lan_tra ";
	$sql.= "WHERE l.lan_con = " . prep_para_bd($con_estoque) . " ";
	// tra_tipo EXATAMENTE 'estoque': a abertura é 'estoque_abertura' e não entra nesta
	// conta, senão a variação sairia a menos pelo valor dela.
	$sql.= "AND t.tra_tipo = 'estoque' AND t.tra_cha = " . prep_para_bd($cha_id);

	$res = executa_sql($sql);
	if (!$res) return null;
	$row = mysqli_fetch_array($res, MYSQLI_ASSOC);

	// a perna guardada é negativa; o valor lançado é o oposto dela
	$lancado = $row ? round(-(float)$row['ja'], 2) : 0.0;

	return array(
		'variacao' => $v['variacao'],
		'lancado'  => $lancado,
		'falta'    => round($v['variacao'] - $lancado, 2),
		'antes'    => $v['antes'],
		'depois'   => $v['depois'],
		'dt'       => $v['dt'],
	);
}


// As chamadas do período que Finanças pode fechar, com o que falta lançar em cada uma.
//
// Só entram as que têm ALGO a lançar ou que já foram fechadas: chamada de Frescos, que
// não guarda estoque, não tem o que fechar hoje e ficaria na lista só fazendo volume.
// Quando a materialização do débito chegar, ela entra aqui do mesmo jeito e a lista
// passa a incluir todas — a forma da tela não muda.
//
// CONTRATO: array (vazio quando não há chamada no período), ou null quando a consulta
// não roda.
function chamadas_a_fechar($de, $ate)
{
	$sql = "SELECT c.cha_id, c.cha_dt_entrega, c.cha_dt_prazo_contabil, pt.prodt_nome, ";
	$sql.= "pt.prodt_mutirao ";
	$sql.= "FROM chamadas c JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt ";
	$sql.= "WHERE c.cha_dt_entrega >= " . prep_para_bd($de) . " ";
	$sql.= "AND c.cha_dt_entrega < " . prep_para_bd($ate) . " ";
	$sql.= "ORDER BY c.cha_dt_entrega, c.cha_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$id = (int)$row['cha_id'];

		$pend = estoque_pendente_da_chamada($id);
		if ($pend === null) return null;

		$deb = debitos_a_materializar($id);
		if ($deb === null) return null;

		$abertura = abertura_pendente_da_chamada($id);
		if ($abertura === null) return null;

		$a_lancar = 0; $ja = 0; $valor = 0.0;
		foreach ($deb as $d)
		{
			if ($d['ja_lancado'])  { $ja++; continue; }
			if ($d['valor'] <= 0)  { continue; }
			$a_lancar++;
			$valor = round($valor + $d['valor'], 2);
		}

		$tem_estoque = (abs($pend['variacao']) > 0.005 || abs($pend['lancado']) > 0.005);
		$tem_debito  = ($a_lancar > 0 || $ja > 0);

		// Chamada que não guarda estoque nem tem entrega registrada não tem o que fechar,
		// e listá-la seria fila só fazendo volume.
		if (!$tem_estoque && !$tem_debito) continue;

		$lista[] = array(
			'cha_id'     => $id,
			'tipo'       => (string)$row['prodt_nome'],
			// chamada que não passa pelo mutirão não guarda estoque: o produtor entrega
			// direto no núcleo. As colunas de estoque dela não são zero medido, são
			// pergunta que não se faz — e a tela mostra travessão, não 0,00.
			'tem_mutirao' => ((int)$row['prodt_mutirao'] === 1),
			'dt'         => $row['cha_dt_entrega'],
			// o prazo contábil é o que autoriza congelar: antes dele os insumos ainda
			// podem mudar, e lançar cedo grava um retrato que a entrega ainda desmente
			'congelavel' => ($row['cha_dt_prazo_contabil'] !== null
			                 && strtotime($row['cha_dt_prazo_contabil']) <= time()),
			// a data em si, para a tela mostrar e deixar mexer: quem fecha é quem precisa
			// saber até quando a entrega ainda pode mudar debaixo do fechamento
			'prazo'      => $row['cha_dt_prazo_contabil'],
			'estoque'    => $pend,
			// quanto esta chamada abriria, se for a primeira da corrente dela
			'abertura'   => $abertura,
			'debitos'    => array('a_lancar' => $a_lancar, 'ja_lancados' => $ja, 'valor' => $valor),
			// fechada só quando NÃO SOBRA NADA dos dois lados: estoque conciliado e
			// nenhum cestante por congelar
			'fechada'    => (abs($pend['falta']) < 0.005 && $a_lancar === 0),
		);
	}

	return $lista;
}


// AS CHAMADAS DO MÊS AINDA SEM NADA A FECHAR — sem entrega registrada nem estoque mexido —, que por
// isso ficam fora de chamadas_a_fechar(). O Fechamento as mostra numa lista à parte, só com o prazo
// de registro da entrega: desde 05/12/2026 é a única tela que muda o prazo (a tela antiga de prazos
// saiu), e sem esta lista uma chamada sem nada registrado e com o prazo vencido ficaria presa — o
// prazo tranca o registro, e sem registro ela nunca entraria na fila.
//
// $fila é a de chamadas_a_fechar() do mesmo período: quem chama já a montou, e montá-la de novo
// custaria as consultas de estoque e débito de cada chamada outra vez. Fila null (não montou) não
// vira lista vazia: devolve null, como a consulta que não roda.
//
// CONTRATO: array de array('cha_id' => int, 'tipo' => string, 'dt' => entrega, 'prazo' => datetime
// ou null), na ordem da entrega; null quando a fila veio null ou a consulta não roda.
function chamadas_sem_nada_a_fechar($de, $ate, $fila)
{
	if (!is_array($fila)) return null;

	$na_fila = array();
	foreach ($fila as $f) $na_fila[(int)$f['cha_id']] = true;

	$sql = "SELECT c.cha_id, c.cha_dt_entrega, c.cha_dt_prazo_contabil, pt.prodt_nome ";
	$sql.= "FROM chamadas c JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt ";
	$sql.= "WHERE c.cha_dt_entrega >= " . prep_para_bd($de) . " ";
	$sql.= "AND c.cha_dt_entrega < " . prep_para_bd($ate) . " ";
	$sql.= "ORDER BY c.cha_dt_entrega, c.cha_id";

	$res = executa_sql($sql);
	if (!$res) return null;

	$lista = array();
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		if (isset($na_fila[(int)$row['cha_id']])) continue;
		$lista[] = array(
			'cha_id' => (int)$row['cha_id'],
			'tipo'   => (string)$row['prodt_nome'],
			'dt'     => $row['cha_dt_entrega'],
			'prazo'  => $row['cha_dt_prazo_contabil'],
		);
	}

	return $lista;
}


// Lança no razão o que o estoque desta chamada mudou.
//
// IDEMPOTENTE POR DIFERENÇA, e não por "já rodou": olha quanto já foi lançado para esta
// chamada e lança só o que falta. Rodar duas vezes sem mudança não faz nada; rodar
// depois de alguém corrigir o estoque lança a correção, sem reescrever o lançamento
// anterior — que talvez já tenha sido conferido num fechamento.
//
// A DATA é a da entrega da chamada, e não a de hoje: é o dia em que o produto de fato
// ficou parado, e é por essa data que o fluxo de caixa e o resultado agrupam.
//
// CONTRATO: tra_id quando lançou · 0 quando não havia o que lançar · null quando a
// chamada não existe ou a consulta não roda. Os três são coisas diferentes, e "não havia
// o que lançar" não pode se confundir com falha.
function lanca_estoque_da_chamada($cha_id)
{
	$v = valor_do_estoque_da_chamada($cha_id);
	if ($v === null) return null;

	$con_estoque = conta_de_estoque();
	$con_rede    = conta_da_rede();
	if (!$con_estoque || !$con_rede) return null;

	// A perna que o estoque DEVERIA ter, somadas todas as chamadas... não: apenas esta.
	// Guardar valor é segurar algo que não é seu para gastar, e na régua do módulo isso
	// é negativo — a mesma leitura do caixa do núcleo.
	$pend = estoque_pendente_da_chamada($cha_id);
	if ($pend === null) return null;

	$falta = round(-$pend['falta'], 2);
	if (abs($falta) < 0.005) return 0;          // nada a lançar — ver o CONTRATO

	$historico = ($falta < 0) ? 'produto que ficou em estoque'
	                          : 'estoque consumido na entrega';

	// falta < 0: o estoque passa a segurar mais valor, e a posição da Rede melhora —
	// ela não perdeu aquele dinheiro, tem produto. falta > 0: o estoque devolve o
	// valor e o custo se realiza contra a venda.
	if ($falta < 0)
		return lanca_transacao($v['dt'], 'estoque', $con_estoque, $con_rede, -$falta,
			$historico, array('cha' => $cha_id));

	return lanca_transacao($v['dt'], 'estoque', $con_rede, $con_estoque, $falta,
		$historico, array('cha' => $cha_id));
}


// O que a materialização desta chamada vai gravar, por cestante — sem gravar nada.
//
// As REGRAS SÃO AS MESMAS de debitos_derivados(): mesmo filtro de disponibilidade, mesma
// exigência de entrega registrada, mesmo casamento de preço pela janela de validade,
// mesma taxa só para associado. Se aquela mudar, esta tem de mudar junto — e o teste que
// compara as duas para o mesmo cestante é o que faz a divergência aparecer.
//
// A diferença é o recorte: lá é um cestante em todas as chamadas, aqui é uma chamada com
// todos os cestantes.
//
// CONTRATO: array de linhas (vazio quando não há o que materializar), ou null quando a
// chamada não existe ou a consulta não roda.
function debitos_a_materializar($cha_id)
{
	$res = executa_sql("SELECT cha_id, cha_dt_entrega, cha_dt_prazo_contabil FROM chamadas "
	     . "WHERE cha_id = " . prep_para_bd($cha_id));
	if (!$res) return null;
	$cha = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$cha) return null;

	// O acréscimo do núcleo sai do núcleo do pedido e da abertura da chamada, como em
	// debitos_derivados(). Um pedido por cestante e chamada, então ped_nuc é um só aqui.
	$sql = "SELECT p.ped_usr usr, u.usr_nome_curto nome, c.cha_taxa_percentual taxa, ";
	$sql.= "c.cha_aplica_taxa_nucleo, c.cha_dt_min, p.ped_nuc, ";
	$sql.= "p.ped_usr_associado assoc, ";
	$sql.= "SUM(IF(p.ped_usr_associado = '0', pr.prod_valor_venda_margem, pr.prod_valor_venda) ";
	$sql.= "    * pp.pedprod_entregue) entregue ";
	$sql.= "FROM pedidos p ";
	$sql.= "JOIN chamadas c        ON c.cha_id = p.ped_cha ";
	$sql.= "JOIN usuarios u        ON u.usr_id = p.ped_usr ";
	$sql.= "JOIN pedidoprodutos pp ON pp.pedprod_ped = p.ped_id ";
	$sql.= "JOIN chamadaprodutos cp ON cp.chaprod_cha = c.cha_id AND cp.chaprod_prod = pp.pedprod_prod ";
	$sql.= "JOIN produtos pr       ON pr.prod_id = pp.pedprod_prod ";
	$sql.= "  AND pr.prod_ini_validade <= c.cha_dt_entrega AND pr.prod_fim_validade >= c.cha_dt_entrega ";
	$sql.= "WHERE p.ped_cha = " . prep_para_bd($cha_id) . " AND p.ped_fechado = 1 ";
	$sql.= "AND cp.chaprod_disponibilidade <> '0' ";
	$sql.= "AND pp.pedprod_entregue > 0 ";
	$sql.= "GROUP BY p.ped_usr ";
	$sql.= "ORDER BY u.usr_nome_curto";

	$res = executa_sql($sql);
	if (!$res) return null;

	// Quem já foi materializado nesta chamada. A trava é a EXISTÊNCIA do lançamento, e
	// não um sinalizador na chamada: sinalizador pode discordar dos fatos, o lançamento é
	// o fato. Rodar duas vezes não pode dobrar dívida de ninguém.
	$sql_ja = "SELECT c.con_usr usr FROM transacoes t ";
	$sql_ja.= "JOIN lancamentos l ON l.lan_tra = t.tra_id ";
	$sql_ja.= "JOIN contas c ON c.con_id = l.lan_con AND c.con_tipo = 'cestante' ";
	$sql_ja.= "WHERE t.tra_tipo = 'debito_entrega' AND t.tra_cha = " . prep_para_bd($cha_id);

	$res_ja = executa_sql($sql_ja);
	if (!$res_ja) return null;

	$ja = array();
	while ($r = mysqli_fetch_array($res_ja, MYSQLI_ASSOC)) $ja[(int)$r['usr']] = true;

	$historico = historico_de_taxas_dos_nucleos();
	if ($historico === null) return null;

	$linhas = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$entregue = round((float)$r['entregue'], 2);
		// a mesma regra de debitos_derivados(): não associado não paga taxa nenhuma; o
		// associado paga a da chamada e o acréscimo do núcleo do pedido, e 'taxa' é o total
		$cha_r = array('cha_taxa_percentual'    => $r['taxa'],
		               'cha_aplica_taxa_nucleo' => $r['cha_aplica_taxa_nucleo'],
		               'cha_dt_min'             => $r['cha_dt_min']);
		$v = valores_da_taxa($entregue, taxas_do_pedido($cha_r, $r['ped_nuc'], $r['assoc'], $historico));

		$linhas[] = array(
			'usr_id'      => (int)$r['usr'],
			'nome'        => (string)$r['nome'],
			'entregue'    => $entregue,
			'taxa'        => $v['total'],
			'taxa_rede'   => $v['rede'],
			'taxa_nucleo' => $v['nucleo'],
			'valor'       => round($entregue + $v['total'], 2),
			'ja_lancado'  => isset($ja[(int)$r['usr']]),
		);
	}

	return $linhas;
}


// O DÉBITO AINDA NÃO CONGELADO DE CADA CESTANTE, de todas as chamadas desde o corte, numa leitura só (12/12/2026).
//
// É a parte do saldo que o razão ainda não tem: a entrega que já aconteceu e cuja chamada não foi fechada. O extrato
// do cestante (a tela Saldo) a soma como "derivado"; o Caixa da Rede precisa do mesmo número para todos de uma vez,
// e o extrato um a um levaria minutos.
//
// AS REGRAS SÃO AS MESMAS de debitos_derivados() e de debitos_a_materializar(): mesmo filtro de disponibilidade,
// mesma exigência de pedido fechado e entrega registrada, mesmo preço pela janela de validade, mesma taxa só para o
// associado, mesmo corte. O congelado é por PAR chamada × cestante, como o extrato decide o que já virou lançamento:
// o pedido que entrou depois do fechamento continua por congelar. Se uma regra mudar lá, tem de mudar aqui — e o
// teste que compara esta função com o extrato, cestante a cestante, é o que faz a divergência aparecer.
//
// O histórico das taxas vem primeiro: sem ele não há conta de dinheiro (é o contrato do módulo), e não adianta ler as
// entregas para descartar.
//
// CONTRATO: array usr_id => valor (positivo, 2 casas), só de quem tem algo acima de meio centavo; null quando alguma
// das leituras não roda. Lista vazia é "ninguém tem entrega por congelar"; null é "não deu para saber".
function debitos_por_congelar()
{
	$historico = historico_de_taxas_dos_nucleos();
	if ($historico === null) return null;

	$sql = "SELECT p.ped_usr usr, p.ped_cha cha, c.cha_taxa_percentual, c.cha_aplica_taxa_nucleo, c.cha_dt_min, ";
	$sql.= "p.ped_nuc, p.ped_usr_associado assoc, ";
	$sql.= "SUM(IF(p.ped_usr_associado = '0', pr.prod_valor_venda_margem, pr.prod_valor_venda) ";
	$sql.= "    * pp.pedprod_entregue) entregue ";
	$sql.= "FROM pedidos p ";
	$sql.= "JOIN chamadas c        ON c.cha_id = p.ped_cha ";
	$sql.= "JOIN pedidoprodutos pp ON pp.pedprod_ped = p.ped_id ";
	$sql.= "JOIN chamadaprodutos cp ON cp.chaprod_cha = c.cha_id AND cp.chaprod_prod = pp.pedprod_prod ";
	$sql.= "JOIN produtos pr       ON pr.prod_id = pp.pedprod_prod ";
	$sql.= "  AND pr.prod_ini_validade <= c.cha_dt_entrega AND pr.prod_fim_validade >= c.cha_dt_entrega ";
	$sql.= "WHERE c.cha_dt_entrega >= " . prep_para_bd(DATA_CORTE_FINANCEIRO) . " AND p.ped_fechado = 1 ";
	$sql.= "AND cp.chaprod_disponibilidade <> '0' ";
	$sql.= "AND pp.pedprod_entregue > 0 ";
	$sql.= "GROUP BY p.ped_id";

	$res = executa_sql($sql);
	if (!$res) return null;
	$entregas = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC)) $entregas[] = $r;

	// os pares já congelados, pela perna da conta do cestante — o critério de debitos_a_materializar()
	$sql = "SELECT DISTINCT t.tra_cha cha, co.con_usr usr FROM transacoes t ";
	$sql.= "JOIN lancamentos l ON l.lan_tra = t.tra_id ";
	$sql.= "JOIN contas co ON co.con_id = l.lan_con AND co.con_tipo = 'cestante' ";
	$sql.= "WHERE t.tra_tipo = 'debito_entrega' AND t.tra_cha IS NOT NULL";

	$res = executa_sql($sql);
	if (!$res) return null;
	$congelado = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC)) $congelado[(int)$r['cha'] . '-' . (int)$r['usr']] = true;

	$por_usr = array();
	foreach ($entregas as $r)
	{
		$usr = (int)$r['usr'];
		if (isset($congelado[(int)$r['cha'] . '-' . $usr])) continue;

		$entregue = round((float)$r['entregue'], 2);
		$v = valores_da_taxa($entregue, taxas_do_pedido($r, $r['ped_nuc'], $r['assoc'], $historico));
		$por_usr[$usr] = round((isset($por_usr[$usr]) ? $por_usr[$usr] : 0.0) + round($entregue + $v['total'], 2), 2);
	}

	return array_filter($por_usr, function ($v) { return $v > 0.005; });
}


// Congela o débito desta chamada: o que era derivado da entrega vira lançamento.
//
// POR QUE ISSO É SEGURO no prazo contábil: os insumos já congelaram sozinhos.
// entrega_cestante.php:44 recusa gravação depois do prazo, e o preço está preso à janela
// de validade do produto. O retrato é tirado depois que o modelo parou de se mexer — e a
// tela só oferece o botão quando o prazo passou.
//
// CORREÇÃO DEPOIS DO CONGELAMENTO NÃO ACONTECE AQUI. A spec é explícita: não se apaga nem
// se reescreve; entra uma transação de ajuste, com valor, motivo e autor. Por isso quem
// já tem lançamento é PULADO, e não recalculado — ao contrário do estoque, onde a
// correção é o próprio número e não há dívida de ninguém no meio.
//
// CONTRATO: array com 'lancados', 'pulados' e 'valor' · null quando a chamada não existe,
// não é congelável, ou a consulta não roda.
function materializa_debitos_da_chamada($cha_id)
{
	$res = executa_sql("SELECT cha_id, cha_dt_entrega, cha_dt_prazo_contabil FROM chamadas "
	     . "WHERE cha_id = " . prep_para_bd($cha_id));
	if (!$res) return null;
	$cha = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$cha) return null;

	// Antes do prazo contábil a entrega ainda muda, e um débito gravado cedo é um retrato
	// que a realidade desmente — sem ninguém perceber, porque ele deixa de ser derivado.
	if ($cha['cha_dt_prazo_contabil'] === null
	    || strtotime($cha['cha_dt_prazo_contabil']) > time()) return null;

	// A data de corte é onde a contabilidade começa: materializar entrega de 2013 criaria
	// dívida que ninguém conferiu e que a Rede já considera resolvida.
	if ($cha['cha_dt_entrega'] < DATA_CORTE_FINANCEIRO) return null;

	$linhas = debitos_a_materializar($cha_id);
	if ($linhas === null) return null;

	$con_rede = conta_da_rede();
	if (!$con_rede) return null;

	$lancados = 0; $pulados = 0; $valor = 0.0;

	global $conn_link, $financeiro_em_transacao;
	$nossa = empty($financeiro_em_transacao);
	if ($nossa) { mysqli_begin_transaction($conn_link); $financeiro_em_transacao = true; }

	foreach ($linhas as $l)
	{
		if ($l['ja_lancado']) { $pulados++; continue; }
		if ($l['valor'] <= 0) { $pulados++; continue; }

		$con = conta_do_cestante($l['usr_id'], true);
		if (!$con)
		{
			if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
			return null;
		}

		// cestante −valor · rede +valor: quem recebeu passa a dever, e a Rede a receber
		$tra = lanca_transacao($cha['cha_dt_entrega'], 'debito_entrega', $con, $con_rede,
			$l['valor'], 'entrega', array('cha' => $cha_id));

		if (!$tra)
		{
			if ($nossa) { mysqli_rollback($conn_link); $financeiro_em_transacao = false; }
			return null;
		}

		$lancados++;
		$valor = round($valor + $l['valor'], 2);
	}

	if ($nossa) { mysqli_commit($conn_link); $financeiro_em_transacao = false; }

	return array('lancados' => $lancados, 'pulados' => $pulados, 'valor' => $valor);
}


// ============================================================================
// AS TRÊS SEQUÊNCIAS DE ABAS DO MÓDULO
//
// O módulo tem duas audiências que não se misturam: quem cuida das finanças de UM
// NÚCLEO e quem cuida das finanças DA REDE. Não é a mesma pessoa — a Rede confirmou
// isso —, e as telas já dizem o mesmo: metade exige RESP_NÚCLEO e a outra metade
// RESP_FINANÇAS.
//
// Num menu só, quem responde por um núcleo via "Despesas da Rede" e "Quotas de rateio",
// telas que iam recusá-lo. Menu que oferece o que não se pode abrir ensina a ignorar o
// menu.
//
// A sequência mora AQUI, e não copiada em cada tela: com oito cópias, a nona tela
// nasceria fora da barra, ou a barra ficaria diferente numa delas — e ninguém notaria.
//
// FINANÇAS PRODUTORES (10/12/2026, a pedido da coordenação) é a terceira sequência: a
// Confirmação Recebido final e A Pagar Produtores saíram de Finanças da Rede, que ficou
// mais leve. Quem acompanha os produtores e quem cuida das finanças de um núcleo as veem
// só para ler; registrar continua com Finanças da Rede.
// ============================================================================


// As telas de cada grupo, na ordem em que se usa.
function abas_financeiras_do_grupo($grupo)
{
	// AS ABAS DO SALDO (12/12/2026): o próprio extrato e as duas telas só de leitura. "Meu saldo" sem ícone: o dele é o do
	// item Saldo no menu principal, como o cofrinho de "Finanças do núcleo". As outras duas levam o ícone da tela de
	// Finanças que mostram.
	if ($grupo === 'saldo')
		return array(
			'meu'        => array('conta_cestante.php',   'Meu saldo',            ''),
			'equilibrio' => array('saldo_equilibrio.php', 'Equilíbrio do núcleo', 'glyphicon-dashboard'),
			'caixa'      => array('saldo_caixa_rede.php', 'Caixa da Rede',        'glyphicon-briefcase'),
		);

	if ($grupo === 'nucleo')
		return array(
			'hub'        => array('financas_nucleo.php',  'Finanças do núcleo', ''),
			// O cofrinho saiu daqui: ele é o ícone da SEÇÃO "Finanças do núcleo" no menu
			// principal (menu.inc.php), e repetido na aba deixava de distinguir as duas
			// coisas. O cartão diz o que a tela faz — registrar pagamento de cestante.
			'pagamentos' => array('conta_pagamentos.php', 'Pagamentos Cestantes',       'glyphicon-credit-card'),
			'caixa'      => array('conta_nucleo.php',     'Despesas e Caixa do Núcleo', 'glyphicon-inbox'),
			'fluxo'      => array('fluxo_caixa.php',      'Fluxo de caixa',     'glyphicon-stats'),
			// "Equilíbrio", e não "Resultado": a pergunta que o núcleo faz é se ele se
			// paga, não quanto lucrou. O ícone é o ponteiro, e não a balança — esta é
			// da Conferência em R$, e duas abas com o mesmo desenho no mesmo sistema
			// deixam de identificar qualquer uma das duas.
			'resultado'  => array('equilibrio.php',      'Equilíbrio',         'glyphicon-dashboard'),
		);

	// FINANÇAS PRODUTORES (10/12/2026): as duas telas na ordem do trabalho — confirma-se o
	// recebido final, paga-se quem entregou. As duas abrem para todos os que alcançam o
	// grupo (Finanças da Rede edita; os outros só leem), então a barra é a mesma para todos.
	if ($grupo === 'produtores')
		return array(
			'recebimento' => array('recebimento.php?action=0&recebimento=final',
			                       'Confirmação Recebido dos Produtores', 'glyphicon-road'),
			'produtores'  => array('contas_produtores.php', 'A Pagar Produtores', 'glyphicon-briefcase'),
		);

	// UMA BARRA SÓ DESDE 05/12/2026. Até ali, quem não tinha Beta Tester via a barra de antes
	// do módulo (Finanças, "Confirmação Entrega dos Produtores" e Configuração Prazos), e a
	// barra se dividia em duas. A versão antiga saiu: o prazo de registro de entrega mora no
	// Fechamento contábil, e quem tem o papel de finanças da Rede vê tudo, com ou sem o Beta.
	//
	// O painel é a aba de sempre; as outras, só para quem as alcança. Oferecer link que a tela
	// vai recusar é pior do que não oferecer — a pessoa clica, leva "sem permissão" e volta para
	// a página inicial. Desde 10/12/2026 a Confirmação Recebido final e A Pagar Produtores moram
	// em Finanças Produtores (o grupo 'produtores', acima).
	$abas = array(
		'hub'        => array('financas.php',            'Finanças',           ''),
	);

	if (pode_ver_financas_da_rede())
	{
		// A ORDEM É A DO TRABALHO, não a da construção das telas: fecha-se a chamada,
		// lançam-se os custos do mês, confere-se a divisão — e só então se olha onde o
		// dinheiro parou (pagar quem entregou mora em Finanças Produtores). Caixa da Rede
		// fica por último porque é consulta, não tarefa.
		$abas['fechamento'] = array('fechamento_chamada.php', 'Fechamento contábil', 'glyphicon-lock');
		$abas['despesas']   = array('despesas_rede.php',      'Despesas da Rede',   'glyphicon-globe');
		$abas['quotas']     = array('quotas_rateio.php',      'Quotas de rateio',   'glyphicon-equalizer');
		// O extrato de cada conta, onde se confere o banco no fim do mês, e os dois
		// lançamentos que só existem ali: transferência entre as contas e receita da Rede.
		$abas['contas']     = array('contas_rede.php',        'Contas da Rede',     'glyphicon-transfer');
		$abas['caixa']      = array('caixa_rede.php',         'Caixa da Rede',      'glyphicon-briefcase');
	}

	return $abas;
}


// Imprime a barra de abas do grupo, marcando a ativa. Mesmo formato de entregas.php e
// mutirao.php, que é o que o time já reconhece.
function abas_financeiras($grupo, $ativa)
{
	$abas = abas_financeiras_do_grupo($grupo);

	echo('<ul class="nav nav-tabs">' . "\n");

	foreach ($abas as $chave => $aba)
	{
		list($url, $rotulo, $icone) = $aba;
		$e_ativa = ($chave === $ativa);

		echo('  <li' . ($e_ativa ? ' class="active"' : '') . '>');
		echo('<a href="' . ($e_ativa ? '#' : h($url)) . '">');
		if ($icone !== '') echo('<i class="glyphicon ' . h($icone) . '"></i> ');
		echo(h($rotulo));
		// os pagamentos informados esperando aprovação, na aba onde se aprova (HTML, fora do h())
		if ($grupo === 'nucleo' && $chave === 'pagamentos') echo(contador_de_avisos(avisos_para_quem_aprova()));
		echo('</a></li>' . "\n");
	}

	echo('</ul>' . "\n<br>\n");
}


// Quem alcança cada grupo. É a mesma pergunta que as telas do grupo fazem — repetida
// aqui só para o menu não oferecer o que vai recusar.
function pode_ver_financas_do_nucleo()
{
	return pode_lancar_pagamento();
}

function pode_ver_financas_da_rede()
{
	return financas_da_rede_na_sessao();
}


// FINANÇAS PRODUTORES (10/12/2026, a pedido da coordenação): quem vê e quem edita. Veem Finanças da Rede
// (Administrador e Responsável Finanças), Acompanhamento de Produtor e Responsável Finanças do Núcleo; edita só
// Finanças da Rede. As telas do grupo fazem as duas perguntas: a primeira deixa entrar, a segunda mostra os botões e
// aceita a gravação — esconder o botão não é a trava.
if (!defined('FINANCAS_PRODUTORES_SO_LEITURA'))
	define('FINANCAS_PRODUTORES_SO_LEITURA', 'Somente leitura: os pagamentos a produtores e a confirmação final do '
	     . 'recebido são registrados por Finanças da Rede.');

function pode_ver_financas_produtores()
{
	if (empty($_SESSION['usr.id'])) return false;
	return financas_da_rede_na_sessao() || !empty($_SESSION[PAP_ACOMPANHA_PRODUTOR])
	    || !empty($_SESSION[PAP_RESP_FINANCAS_NUCLEO]);
}

function pode_editar_financas_produtores()
{
	return financas_da_rede_na_sessao();
}


// A CONFIRMAÇÃO DO RECEBIDO TEM DOIS MODOS. A prévia é o que o Mutirão conta, e segue com os papéis de sempre
// (Administrador, Mutirão, Entrega e Responsável Finanças). O final é o confirmado por Finanças da Rede, que dá
// origem ao pagamento ao produtor: abre para quem vê Finanças Produtores e se edita só com Finanças da Rede. Até
// 10/12/2026 o final abria também para Mutirão e Entrega, pelo endereço.
function pode_abrir_recebimento($modo)
{
	if ($modo === 'final') return pode_ver_financas_produtores();
	if (empty($_SESSION['usr.id'])) return false;
	return !empty($_SESSION[PAP_ADM]) || !empty($_SESSION[PAP_RESP_MUTIRAO]) || !empty($_SESSION[PAP_RESP_ENTREGA])
	    || !empty($_SESSION[PAP_RESP_FINANCAS]);
}

// A prévia ainda depende do prazo da chamada, que a própria tela confere.
function pode_editar_recebimento($modo)
{
	if ($modo === 'final') return pode_editar_financas_produtores();
	return pode_abrir_recebimento($modo);
}


// A linha de só leitura das telas de Finanças Produtores: para quem vê e não edita; '' para quem edita ou não vê.
function aviso_so_leitura_financas_produtores()
{
	if (!pode_ver_financas_produtores() || pode_editar_financas_produtores()) return '';
	return '<p class="text-muted"><i class="glyphicon glyphicon-eye-open"></i> ' . h(FINANCAS_PRODUTORES_SO_LEITURA) . '</p>';
}


// O DETALHAMENTO DA PREVISÃO DE PAGAMENTO (rel_previsao_pagamento_detalhado.php): a lista de papéis da tela, que pergunta
// aqui desde 10/12/2026. O extrato do produtor só oferece o link a quem a tela deixa entrar: o Responsável Finanças do
// Núcleo, que passou a ver o extrato, não está na lista, e o link o levaria a "sem permissão".
function pode_abrir_previsao_pagamento_detalhado()
{
	if (empty($_SESSION['usr.id'])) return false;
	foreach (array(PAP_ADM, PAP_RESP_PEDIDO, PAP_RESP_NUCLEO, PAP_ACOMPANHA_PRODUTOR, PAP_ACOMPANHA_RELATORIOS,
	               PAP_RESP_ENTREGA, PAP_RESP_FINANCAS) as $p)
		if (!empty($_SESSION[$p])) return true;
	return false;
}


// OS LINKS DA LINHA DE ENTREGA NO EXTRATO DO PRODUTOR (05/12/2026): o detalhe do que foi confirmado, só para quem o
// relatório deixa entrar, e a Confirmação Recebido final, onde se revisa a quantidade — que abre para todos que veem o
// extrato (para quem só lê, em leitura). CONTRATO: o HTML dos links, cada um começando com "&middot; ".
function links_da_entrega_no_extrato($cha)
{
	$c = h((string)$cha);
	$h = '';
	if (pode_abrir_previsao_pagamento_detalhado())
		$h .= '&middot; <a href="rel_previsao_pagamento_detalhado.php?cha_id=' . $c . '" title="o que foi confirmado nesta entrega (chamada '
		    . $c . ')">ver detalhamento</a>' . "\n";
	$h .= '&middot; <a href="recebimento.php?action=0&amp;recebimento=final&amp;cha_id=' . $c . '" title="a Confirmação Recebido dos '
	    . 'Produtores desta entrega (chamada ' . $c . ')">revisar quantidade</a>';
	return $h;
}


// O RESULTADO DA REDE, mês a mês do ano: a operação inteira se paga?
//
// É o equilíbrio do núcleo olhado de cima. A receita é a MESMA — associação, taxa e
// margem —, só que de todos os núcleos somados; não é dinheiro novo, é o mesmo dinheiro
// visto de outro lugar, e a tela precisa dizer isso ou alguém soma os dois.
//
// O CUSTO TEM DUAS METADES que o núcleo não vê juntas: as despesas que os núcleos
// lançaram no caixa deles, e as despesas centrais da Rede ANTES do rateio. O rateio não
// entra: ele é atribuição interna, move custo da Rede para os núcleos no papel e não
// muda um centavo do total. Somá-lo contaria o mesmo gasto duas vezes.
//
// A CONFERÊNCIA QUE SÓ EXISTE AQUI: a soma dos resultados dos núcleos, mais o fundo de reserva
// que eles separam, menos o que a Rede deixou de ratear (e mais as receitas da Rede, abaixo), tem
// de dar este resultado. Vem da álgebra — o resultado do núcleo é receita menos fundo de reserva
// menos despesa própria menos rateio, e o da Rede é receita menos despesa própria menos despesa da
// Rede: a reserva é dinheiro da Rede, que no núcleo só sai da conta do mês. A diferença entre os
// dois é a sobra menos o fundo de reserva. Quando não bate, há rateio apontando para núcleo que não
// entra na conta, ou despesa sem perna de custo.
//
// UMA CONSULTA POR ANO, e não doze: a receita sai agrupada por mês numa varredura só —
// medido em cerca de um segundo sobre a base inteira. Doze chamadas da versão do núcleo
// levariam doze vezes isso, e a tela é de olhar o ano.
//
// CONTRATO: array, ou null quando alguma consulta não roda.
function resultado_da_rede($ano)
{
	$ano = (int)$ano;
	if ($ano < 2000 || $ano > 2200) return null;

	$de  = sprintf('%04d-01-01 00:00:00', $ano);
	$ate = sprintf('%04d-01-01 00:00:00', $ano + 1);

	// A DATA DE CORTE MANDA, e aqui ela não é detalhe: a receita sai de `pedidos`, que
	// existe desde 2013, e o custo sai do razão, que começa no corte. Sem a trava, todo
	// mês anterior aparecia com receita cheia e custo zero — lucrativo por falta de
	// dado, que é o pior tipo de número numa tela de desempenho.
	//
	// O ano inteiro antes do corte devolve doze meses vazios, marcados: é diferente de
	// "não houve movimento", e a tela diz qual dos dois é.
	$corte = DATA_CORTE_FINANCEIRO;
	if ($de < $corte) $de = $corte;
	$mes_corte = (substr($corte, 0, 4) == $ano) ? (int)substr($corte, 5, 2) : 0;

	$zeros = array();
	for ($m = 1; $m <= 12; $m++)
		$zeros[$m] = array(
			'associacao' => 0.0, 'taxa' => 0.0, 'taxa_nucleos' => 0.0, 'margem_nao_associado' => 0.0,
			'margem_produto' => 0.0, 'outras' => 0.0, 'receitas_rede' => 0.0, 'receita' => 0.0,
			'despesas_nucleos' => 0.0, 'despesas_rede' => 0.0, 'custo' => 0.0,
			'rateado' => 0.0, 'sobra' => 0.0, 'pago_pelo_fundo' => 0.0, 'resultado' => 0.0,
			// mês que o razão não alcança: sem dado de custo, e por isso sem veredito
			'antes_do_corte' => ($ano < (int)substr($corte, 0, 4))
			                    || ($mes_corte > 0 && $m < $mes_corte),
		);

	$mes = $zeros;
	$v = function ($x) { return ($x === null) ? 0.0 : round((float)$x, 2); };

	// ---- receita: a mesma conta do equilíbrio do núcleo, sem o recorte de ped_nuc ----
	$sql = "SELECT MONTH(c.cha_dt_entrega) m, ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome LIKE 'Associa%' ";
	$sql.= "     THEN pr.prod_valor_venda * pp.pedprod_entregue ELSE 0 END) associacao, ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome NOT LIKE 'Associa%' AND p.ped_usr_associado <> '0' ";
	$sql.= "     THEN pr.prod_valor_venda * pp.pedprod_entregue * c.cha_taxa_percentual ELSE 0 END) taxa, ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome NOT LIKE 'Associa%' AND p.ped_usr_associado = '0' ";
	$sql.= "     THEN (pr.prod_valor_venda_margem - pr.prod_valor_compra) * pp.pedprod_entregue ELSE 0 END) margem_na, ";
	$sql.= "SUM(CASE WHEN pt.prodt_nome NOT LIKE 'Associa%' AND p.ped_usr_associado <> '0' ";
	$sql.= "     THEN (pr.prod_valor_venda - pr.prod_valor_compra) * pp.pedprod_entregue ELSE 0 END) margem_a ";
	$sql.= "FROM pedidos p ";
	$sql.= "JOIN pedidoprodutos pp  ON pp.pedprod_ped = p.ped_id ";
	$sql.= "JOIN chamadas c         ON c.cha_id = p.ped_cha ";
	$sql.= "JOIN produtotipos pt    ON pt.prodt_id = c.cha_prodt ";
	$sql.= "JOIN chamadaprodutos cp ON cp.chaprod_cha = p.ped_cha AND cp.chaprod_prod = pp.pedprod_prod ";
	$sql.= "JOIN produtos pr        ON pr.prod_id = pp.pedprod_prod ";
	$sql.= "WHERE p.ped_fechado = 1 AND cp.chaprod_disponibilidade <> '0' ";
	$sql.= "AND pr.prod_ini_validade <= c.cha_dt_entrega AND pr.prod_fim_validade >= c.cha_dt_entrega ";
	$sql.= "AND c.cha_dt_entrega >= " . prep_para_bd($de) . " AND c.cha_dt_entrega < " . prep_para_bd($ate) . " ";
	$sql.= "GROUP BY m";

	$res = executa_sql($sql);
	if (!$res) return null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$m = (int)$r['m'];
		if (!isset($mes[$m])) continue;
		$mes[$m]['associacao']           = $v($r['associacao']);
		$mes[$m]['taxa']                 = $v($r['taxa']);
		$mes[$m]['margem_nao_associado'] = $v($r['margem_na']);
		$mes[$m]['margem_produto']       = $v($r['margem_a']);
	}

	// ---- o acréscimo dos núcleos: receita deles, na linha própria e DENTRO do total ----
	// O resultado da Rede é a operação inteira, e já conta as despesas e as outras receitas
	// dos núcleos. Fora do total, a conferência (soma dos núcleos + fundo de reserva − sobra + receitas da Rede; a sobra inclui o que o fundo de reserva pagou)
	// deixaria de fechar no primeiro núcleo com acréscimo. Só os núcleos com histórico entram
	// na consulta; sem nenhum, ela nem roda.
	$historico = historico_de_taxas_dos_nucleos();
	if ($historico === null) return null;
	$acrescimo = soma_do_acrescimo_dos_nucleos(array_keys($historico), $de, $ate, $historico);
	if ($acrescimo === null) return null;
	foreach ($acrescimo as $m => $valor)
		if (isset($mes[$m])) $mes[$m]['taxa_nucleos'] = round($valor, 2);

	// Os meses com valor que ainda poderá ser alterado, fora do molde $zeros de propósito: o total do
	// ano SOMA as chaves do molde, e uma marca não se soma.
	$prov_nucleos = array();
	$prov_rede    = array();

	// ---- despesas e outras receitas lançadas nos caixas dos núcleos ----
	// MAX(tra_provisorio): basta uma despesa com valor que ainda poderá ser alterado no mês para a
	// coluna levar a marca (correção na avaliação, até 31/12/2026).
	$sql = "SELECT MONTH(t.tra_dt) m, t.tra_tipo tipo, SUM(ABS(l.lan_valor)) v, MAX(t.tra_provisorio) prov ";
	$sql.= "FROM lancamentos l ";
	$sql.= "JOIN transacoes t ON t.tra_id = l.lan_tra ";
	$sql.= "JOIN contas c     ON c.con_id = l.lan_con AND c.con_tipo = 'nucleo' ";
	$sql.= "WHERE t.tra_tipo IN ('despesa','receita') ";
	$sql.= "AND t.tra_dt >= " . prep_para_bd($de) . " AND t.tra_dt < " . prep_para_bd($ate) . " ";
	$sql.= "GROUP BY m, tipo";

	$res = executa_sql($sql);
	if (!$res) return null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$m = (int)$r['m'];
		if (!isset($mes[$m])) continue;
		if ((string)$r['tipo'] === 'receita') $mes[$m]['outras']           = $v($r['v']);
		else
		{
			$mes[$m]['despesas_nucleos'] = $v($r['v']);
			if (!empty($r['prov'])) $prov_nucleos[$m] = true;
		}
	}

	// ---- despesas centrais da Rede, e quanto delas foi rateado ----
	$con_rede_r = conta_da_rede();
	if (!$con_rede_r) return null;

	$sql = "SELECT MONTH(t.tra_dt) m, SUM(ABS(l.lan_valor)) v, MAX(t.tra_provisorio) prov, ";
	$sql.= "IFNULL((SELECT SUM(r.rat_valor) FROM rateios r ";
	$sql.= "        WHERE r.rat_tra IN (SELECT t2.tra_id FROM transacoes t2 ";
	$sql.= "          WHERE t2.tra_tipo = 'despesa_rede' AND MONTH(t2.tra_dt) = MONTH(t.tra_dt) ";
	$sql.= "            AND t2.tra_dt >= " . prep_para_bd($de) . " AND t2.tra_dt < " . prep_para_bd($ate) . ")),0) rateado ";
	$sql.= "FROM lancamentos l ";
	$sql.= "JOIN transacoes t ON t.tra_id = l.lan_tra ";
	$sql.= "WHERE t.tra_tipo = 'despesa_rede' AND l.lan_con = " . prep_para_bd($con_rede_r) . " ";
	$sql.= "AND t.tra_dt >= " . prep_para_bd($de) . " AND t.tra_dt < " . prep_para_bd($ate) . " ";
	$sql.= "GROUP BY m";

	$res = executa_sql($sql);
	if (!$res) return null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$m = (int)$r['m'];
		if (!isset($mes[$m])) continue;
		$mes[$m]['despesas_rede'] = $v($r['v']);
		$mes[$m]['rateado']       = $v($r['rateado']);
		if (!empty($r['prov'])) $prov_rede[$m] = true;
	}

	// ---- o que o fundo de reserva pagou (Sem Rateio, 05/12/2026) ----
	// As despesas da Rede que nenhum núcleo paga, pelo mesmo critério da lista do mês e do Equilíbrio
	// (despesa_paga_pelo_fundo). Ficam DENTRO da sobra — ela continua despesas da Rede menos rateado —,
	// e a tela separa as duas: o que o fundo pagou, e os centavos da divisão.
	$lista_fundo = despesas_da_rede($de, $ate);
	if ($lista_fundo === null) return null;
	foreach ($lista_fundo as $lf)
	{
		if (!despesa_paga_pelo_fundo($lf)) continue;
		$m = (int)substr((string)$lf['dt'], 5, 2);
		if (!isset($mes[$m])) continue;
		$mes[$m]['pago_pelo_fundo'] = round($mes[$m]['pago_pelo_fundo'] + $lf['valor'], 2);
	}

	// ---- receitas da própria Rede (rendimento), numa linha só delas ----
	// Entram na receita da Rede e NÃO nos núcleos, que não as recebem. Por isso a conferência
	// do topo ganha um termo: a soma dos núcleos, mais o fundo de reserva, menos a sobra, MAIS
	// estas receitas, dá o resultado da Rede.
	$sql = "SELECT MONTH(t.tra_dt) m, SUM(l.lan_valor) v ";
	$sql.= "FROM lancamentos l ";
	$sql.= "JOIN transacoes t ON t.tra_id = l.lan_tra ";
	$sql.= "WHERE t.tra_tipo = 'receita_rede' AND l.lan_con = " . prep_para_bd($con_rede_r) . " ";
	$sql.= "AND t.tra_dt >= " . prep_para_bd($de) . " AND t.tra_dt < " . prep_para_bd($ate) . " ";
	$sql.= "GROUP BY m";

	$res = executa_sql($sql);
	if (!$res) return null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$m = (int)$r['m'];
		if (!isset($mes[$m])) continue;
		$mes[$m]['receitas_rede'] = $v($r['v']);
	}

	// ---- fecha cada mês, e o ano ----
	$ano_tot = $zeros[1];
	unset($ano_tot['antes_do_corte']);
	foreach ($mes as $m => $x)
	{
		$mes[$m]['receita'] = round($x['associacao'] + $x['taxa'] + $x['taxa_nucleos'] + $x['margem_nao_associado']
		                          + $x['margem_produto'] + $x['outras'] + $x['receitas_rede'], 2);
		$mes[$m]['custo']   = round($x['despesas_nucleos'] + $x['despesas_rede'], 2);
		$mes[$m]['sobra']   = round($x['despesas_rede'] - $x['rateado'], 2);
		$mes[$m]['resultado'] = round($mes[$m]['receita'] - $mes[$m]['custo'], 2);

		// mês fora do alcance do razão não entra no total: somar receita sem o custo dela
		// daria um ano melhor do que foi
		if ($mes[$m]['antes_do_corte']) continue;
		foreach ($ano_tot as $k => $_) $ano_tot[$k] = round($ano_tot[$k] + $mes[$m][$k], 2);
	}

	foreach ($mes as $m => $x)
	{
		$mes[$m]['provisorio_nucleos'] = !empty($prov_nucleos[$m]);
		$mes[$m]['provisorio_rede']    = !empty($prov_rede[$m]);
	}
	$ano_prov = array('nucleos' => false, 'rede' => false);
	foreach ($mes as $x)
	{
		if (!empty($x['antes_do_corte'])) continue;   // como o total: mês fora do razão não entra
		if ($x['provisorio_nucleos']) $ano_prov['nucleos'] = true;
		if ($x['provisorio_rede'])    $ano_prov['rede']    = true;
	}

	return array('ano' => $ano, 'meses' => $mes, 'ano_total' => $ano_tot,
	             'corte' => $corte, 'provisorio_ano' => $ano_prov);
}


// A POSIÇÃO DA REDE, num retrato só: onde o dinheiro está agora, e o que está pendurado.
//
// É a pergunta que nenhuma tela respondia. Havia o caixa de cada núcleo, a conta de cada
// cestante e a fila dos produtores — cada um o seu pedaço, e nada que somasse. Quem cuida
// do dinheiro da Rede precisa dos dois números antes de qualquer outro: quanto há, e
// quanto está comprometido.
//
// O SINAL VIRA PALAVRA, como no resto do módulo. No razão, conta que SEGURA dinheiro tem
// saldo negativo — dinheiro que entra soma negativo, dinheiro que sai soma positivo. As
// três telas que já mostram saldo (caixa do núcleo, conta do cestante, estoque no
// fechamento) exibem todas `-saldo`, e esta faz o mesmo: os números que saem daqui já
// vêm no sentido em que se fala deles.
//
// A CONTA DE RESULTADO FICA FORA DO CAIXA, e é o ponto inteiro da separação. Ela é do
// tipo 'rede' como as outras, mas não guarda dinheiro: acumula o que a Rede absorveu de
// custo e o que os cestantes lhe devem. Somá-la ao caixa misturaria "quanto temos" com
// "como estamos", que são perguntas diferentes e se respondem em blocos diferentes.
//
// CONTRATO: array, ou null quando alguma das consultas não roda. Zero é resposta; falha
// não pode virar zero numa tela que resume dinheiro.
function posicao_da_rede()
{
	// O NÚCLEO DE CADA CONTA vem junto, para as sublinhas "por núcleo" da tela (05/12/2026): o da conta,
	// no caixa do núcleo; o do cadastro da pessoa, na conta do cestante (quem muda de núcleo leva a dívida).
	$saldos = array();
	$sql = "SELECT c.con_id, c.con_tipo, c.con_nome, c.con_chave, c.con_nuc, c.con_usr, n.nuc_nome_curto, ";
	$sql.= "u.usr_nuc, nu.nuc_nome_curto nuc_do_cestante, ";
	$sql.= "IFNULL((SELECT SUM(l.lan_valor) FROM lancamentos l WHERE l.lan_con = c.con_id),0) saldo ";
	$sql.= "FROM contas c LEFT JOIN nucleos n ON n.nuc_id = c.con_nuc ";
	$sql.= "LEFT JOIN usuarios u ON u.usr_id = c.con_usr ";
	$sql.= "LEFT JOIN nucleos nu ON nu.nuc_id = u.usr_nuc ";
	$sql.= "WHERE c.con_archive = 0";

	$res = executa_sql($sql);
	if (!$res) return null;
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) $saldos[] = $row;

	// O SALDO DE CADA CESTANTE É O DA TELA SALDO (12/12/2026, a pedido da coordenação): o razão MAIS o débito ainda não
	// congelado das chamadas que não fecharam. Só o razão dava a quem já pagou a entrega de uma chamada ainda aberta um
	// crédito que o Saldo dele não mostra (um núcleo inteiro aparecia com crédito alto), e a mesma pessoa não pode ter dois
	// saldos. O débito por congelar vem de debitos_por_congelar(), que segue as regras do extrato.
	$por_congelar = debitos_por_congelar();
	if ($por_congelar === null) return null;

	// Conta de cestante ARQUIVADA continua fora, como sempre esteve: nem o razão dela nem o que ela tem por congelar.
	// À parte, e não alargando a consulta de cima: lá ela poria no caixa as contas arquivadas de núcleo e da Rede.
	$visto = array();   // usr_id => true: já contado pela conta, ou fora por estar arquivado
	$res = executa_sql("SELECT con_usr FROM contas WHERE con_tipo = 'cestante' AND con_archive = 1 AND con_usr IS NOT NULL");
	if (!$res) return null;
	while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) $visto[(int)$row['con_usr']] = true;
	$cestantes = array();   // tem (positivo deve, negativo tem crédito), nuc (do cadastro), nome do núcleo

	$contas_caixa = array();
	$em_nucleos = 0.0;
	$caixa_por_nucleo = array();   // nuc_id => nome, valor (toda conta de núcleo, inclusive a zerada)
	$devem_por_nucleo = array();   // nuc_id do cadastro (0 = sem núcleo) => nome, valor, quantos
	$credito_por_nucleo = array(); // idem, para quem tem crédito no Saldo
	$cestantes_devem = 0.0;   $cestantes_quantos = 0;
	$cestantes_credito = 0.0; $credito_quantos = 0;
	$estoque = 0.0;
	$resultado = 0.0;
	$passagem = 0.0;
	$passagem_id = 0;

	foreach ($saldos as $c)
	{
		// -saldo: o sentido em que se fala do número
		$tem = round(-(float)$c['saldo'], 2);

		if ($c['con_tipo'] === 'rede')
		{
			if ((string)$c['con_chave'] === CONTA_CHAVE_REDE) { $resultado = $tem; continue; }
			// A CONTA DE PASSAGEM NÃO É CAIXA: o total em caixa é o que se confere com os bancos.
			// O saldo dela é o que falta casar — positivo, alguém pagou um custo da Rede e falta a
			// despesa; negativo, a despesa foi lançada e falta o registro de quem pagou.
			if ((string)$c['con_chave'] === CONTA_CHAVE_PASSAGEM)
			{
				$passagem = round($passagem + $tem, 2);
				$passagem_id = (int)$c['con_id'];   // a tela precisa dele para o ajuste da linha "a casar"
				continue;
			}
			$contas_caixa[] = array(
				'con_id'   => (int)$c['con_id'],
				'nome'     => (string)$c['con_nome'],
				'em_caixa' => $tem,
			);
		}
		else if ($c['con_tipo'] === 'nucleo')
		{
			$em_nucleos = round($em_nucleos + $tem, 2);
			$k = (int)$c['con_nuc'];
			if (!isset($caixa_por_nucleo[$k]))
				$caixa_por_nucleo[$k] = array('nuc_id' => $k, 'valor' => 0.0,
					'nome' => trim((string)$c['nuc_nome_curto']) !== '' ? trim((string)$c['nuc_nome_curto']) : (string)$c['con_nome']);
			$caixa_por_nucleo[$k]['valor'] = round($caixa_por_nucleo[$k]['valor'] + $tem, 2);
		}
		else if ($c['con_tipo'] === 'estoque')  $estoque    = round($estoque + $tem, 2);
		else if ($c['con_tipo'] === 'cestante')
		{
			$u = (int)$c['con_usr'];
			$visto[$u] = true;
			$cestantes[] = array('tem'  => round($tem + (isset($por_congelar[$u]) ? $por_congelar[$u] : 0.0), 2),
			                     'nuc'  => (int)$c['usr_nuc'],
			                     'nome' => (string)$c['nuc_do_cestante']);
		}
	}

	// Quem só tem entrega por congelar e ainda não tem conta no razão também deve, e entra pelo núcleo do cadastro.
	$sem_conta = array();
	foreach ($por_congelar as $u => $v) if (!isset($visto[(int)$u])) $sem_conta[] = (int)$u;
	if (count($sem_conta))
	{
		$res = executa_sql("SELECT u.usr_id, u.usr_nuc, n.nuc_nome_curto FROM usuarios u "
		     . "LEFT JOIN nucleos n ON n.nuc_id = u.usr_nuc WHERE u.usr_id IN (" . implode(',', $sem_conta) . ")");
		if (!$res) return null;
		$cadastro = array();
		while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) $cadastro[(int)$row['usr_id']] = $row;
		foreach ($sem_conta as $u)
			$cestantes[] = array('tem'  => round($por_congelar[$u], 2),
			                     'nuc'  => isset($cadastro[$u]) ? (int)$cadastro[$u]['usr_nuc'] : 0,
			                     'nome' => isset($cadastro[$u]) ? (string)$cadastro[$u]['nuc_nome_curto'] : '');
	}

	// devedores e credores contados SEPARADAMENTE: a soma líquida esconderia
	// que há gente devendo enquanto outra tem crédito, e são duas conversas
	foreach ($cestantes as $x)
	{
		$tem = $x['tem'];
		$k = $x['nuc'];
		$nome = trim($x['nome']) !== '' ? trim($x['nome']) : 'sem núcleo';
		if ($tem > 0.005)
		{
			$cestantes_devem = round($cestantes_devem + $tem, 2);   $cestantes_quantos++;
			if (!isset($devem_por_nucleo[$k]))
				$devem_por_nucleo[$k] = array('nuc_id' => $k, 'valor' => 0.0, 'quantos' => 0, 'nome' => $nome);
			$devem_por_nucleo[$k]['valor'] = round($devem_por_nucleo[$k]['valor'] + $tem, 2);
			$devem_por_nucleo[$k]['quantos']++;
		}
		else if ($tem < -0.005)
		{
			$cestantes_credito = round($cestantes_credito - $tem, 2); $credito_quantos++;
			if (!isset($credito_por_nucleo[$k]))
				$credito_por_nucleo[$k] = array('nuc_id' => $k, 'valor' => 0.0, 'quantos' => 0, 'nome' => $nome);
			$credito_por_nucleo[$k]['valor'] = round($credito_por_nucleo[$k]['valor'] - $tem, 2);
			$credito_por_nucleo[$k]['quantos']++;
		}
	}

	usort($contas_caixa, function ($a, $b) { return strcasecmp($a['nome'], $b['nome']); });
	$por_nome = function ($a, $b) { return strcasecmp($a['nome'], $b['nome']); };
	$caixa_por_nucleo = array_values($caixa_por_nucleo); usort($caixa_por_nucleo, $por_nome);
	$devem_por_nucleo = array_values($devem_por_nucleo); usort($devem_por_nucleo, $por_nome);
	$credito_por_nucleo = array_values($credito_por_nucleo); usort($credito_por_nucleo, $por_nome);

	$em_contas = 0.0;
	foreach ($contas_caixa as $c) $em_contas = round($em_contas + $c['em_caixa'], 2);

	// O A PAGAR AOS PRODUTORES NÃO SAI DO RAZÃO: o que eles têm a receber é derivado da
	// confirmação de Finanças, e só o que já foi pago vira lançamento. posicao_dos_produtores()
	// é quem junta os dois lados, e é dela que este número tem de vir — dois caminhos para
	// o mesmo número divergiriam no primeiro ajuste.
	$prod = posicao_dos_produtores(DATA_CORTE_FINANCEIRO, '2200-01-01 00:00:00', true);   // com a abertura, como A Pagar
	if ($prod === null) return null;

	$a_pagar = 0.0; $prod_quantos = 0;
	$adiantado = 0.0; $adiantado_quantos = 0;
	$a_pagar_por_produtor = array();   // as sublinhas "por produtor" da tela (05/12/2026)
	$adiantado_por_produtor = array(); // e as do pago além do confirmado, com o valor sem o sinal, como a tela mostra
	foreach ($prod as $x)
	{
		if ($x['saldo'] > 0.005)
		{
			$a_pagar = round($a_pagar + $x['saldo'], 2);   $prod_quantos++;
			$a_pagar_por_produtor[] = array('forn_id' => (int)$x['forn_id'], 'nome' => (string)$x['nome'], 'valor' => round($x['saldo'], 2));
		}
		else if ($x['saldo'] < -0.005)
		{
			$adiantado = round($adiantado - $x['saldo'], 2); $adiantado_quantos++;
			$adiantado_por_produtor[] = array('forn_id' => (int)$x['forn_id'], 'nome' => (string)$x['nome'], 'valor' => round(-$x['saldo'], 2));
		}
	}
	usort($a_pagar_por_produtor, $por_nome);
	usort($adiantado_por_produtor, $por_nome);

	return array(
		'caixa' => array(
			'contas'   => $contas_caixa,
			'em_contas'=> $em_contas,
			'nucleos'  => $em_nucleos,
			// a mesma soma, núcleo a núcleo, em ordem de nome — inclusive o núcleo com caixa zerado
			'por_nucleo' => $caixa_por_nucleo,
			'total'    => round($em_contas + $em_nucleos, 2),
		),
		'pendurado' => array(
			'cestantes_devem'    => $cestantes_devem,    'cestantes_quantos' => $cestantes_quantos,
			// o que os cestantes devem pelo saldo da tela Saldo (razão + por congelar), pelo núcleo do cadastro
			// (nuc_id 0 = sem núcleo), em ordem de nome
			'devem_por_nucleo'   => $devem_por_nucleo,
			// o crédito de quem tem crédito no Saldo, do mesmo jeito
			'credito_por_nucleo' => $credito_por_nucleo,
			// o a pagar de cada produtor (saldo positivo de posicao_dos_produtores()), em ordem de nome
			'a_pagar_por_produtor' => $a_pagar_por_produtor,
			// o pago a mais a cada produtor (saldo negativo, sem o sinal), em ordem de nome
			'adiantado_por_produtor' => $adiantado_por_produtor,
			'cestantes_credito'  => $cestantes_credito,  'credito_quantos'   => $credito_quantos,
			'produtores_a_pagar' => $a_pagar,            'produtores_quantos'=> $prod_quantos,
			'produtores_adiantado' => $adiantado,        'adiantado_quantos' => $adiantado_quantos,
			'estoque'            => $estoque,
			'passagem_a_casar'   => $passagem,         'passagem_con_id'   => $passagem_id,
		),
		// não entra no caixa: é como a Rede está, não quanto ela tem
		'resultado' => $resultado,
	);
}


// A posição de cada produtor no período: quanto a Rede lhe deve pelo que ele entregou, e
// quanto já foi pago.
//
// O A RECEBER É DERIVADO, como o débito do cestante era antes da materialização: sai de
// `chaprod_recebido_confirmado × prod_valor_compra`, que é o mesmo número que
// rel_previsao_pagamento.php:26 já calcula — e que Finanças confirma depois de ler as
// justificativas de divergência. Não há cópia gravada que possa divergir dele.
//
// O PAGO vem do razão: pagamento de cestante direto ao produtor, e pagamento do núcleo ao
// produtor, os dois deixam a conta dele negativa. Aqui o sinal se inverte, porque quem lê
// quer saber "quanto já pagamos", não "quanto ele deve".
//
// É esta tela que a conta do produtor sempre precisou. Em contas.php o saldo dele aparece
// como "—", porque lá só o lado do PAGO existe e um número isolado diria o inverso da
// verdade: que o produtor deve à Rede.
//
// O A RECEBER DE CADA PRODUTOR NO PERÍODO, em SQL. A junção COMEÇA PELAS CHAMADAS do período e a
// ordem é fixa (STRAIGHT_JOIN). chamadas não tem índice em cha_dt_entrega, e com as estatísticas
// velhas da produção o MySQL 5.6 começava pelos fornecedores: lia toda a chamadaprodutos desde
// 2013, uma vez por versão de produto (~1,5 milhão de leituras), para filtrar a data só na última
// junção. Eram ~1,6 s por consulta, duas por abertura de A Pagar Produtores (504 em 02/12/2026);
// começando pelas chamadas, ~0,03 s, com o mesmo resultado. A ordem não pode ficar a critério do
// otimizador: duas execuções seguidas de ANALYZE TABLE chegaram a dar planos opostos.
function sql_a_receber_dos_produtores($de, $ate)
{
	$sql = "SELECT STRAIGHT_JOIN f.forn_id, f.forn_nome_curto nome, f.forn_archive, ";
	$sql.= "SUM(cp.chaprod_recebido_confirmado * p.prod_valor_compra) v ";
	$sql.= "FROM chamadas c ";
	$sql.= "JOIN chamadaprodutos cp ON cp.chaprod_cha = c.cha_id ";
	$sql.= "JOIN produtos p   ON p.prod_id = cp.chaprod_prod ";
	$sql.= "  AND p.prod_ini_validade <= c.cha_dt_entrega AND p.prod_fim_validade >= c.cha_dt_entrega ";
	$sql.= "JOIN fornecedores f ON f.forn_id = p.prod_forn ";
	$sql.= "WHERE cp.chaprod_disponibilidade <> '0' ";
	$sql.= "AND c.cha_dt_entrega >= " . prep_para_bd($de) . " ";
	$sql.= "AND c.cha_dt_entrega <  " . prep_para_bd($ate) . " ";
	$sql.= "GROUP BY f.forn_id";
	return $sql;
}

// A COR DA FALTA DO MÊS em A Pagar Produtores: a classe da célula. Amarelo (falta-a-pagar) quando
// ainda falta pagar o que o mês pediu; verde (falta-pago-a-mais) quando se pagou mais do que as
// entregas do mês — o que no mês é comum e quase sempre normal (o pagamento de outubro de uma
// entrega de setembro deixa outubro negativo), e por isso não é vermelho; zero fica com o fundo de
// sempre. As classes são da tela, e não as do Bootstrap: a linha do produtor aberto é azul (info),
// e no Bootstrap a cor da linha cobre a da célula que vem antes dela na folha (o verde, por exemplo).
function classe_da_falta_no_mes($falta)
{
	if ($falta > 0.005)  return 'falta-a-pagar';
	if ($falta < -0.005) return 'falta-pago-a-mais';
	return '';
}

// CONTRATO: array (vazio quando não há produtor com movimento), ou null quando a consulta
// não roda. Cada linha: forn_id, nome, arquivado, a_receber, pago, saldo e tipo — o tipo do
// cadastro do produtor ('' quando ele não tem; null quando a consulta dos tipos não rodou).
//
// $com_abertura: o acumulado desde o corte conta também a abertura do produtor — o crédito ou a
// dívida que a Rede tinha com ele em 31/08, datada antes do corte —, que é o ponto de partida da
// fila. A visão de um mês não pede: a abertura não aconteceu em mês nenhum.
function posicao_dos_produtores($de, $ate, $com_abertura = false)
{
	// ---- o que ele tem a receber pelo que entregou ----
	$res = executa_sql(sql_a_receber_dos_produtores($de, $ate));
	if (!$res) return null;

	$linhas = array();
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$linhas[(int)$r['forn_id']] = array(
			'forn_id'   => (int)$r['forn_id'],
			'nome'      => (string)$r['nome'],
			'arquivado' => ((int)$r['forn_archive'] === 1),
			'a_receber' => ($r['v'] === null) ? 0.0 : round((float)$r['v'], 2),
			'pago'      => 0.0);

	// ---- o que já foi pago a ele, pelo razão ----
	$sql = "SELECT c.con_forn forn, f.forn_nome_curto nome, f.forn_archive, ";
	$sql.= "SUM(-l.lan_valor) v ";
	$sql.= "FROM lancamentos l ";
	$sql.= "JOIN transacoes t   ON t.tra_id = l.lan_tra ";
	$sql.= "JOIN contas c       ON c.con_id = l.lan_con AND c.con_tipo = 'produtor' ";
	$sql.= "JOIN fornecedores f ON f.forn_id = c.con_forn ";
	$sql.= "WHERE ((t.tra_dt >= " . prep_para_bd($de) . " AND t.tra_dt < " . prep_para_bd($ate) . ")"
	     . ($com_abertura ? " OR t.tra_tipo = 'abertura'" : "") . ") ";
	$sql.= "GROUP BY c.con_forn";

	$res = executa_sql($sql);
	if (!$res) return null;

	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$id = (int)$r['forn'];
		// produtor pago sem ter entregue no período também aparece: é justamente o caso
		// em que alguém quer olhar, e escondê-lo esconderia o pagamento adiantado ou o
		// pagamento lançado no produtor errado
		if (!isset($linhas[$id]))
			$linhas[$id] = array('forn_id' => $id, 'nome' => (string)$r['nome'],
			                     'arquivado' => ((int)$r['forn_archive'] === 1),
			                     'a_receber' => 0.0, 'pago' => 0.0);

		$linhas[$id]['pago'] = round((float)$r['v'], 2);
	}

	foreach ($linhas as $id => $x)
		$linhas[$id]['saldo'] = round($x['a_receber'] - $x['pago'], 2);

	// ---- o tipo do produtor, o do cadastro ----
	// O mesmo dos blocos "Produtores · tipo" dos seletores de pagamento. Consulta à parte, e não dentro da do
	// a receber, que tem a ordem da junção fixada por desempenho. Sem tipo no cadastro (-1): ''. Se esta consulta
	// não roda, o tipo fica null e a posição segue: os valores são o que a tela existe para mostrar.
	foreach ($linhas as $id => $x) $linhas[$id]['tipo'] = null;
	if ($linhas)
	{
		$res = executa_sql("SELECT f.forn_id, pt.prodt_nome FROM fornecedores f "
		                 . "LEFT JOIN produtotipos pt ON pt.prodt_id = f.forn_prodt "
		                 . "WHERE f.forn_id IN (" . implode(',', array_map('intval', array_keys($linhas))) . ")");
		if ($res)
			while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
				if (isset($linhas[(int)$r['forn_id']])) $linhas[(int)$r['forn_id']]['tipo'] = trim((string)$r['prodt_nome']);
	}

	// maior saldo primeiro: é a fila de quem esperar receber
	uasort($linhas, function ($a, $b) {
		if (abs($a['saldo'] - $b['saldo']) < 0.005) return strcasecmp($a['nome'], $b['nome']);
		return ($a['saldo'] > $b['saldo']) ? -1 : 1;
	});

	return array_values($linhas);
}

// A FILA DE QUEM ESPERA RECEBER, a ordem em que A Pagar Produtores sai do servidor (11/12/2026): a falta acumulada, da
// maior para a menor. Antes a tela trocava de critério conforme os dados (a ordem do mês, quando ninguém aparecia só pelo
// acumulado) e não dizia qual valia. Agora quem escolhe a ordem é a pessoa, no lugar, no navegador
// (js/ordem-produtores.js), e esta é a inicial. Quem não está em $acum conta zero. Diferença abaixo de meio centavo é
// empate, que vai pelo nome e por fim pelo número do produtor.
function ordena_pela_fila_de_quem_espera(array $linhas, array $acum)
{
	$falta = function ($l) use ($acum) {
		$id = isset($l['forn_id']) ? (int)$l['forn_id'] : 0;
		return isset($acum[$id]['saldo']) ? (float)$acum[$id]['saldo'] : 0.0;
	};
	usort($linhas, function ($a, $b) use ($falta) {
		$fa = $falta($a);
		$fb = $falta($b);
		if (abs($fa - $fb) >= 0.005) return ($fa > $fb) ? -1 : 1;
		$pelo_nome = strcasecmp((string)$a['nome'], (string)$b['nome']);
		if ($pelo_nome !== 0) return $pelo_nome;
		return (int)$a['forn_id'] - (int)$b['forn_id'];
	});
	return array_values($linhas);
}




// O EXTRATO DE UM PRODUTOR: cada entrega (o que a Rede passou a lhe dever) e cada
// pagamento (quem pagou), em ordem de data, com o saldo corrido.
//
// A Pagar Produtores mostra só os totais, e para conferir um pagamento que não bate — um
// valor a mais, uma entrega paga junto com outra — é preciso ver as linhas. As DUAS
// metades seguem as regras de posicao_dos_produtores(), e o teste confere que os totais
// fecham com ela:
//   entrega    chaprod_recebido_confirmado × prod_valor_compra, por chamada, só produto
//              disponível e só a versão do produto válida na data da entrega. É DERIVADO,
//              como na tela de totais: corrigir a confirmação do recebimento muda a linha.
//   pagamento  o que caiu na conta do produtor, venha de onde vier — conta da Rede, caixa
//              de núcleo ou cestante que pagou direto. Quem pagou é a outra perna.
//
// O SINAL É O DE QUEM DEVE: entrega soma (a Rede passa a dever mais), pagamento subtrai, e
// o saldo é quanto a Rede ainda deve. Negativo é adiantado.
//
// $de é o início, 'Y-m-d'; sem ele, a data de corte. O que o produtor tinha a receber antes
// dela não foi carregado, e por isso pagamento de entrega anterior aparece como adiantado.
//
// CONTRATO: array('produtor', 'nome_completo', 'linhas', 'a_receber', 'pago', 'saldo'), ou
// null quando o id não é de produtor que exista, a data não serve, ou uma consulta não roda.
function extrato_do_produtor($forn_id, $de = null)
{
	if (!is_string($forn_id) && !is_int($forn_id)) return null;
	if (!ctype_digit((string)$forn_id) || (int)$forn_id <= 0) return null;
	$forn_id = (int)$forn_id;

	if ($de === null) $de = substr(DATA_CORTE_FINANCEIRO, 0, 10);
	if (!is_string($de) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $de)) return null;
	$desde = $de . " 00:00:00";

	$res = executa_sql("SELECT forn_nome_curto, forn_nome_completo FROM fornecedores WHERE forn_id = "
	     . prep_para_bd($forn_id));
	if (!$res) return null;
	$f = mysqli_fetch_array($res, MYSQLI_ASSOC);
	if (!$f) return null;

	$linhas = array();

	// ---- entregas: o que a Rede passou a dever, por chamada ----
	$sql = "SELECT c.cha_id, c.cha_dt_entrega dt, pt.prodt_nome tipo, ";
	$sql.= "SUM(cp.chaprod_recebido_confirmado * p.prod_valor_compra) v ";
	$sql.= "FROM chamadaprodutos cp ";
	$sql.= "JOIN chamadas c   ON c.cha_id = cp.chaprod_cha ";
	$sql.= "JOIN produtos p   ON p.prod_id = cp.chaprod_prod ";
	$sql.= "  AND p.prod_ini_validade <= c.cha_dt_entrega AND p.prod_fim_validade >= c.cha_dt_entrega ";
	$sql.= "LEFT JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt ";
	$sql.= "WHERE p.prod_forn = " . prep_para_bd($forn_id) . " AND cp.chaprod_disponibilidade <> '0' ";
	$sql.= "AND c.cha_dt_entrega >= " . prep_para_bd($desde) . " ";
	$sql.= "GROUP BY c.cha_id, c.cha_dt_entrega, pt.prodt_nome";

	$res = executa_sql($sql);
	if (!$res) return null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
	{
		$v = ($r['v'] === null) ? 0.0 : round((float)$r['v'], 2);
		if ($v < 0.005) continue;   // chamada em que nada dele foi confirmado não é entrega

		$tipo = trim((string)$r['tipo']);
		$linhas[] = array(
			'dt' => (string)$r['dt'], 'ordem' => 0, 'tra_id' => 0,
			'tipo' => 'entrega', 'cha' => (int)$r['cha_id'],
			// "entrega Frescos", sem o "de": a tela do produtor soma a data inteira ao lado (05/12/2026)
			'descricao' => ($tipo === '') ? 'entrega' : 'entrega ' . $tipo,
			'quem' => '', 'comprovante' => '', 'valor' => $v,
		);
	}

	// ---- pagamentos: o que caiu na conta dele, e quem pagou ----
	$sql = "SELECT t.tra_id, t.tra_dt, t.tra_tipo, t.tra_historico, t.tra_comprovante, l.lan_valor, ";
	$sql.= "co.con_tipo contra_tipo, co.con_nome contra_nome, ";
	$sql.= "n.nuc_nome_curto, f2.forn_nome_curto, u.usr_nome_curto ";
	$sql.= "FROM contas c ";
	$sql.= "JOIN lancamentos l  ON l.lan_con = c.con_id ";
	$sql.= "JOIN transacoes t   ON t.tra_id = l.lan_tra ";
	$sql.= "LEFT JOIN lancamentos l2 ON l2.lan_tra = t.tra_id AND l2.lan_con <> l.lan_con ";
	$sql.= "LEFT JOIN contas co ON co.con_id = l2.lan_con ";
	$sql.= "LEFT JOIN nucleos n ON n.nuc_id = co.con_nuc ";
	$sql.= "LEFT JOIN fornecedores f2 ON f2.forn_id = co.con_forn ";
	$sql.= "LEFT JOIN usuarios u ON u.usr_id = co.con_usr ";
	$sql.= "WHERE c.con_tipo = 'produtor' AND c.con_forn = " . prep_para_bd($forn_id) . " ";
	// A ABERTURA do produtor (o crédito ou a dívida de 31/08, datada antes do corte) entra quando o extrato
	// começa no corte, ou antes: é o saldo de onde ele parte. Começando depois, ela já está no saldo anterior.
	$sql.= "AND (t.tra_dt >= " . prep_para_bd($desde)
	     . ($de <= substr(DATA_CORTE_FINANCEIRO, 0, 10) ? " OR t.tra_tipo = 'abertura'" : "") . ") ";
	$sql.= "ORDER BY t.tra_dt, t.tra_id";

	$res = executa_sql($sql);
	if (!$res) return null;
	while ($r = mysqli_fetch_array($res, MYSQLI_ASSOC))
		$linhas[] = array(
			'dt' => (string)$r['tra_dt'], 'ordem' => 1, 'tra_id' => (int)$r['tra_id'],
			'tipo' => (string)$r['tra_tipo'], 'cha' => null,
			'descricao' => trim((string)$r['tra_historico']),
			// a abertura não tem quem pagou: do outro lado está a conta de Sistema
			'quem' => ((string)$r['tra_tipo'] === 'abertura') ? '' : rotulo_de_contraparte($r),
			'comprovante' => trim((string)$r['tra_comprovante']),
			'valor' => round((float)$r['lan_valor'], 2),
		);

	// Pela data; no mesmo dia, a entrega antes do pagamento, e os pagamentos na ordem em
	// que foram gravados.
	usort($linhas, function ($a, $b) {
		$da = substr($a['dt'], 0, 10); $db = substr($b['dt'], 0, 10);
		if ($da !== $db) return strcmp($da, $db);
		if ($a['ordem'] !== $b['ordem']) return $a['ordem'] - $b['ordem'];
		return $a['tra_id'] - $b['tra_id'];
	});

	$saldo = 0.0; $a_receber = 0.0; $pago = 0.0;
	foreach ($linhas as $i => $l)
	{
		$saldo = round($saldo + $l['valor'], 2);
		if ($l['valor'] > 0) $a_receber = round($a_receber + $l['valor'], 2);
		else                 $pago      = round($pago - $l['valor'], 2);
		$linhas[$i]['saldo'] = $saldo;
		unset($linhas[$i]['ordem']);
	}

	return array(
		'produtor'      => trim((string)$f['forn_nome_curto']),
		'nome_completo' => trim((string)$f['forn_nome_completo']),
		'linhas'        => $linhas,
		'a_receber'     => $a_receber,
		'pago'          => $pago,
		'saldo'         => $saldo,
	);
}


// O EXTRATO DE UM MÊS SÓ, para o caixa do núcleo. A soma do saldo é feita do mais antigo para o
// mais novo em extrato_do_nucleo(), e cada linha já traz o acumulado até ela: recortar um mês não
// refaz conta nenhuma. O que o recorte acrescenta é o ponto de partida, o saldo de antes do mês,
// que é o saldo da última linha anterior a ele (zero quando não há nenhuma). As linhas precisam
// vir em ordem cronológica, como extrato_do_nucleo() as devolve.
//
// O SALDO NO FIM DO MÊS vem junto: é o da última linha do mês, e o mês sem lançamento termina com o
// saldo com que começou. É o que o topo do caixa mostra ao lado do saldo de hoje quando há um mês
// escolhido — "em 30/09", com a data, e não "saldo do mês", que se leria como o resultado do mês.
//
// CONTRATO: $mes no formato 'AAAA-MM'. Devolve array('linhas' => as linhas do mês, na mesma
// ordem, 'saldo_anterior' => float, 'saldo_final' => float), ou null quando $mes não é um mês válido.
function recorte_do_mes($extrato, $mes)
{
	if (!mes_valido($mes)) return null;
	$linhas = array();
	$anterior = 0.0;
	foreach ((array)$extrato as $l)
	{
		$m = substr((string)$l['dt'], 0, 7);
		if ($m < $mes) $anterior = (float)$l['saldo'];
		else if ($m === $mes) $linhas[] = $l;
	}
	$final = $linhas ? (float)$linhas[count($linhas) - 1]['saldo'] : $anterior;
	return array('linhas' => $linhas, 'saldo_anterior' => round($anterior, 2), 'saldo_final' => round($final, 2));
}

// Os meses que têm lançamento no extrato, do mais novo para o mais antigo, como 'AAAA-MM'.
function meses_do_extrato($extrato)
{
	$meses = array();
	foreach ((array)$extrato as $l) $meses[substr((string)$l['dt'], 0, 7)] = true;
	$meses = array_keys($meses);
	rsort($meses);
	return $meses;
}

// 'AAAA-MM' com mês de 01 a 12. Texto da URL que não for isso não vira filtro.
function mes_valido($mes)
{
	return is_string($mes) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes) === 1;
}

// "setembro de 2026" para '2026-09'; '' quando não é um mês válido.
function rotulo_do_mes($mes)
{
	if (!mes_valido($mes)) return '';
	$nomes = array(1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho',
	               'agosto', 'setembro', 'outubro', 'novembro', 'dezembro');
	return $nomes[(int)substr($mes, 5, 2)] . ' de ' . substr($mes, 0, 4);
}


// ============================================================================
// FILTROS LEMBRADOS ENTRE AS ABAS DE FINANÇAS (DO NÚCLEO E DA REDE)
//
// Como a chamada em Entregas (cha_id_pref): a última escolha fica na sessão de quem está logado,
// e a aba que abre sem o parâmetro no endereço usa a lembrada. O que vem no endereço manda e passa
// a ser o lembrado, mas só quando difere do que a aba já abriria (os formulários reenviam o período
// da tela, e esse eco não é escolha). Sair do sistema zera, como lá.
//
// O PERÍODO É UM MÊS SÓ, para as abas do núcleo e as da Rede, e cada uma o usa na medida dela: o
// Caixa do núcleo abre no mês; o Equilíbrio, o Fechamento contábil, A Pagar Produtores, Despesas da
// Rede e Contas da Rede no mês e no ano; o Fluxo e o Caixa da Rede no ano. Pagamentos Cestantes
// trabalha com um DIA, que ela lembra à parte; escolher um dia também muda o mês lembrado. Contas da
// Rede lembra ainda a conta aberta. O núcleo lembrado mora junto de nucleo_do_caixa_em_foco(), que
// é quem o protege.
//
// Desenho: docs/superpowers/specs/2026-12-02-financas-nucleo-filtros-lembrados-design.md
// ============================================================================

if (!defined('FIN_PREF_NUC')) define('FIN_PREF_NUC', 'fin_nuc_pref');
if (!defined('FIN_PREF_MES')) define('FIN_PREF_MES', 'fin_mes_pref');
if (!defined('FIN_PREF_DIA')) define('FIN_PREF_DIA', 'fin_dia_pref');

// O núcleo lembrado, só dígitos, ou ''.
function nucleo_lembrado()
{
	$n = isset($_SESSION[FIN_PREF_NUC]) ? $_SESSION[FIN_PREF_NUC] : '';
	if (!is_string($n) && !is_int($n)) return '';
	return (ctype_digit((string)$n) && (int)$n > 0) ? (string)(int)$n : '';
}

function lembra_nucleo($nuc)
{
	if (!is_string($nuc) && !is_int($nuc)) return;
	if (ctype_digit((string)$nuc) && (int)$nuc > 0) $_SESSION[FIN_PREF_NUC] = (string)(int)$nuc;
}

// O núcleo lembrado que ainda vale para abrir: só para quem alcança todo núcleo, e só se ele
// continua na lista de caixas (núcleo arquivado ou sem caixa sai dela). Fora disso, ''. Quem
// responde por um núcleo só nunca é levado a outro por um lembrado.
function nucleo_lembrado_valido()
{
	if (!alcanca_todo_nucleo()) return '';
	$n = nucleo_lembrado();
	if ($n === '') return '';
	$lista = nucleos_com_caixa();
	return (is_array($lista) && isset($lista[(int)$n])) ? $n : '';
}

// O mês lembrado, 'AAAA-MM', ou '' quando não há (ou o que há não é mês).
function mes_lembrado()
{
	$m = isset($_SESSION[FIN_PREF_MES]) ? $_SESSION[FIN_PREF_MES] : '';
	return mes_valido($m) ? $m : '';
}

function lembra_mes($mes)
{
	if (mes_valido($mes)) $_SESSION[FIN_PREF_MES] = $mes;
}

// O dia lembrado por Pagamentos Cestantes, 'Y-m-d', ou ''.
function dia_lembrado()
{
	$d = isset($_SESSION[FIN_PREF_DIA]) ? $_SESSION[FIN_PREF_DIA] : '';
	return (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : '';
}

// Lembra o dia escolhido em Pagamentos e, com ele, o mês: escolher 12/09 é olhar setembro. Só
// guarda o que a tela aceitaria como data de pagamento (do corte até hoje).
function lembra_dia($dt)
{
	if (!data_aceita_para_pagamento($dt)) return;
	$_SESSION[FIN_PREF_DIA] = $dt;
	lembra_mes(substr($dt, 0, 7));
}

// O DIA COM QUE PAGAMENTOS ABRE quando o endereço não traz um. O dia lembrado, se ele cai no mês
// lembrado; senão o último dia do mês lembrado, sem passar de hoje (no mês corrente, é hoje); e
// hoje quando não há mês lembrado ou a data cairia antes do corte. É a mesma janela de
// data_aceita_para_pagamento(), mas com o $hoje recebido, para os testes não dependerem do relógio.
function dia_padrao_dos_pagamentos($hoje = null)
{
	$hoje  = ($hoje === null) ? date('Y-m-d') : $hoje;
	$mes   = mes_lembrado();
	if ($mes === '') return $hoje;

	$dia = dia_lembrado();
	if ($dia === '' || substr($dia, 0, 7) !== $mes)
		$dia = date('Y-m-t', strtotime($mes . '-01'));
	if ($dia > $hoje) $dia = $hoje;

	$corte = substr(DATA_CORTE_FINANCEIRO, 0, 10);
	return ($dia < $corte) ? $hoje : $dia;
}

// O ano com que o Fluxo abre: o do mês lembrado, ou o corrente.
function ano_padrao_do_fluxo($hoje = null)
{
	$mes = mes_lembrado();
	if ($mes !== '') return (int)substr($mes, 0, 4);
	return (int)substr(($hoje === null) ? date('Y-m-d') : $hoje, 0, 4);
}

// Trocar o ano no Fluxo muda o ano do mês lembrado e mantém o mês; sem mês lembrado, vale o mês
// corrente.
function lembra_ano_do_fluxo($ano, $hoje = null)
{
	if (!is_int($ano) && !(is_string($ano) && ctype_digit($ano))) return;
	$ano = (int)$ano;
	if ($ano < 2000 || $ano > 2200) return;
	$mes = mes_lembrado();
	$mm  = ($mes !== '') ? substr($mes, 5, 2) : substr(($hoje === null) ? date('Y-m-d') : $hoje, 5, 2);
	lembra_mes(sprintf('%04d', $ano) . '-' . $mm);
}

// O mês e o ano com que o Equilíbrio abre: os do mês lembrado, ou os correntes.
function mes_padrao_do_equilibrio($hoje = null)
{
	$mes = mes_lembrado();
	if ($mes === '') $mes = substr(($hoje === null) ? date('Y-m-d') : $hoje, 0, 7);
	return array((int)substr($mes, 5, 2), (int)substr($mes, 0, 4));
}

// Inteiro de um parâmetro que só vale se for número dentro da faixa; senão, null.
function numero_do_pedido_na_faixa($v, $min, $max)
{
	if (!is_string($v) && !is_int($v)) return null;
	if (!ctype_digit((string)$v)) return null;
	$n = (int)$v;
	return ($n >= $min && $n <= $max) ? $n : null;
}

// O MÊS E O ANO DA TELA, para as abas que trabalham com os dois: o Equilíbrio e as abas de Finanças
// da Rede (Fechamento contábil, A Pagar Produtores, Despesas da Rede, Contas da Rede). Sem nenhum dos
// dois no endereço, vale o mês lembrado (ou o corrente). O que vem no endereço manda, mas só vira o
// lembrado se é diferente do que a aba já abriria: os formulários reenviam o mês e o ano da tela em
// todo envio, e esse eco não é escolha. Valor inválido abre o corrente e não grava nada.
function mes_e_ano_da_tela($hoje = null)
{
	$hoje = ($hoje === null) ? date('Y-m-d') : $hoje;
	list($mes_padrao, $ano_padrao) = mes_padrao_do_equilibrio($hoje);
	$mes_pedido = request_get("mes", null);
	$ano_pedido = request_get("ano", null);
	if ($mes_pedido === null && $ano_pedido === null) return array($mes_padrao, $ano_padrao);

	$valido = true;
	$mes = $mes_padrao;
	$ano = $ano_padrao;
	if ($mes_pedido !== null)
	{
		$m = numero_do_pedido_na_faixa($mes_pedido, 1, 12);
		if ($m === null) { $mes = (int)substr($hoje, 5, 2); $valido = false; } else $mes = $m;
	}
	if ($ano_pedido !== null)
	{
		$a = numero_do_pedido_na_faixa($ano_pedido, 2000, 2200);
		if ($a === null) { $ano = (int)substr($hoje, 0, 4); $valido = false; } else $ano = $a;
	}
	if ($valido && ($mes !== $mes_padrao || $ano !== $ano_padrao))
		lembra_mes(sprintf('%04d-%02d', $ano, $mes));
	return array($mes, $ano);
}

// O ANO DA TELA, para as abas que trabalham só com o ano: o Fluxo e o Caixa da Rede. Sem ano no
// endereço, vale o do mês lembrado (ou o corrente). Ano escolhido e diferente do padrão muda o ano do
// mês lembrado e mantém o mês; ano inválido abre o corrente e não grava.
function ano_da_tela($hoje = null)
{
	$hoje   = ($hoje === null) ? date('Y-m-d') : $hoje;
	$padrao = ano_padrao_do_fluxo($hoje);
	$pedido = request_get("ano", null);
	if ($pedido === null) return $padrao;
	$a = numero_do_pedido_na_faixa($pedido, 2000, 2200);
	if ($a === null) return (int)substr($hoje, 0, 4);
	if ($a !== $padrao) lembra_ano_do_fluxo($a, $hoje);
	return $a;
}


// O NÚCLEO DA ABA EQUILÍBRIO DO SALDO (12/12/2026): qualquer um da lista que Finanças vê ($lista, nuc_id => nome, de
// nucleos_com_caixa()). O pedido no endereço, se é um deles; senão o do cadastro da pessoa (o da sessão); senão o primeiro
// da lista. Nunca recusa por causa do pedido, e não lembra nada: o "núcleo lembrado" é de Finanças (lembra_nucleo()).
// Só string e int passam: ?nuc_id[]=1 entrega array.
//
// CONTRATO: o nuc_id (int); 0 com a lista vazia; null quando a lista não carregou.
function nucleo_das_abas_do_saldo($pedido, $lista, $nuc_sessao = null)
{
	if (!is_array($lista)) return null;
	if (!count($lista)) return 0;
	if ($nuc_sessao === null) $nuc_sessao = isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : '';

	foreach (array($pedido, $nuc_sessao) as $c)
		if ((is_string($c) || is_int($c)) && ctype_digit((string)$c) && (int)$c > 0 && isset($lista[(int)$c]))
			return (int)$c;

	$ids = array_keys($lista);
	return (int)$ids[0];
}

// O PERÍODO DAS ABAS DO SALDO (12/12/2026). Quem vê pelo Saldo só escolhe período com dado: do corte do razão
// (DATA_CORTE_FINANCEIRO) ao corrente. Antes do corte o custo do núcleo não existe no razão e a receita sim, e o
// equilíbrio sairia "contribuiu mais do que custou" sem custo nenhum por trás — o mesmo motivo pelo qual o Desempenho do
// Caixa da Rede pula esses meses. As telas de Finanças seguem oferecendo tudo. $hoje e $corte são injetáveis para a suíte.
//
// Os meses, 'AAAA-MM', do corrente ao do corte, o mais recente primeiro. Nunca vazia: com hoje antes do corte, só o dele.
function meses_das_abas_do_saldo($hoje = null, $corte = null)
{
	$hoje  = ($hoje === null) ? date('Y-m-d') : $hoje;
	$corte = ($corte === null) ? DATA_CORTE_FINANCEIRO : $corte;
	$ini = substr($corte, 0, 7);
	$m   = substr($hoje, 0, 7);
	if ($m < $ini) return array($ini);

	$meses = array();
	while ($m >= $ini)
	{
		$meses[] = $m;
		$a = (int)substr($m, 0, 4);
		$n = (int)substr($m, 5, 2) - 1;
		if ($n === 0) { $a--; $n = 12; }
		$m = sprintf('%04d-%02d', $a, $n);
	}
	return $meses;
}

// O mês da aba Equilíbrio, 'AAAA-MM'. O padrão é o lembrado entre as abas (o mesmo de Finanças) ou o corrente, levado para
// dentro da faixa. O pedido no endereço manda quando é mês válido: fora da faixa vai à ponta mais próxima, sem gravar;
// dentro e diferente do padrão, vira o lembrado, como em mes_e_ano_da_tela() — o formulário reenvia o mês em todo envio, e
// esse eco não é escolha. O lembrado fora da faixa (Finanças olhou um mês antes do corte) não é reescrito.
function mes_das_abas_do_saldo($pedido, $hoje = null, $corte = null)
{
	$hoje  = ($hoje === null) ? date('Y-m-d') : $hoje;
	$meses = meses_das_abas_do_saldo($hoje, $corte);
	$max = $meses[0];
	$min = $meses[count($meses) - 1];
	$dentro = function ($m) use ($min, $max) { return ($m < $min) ? $min : (($m > $max) ? $max : $m); };

	$padrao = mes_lembrado();
	$padrao = $dentro($padrao !== '' ? $padrao : substr($hoje, 0, 7));

	if (!mes_valido($pedido)) return $padrao;
	if ($pedido < $min || $pedido > $max) return $dentro($pedido);
	if ($pedido !== $padrao) lembra_mes($pedido);
	return $pedido;
}

// Os anos da aba Caixa da Rede, do corrente ao do corte. Nunca vazia.
function anos_das_abas_do_saldo($hoje = null, $corte = null)
{
	$hoje  = ($hoje === null) ? date('Y-m-d') : $hoje;
	$corte = ($corte === null) ? DATA_CORTE_FINANCEIRO : $corte;
	$ini = (int)substr($corte, 0, 4);
	$fim = (int)substr($hoje, 0, 4);
	return ($fim < $ini) ? array($ini) : range($fim, $ini);
}

// O ano da aba Caixa da Rede: a regra de mes_das_abas_do_saldo(), com o ano do mês lembrado (ano_padrao_do_fluxo()) de
// padrão e lembra_ano_do_fluxo() para gravar. Só int e string de dígitos são pedido.
function ano_das_abas_do_saldo($pedido, $hoje = null, $corte = null)
{
	$hoje = ($hoje === null) ? date('Y-m-d') : $hoje;
	$anos = anos_das_abas_do_saldo($hoje, $corte);
	$max = $anos[0];
	$min = $anos[count($anos) - 1];
	$padrao = min($max, max($min, ano_padrao_do_fluxo($hoje)));

	if (!is_int($pedido) && !(is_string($pedido) && ctype_digit($pedido))) return $padrao;
	$a = (int)$pedido;
	if ($a < $min || $a > $max) return min($max, max($min, $a));
	if ($a !== $padrao) lembra_ano_do_fluxo($a, $hoje);
	return $a;
}

// A TELA ABRIU NO MÊS LEMBRADO (sem mês nem ano no endereço) e ele não é o corrente. As telas da Rede
// que puxam a data do formulário do mês da tela (Despesas da Rede, Contas da Rede) avisam, com o
// caminho para o mês atual, como Pagamentos avisa do dia: quem olhou novembro em outra aba e abre
// Despesas da Rede para lançar uma conta de dezembro não pode ratear em novembro sem perceber.
function periodo_veio_do_lembrado($mes, $ano, $hoje = null)
{
	if (request_get("mes", null) !== null || request_get("ano", null) !== null) return false;
	$hoje = ($hoje === null) ? date('Y-m-d') : $hoje;
	return !((int)$mes === (int)substr($hoje, 5, 2) && (int)$ano === (int)substr($hoje, 0, 4));
}

// A CONTA DA REDE ABERTA por último em Contas da Rede, só dígitos, ou ''. Quem a valida é a tela,
// com conta_de_caixa_da_rede_valida(): conta lembrada que deixou de valer cai na primeira.
if (!defined('FIN_PREF_CON')) define('FIN_PREF_CON', 'fin_con_pref');

function conta_da_rede_lembrada()
{
	$c = isset($_SESSION[FIN_PREF_CON]) ? $_SESSION[FIN_PREF_CON] : '';
	if (!is_string($c) && !is_int($c)) return '';
	return (ctype_digit((string)$c) && (int)$c > 0) ? (string)(int)$c : '';
}

function lembra_conta_da_rede($con)
{
	if (!is_string($con) && !is_int($con)) return;
	if (ctype_digit((string)$con) && (int)$con > 0) $_SESSION[FIN_PREF_CON] = (string)(int)$con;
}
