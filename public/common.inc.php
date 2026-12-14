<?php

require_once(__DIR__ . "/vendor/autoload.php");
require_once("settings.php");

// endurece o cookie de sessão (antes do session_start). Compatível 5.6 → 8.4:
// sem ?? (7.0+) nem forma de array de session_set_cookie_params (7.3+).
$xfp = isset($_SERVER['HTTP_X_FORWARDED_PROTO']) ? $_SERVER['HTTP_X_FORWARDED_PROTO'] : '';
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($xfp === 'https');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_secure', $https ? '1' : '0'); // só exige https quando a requisição é https (local http não quebra)
if (PHP_VERSION_ID >= 70300) ini_set('session.cookie_samesite', 'Lax'); // ini existe a partir do 7.3

session_start();

define('PAGINAPRINCIPAL', "inicio.php");

//nome dos papéis tal como na tabela papeis
define('PAP_ADM',"Administrador");
define('PAP_RESP_NUCLEO',"Responsável por Núcleo");
define('PAP_RESP_PEDIDO',"Responsável por Pedido");
define('PAP_RESP_MUTIRAO',"Responsável pelo Mutirão");
define('PAP_BETA_TESTER',"Beta Tester");
define('PAP_ACOMPANHA_PRODUTOR',"Acompanhamento de Produtor");
define('PAP_ACOMPANHA_RELATORIOS',"Acompanhamento Relatórios");
define('PAP_RESP_ENTREGA',"Responsável Entrega");
define('PAP_RESP_FINANCAS',"Responsável Finanças");
define('PAP_RESP_FINANCAS_NUCLEO',"Responsável Finanças do Núcleo");   // o nome é o da tabela papeis, byte a byte
 

define('ACAO_EXIBIR_LEITURA',0);
define('ACAO_EXIBIR_EDICAO',1);
define('ACAO_SALVAR',2);
define('ACAO_INCLUIR',3);

define('ACAO_EXCLUIR',4);

define('ACAO_CONFIRMAR_PEDIDO',5);
define('ACAO_CANCELAR_PEDIDO',6);
define('ACAO_SALVAR_E_CONFIRMAR_PEDIDO',7);

define('MSG_TIPO_ERRO',3);
define('MSG_TIPO_AVISO',2);
define('MSG_TIPO_INFO',1);
define('MSG_TIPO_SUCESSO',0);

$protocol='http';
if (isset($_SERVER['HTTPS']))
  if (strtoupper($_SERVER['HTTPS'])=='ON')
    $protocol='https';

// Em CLI (cron) não há requisição de onde derivar o host: usa a URL canônica do
// settings.php. Fica vazia se ela não estiver definida — quem monta link em CLI
// precisa conferir, sob pena de enviar e-mail com link quebrado.
if (isset($_SERVER["SERVER_NAME"]))
	define('URL_ABSOLUTA', $protocol . "://" . $_SERVER["SERVER_NAME"] . substr($_SERVER["PHP_SELF"],0,strrpos($_SERVER["PHP_SELF"],"/")));
else
	define('URL_ABSOLUTA', defined('URL_SISTEMA') ? rtrim(URL_SISTEMA,"/") : "");


$meses = array("","janeiro", "fevereiro", "março", "abril", "maio", "junho", "julho", "agosto", "setembro", "outubro", "novembro", "dezembro");

$msg_tipo_erros = array(MSG_TIPO_SUCESSO => "success", MSG_TIPO_INFO => "info", MSG_TIPO_AVISO => "warning", MSG_TIPO_ERRO => "danger");

date_default_timezone_set ('America/Sao_Paulo');

// PHP 8.1+ lança exceções mysqli por padrão; preserva o contrato if(!$res) deste código
mysqli_report(MYSQLI_REPORT_OFF);

$conn_link = @mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME );

if (mysqli_connect_errno()) 
{
	redireciona("bd_fora.php");
}

mysqli_set_charset($conn_link,'utf8');




// Destino seguro para voltar depois do login, lido da requisição atual.
// Devolve "" quando não há destino aproveitável — e aí o login manda para a
// página inicial, como sempre fez.
//
// A validação é a mesma expressão que redireciona() aplica no consumo. É de
// propósito que apareça duas vezes: defesa que só existe na outra ponta é
// defesa só, e esta função não pode nem PRODUZIR um destino que leve para fora
// da aplicação.
function destino_para_voltar()
{
	// POST não se reconstrói pela URL: o corpo se perde, e devolver a tela vazia
	// daria a impressão de que o envio funcionou
	if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'GET') return "";

	$uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : "";
	if ($uri === "") return "";

	$caminho = parse_url($uri, PHP_URL_PATH);
	$alvo    = (is_string($caminho) && $caminho !== "") ? basename($caminho) : "";
	$query   = parse_url($uri, PHP_URL_QUERY);
	if (is_string($query) && $query !== "") $alvo .= '?' . $query;

	// voltar para o próprio login é laço: entra, volta para o login, entra de novo
	if ($alvo === "" || strncmp($alvo, 'login.php', 9) === 0) return "";

	return destino_interno_valido($alvo);
}


// Devolve o alvo se ele for uma página da própria aplicação (nome.php?query), ou
// "" se não for. É a mesma regra que redireciona() aplica no consumo — aqui ela
// existe como função porque o login precisa aplicá-la também ao devolver o valor
// para dentro do formulário.
function destino_interno_valido($alvo)
{
	if (!is_string($alvo) || $alvo === "") return "";
	if (strncmp($alvo, 'login.php', 9) === 0) return "";
	if (!preg_match('#^[A-Za-z0-9_-]+\.php(\?[^\s\'"<>]*)?$#', $alvo)) return "";

	return $alvo;
}


function verifica_seguranca($parametro_validacao = true)
{
	$validado = false;
	$pagina="login.php";

	if(( isset($_SESSION["usr.id"]) && strlen($_SESSION["usr.id"]) ) )
	{
		$sql = "SELECT usr_archive FROM usuarios ";
		$sql.= " WHERE usr_id = " . prep_para_bd($_SESSION["usr.id"]);				
		$res = executa_sql($sql);
		if($res)
		{
			if(mysqli_num_rows($res))
			{
				$row = mysqli_fetch_array($res,MYSQLI_ASSOC);
				if($row["usr_archive"]==1)
				{
					adiciona_mensagem_status(MSG_TIPO_ERRO,"Usuário não possui mais conta.");
					$pagina="login.php?logoff=sim";
				}	
				else
				{
					if(isset($_SESSION[PAP_ADM]) && $_SESSION[PAP_ADM] ) 
					{
						$validado = true;
					}
					else
					{
						$validado = $parametro_validacao;			
					}
					
					if(!$validado)
					{					
						adiciona_mensagem_status(MSG_TIPO_ERRO,"Usuário não possui permissão para a ação executada.");
						$pagina=PAGINAPRINCIPAL;
					}
				}
			}		
		}					 
	}	
	else $pagina="login.php";

	
	if(!$validado )
	{
		// Só o caminho "não está logado" carrega o destino de volta. O de falta de
		// permissão manda para a página inicial e não pode voltar: viraria laço,
		// porque a página que recusou vai recusar de novo.
		if ($pagina === "login.php")
		{
			$volta = destino_para_voltar();
			if ($volta !== "") $pagina .= "?volta=" . urlencode($volta);
		}

		// o header solto que existia aqui saiu: ele definia Location com o valor
		// ANTES da validação do redireciona(), e passou a ser perigoso agora que
		// $pagina pode conter algo vindo da requisição
		redireciona($pagina);
		exit();
	}
}

function redireciona($pagina)
{
	// require_once("registro_visita.inc.php");
	// URL absoluta do PRÓPRIO host (ex.: back_url preenchido com document.referrer):
	// reduz à forma relativa (pagina.php?query) e deixa a validação abaixo decidir.
	if (preg_match('#^https?://#i', $pagina))
	{
		$u = parse_url($pagina);
		$host_req = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
		$host_url = isset($u['host']) ? $u['host'] : '';
		if (isset($u['port'])) $host_url .= ':' . $u['port'];
		if ($host_req !== '' && strcasecmp($host_url, $host_req) === 0)
		{
			$pagina = basename(isset($u['path']) ? $u['path'] : '');
			if (isset($u['query']) && $u['query'] !== '') $pagina .= '?' . $u['query'];
		}
	}
	// só permite alvo relativo da app (nome.php?query); bloqueia esquema (http://),
	// protocol-relative (//) e caracteres perigosos — fecha open-redirect via back_url.
	if (!preg_match('#^[A-Za-z0-9_-]+\.php(\?[^\s\'"<>]*)?$#', $pagina))
	{
		$pagina = PAGINAPRINCIPAL;
	}
	if (!headers_sent())
	{
		header('Location: ' . $pagina);
	}
	// fallback (se a saída já começou) — json_encode escapa corretamente p/ JS e preserva & na URL
	echo("<script>location.href=" . json_encode($pagina) . "</script>");
	exit();
}

function prep_para_bd($texto)
{
		global $conn_link;
		return "'" . mysqli_real_escape_string($conn_link,$texto) . "'";
}


function prep_para_html($texto)
{
		$quebra_linha = array("\r\n", "\n", "\r");
		$sem_special = htmlspecialchars($texto, ENT_QUOTES);
		return str_replace($quebra_linha,'<br />',$sem_special);

}

// escapa texto para saída segura em HTML (uso: echo(h($row['campo'])) )
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }


// O NÚCLEO CUJAS FINANÇAS A SESSÃO CUIDA: o da pessoa, quando ela tem o papel Responsável
// Finanças do Núcleo; 0 quando não tem, quando não há usuário na sessão ou quando o núcleo da
// sessão não é um inteiro positivo. NÃO passa pelo Beta Tester: o papel abre sozinho as finanças
// do próprio núcleo. Sessão aberta antes de o papel existir não tem a chave, daí o empty().
// Mora aqui, e não em financeiro.inc.php, porque a Taxa do núcleo também pergunta, e aquela tela
// não carrega o módulo financeiro.
function nucleo_das_financas_da_sessao()
{
	if (empty($_SESSION['usr.id']) || empty($_SESSION[PAP_RESP_FINANCAS_NUCLEO])) return 0;
	if (!isset($_SESSION['usr.nuc'])) return 0;
	$nuc = $_SESSION['usr.nuc'];
	if (!is_string($nuc) && !is_int($nuc)) return 0;
	if (!ctype_digit((string)$nuc) || (int)$nuc <= 0) return 0;
	return (int)$nuc;
}

// --- senhas: hash bcrypt + verificação com fallback para o hash legado (crypt) ---
function hash_senha($pw) { return password_hash($pw, PASSWORD_DEFAULT); }

function verifica_senha($pw, $hash)
{
	if ($hash === null || $hash === '') return false;
	if (password_verify($pw, $hash)) return true;            // bcrypt
	return hash_equals($hash, crypt($pw, PASSWORD_SALT));    // hash legado (crypt + PASSWORD_SALT)
}

function eh_palavra_temp($pw)
{
	$r = executa_sql("SELECT 1 FROM temp_senhas WHERE pass_nome = " . prep_para_bd($pw) . " LIMIT 1");
	return ($r && mysqli_num_rows($r) > 0);
}

// --- throttling de login: lockout brando ---
function login_bloqueado($email)
{
	$r = executa_sql("SELECT COUNT(*) c FROM login_tentativas WHERE tent_email = " . prep_para_bd($email) . " AND tent_dt > (NOW() - INTERVAL 15 MINUTE)");
	if (!$r) return false;
	$row = mysqli_fetch_array($r, MYSQLI_ASSOC);
	return ($row['c'] >= 5);
}
function registra_tentativa_login($email)
{
	executa_sql("INSERT INTO login_tentativas (tent_email, tent_dt) VALUES (" . prep_para_bd($email) . ", NOW())");
	if (mt_rand(1, 20) === 1) executa_sql("DELETE FROM login_tentativas WHERE tent_dt < (NOW() - INTERVAL 1 DAY)");
}
function limpa_tentativas_login($email)
{
	executa_sql("DELETE FROM login_tentativas WHERE tent_email = " . prep_para_bd($email));
}

// $lado escolhe para onde o balão abre. Sem ele, o Bootstrap abre à direita, e um (i) encostado
// na margem esquerda, no celular, sairia da tela; para baixo, o balão é mantido dentro da largura.
// Só os quatro lados do Bootstrap passam: o valor vai cru para dentro do atributo.
// $no_corpo: o balão é desenhado no corpo da página, e não ao lado do ícone. Serve para ícone dentro
// de título de coluna fixo (position: sticky): ali o balão ficava preso na célula, estreito e fora
// do lugar, piscando por cima do próprio ícone.
function adiciona_popover_descricao($titulo,$texto,$lado=null,$no_corpo=false)
{
	if(isset($texto) && $texto!="")
	{
		$posicao = in_array($lado, array('top', 'bottom', 'left', 'right'), true) ? " data-placement='" . $lado . "'" : "";
		$corpo   = ($no_corpo === true) ? " data-container='body'" : "";
		echo(" <span class='btn-popover' data-content='" .  prep_para_html($texto) . "' data-html='true' data-title='" . $titulo . "' data-trigger='hover'" . $posicao . $corpo . "><i class='glyphicon glyphicon-info-sign'></i></span>");
	}
}

// QUADRO RECOLHÍVEL: o formulário de lançamento que se recolhe pelo título (Caixa do núcleo, Despesas
// da Rede), para quem vem só conferir a lista não rolar por cima dele. Abre como ficou da última vez
// NESTE APARELHO, guardado no navegador com uma chave por tela; na primeira vez, fechado. O HTML sai
// ABERTO, e o script de fecha_quadro_recolhivel(), logo depois do quadro, o fecha antes de a tela
// aparecer: sem JavaScript, nada fica escondido. $forca_aberto abre de qualquer jeito (o rascunho de
// uma gravação que falhou: nada do que foi digitado pode ficar escondido) e não mexe na escolha
// guardada. $selo, quando há, sai logo depois do título, num label azul (o "novo" do Informar
// pagamento). O conteúdo vai entre as duas funções; $id é o do corpo, o mesmo nas duas.
function abre_quadro_recolhivel($id, $chave, $titulo, $explica = '', $forca_aberto = false, $selo = '')
{
	// A faixa inteira do título é o botão (cobre o respiro do panel-heading). O contorno de foco fica
	// para quem navega pelo teclado: depois de um clique, o a:focus do Bootstrap 3 desenharia um
	// retângulo azul em volta da faixa toda.
	echo("<style>\n"
	   . "  .quadro-recolhivel-titulo { display:block; margin:-10px -15px; padding:10px 15px; color:inherit; text-decoration:none; }\n"
	   . "  .quadro-recolhivel-titulo:hover, .quadro-recolhivel-titulo:focus { color:inherit; text-decoration:none; }\n"
	   . "  .quadro-recolhivel-titulo:focus:not(:focus-visible) { outline:none; }\n"
	   . "</style>\n");
	echo("<div class=\"panel panel-default quadro-recolhivel\">\n"
	   . "  <div class=\"panel-heading\">\n"
	   . "    <a href=\"#" . h($id) . "\" id=\"" . h($id) . "-titulo\" class=\"quadro-recolhivel-titulo\" data-toggle=\"collapse\""
	   . " role=\"button\" aria-controls=\"" . h($id) . "\" aria-expanded=\"true\">"
	   . "<i class=\"glyphicon glyphicon-chevron-down\"></i> " . h($titulo)
	   . ($selo !== '' ? " <span class=\"label label-primary\">" . h($selo) . "</span>" : "")
	   . ($explica !== '' ? " <small class=\"text-muted\">" . h($explica) . "</small>" : "") . "</a>\n"
	   . "  </div>\n"
	   . "  <div id=\"" . h($id) . "\" class=\"panel-collapse collapse in\" data-chave=\"" . h($chave) . "\""
	   . ($forca_aberto ? " data-forca-aberto=\"1\"" : "") . ">\n"
	   . "  <div class=\"panel-body\">\n");
}

function fecha_quadro_recolhivel($id)
{
	echo("  </div>\n  </div>\n</div>\n");
	// Abrir ou fechar pelo título grava a escolha; o quadro aberto à força não grava nada. Guardar
	// pode falhar (janela anônima, armazenamento bloqueado): aí vale o padrão, fechado. Os eventos de
	// um collapse de dentro do quadro sobem até o corpo, e por isso só valem os do próprio corpo.
	$js_id = json_encode((string)$id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
	echo("<script type=\"text/javascript\">\n"
	   . "(function () {\n"
	   . "  var corpo = document.getElementById(" . $js_id . ");\n"
	   . "  if (!corpo) return;\n"
	   . "  var titulo = document.getElementById(corpo.id + '-titulo');\n"
	   . "  var chave  = corpo.getAttribute('data-chave');\n"
	   . "  var aberto = corpo.getAttribute('data-forca-aberto') === '1';\n"
	   . "  if (!aberto) { try { aberto = window.localStorage.getItem(chave) === 'aberto'; } catch (e) {} }\n"
	   . "  function marca(sim) {\n"
	   . "    var seta = titulo ? titulo.querySelector('.glyphicon') : null;\n"
	   . "    if (seta) seta.className = 'glyphicon glyphicon-chevron-' + (sim ? 'down' : 'right');\n"
	   . "    if (titulo) titulo.setAttribute('aria-expanded', sim ? 'true' : 'false');\n"
	   . "  }\n"
	   . "  function guarda(sim) { try { window.localStorage.setItem(chave, sim ? 'aberto' : 'fechado'); } catch (e) {} }\n"
	   . "  if (!aberto) corpo.classList.remove('in');\n"
	   . "  marca(aberto);\n"
	   . "  if (window.jQuery) window.jQuery(function ($) {\n"
	   . "    $(corpo).on('show.bs.collapse', function (e) { if (e.target !== corpo) return; marca(true);  guarda(true); })\n"
	   . "            .on('hide.bs.collapse', function (e) { if (e.target !== corpo) return; marca(false); guarda(false); });\n"
	   . "  });\n"
	   . "})();\n"
	   . "</script>\n");
}

	
				


function formata_numero_para_mysql($numero)
{
	return str_replace('_',',',str_replace(',','.',str_replace('.','_',$numero)));
}

function formata_numero_de_mysql($numero)
{
	return str_replace('_','.',str_replace('.',',',str_replace(',','_',$numero)));
}

function formata_moeda($numero)
{
	if(! is_numeric($numero))
	{
		if ( (strpos($numero, ".") != false) && (strpos($numero, ",") != false) )
		{
			$numero = (float) str_replace(',','',$numero);	
		}
	}	
	return number_format($numero, 2, ',', '.');
}



function formata_data_para_mysql($data)
{

	return date_format(date_create_from_format("d/m/Y",$data),"Y-m-d");
}

function formata_data_hora_para_mysql($data)
{
	return date_format(date_create_from_format("d/m/Y G:i",$data),"Y-m-d G:i:00");
}

function prepara_sql_atualizacao($key_field,$fields,$table,$key_value = "") 
{ 
	$key_value_temp = request_get($key_field,$key_value);

    if ($key_value_temp!="") 
	{ 
        $update_fields = array(); 
        foreach ($fields as $field) 
		{ 
			if(isset($_REQUEST[$field]))
			{
            	$update_fields[] = "$field = ". prep_para_bd(($_REQUEST[$field])); 
			}
        } 
        return "UPDATE $table SET " . join(',',$update_fields) .
               " WHERE $key_field = ". prep_para_bd($key_value_temp);
    } 
	else 
	{ 
        $insert_values = array(); 
        foreach ($fields as $field) 
		{ 
			if(isset($_REQUEST[$field]))
			{
            	$insert_values[] = prep_para_bd(($_REQUEST[$field])); 
			}
        } 
        return "INSERT INTO $table (" . join(',',$fields) .  
               ") VALUES (" . join(',',$insert_values) . ')'; 
    } 

} 



function top($titulo = "Sistema de Pedidos Online")
{
	require("header.inc.php"); 
}


function footer()
{
	require("footer.inc.php");
}

function request_get($parametro, $valor_padrao)
{
	$retorno = $valor_padrao;
	if(isset($_POST["$parametro"])) $retorno = $_POST["$parametro"];
	else if(isset($_GET["$parametro"])) $retorno = $_GET["$parametro"];
	return $retorno;
}


function id_inserido()
{
	global $conn_link;
	return mysqli_insert_id($conn_link);	
}

function registros_afetados()
{
	global $conn_link;
	return mysqli_affected_rows($conn_link);	
}


function executa_sql($sql,$aborta_se_erro = 0) {

	global $conn_link;
	
    if(empty($sql) OR !($conn_link)) 
		return 0;
	
   $res = mysqli_query($conn_link, $sql);
   
   if(!$res && $aborta_se_erro) die(mysqli_error($conn_link));

  	//echo "sql = $sql;";
				 
    return $res;
}

function adiciona_mensagem_status($tipo, $texto) 
{
	if(!isset($_SESSION['msg.type'])) $_SESSION['msg.type'] = $tipo;
	else if($_SESSION['msg.type'] < $tipo) $_SESSION['msg.type'] = $tipo; 
	
	if(isset($_SESSION['msg.text']) && $_SESSION['msg.text']!="") $_SESSION['msg.text'] .= "<br />" . $texto;
	else $_SESSION['msg.text'] = $texto;
	
}

function escreve_mensagem_status() 
{
	global $msg_tipo_erros;
  
	if(isset($_SESSION["msg.type"]) && $_SESSION["msg.type"]!=-1 && isset($_SESSION["msg.text"]) && $_SESSION["msg.text"]!="") 
	{
	  ?>

	  <div class="alert alert-<?php echo($msg_tipo_erros[$_SESSION["msg.type"]]);?>">
		<button type="button" class="close" data-dismiss="alert">&times;</button>
		 <?php echo(ltrim($_SESSION["msg.text"]));?>
	  
      </div>
      
	
	  <?php
	  $_SESSION["msg.text"]="";
	  $_SESSION["msg.type"]=-1;	  
	}
}


function get_usr_from_ped_id($ped_id)
{
	$sql = "SELECT ped_usr FROM pedidos WHERE ped_id = " . prep_para_bd($ped_id) ;
	$ped_usr="";
	if($row = mysqli_fetch_array(executa_sql($sql),MYSQLI_ASSOC))
	{
		$ped_usr = $row["ped_usr"];
	}	
	return $ped_usr;
}

function pedido_esta_dentro_do_prazo($ped_id)
{
	$sql = "SELECT cha_dt_max > NOW() as no_prazo FROM chamadas INNER JOIN pedidos on ped_cha = cha_id WHERE ped_id = " . prep_para_bd($ped_id) ;
	$no_prazo = false;
	if($row = mysqli_fetch_array(executa_sql($sql),MYSQLI_ASSOC))
	{
		$no_prazo = $row["no_prazo"];
	}	
	return $no_prazo;
}


function envia_email_cestante($usr_id,$assunto,$corpo_html,$corpo_texto)
{
	$sql = "SELECT usr_email, usr_email_alternativo, usr_nome_curto FROM usuarios WHERE usr_id = " . prep_para_bd($usr_id) ;
	if($row = mysqli_fetch_array(executa_sql($sql),MYSQLI_ASSOC))
	{
		$email_cc = (isset($row["usr_email_alternativo"]) && $row["usr_email_alternativo"]<>"") ? $row["usr_email_alternativo"] : "" ;
		return envia_email($row["usr_nome_curto"],$row["usr_email"],$email_cc, $assunto,$corpo_html,$corpo_texto);
	}
	return false;	
}

function envia_email($dest_nome, $dest_email, $dest_cc, $assunto,$corpo_html,$corpo_texto )
{ 
	// $dest_cc é separado por vírgula
	

	 
	$mail = new PHPMailer\PHPMailer\PHPMailer();

	$mail->IsSMTP();
//	$mail->SMTPDebug = 2;
	$mail->Host = MAIL_HOST;
	$mail->Port = MAIL_PORT;
	$mail->SMTPAuth = true;
	$mail->SMTPSecure = MAIL_SECURE;
	if (MAIL_SECURE == "") { $mail->SMTPAutoTLS = false; }  // PHPMailer 6 tenta STARTTLS sozinho; Mailpit local não tem TLS                 
	$mail->Username = MAIL_USER;
	$mail->Password = MAIL_PASS;
	$mail->From = MAIL_FROM;
	$mail->Sender = MAIL_SENDER;
	$mail->FromName = MAIL_FROM_NAME;
	 
	$mail->AddAddress($dest_email, $dest_nome);
	
	if($dest_cc!="")
	{		
		$emails_cc = explode(',', $dest_cc);
		foreach ($emails_cc as $email_cc)
		{
			$mail->AddCC($email_cc);
		}
	}

	$mail->CharSet = 'UTF-8';  
	$mail->Subject  = $assunto; 
	if($corpo_html=="")
	{
		$mail->IsHTML(false); 
		$mail->Body = $corpo_texto;
	}
	else
	{
		$mail->IsHTML(true); 
		$mail->Body = $corpo_html;
		$mail->AltBody = $corpo_texto;					
	}
	 
	$enviado = $mail->Send();
	 
	$mail->ClearAllRecipients();
	$mail->ClearAttachments();
	$mail->SmtpClose();
	
	 
	return $enviado;
	
}



function gera_primeira_senha_acesso($usr_id)
{
	$codigo = bin2hex(random_bytes(16));
	$res = executa_sql("INSERT INTO usuarioreiniciasenha (pass_usr, pass_codigo) VALUES (" . prep_para_bd($usr_id) . ", " . prep_para_bd($codigo) . ")");
	if(!$res) return false;

	$res2 = executa_sql("SELECT usr_email FROM usuarios WHERE usr_id = " . prep_para_bd($usr_id));
	if(!$res2 || !mysqli_num_rows($res2)) return false;

	$mensagem  = "Sua conta foi criada no " . NOME_SISTEMA . ". Seja bem-vindo(a).\n\n";
	$mensagem .= "Para criar sua senha de acesso, acesse o link abaixo:\n";
	$mensagem .= URL_ABSOLUTA . "/senha_zera.php?ui=" . $usr_id . "&temp=" . urlencode($codigo) . "\n\n";
	$mensagem .= "Ao abrir o link, você poderá definir uma senha de no mínimo 8 caracteres.\n\n";
	$mensagem .= get_texto_interno("txt_email_final_info_conta");

	return envia_email_cestante($usr_id, "Acesso ao " . NOME_SISTEMA, "", $mensagem);
}

function get_hifen_se_zero($valor)
{
	if ($valor=="0,0" || $valor=="0"  || $valor=="0,00") return "-";
	return $valor;
}


function get_ultima_chamada_pelo_tipo($prodt_id)
{
	$cha_id_anterior="";
		
	$sql = "SELECT cha_id FROM chamadas WHERE cha_prodt = " . prep_para_bd($prodt_id) . " ORDER BY cha_dt_entrega DESC limit 1" ;
	if($row = mysqli_fetch_array(executa_sql($sql),MYSQLI_ASSOC))
	{
		$cha_id_anterior = $row["cha_id"];
	}
	return 	$cha_id_anterior;	
}

function get_chamada_anterior($cha_id)
{
	$cha_id_anterior="";
	$cha_id_bd = prep_para_bd($cha_id);
	
	$sql = "SELECT cha_id FROM chamadas WHERE cha_prodt in (SELECT cha_prodt from chamadas where cha_id=" . $cha_id_bd  . ") AND cha_dt_entrega < (SELECT cha_dt_entrega FROM chamadas WHERE cha_id=" . $cha_id_bd  . ") AND cha_id <> " . $cha_id_bd  . " ORDER BY cha_dt_entrega DESC limit 1" ;
	if($row = mysqli_fetch_array(executa_sql($sql),MYSQLI_ASSOC))
	{
		$cha_id_anterior = $row["cha_id"];
	}
	return 	$cha_id_anterior;	
}
  
function importar_estoque_anterior($cha_id)
{
	
	$cha_id_anterior=get_chamada_anterior($cha_id);
	
	if($cha_id_anterior!="")
	{
		$sql = " INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes) ";
		$sql.= " SELECT " . prep_para_bd($cha_id) . ", est_prod, est_prod_qtde_depois ";
		$sql.= " FROM estoque estoque_anterior WHERE estoque_anterior.est_cha = " . prep_para_bd($cha_id_anterior);
		$sql.= " ON DUPLICATE KEY UPDATE est_prod_qtde_antes = estoque_anterior.est_prod_qtde_depois ";
		$res = executa_sql($sql);		
		if($res) return true;
	}
	
	return false;
		
}

function get_texto_interno($nome_interno)
{
	
	$sql="SELECT txt_conteudo_publicado FROM textos where txt_nome_curto = " . prep_para_bd($nome_interno);		
	$res = executa_sql($sql);
	if($res && mysqli_num_rows($res))
	{
		$row = mysqli_fetch_array($res,MYSQLI_ASSOC);
		return $row['txt_conteudo_publicado'];
	}
	return "";
}

function chaprod_recebido_get_sum_dist_quantidade($cha_id)
{
	// função utilizada quando o tipo de chamada não tem mutirão, ou seja, quando no processo não ocorre uma contagem geral 
	// dos produtos recebidos antes da distribuição aos núcleos, então o recebido pela rede passa a ser o somatório 
	// da quantidade recebida pelos núcleos
	
	$sql = "UPDATE chamadaprodutos cp1 ";
	$sql.= "INNER JOIN ";
	$sql.= "( ";
	$sql.= " SELECT chaprod_cha, chaprod_prod, SUM(dist_quantidade) total_acumulado ";
	$sql.= " FROM chamadaprodutos ";
	$sql.= " INNER JOIN chamadas ON cha_id = chaprod_cha ";
	$sql.= " INNER JOIN produtos ON prod_id = chaprod_prod ";
	$sql.= " INNER JOIN distribuicao ON dist_cha = chaprod_cha AND dist_prod = chaprod_prod ";
	$sql.= " WHERE chaprod_cha= " . prep_para_bd($cha_id) .  " AND chaprod_disponibilidade <> '0' AND ";
	$sql.= " prod_ini_validade<=cha_dt_entrega AND prod_fim_validade>=cha_dt_entrega ";
	$sql.= " GROUP BY prod_id ";
	$sql.= ") cp2 ON cp1.chaprod_cha = cp2.chaprod_cha AND cp1.chaprod_prod = cp2.chaprod_prod ";
	$sql.= " SET cp1.chaprod_recebido = cp2.total_acumulado ";
	$sql.= " WHERE cp1.chaprod_cha= " . prep_para_bd($cha_id);		
	$res2 = executa_sql($sql);	
}


function campanha_atualizacao_cadastro()
{
	 $sql = "SELECT usr_nome_completo, usr_associado, DATE_FORMAT(usr_desde,'%d/%m/%Y') usr_desde, usr_atividades FROM usuarios ";
	 $sql.= " WHERE usr_id=". prep_para_bd($_SESSION['usr.id']);
	 $sql.= " AND usr_associado!=0 ";
	 $sql.= " AND (usr_desde IS NULL OR usr_atividades IS NULL OR usr_atividades='a preencher' ) ";	 	 
 	 $res = executa_sql($sql);	
  	 if ($res && mysqli_num_rows($res)) 
	 {	
		$row = mysqli_fetch_array($res,MYSQLI_ASSOC);
		$texto = "Prezad@ <strong>" . $row['usr_nome_completo'] . "</strong>,<br>";
		$texto.= "Por favor, tome um tempo e atualize os seus dados.<br>";
		if(strlen($row['usr_desde'])<6)
		{
			$texto.= "Preencha o campo 'Data de Entrada', que é a data estimada que você entrou na " . NOME_GRUPO_CONSUMO . ".<br>";
		}
		if(strlen($row['usr_atividades'])==0  ||  $row['usr_atividades']=='a preencher' )
		{
			$texto.= "Preencha o campo 'Atuais atividades na " . NOME_GRUPO_CONSUMO . "'.<br>";
		}

		$texto.= "Depois clique no botão 'salvar alterações'.<br>";
	 	adiciona_mensagem_status(MSG_TIPO_AVISO,$texto);
		?>
        	<script language="javascript">
			    alert("ATENÇÃO.\nPara fazer seu pedido é necessário cumprir o compromisso de estar com o cadastro atualizado na <?php echo(NOME_GRUPO_CONSUMO); ?>.\nVeja as informações a seguir e atualize o seu cadastro.");
			</script>
		<?php
		redireciona("cestante.php?action=" . ACAO_EXIBIR_EDICAO . "&usr_id=" . $_SESSION["usr.id"]);
		
	 }
	 
}

function get_cestantes_ativos($dt_ini, $dt_fim, $nuc_id = -1)
{
	$sql="	SELECT usr_id ";
	$sql.="	FROM  ";
	$sql.="	(  ";
	$sql.="	SELECT usr_id, usr_archive ";
	$sql.="	FROM usuarios u LEFT JOIN nucleos ON usr_nuc = nuc_id  ";
	$sql.="	WHERE ";
	if($nuc_id!=-1) $sql.= "usr_nuc =  " . prep_para_bd($nuc_id) . " AND " ;
	$sql.="	usr_dt_atualizacao <=  " . prep_para_bd(formata_data_para_mysql($dt_fim) . " 23:59:59") . "  ";
	$sql.="	UNION  ";
	$sql.="	SELECT a.usrlog_usr usr_id, usrlog_archive usr_archive ";
	$sql.="	FROM usuarios_changelog a  ";
	$sql.="	 INNER JOIN  ";
	$sql.="	  (SELECT usrlog_usr, MAX(usrlog_dt_atualizacao) AS ult_atualizacao  ";
	$sql.="	  FROM usuarios_changelog WHERE usrlog_dt_atualizacao <=  " . prep_para_bd(formata_data_para_mysql($dt_ini) . " 00:00:00") . "  ";
	$sql.="	  GROUP BY usrlog_usr ) AS b  ";
	$sql.="	 ON a.usrlog_usr = b.usrlog_usr AND a.usrlog_dt_atualizacao = b.ult_atualizacao  ";
	$sql.="	 LEFT JOIN nucleos ON usrlog_nuc = nuc_id ";
	if($nuc_id!=-1) $sql.= " WHERE usrlog_nuc =  " . prep_para_bd($nuc_id) . "  ";
	$sql.="	UNION ";
	$sql.="	SELECT usrlog_usr usr_id, usrlog_archive usr_archive ";
	$sql.="	FROM usuarios_changelog  ";
	$sql.="	LEFT JOIN nucleos ON usrlog_nuc = nuc_id  ";
	$sql.="	WHERE ";
	if($nuc_id!=-1) $sql.=" usrlog_nuc =  " . prep_para_bd($nuc_id) . " AND ";
	$sql.=" usrlog_dt_atualizacao >  " . prep_para_bd(formata_data_para_mysql($dt_ini) . " 00:00:00") . " AND usrlog_dt_atualizacao <=  " . prep_para_bd(formata_data_para_mysql($dt_fim) . " 23:59:59") . "  ";
	$sql.="	) uniao_final  ";
	$sql.="	GROUP BY usr_id  ";
	$sql.="	HAVING MIN(usr_archive)=0  ";
	
	$res = executa_sql($sql);

	
	$cestantes = array();
	
	if($res)
	{
		while($row = mysqli_fetch_array($res,MYSQLI_ASSOC))
		{
			$cestantes[] = $row["usr_id"];
		}
	}

	return $cestantes;
}


function echo_digitos_significativos($numero,$se_zero="-")
{
	if($numero<0)
	{
		echo("-");
		$numero*=-1;
	}
	if($numero>0)
	{
		$cont=0;
		$fracao = $numero - floor(round($numero,0));	

		while(abs($fracao) > 0.00001)
		{	
			$fracao=$fracao*10.0;	
			$cont++;	
			$fracao=$fracao - floor(round($fracao,0));	
		}
		
		echo(number_format($numero,$cont,',','.'));		
	}
	else
	{
		echo($se_zero);
	}
}

