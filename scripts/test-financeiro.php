<?php
// Testes do módulo financeiro.
// Não roda direto: use scripts/test-financeiro.sh.
//
// Os dados de teste são criados dentro de uma transação e desfeitos no final:
// o banco local carrega uma cópia real de produção e não pode ser sujado.

$falhas = 0;
$total  = 0;

function verifica($descricao, $condicao, $detalhe = '')
{
    global $falhas, $total;
    $total++;
    if ($condicao) {
        echo "  ok    $descricao\n";
        return;
    }
    $falhas++;
    echo "  FALHA $descricao" . ($detalhe !== '' ? "\n         -> $detalhe" : "") . "\n";
}

function insere($sql)
{
    $res = executa_sql($sql);
    if (!$res) { echo "  ERRO no fixture: $sql\n"; exit(2); }
    return id_inserido();
}

function valor_escalar($sql)
{
    $res = executa_sql($sql);
    if (!$res) return null;
    $row = mysqli_fetch_array($res, MYSQLI_NUM);
    return $row ? $row[0] : null;
}

// Todas as linhas de uma consulta, como arrays associativos; consulta que não roda devolve
// array() — quem compara contra o resultado vai falhar, e o detalhe do teste mostra o vazio.
function todas_as_linhas($sql)
{
    $res = executa_sql($sql);
    $o = array();
    if ($res) while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC)) $o[] = $row;
    return $o;
}

require "/var/www/html/common.inc.php";
// O piso de DATA_CORTE_FINANCEIRO é definido AQUI, antes do require, porque o
// financeiro.inc.php usa if(!defined).
//
// 2014-01-01 não é arbitrário: mantém o fixture de 2014-06-01 (que testa janela de
// preço e congelavel) dentro do alcance, e fica DEPOIS de 2013-01-01, quando o
// produto 1 passa a ter versão. Um piso mais antigo faria o teste da fronteira
// passar pelo motivo errado — a entrega seria excluída pela janela de preço, não
// pelo corte, e as duas causas ficariam indistinguíveis.
define('DATA_CORTE_FINANCEIRO', '2014-01-01 00:00:00');

require "/var/www/html/financeiro.inc.php";
// O comprovante do pagamento informado (etapa 2) mora em arquivo próprio. Guardado por file_exists para a
// suíte rodar, e falhar teste a teste, antes de o arquivo existir.
if (file_exists("/var/www/html/comprovante.inc.php")) require_once "/var/www/html/comprovante.inc.php";
if (file_exists("/var/www/html/informar.inc.php"))    require_once "/var/www/html/informar.inc.php";
// O desenho do Equilíbrio (12/12/2026, as abas do Saldo), em arquivo próprio; guardado como os de cima.
if (file_exists("/var/www/html/equilibrio.inc.php"))  require_once "/var/www/html/equilibrio.inc.php";
if (file_exists("/var/www/html/caixa_rede.inc.php"))  require_once "/var/www/html/caixa_rede.inc.php";
// O papel Responsável Finanças do Núcleo vem de common.inc.php. Guardado ANTES da reserva abaixo,
// para o teste do nome exato não passar por causa dela; a reserva só deixa a suíte rodar, e
// falhar teste a teste, num código que ainda não define o papel.
$papel_fin_nuc_no_codigo = defined('PAP_RESP_FINANCAS_NUCLEO');
if (!$papel_fin_nuc_no_codigo) define('PAP_RESP_FINANCAS_NUCLEO', 'Responsável Finanças do Núcleo');

echo "\nrazao\n";

mysqli_begin_transaction($conn_link);

// A transação é nossa: avisa o módulo, senão lanca_transacao abre um BEGIN
// aninhado — que no MySQL faz COMMIT implícito desta e o rollback do fim não
// desfaz nada.
$financeiro_em_transacao = true;

// ---------------------------------------------------------------------------
// Núcleos e produtores DESCARTÁVEIS, criados aqui dentro da transação.
//
// Antes a suíte pendurava as contas de teste em ids fixos da cópia (núcleo 2, 3,
// 21; produtor 2, 3, 10). Isso a fazia depender de `contas` estar VAZIA, e produção
// nunca vai estar — assim que o módulo entrar, todo núcleo e produtor ativo terá a
// sua conta, e a UNIQUE de con_nuc/con_forn passaria a recusar os INSERTs do
// fixture.
//
// Pior que o incômodo: com aquelas contas já existentes, o teste da chave reservada
// passava pelo motivo ERRADO. Ele espera null de cria_conta(), e o null viria da
// UNIQUE de con_nuc em vez da regra da chave — verde sem testar nada.
//
// Entidades próprias resolvem os dois: o vínculo é garantidamente livre, e elas são
// ATIVAS, o que importa porque contas_de_destino() exclui núcleo e produtor
// arquivados. Tudo desfeito no rollback.
$nuc_livre = array();
for ($i = 0; $i < 4; $i++)
    $nuc_livre[] = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive)
        VALUES ('nucteste$i', 'Nucleo de teste $i', 0)");

$forn_livre = array();
for ($i = 0; $i < 3; $i++)
    $forn_livre[] = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
        VALUES (1, 'fornteste$i', 'Produtor de teste $i', 0)");

$con_a = insere("INSERT INTO contas (con_tipo, con_nome) VALUES ('rede','Teste A')");
$con_b = insere("INSERT INTO contas (con_tipo, con_nome) VALUES ('rede','Teste B')");

$tra = lanca_transacao('2026-08-01 10:00:00', 'ajuste', $con_a, $con_b, 100.00,
                       'teste de lancamento', array('obs' => 'unitario'));

verifica("lanca_transacao devolve o id da transacao",
    is_numeric($tra) && $tra > 0, var_export($tra, true));

verifica("a conta debitada fica negativa",
    saldo_da_conta($con_a) == -100.00, "saldo = " . saldo_da_conta($con_a));

verifica("a conta creditada fica positiva",
    saldo_da_conta($con_b) == 100.00, "saldo = " . saldo_da_conta($con_b));

verifica("a transacao gerou exatamente duas pernas",
    (int)valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = $tra") === 2);

verifica("valor zero ou negativo é recusado",
    lanca_transacao('2026-08-01 10:00:00','ajuste',$con_a,$con_b,0,'x') === null
    && lanca_transacao('2026-08-01 10:00:00','ajuste',$con_a,$con_b,-5,'x') === null);

verifica("transferir de uma conta para ela mesma é recusado",
    lanca_transacao('2026-08-01 10:00:00','ajuste',$con_a,$con_a,10,'x') === null);

// O invariante roda sobre a base inteira, não só sobre o fixture: se qualquer
// transação já gravada estiver torta, este teste acusa.
$tortas = transacoes_desbalanceadas();
verifica("nenhuma transacao da base esta desbalanceada",
    count($tortas) === 0, "tra_id fora: " . implode(",", array_slice($tortas, 0, 5)));

// As duas quebras abaixo vão à mão: lanca_transacao nunca produz transação sem
// par de pernas, e é justamente esse estado que o invariante tem de pegar. Vêm
// DEPOIS da varredura acima, que exige a base coerente.
$tra_sem_perna = insere("INSERT INTO transacoes (tra_dt, tra_tipo, tra_historico, tra_usr_registro)
    VALUES ('2026-08-01 10:00:00','ajuste','teste sem perna',0)");

verifica("transacao sem perna nenhuma é acusada",
    in_array($tra_sem_perna, transacoes_desbalanceadas()),
    "tra_id $tra_sem_perna nao apareceu na varredura");

$tra_uma_perna = insere("INSERT INTO transacoes (tra_dt, tra_tipo, tra_historico, tra_usr_registro)
    VALUES ('2026-08-01 10:00:00','ajuste','teste uma perna',0)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_uma_perna, $con_a, 10.00)");

verifica("transacao com uma perna só é acusada",
    in_array($tra_uma_perna, transacoes_desbalanceadas()),
    "tra_id $tra_uma_perna nao apareceu na varredura");

// Três pernas que somam zero: o total fecha e mesmo assim não é partida dobrada.
// É o único caso em que a soma está certa e só a contagem denuncia.
$tra_tres_pernas = insere("INSERT INTO transacoes (tra_dt, tra_tipo, tra_historico, tra_usr_registro)
    VALUES ('2026-08-01 10:00:00','ajuste','teste tres pernas',0)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_tres_pernas, $con_a, -10.00)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_tres_pernas, $con_b,   4.00)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_tres_pernas, $con_b,   6.00)");

verifica("transacao com três pernas, mesmo somando zero, é acusada",
    in_array($tra_tres_pernas, transacoes_desbalanceadas()),
    "tra_id $tra_tres_pernas nao apareceu na varredura");

// Desfaz as quebras deliberadas para o resto do arquivo — e as tarefas que vierem
// acrescentar teste aqui — voltar a ver uma base coerente.
executa_sql("DELETE FROM lancamentos WHERE lan_tra IN ($tra_uma_perna, $tra_tres_pernas)");
executa_sql("DELETE FROM transacoes WHERE tra_id IN ($tra_sem_perna, $tra_uma_perna, $tra_tres_pernas)");

// Confere só as três quebras deste fixture, não a base inteira: quebra alheia já
// é assunto da varredura lá de cima, e contar duas vezes daria duas falhas para
// uma causa só.
$ainda_tortas = array_intersect(transacoes_desbalanceadas(),
    array($tra_sem_perna, $tra_uma_perna, $tra_tres_pernas));

verifica("desfeitas as quebras, nenhuma delas sobra na varredura",
    count($ainda_tortas) === 0, "sobrou: " . implode(",", $ainda_tortas));

echo "\ncontas\n";

$usr_t = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Teste Conta','tconta','teste-conta@dev.local','x','0',1)");

verifica("cestante sem movimento nao tem conta criada a toa",
    conta_do_cestante($usr_t) === null);

$con_t = conta_do_cestante($usr_t, true);
verifica("conta do cestante e criada quando pedida",
    is_numeric($con_t) && $con_t > 0, var_export($con_t, true));

// O runner conta linhas antes e depois, mas este bloco roda dentro da transação:
// nada do que ele grava chega lá. Conferir a linha que nasceu é o único jeito de
// pegar uma conta criada com o tipo certo e o vínculo errado — ou o contrário.
verifica("a conta nasce com tipo cestante e vinculada ao usuario",
    valor_escalar("SELECT COUNT(*) FROM contas WHERE con_id = " . (int)$con_t
        . " AND con_tipo = 'cestante' AND con_usr = " . (int)$usr_t) == 1);

verifica("chamar de novo devolve a mesma conta, nao cria outra",
    conta_do_cestante($usr_t, true) == $con_t);

verifica("conta nova nasce zerada",
    saldo_da_conta($con_t) == 0.0);

// A busca da conta do cestante é só por con_usr, e estes dois testes é que
// seguram isso. Um filtro por coluna editável — con_tipo ou con_archive — faria
// a busca errar, o INSERT seguinte bater na UNIQUE conta_usuario, e
// conta_do_cestante devolver null: o cestante ficaria SEM CONTA para sempre, com
// lanca_transacao recebendo null e deixando de gravar calado. Falha silenciosa e
// permanente, que é a pior combinação num razão.
//
// Cada teste devolve a coluna ao valor original: o que vem depois tem de ver a
// conta como ela nasceu.
executa_sql("UPDATE contas SET con_tipo = 'rede' WHERE con_id = " . (int)$con_t);
verifica("con_tipo adulterado nao faz a conta do cestante sumir",
    conta_do_cestante($usr_t) == $con_t,
    "esperado $con_t · veio " . var_export(conta_do_cestante($usr_t), true));
executa_sql("UPDATE contas SET con_tipo = 'cestante' WHERE con_id = " . (int)$con_t);

// O comentário da função sempre afirmou que conta arquivada tem de ser achada,
// mas nada testava: um `AND con_archive = 0` acrescentado por engano passaria
// verde, com o mesmo desfecho do caso acima.
executa_sql("UPDATE contas SET con_archive = 1 WHERE con_id = " . (int)$con_t);
verifica("conta arquivada continua sendo encontrada",
    conta_do_cestante($usr_t) == $con_t,
    "esperado $con_t · veio " . var_export(conta_do_cestante($usr_t), true));
executa_sql("UPDATE contas SET con_archive = 0 WHERE con_id = " . (int)$con_t);

// Chave reservada em tipo que não é o dono dela. É a coerência que faltava:
// con_chave entrou como campo livre ("qualquer tipo pode ter uma chave") e a
// busca de conta_da_rede() de propósito não filtra con_tipo. Juntas, as duas
// decisões deixavam 'rede_principal' caber numa conta de núcleo — e aí
// conta_da_rede() devolveria essa linha de núcleo como a conta principal da Rede.
//
// Vem ANTES de a conta da Rede existir, e isso é essencial: com 'rede_principal'
// já gravada, a UNIQUE KEY conta_chave recusaria o INSERT sozinha e a asserção
// passaria verde mesmo com a regra removida — exatamente o falso-verde que a
// UNIQUE conta_usuario já produziu uma vez nesta suíte. A contagem entra na
// mesma asserção para o teste não depender de nenhum outro.
$contas_antes_reserva = (int)valor_escalar("SELECT COUNT(*) FROM contas");

verifica("chave reservada e recusada em tipo que nao e o dono",
    cria_conta('nucleo',      array('con_nuc'  => $nuc_livre[0],  'con_chave' => 'rede_principal')) === null
    && cria_conta('produtor', array('con_forn' => $forn_livre[0], 'con_chave' => 'rede_principal')) === null
    && (int)valor_escalar("SELECT COUNT(*) FROM contas") === $contas_antes_reserva);


// A guarda de chave reservada compara em PHP, byte a byte; a busca de
// conta_da_rede() compara em MySQL. Enquanto con_chave era utf8_general_ci — que
// dobra caixa E acento — as duas discordavam sobre o que é "a mesma chave", e o
// ataque passava pela fresta: nenhuma das variantes abaixo é 'rede_principal'
// para o PHP, mas todas eram para o SQL. A conta de núcleo era aceita e
// conta_da_rede() devolvia ELA. Com con_chave em utf8_bin, guarda, `=` e UNIQUE
// passam a concordar por construção.
//
// Testar só o literal exato — como a primeira versão deste bloco fazia — deixava
// a rede de regressão com o mesmo furo da regra. Por isso as variantes.
//
// Vêm ANTES de a conta da Rede existir: é a única janela em que o ataque
// funciona, porque depois a UNIQUE recusaria a colisão.
$variantes_chave = array('REDE_PRINCIPAL', 'rede_principál', 'ReDe_PrInCiPaL');
$contas_variantes = array();
// Cada variante tem o seu núcleo de verdade. Com um id inventado (101, 102, 103), o núcleo que
// outra seção cria MAIS ADIANTE nesta rodada podia receber o mesmo id, e o caixa dele não nascia
// (UNIQUE de con_nuc): seções inteiras falhavam sem causa à vista. O id de cada rodada anda,
// porque o rollback não devolve o auto-incremento e o mysqld reciclado recomeça do maior id + 1;
// por isso a falha aparecia numa rodada e sumia na seguinte.
foreach ($variantes_chave as $i => $variante)
{
    $nuc_variante = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive)
        VALUES ('nucvariante$i', 'Nucleo da variante $i', 0)");
    $contas_variantes[$variante] = cria_conta('nucleo',
        array('con_nuc' => $nuc_variante, 'con_chave' => $variante));
}

// Sob utf8_general_ci as três colidem entre si e com a chave real, então a UNIQUE
// recusa da segunda em diante e vêm nulls — este teste já acusa a colação errada.
verifica("variantes da chave reservada sao chaves distintas, nao a mesma",
    count(array_filter($contas_variantes)) === count($variantes_chave),
    "criadas: " . json_encode($contas_variantes));


// Duas chamadas, os dois valores guardados: a segunda tem de ACHAR a primeira.
// Se o acento de 'Rede Ecológica' se perdesse na gravação, a busca por nome
// erraria e viria um id novo — é este teste que prova o ida-e-volta em utf8.
$con_rede  = conta_da_rede();
$con_rede2 = conta_da_rede();

verifica("a conta da Rede existe ou e criada",
    is_numeric($con_rede) && $con_rede > 0, var_export($con_rede, true));

verifica("a segunda chamada acha a mesma conta da Rede, nao cria outra",
    $con_rede2 == $con_rede, "primeira = " . var_export($con_rede, true)
        . " · segunda = " . var_export($con_rede2, true));

verifica("a conta da Rede nasce com tipo, nome e chave estavel",
    valor_escalar("SELECT COUNT(*) FROM contas WHERE con_id = " . (int)$con_rede
        . " AND con_tipo = 'rede' AND con_nome = 'Rede Ecológica'"
        . " AND con_chave = 'rede_principal'") == 1);

// O teste que fecha o buraco: com as variantes gravadas, conta_da_rede() tem de
// devolver a conta CERTA e nunca uma delas. Sob utf8_general_ci a busca por
// 'rede_principal' casava com a primeira variante e era ela que voltava — uma
// conta de núcleo servindo de contraparte dos débitos de entrega.
verifica("nenhuma variante da chave e devolvida como a conta da Rede",
    $con_rede > 0 && !in_array($con_rede, $contas_variantes, true),
    "conta_da_rede() = " . var_export($con_rede, true)
        . " · variantes = " . json_encode($contas_variantes));

// BINARY força a comparação byte a byte independente da colação da coluna: se a
// linha devolvida não tiver exatamente a chave, este teste acusa mesmo que a
// colação volte a dobrar caixa e acento.
verifica("a conta devolvida tem a chave byte a byte exata",
    valor_escalar("SELECT COUNT(*) FROM contas WHERE con_id = " . (int)$con_rede
        . " AND con_chave = BINARY 'rede_principal'") == 1);


// Identidade não é rótulo. Renomear a conta principal é coisa que a administração
// pode fazer pela tela; com a busca por con_nome, como era antes, a chamada
// seguinte não acharia mais a conta e cairia no INSERT — nasceria uma SEGUNDA
// conta principal e os débitos de entrega passariam a ter duas contrapartes.
//
// O que a asserção observa é que a busca continua achando a MESMA conta. Sob a
// volta para busca por nome ela falha de todo jeito: com a UNIQUE KEY no lugar,
// o INSERT da segunda conta é recusado e conta_da_rede() devolve null; sem a
// chave única, devolveria um id diferente. Nos dois casos, diferente de
// $con_rede.
executa_sql("UPDATE contas SET con_nome = 'Rede Ecologica (renomeada na mao)'
             WHERE con_id = " . (int)$con_rede);

verifica("renomear a conta da Rede nao faz a busca perder a conta",
    conta_da_rede() == $con_rede,
    "antes = " . var_export($con_rede, true)
        . " · depois = " . var_export(conta_da_rede(), true));

// A UNIQUE KEY conta_chave é o que impede duas contas com a mesma identidade.
// Sem ela — um ALTER que tivesse acrescentado só a coluna — todo o resto da
// suíte seguiria verde: este é o único teste que acusa a chave faltando no banco.
//
// A chave aqui é NÃO reservada de propósito. Com 'rede_principal', a regra de
// chave reservada recusaria antes de o SQL sair, e o teste passaria verde mesmo
// sem índice nenhum — deixaria de falar do banco e passaria a falar da validação,
// que já tem teste próprio logo abaixo.
$con_chave_a = cria_conta('nucleo', array('con_nuc' => $nuc_livre[1], 'con_chave' => 'teste_chave_unica'));

verifica("chave repetida e recusada pelo banco",
    is_numeric($con_chave_a) && $con_chave_a > 0
    && cria_conta('produtor', array('con_forn' => $forn_livre[1], 'con_chave' => 'teste_chave_unica')) === null,
    "primeira conta = " . var_export($con_chave_a, true));

// Usuários novos, ainda sem conta: as recusas abaixo têm de vir da validação, e
// não da UNIQUE KEY conta_usuario. Reusando $usr_t, que já ganhou conta lá em
// cima, o INSERT falha por chave duplicada e a asserção passa sem provar nada —
// foi o que aconteceu com "rotulo vazio", que ficou verde com o crivo removido.
$usr_t2 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Teste Conta 2','tconta2','teste-conta-2@dev.local','x','0',1)");
$usr_t3 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Teste Conta 3','tconta3','teste-conta-3@dev.local','x','0',1)");

// Coerência entre con_tipo e o campo de vínculo: o MySQL 5.6 aceita CHECK e o
// ignora em silêncio, então quem barra é cria_conta. A contagem em volta das
// recusas garante que elas acontecem ANTES do INSERT — sem ela, um refactor que
// movesse a validação para depois passaria despercebido.
$contas_antes = (int)valor_escalar("SELECT COUNT(*) FROM contas");

verifica("tipo de conta fora da lista e recusado",
    cria_conta('carteira', array('con_nome' => 'Tipo Inventado')) === null);

verifica("conta da rede sem nome e recusada",
    cria_conta('rede') === null
    && cria_conta('rede', array('con_nome' => '   ')) === null);

verifica("cestante sem usuario e recusado",
    cria_conta('cestante') === null
    && cria_conta('cestante', array('con_nome' => 'sem usuario')) === null);

// O crivo vale para TODO campo informado, não só para o exigido. Sem estes dois,
// a conta sairia coerente na coluna que o tipo pede e torta em outra — e, como
// con_nuc e con_forn têm UNIQUE KEY, o '' virado 0 só estouraria mais tarde, num
// INSERT sem relação nenhuma com a causa.
verifica("vinculo de outro tipo na mesma conta e recusado",
    cria_conta('cestante', array('con_usr' => $usr_t2, 'con_forn' => 3)) === null
    && cria_conta('rede', array('con_nome' => 'Rede com nucleo', 'con_nuc' => 1)) === null);

// Com os vínculos mutuamente exclusivos, o único campo que pode acompanhar outro
// é con_nome — e ele passa pelo mesmo crivo do exigido, não por um mais frouxo.
verifica("rotulo vazio e recusado mesmo num tipo que nao o exige",
    cria_conta('cestante', array('con_usr' => $usr_t3, 'con_nome' => '   ')) === null);

verifica("nenhuma conta foi gravada pelas recusas",
    (int)valor_escalar("SELECT COUNT(*) FROM contas") === $contas_antes,
    "antes = $contas_antes · depois = " . valor_escalar("SELECT COUNT(*) FROM contas"));

// Fecham os quatro tipos: cestante e rede saíram exercitados lá em cima, núcleo e
// produtor só existiam no mapa. Confirmam que a montagem genérica das colunas
// serve a vínculos além do primeiro, e que o rótulo acompanha um tipo que não o
// exige. Vêm DEPOIS da contagem acima, que exige que nada tenha sido gravado.
// Núcleo 21 e produtor 10 são ATIVOS de propósito (o 2 já é usado acima): contas_de_destino() não lista
// conta de núcleo ou produtor arquivado, e o fixture antes usava o núcleo 1 e o
// produtor 1, os dois arquivados nesta cópia. Passava porque não havia o filtro; com
// ele, o destino sumia da lista e registra_pagamento() recusava o pagamento — a
// falha aparecia nos testes de pagamento, longe de onde a causa estava.
$con_nuc_t = cria_conta('nucleo', array('con_nuc' => $nuc_livre[2], 'con_nome' => 'Teste Nucleo'));
verifica("conta de nucleo nasce com o vinculo e o rotulo",
    valor_escalar("SELECT COUNT(*) FROM contas WHERE con_id = " . (int)$con_nuc_t
        . " AND con_tipo = 'nucleo' AND con_nuc = " . (int)$nuc_livre[2] . " AND con_nome = 'Teste Nucleo'") == 1,
    var_export($con_nuc_t, true));

$con_forn_t = cria_conta('produtor', array('con_forn' => $forn_livre[2]));
verifica("conta de produtor nasce com o vinculo",
    valor_escalar("SELECT COUNT(*) FROM contas WHERE con_id = " . (int)$con_forn_t
        . " AND con_tipo = 'produtor' AND con_forn = " . (int)$forn_livre[2]) == 1,
    var_export($con_forn_t, true));

echo "\ndebito derivado\n";

// O débito é derivado da entrega, e o preço é o da ÉPOCA dela: produtos guarda
// uma linha por versão do produto (prod_id NÃO é único) e é a janela de validade
// que casa a versão certa com cha_dt_entrega.
//
// Os valores esperados não são literais aqui: o banco é cópia de produção e o
// preço do produto 1 muda na próxima carga. Vêm de uma consulta DIFERENTE da que
// a implementação faz — "a última versão que começou até a data" —, para o teste
// não repetir a regra que deveria estar conferindo. Se a implementação perder a
// janela de validade, ela soma TODAS as versões do produto e o valor não bate.
$preco_hoje  = (float)valor_escalar("SELECT prod_valor_venda FROM produtos WHERE prod_id = 1
    AND prod_ini_validade <= NOW() - INTERVAL 3 DAY ORDER BY prod_ini_validade DESC LIMIT 1");
$margem_hoje = (float)valor_escalar("SELECT prod_valor_venda_margem FROM produtos WHERE prod_id = 1
    AND prod_ini_validade <= NOW() - INTERVAL 3 DAY ORDER BY prod_ini_validade DESC LIMIT 1");
$preco_2014  = (float)valor_escalar("SELECT prod_valor_venda FROM produtos WHERE prod_id = 1
    AND prod_ini_validade <= '2014-06-01 00:00:00' ORDER BY prod_ini_validade DESC LIMIT 1");

// Chamada com prazo contábil no futuro: ainda pode mudar, logo não é congelável.
$cha_t = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY, 0.10, NOW() + INTERVAL 5 DAY)");

// Chamada velha, com o prazo contábil já vencido: congelável, e com preço de 2014.
$cha_velha = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, '2014-06-01 10:00:00', '2014-05-20 10:00:00', '2014-05-28 10:00:00', 0.10, '2014-07-01 10:00:00')");

// Chamada com pedido em aberto: entrega registrada, mas o pedido não foi fechado.
$cha_aberta = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY, 0.10, NOW() + INTERVAL 5 DAY)");

// Chamada fechada em que nada foi entregue. É o caso mais comum da base: na
// conferência contra o Quadro apareceram 576 dessas em 28 cestantes. O Quadro
// imprime a linha com 0,00 porque a tela é uma grade; o débito derivado omite,
// porque quem não recebeu nada não deve nada.
$cha_zero = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY, 0.10, NOW() + INTERVAL 5 DAY)");

// O produto 2 entra na chamada marcado como INDISPONÍVEL e mesmo assim ganha
// entrega registrada. É o estado que existe na base de produção e que o Quadro
// de Cestantes ignora — se o débito derivado o contasse, divergiria da tela.
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_t, 1, 2)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_t, 2, 0)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_velha, 1, 2)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_aberta, 1, 2)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_zero, 1, 2)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_zero, 2, 2)");

// Associado: paga o preço de venda e a taxa por cima.
$ped_t = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t, 1, 1, $cha_t, '1')");
// Não associado, na MESMA chamada: paga o preço com margem e não paga taxa.
$ped_t2 = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t2, 0, 1, $cha_t, '1')");
$ped_velho = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t, 1, 1, $cha_velha, '1')");
$ped_aberto = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t, 1, 1, $cha_aberta, '0')");
$ped_zero = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t, 1, 1, $cha_zero, '1')");

// Pediu 5, recebeu 2: o débito é do que foi entregue.
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($ped_t, 1, 5, 2)");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($ped_t, 2, 3, 3)");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($ped_t2, 1, 5, 2)");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($ped_velho, 1, 5, 2)");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($ped_aberto, 1, 5, 2)");
// Pedido fechado sem entrega: as duas formas que a base guarda — NULL (a tela de
// entrega nunca foi preenchida) e 0 (foi preenchida com zero).
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($ped_zero, 1, 5, NULL)");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($ped_zero, 2, 3, 0)");

$deb = debitos_derivados($usr_t);
$linha = null;
$linha_velha = null;
$linha_aberta = null;
$linha_zero = null;
foreach ($deb as $d)
{
    if ($d['cha_id'] == $cha_t)      $linha        = $d;
    if ($d['cha_id'] == $cha_velha)  $linha_velha  = $d;
    if ($d['cha_id'] == $cha_aberta) $linha_aberta = $d;
    if ($d['cha_id'] == $cha_zero)   $linha_zero   = $d;
}

verifica("o debito derivado aparece para a chamada entregue",
    $linha !== null, "nenhuma linha para cha_id=$cha_t");

// Pediu 5, recebeu 2 — os dois números são diferentes de propósito: com
// pedprod_quantidade no lugar de pedprod_entregue o valor seria 5 * o preço.
verifica("o valor considera a quantidade entregue, nao a pedida",
    $linha && round($linha['valor_entregue'], 2) == round(2 * $preco_hoje, 2),
    $linha ? "valor_entregue={$linha['valor_entregue']} esperado=" . round(2 * $preco_hoje, 2)
           : var_export($linha, true));

verifica("associado paga taxa sobre o entregue, somada ao valor",
    $linha && round($linha['taxa'], 2) == round(2 * $preco_hoje * 0.10, 2)
    && round($linha['valor'], 2) == round($linha['valor_entregue'] + $linha['taxa'], 2),
    $linha ? "taxa={$linha['taxa']} entregue={$linha['valor_entregue']} valor={$linha['valor']}" : '');

verifica("com prazo contabil no futuro a chamada ainda nao e congelavel",
    $linha && !$linha['congelavel']);

verifica("com prazo contabil vencido a chamada e congelavel",
    $linha_velha && $linha_velha['congelavel'],
    var_export($linha_velha, true));

// ---------------------------------------------------------------------------
// Piso da data de corte: entrega anterior à entrada em operação não vira débito.
// A suíte roda com DATA_CORTE_FINANCEIRO = 2014-01-01 (definida no topo), então
// o par abaixo cerca exatamente essa fronteira.
// ---------------------------------------------------------------------------
$cha_antes_corte = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, '2013-12-31 23:59:59', '2013-12-01 10:00:00', '2013-12-20 10:00:00', 0.10, '2014-01-20 10:00:00')");
$cha_no_corte = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, '2014-01-01 00:00:00', '2013-12-01 10:00:00', '2013-12-20 10:00:00', 0.10, '2014-01-20 10:00:00')");

// Cestante PRÓPRIO para o corte. Pendurar estas duas entregas no $usr_t poluiria
// os testes de extrato, que conferem contagem e posição exatas das linhas dele.
$usr_corte = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Teste Corte', 'corte', 'testecorte@dev.local', 'x', '0', 1)");

foreach (array($cha_antes_corte, $cha_no_corte) as $c_corte)
{
    insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($c_corte, 1, 2)");
    $ped_corte = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
        VALUES ($usr_corte, 1, 1, $c_corte, '1')");
    insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
        VALUES ($ped_corte, 1, 2, 2)");
}

$deb_corte = debitos_derivados($usr_corte);
$chas_corte = array();
foreach ((array)$deb_corte as $d) $chas_corte[$d['cha_id']] = true;

verifica("entrega ANTERIOR a data de corte nao vira debito",
    !isset($chas_corte[$cha_antes_corte]),
    "cha $cha_antes_corte (2013-12-31) apareceu, e o corte e 2014-01-01");

verifica("entrega NA data de corte vira debito",
    isset($chas_corte[$cha_no_corte]),
    "cha $cha_no_corte (2014-01-01) nao apareceu");

// O extrato TEM de repassar o congelavel: a tela marca "a confirmar" e esse aviso é
// sobre o valor PODER MUDAR, não sobre estar lançado. Sem o campo, toda linha
// derivada levava o aviso — 606 das 679 chamadas do cestante 101 já estão fechadas.
$ext_cong = extrato_do_cestante($usr_t);
$deriv_cong = array();
foreach ((array)$ext_cong as $l) if ($l['situacao'] === 'derivado') $deriv_cong[$l['cha']] = $l;

verifica("o extrato repassa congelavel nas linhas derivadas",
    isset($deriv_cong[$cha_t]) && array_key_exists('congelavel', $deriv_cong[$cha_t]),
    var_export(isset($deriv_cong[$cha_t]) ? $deriv_cong[$cha_t] : null, true));

verifica("chamada de prazo vencido chega ao extrato como congelavel",
    isset($deriv_cong[$cha_velha]) && $deriv_cong[$cha_velha]['congelavel'] === true,
    var_export(isset($deriv_cong[$cha_velha]) ? $deriv_cong[$cha_velha]['congelavel'] : null, true));

verifica("chamada de prazo no futuro chega ao extrato como NAO congelavel",
    isset($deriv_cong[$cha_t]) && $deriv_cong[$cha_t]['congelavel'] === false,
    var_export(isset($deriv_cong[$cha_t]) ? $deriv_cong[$cha_t]['congelavel'] : null, true));

// O preço tem de ser o da data da entrega, não o de hoje. A guarda de desigualdade
// está na mesma asserção porque, se as duas versões do produto tivessem o mesmo
// preço, o teste passaria sem exercitar nada.
verifica("o preco e o vigente na data da entrega, nao o de hoje",
    $preco_2014 > 0 && $preco_2014 != $preco_hoje
    && $linha_velha && round($linha_velha['valor_entregue'], 2) == round(2 * $preco_2014, 2),
    "preco_2014=$preco_2014 preco_hoje=$preco_hoje entregue="
        . ($linha_velha ? $linha_velha['valor_entregue'] : 'sem linha'));

// O Quadro de Cestantes descarta o produto marcado indisponível na chamada. A
// primeira condição confere que o fixture criou mesmo esse estado — sem ela, o
// teste ficaria verde por não haver o que descartar.
$entregue_indisponivel = (float)valor_escalar("SELECT pedprod_entregue FROM pedidoprodutos
    WHERE pedprod_ped = " . (int)$ped_t . " AND pedprod_prod = 2");

verifica("produto indisponivel na chamada nao entra na conta",
    $entregue_indisponivel > 0
    && $linha && round($linha['valor_entregue'], 2) == round(2 * $preco_hoje, 2),
    "entregue do indisponivel=$entregue_indisponivel · valor_entregue="
        . ($linha ? $linha['valor_entregue'] : 'sem linha'));

verifica("pedido nao fechado nao gera debito",
    $linha_aberta === null, var_export($linha_aberta, true));

// Sem entrega não há débito, e a chamada nem aparece na lista. O Quadro imprime
// 0,00 porque é uma grade; aqui a lista é de dívida, e linha de valor zero só
// atrapalharia quem for lançar. A guarda confere que o fixture criou mesmo o
// pedido fechado sem entrega — senão o teste ficaria verde por não haver caso.
$linhas_sem_entrega = (int)valor_escalar("SELECT COUNT(*) FROM pedidoprodutos
    WHERE pedprod_ped = " . (int)$ped_zero . " AND COALESCE(pedprod_entregue, 0) = 0");

verifica("chamada fechada sem entrega nenhuma nao vira linha de debito",
    $linhas_sem_entrega === 2 && $linha_zero === null,
    "linhas sem entrega=$linhas_sem_entrega · linha=" . var_export($linha_zero, true));

// Não associado: o preço já vem com a margem embutida e não há taxa. Está na
// MESMA chamada do associado, então este teste também segura o filtro por
// cestante — sem ele, as duas chamadas somariam os dois pedidos e nenhum dos
// dois valores bateria.
$deb2 = debitos_derivados($usr_t2);
$linha2 = null;
foreach ($deb2 as $d) if ($d['cha_id'] == $cha_t) $linha2 = $d;

verifica("nao associado paga o preco com margem e nao paga taxa",
    $margem_hoje != $preco_hoje && $linha2
    && round($linha2['valor_entregue'], 2) == round(2 * $margem_hoje, 2)
    && round($linha2['taxa'], 2) == 0.0
    && round($linha2['valor'], 2) == round(2 * $margem_hoje, 2),
    $linha2 ? "entregue={$linha2['valor_entregue']} taxa={$linha2['taxa']} valor={$linha2['valor']}"
            : "nenhuma linha para cha_id=$cha_t no cestante $usr_t2");

// A consulta que NÃO RODA não pode virar "não deve nada". ONLY_FULL_GROUP_BY é o
// que quebra exatamente esta consulta e mais nada: o GROUP BY é por cha_id e a
// lista traz colunas não agregadas, então o servidor a recusa. A função tem de
// devolver null. O sql_mode volta ao valor original na linha seguinte — tudo o
// que roda daqui para baixo depende dele.
$sql_mode_antes = valor_escalar("SELECT @@SESSION.sql_mode");
executa_sql("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY'");
$deb_quebrado = debitos_derivados($usr_t);
executa_sql("SET SESSION sql_mode = " . prep_para_bd((string)$sql_mode_antes));

// O === é obrigatório: em PHP array() == null é VERDADEIRO, e com == este teste
// passaria também com o `return $linhas` que ele existe justamente para reprovar.
verifica("consulta recusada pelo servidor devolve null, nao lista vazia",
    $deb_quebrado === null, var_export($deb_quebrado, true));

// Fecha o teste acima por três lados: prova que o null veio do sql_mode e não de
// um cestante errado, que a restauração pegou, e que o erro do servidor não levou
// junto a transação de onde saem todos os fixtures.
$deb_restaurado = debitos_derivados($usr_t);
verifica("com o sql_mode restaurado a mesma chamada volta a listar",
    is_array($deb_restaurado) && count($deb_restaurado) > 0,
    "sql_mode = " . var_export(valor_escalar("SELECT @@SESSION.sql_mode"), true)
        . " · resultado = " . var_export($deb_restaurado, true));


// O SELECT que NÃO RODA não pode virar "não existe conta" e cair no cria_conta:
// criar por cima de uma pergunta sem resposta é pedir uma segunda conta para quem
// já tem uma. A alavanca é uma TEMPORARY TABLE `contas` SEM a coluna con_id — ela
// sombreia a tabela real só nesta sessão, faz o servidor recusar os dois SELECTs
// (ERROR 1054 Unknown column 'con_id') e deixa de pé o INSERT do cria_conta, que
// não menciona con_id. Uma sombra só cobre as duas funções.
//
// CREATE e DROP TEMPORARY TABLE são a exceção documentada que NÃO faz COMMIT
// implícito — ALTER numa temporária faz, então o bloco se limita a criar e
// derrubar. É o que torna esta alavanca usável aqui dentro: a transação que envolve todo
// o fixture sobrevive. Se não sobrevivesse, o rollback do fim não desfaria nada e
// a contagem de tabelas do runner reprovaria a corrida — a prova é automática.
//
// O bloco é apertado de propósito: enquanto a sombra existe, TODA consulta a
// `contas` cai nela. Por isso ele vem depois de tudo que usa a tabela de verdade,
// e a sombra é derrubada antes das asserções.
executa_sql("CREATE TEMPORARY TABLE contas (
    con_tipo  varchar(10) NOT NULL,
    con_usr   mediumint(6) unsigned DEFAULT NULL,
    con_nuc   mediumint(6) unsigned DEFAULT NULL,
    con_forn  mediumint(6) unsigned DEFAULT NULL,
    con_nome  varchar(120) DEFAULT NULL,
    con_chave varchar(30)  DEFAULT NULL) ENGINE=InnoDB");

$sombra_de_pe   = (executa_sql("SELECT con_tipo FROM contas") !== false);
$select_recusado= (executa_sql("SELECT con_id FROM contas WHERE con_usr = 1") === false);

$cestante_no_erro = conta_do_cestante($usr_t, true);
$rede_no_erro     = conta_da_rede();
$gravadas_na_sombra = (int)valor_escalar("SELECT COUNT(*) FROM contas");

executa_sql("DROP TEMPORARY TABLE contas");

// Guarda do fixture: sem ela o teste ficaria verde por não haver o que quebrar.
verifica("a sombra sem con_id faz o servidor recusar a busca de conta",
    $sombra_de_pe && $select_recusado,
    "sombra=" . var_export($sombra_de_pe, true)
        . " · select recusado=" . var_export($select_recusado, true));

// O === null é obrigatório, e não é preciosismo: com a guarda revertida o INSERT
// do cria_conta entra na sombra, que não tem AUTO_INCREMENT, id_inserido()
// devolve 0 e cria_conta devolve 0 — falsy. Escrito como `!$r`, este teste
// passaria também contra a versão defeituosa.
verifica("busca recusada nao vira conta nova: conta_do_cestante devolve null",
    $cestante_no_erro === null, var_export($cestante_no_erro, true));

verifica("busca recusada nao vira conta nova: conta_da_rede devolve null",
    $rede_no_erro === null, var_export($rede_no_erro, true));

// A prova direta de que o cria_conta nem foi chamado: o INSERT dele cairia na
// sombra, e é lá que se conta. Com a guarda revertida este número é 2.
verifica("com a busca recusada nenhum INSERT de conta chega a ser tentado",
    $gravadas_na_sombra === 0, "linhas gravadas na sombra = $gravadas_na_sombra");

// Derrubada a sombra, a tabela real tem de voltar a aparecer — senão tudo o que
// vier depois estaria olhando para a tabela errada sem avisar.
verifica("derrubada a sombra, a busca volta a enxergar a conta real do cestante",
    conta_do_cestante($usr_t) == $con_t,
    "esperado $con_t · veio " . var_export(conta_do_cestante($usr_t), true));

echo "\nextrato\n";

// O extrato é a junção das duas metades: o débito que ainda é DERIVADO da entrega
// e o lançamento que já está GRAVADO no razão. Tudo aqui roda ACIMA do rollback,
// em cima do fixture do débito derivado — é ele que cria $usr_t, $con_t, as
// chamadas e as entregas de que o extrato depende.
//
// $con_rede já foi obtido lá em cima e é o mesmo con_id que conta_da_rede()
// devolveria de novo.

// Datas vindas do BANCO, não do relógio do PHP: cha_dt_entrega foi gravada com
// NOW() do MySQL, e comparar com date() daqui misturaria dois relógios.
$agora_bd          = valor_escalar("SELECT NOW()");
$dt_entrega_t      = valor_escalar("SELECT cha_dt_entrega FROM chamadas WHERE cha_id = " . (int)$cha_t);
$dt_entrega_velha  = valor_escalar("SELECT cha_dt_entrega FROM chamadas WHERE cha_id = " . (int)$cha_velha);
$prodt_nome_1      = valor_escalar("SELECT prodt_nome FROM produtotipos WHERE prodt_id = 1");

// Paga uma parte do que deve, com data posterior às duas entregas.
$tra_pag = lanca_transacao($agora_bd, 'pagamento', $con_rede, $con_t, 10.00, 'pagamento teste');

$ext = extrato_do_cestante($usr_t);
$ext = is_array($ext) ? $ext : array();

$derivadas = array();
$gravadas  = array();
foreach ($ext as $l)
{
    if ($l['situacao'] === 'derivado') $derivadas[] = $l;
    if ($l['situacao'] === 'gravado')  $gravadas[]  = $l;
}

// $usr_t tem exatamente DUAS entregas que viram débito ($cha_t e $cha_velha) — a
// aberta e a sem entrega não contam — mais o pagamento recém-lançado. A contagem
// exata é o que segura as duas fontes: some qualquer uma delas e o número muda.
verifica("o extrato junta as duas entregas derivadas e o pagamento gravado",
    count($ext) === 3 && count($derivadas) === 2 && count($gravadas) === 1
    && $gravadas[0]['historico'] === 'pagamento teste'
    && $gravadas[0]['tra_id'] == $tra_pag && $derivadas[0]['tra_id'] === null,
    "linhas = " . count($ext) . " · derivadas = " . count($derivadas)
        . " · gravadas = " . count($gravadas));

// Regra de sinal do módulo: negativo deve, positivo tem a receber. A entrega
// recebida é dívida do cestante, e debitos_derivados() devolve o valor POSITIVO —
// quem inverte o sinal é o extrato. Sem essa inversão, entrega e pagamento
// somariam no mesmo sentido e o saldo cresceria a cada entrega.
verifica("entrega entra negativa e pagamento entra positivo",
    count($derivadas) === 2 && $derivadas[0]['valor'] < 0 && $derivadas[1]['valor'] < 0
    && count($gravadas) === 1 && round($gravadas[0]['valor'], 2) == 10.00,
    "derivadas = " . json_encode(array_map(function($l){ return $l['valor']; }, $derivadas))
        . " · gravadas = " . json_encode(array_map(function($l){ return $l['valor']; }, $gravadas)));

// O histórico da linha derivada nomeia o tipo de produto e a data da entrega:
// "entrega Frescos de 05/09". O caso do nome em branco está no fim deste bloco.
verifica("a linha derivada diz o tipo de produto e a data da entrega",
    count($derivadas) === 2
 && $derivadas[0]['historico'] === 'entrega ' . $prodt_nome_1 . ' de ' . date('d/m', strtotime($derivadas[0]['dt'])),
    count($derivadas) ? var_export($derivadas[0]['historico'], true) : 'sem linha derivada');

// O saldo é acumulado NA ORDEM EM QUE AS LINHAS SAEM, e conferido linha a linha —
// não só no fim. Somar antes de ordenar dá o mesmo total e saldos errados no meio,
// e é justamente o erro que uma checagem só do último valor deixaria passar.
$acumulado  = 0.0;
$saldo_bate = (count($ext) > 0);
foreach ($ext as $l)
{
    $acumulado = round($acumulado + $l['valor'], 2);
    if (abs($l['saldo'] - $acumulado) > 0.005) $saldo_bate = false;
}

verifica("o saldo de cada linha e a soma de tudo que veio ate ela",
    $saldo_bate, json_encode(array_map(function($l){
        return array('dt' => $l['dt'], 'valor' => $l['valor'], 'saldo' => $l['saldo']); }, $ext)));


// Lançamento com data ANTERIOR ao que já existe. É o caso que motivou não gravar
// saldo: o núcleo lança na segunda um pagamento feito na sexta. A data escolhida
// cai ENTRE a entrega de 2014 e a de três dias atrás, então a linha tem de se
// enfiar no meio — sem o usort ela ficaria no fim, que é a ordem em que a consulta
// a devolve.
$tra_retro = lanca_transacao('2020-01-01 08:00:00', 'ajuste', $con_rede, $con_t, 5.00, 'retroativo teste');
$ext2 = extrato_do_cestante($usr_t);
$ext2 = is_array($ext2) ? $ext2 : array();

$datas2 = array();
foreach ($ext2 as $l) $datas2[] = $l['dt'];
$ordenado2 = $datas2;
sort($ordenado2);

verifica("o extrato sai em ordem de data mesmo com lancamento retroativo",
    count($ext2) === 4 && $datas2 === $ordenado2, implode(" | ", $datas2));

$pos_retro = null;
foreach ($ext2 as $i => $l) if ($l['historico'] === 'retroativo teste') $pos_retro = $i;

verifica("o lancamento retroativo entra na posicao da data dele, nao no fim",
    $pos_retro === 1, "posicao = " . var_export($pos_retro, true) . " · " . implode(" | ", $datas2));

// O saldo de todas as linhas seguintes se reordenou sozinho, porque não estava
// gravado em lugar nenhum.
$acumulado2  = 0.0;
$saldo_bate2 = (count($ext2) > 0);
foreach ($ext2 as $l)
{
    $acumulado2 = round($acumulado2 + $l['valor'], 2);
    if (abs($l['saldo'] - $acumulado2) > 0.005) $saldo_bate2 = false;
}

verifica("depois do retroativo o saldo de cada linha continua batendo",
    $saldo_bate2, json_encode(array_map(function($l){
        return array('dt' => $l['dt'], 'valor' => $l['valor'], 'saldo' => $l['saldo']); }, $ext2)));


// A entrega que JÁ virou lançamento sai da lista de derivados. Sem isso o cestante
// veria a mesma entrega cobrada duas vezes — uma como débito derivado, outra como
// o lançamento que acabou de ser gravado — e o saldo dobraria a dívida.
//
// A segunda metade da asserção é tão necessária quanto a primeira: um descarte
// grosso demais, que jogasse fora TODA linha derivada, também deixaria a primeira
// verde. A entrega de 2014 não foi lançada e tem de continuar aparecendo.
//
// O valor do lançamento sai do PRÓPRIO extrato, e não do $linha do bloco do débito
// derivado, ~290 linhas acima: uma variável emprestada daquela distância continua
// funcionando hoje e cai calada num valor qualquer no dia em que alguém renomear
// ou mover a de lá — e o teste seguiria verde medindo outra coisa. Sem fallback,
// de propósito: se a linha derivada não estiver aqui, lanca_transacao recebe null,
// devolve null e a asserção reprova alto.
$valor_derivado_cha_t = null;
foreach ($ext2 as $l)
    if ($l['situacao'] === 'derivado' && $l['cha'] == $cha_t) $valor_derivado_cha_t = -$l['valor'];

$tra_deb = lanca_transacao($dt_entrega_t, 'debito_entrega', $con_t, $con_rede, $valor_derivado_cha_t,
                           'entrega lancada', array('cha' => $cha_t));
$ext3 = extrato_do_cestante($usr_t);
$ext3 = is_array($ext3) ? $ext3 : array();

$derivada_de_cha_t = 0;
$gravada_de_cha_t  = 0;
$derivada_da_velha = 0;
foreach ($ext3 as $l)
{
    if ($l['situacao'] === 'derivado' && $l['cha'] == $cha_t)     $derivada_de_cha_t++;
    if ($l['situacao'] === 'gravado'  && $l['cha'] == $cha_t)     $gravada_de_cha_t++;
    if ($l['situacao'] === 'derivado' && $l['cha'] == $cha_velha) $derivada_da_velha++;
}

verifica("entrega ja lancada aparece uma vez so, e as outras derivadas ficam",
    $tra_deb > 0 && $derivada_de_cha_t === 0 && $gravada_de_cha_t === 1
    && $derivada_da_velha === 1 && count($ext3) === 4,
    "derivada de cha_t = $derivada_de_cha_t · gravada de cha_t = $gravada_de_cha_t"
        . " · derivada da velha = $derivada_da_velha · linhas = " . count($ext3));


// Duas transações no MESMO instante: a ordem entre elas tem de continuar sendo a
// do tra_id, que é a que o ORDER BY da consulta estabelece. Um comparador que
// devolve 1 para os DOIS lados do empate — cada uma se dizendo maior que a outra —
// não é antissimétrico, e o PHP não confere: ele só entrega a ordem em que o
// algoritmo tropeçar, que aqui é a INVERTIDA (medido no PHP 8.4 do container).
// Empate devolvendo 0 preserva a ordem de inserção, porque usort é estável desde
// o PHP 8.0.
$dt_gemeo = '2019-03-05 09:00:00';
$tra_g1 = lanca_transacao($dt_gemeo, 'ajuste', $con_rede, $con_t, 1.00, 'gemeo 1');
$tra_g2 = lanca_transacao($dt_gemeo, 'ajuste', $con_rede, $con_t, 2.00, 'gemeo 2');
$ext4 = extrato_do_cestante($usr_t);
$ext4 = is_array($ext4) ? $ext4 : array();

$ordem_gemeos = array();
foreach ($ext4 as $l) if ($l['dt'] === $dt_gemeo) $ordem_gemeos[] = (int)$l['tra_id'];

verifica("duas gravadas no mesmo instante saem sempre na ordem do tra_id",
    $ordem_gemeos === array((int)$tra_g1, (int)$tra_g2),
    "ordem = " . json_encode($ordem_gemeos) . " · esperado = "
        . json_encode(array((int)$tra_g1, (int)$tra_g2)));


// Empate de data entre uma DERIVADA e uma GRAVADA. cha_dt_entrega e tra_dt são os
// dois datetime, então o empate exato acontece de verdade — e a data vem do banco
// justamente para a colisão ser real, e não um quase-empate de relógios diferentes.
//
// count($seq) === 2 é a guarda do fixture: prova que as duas linhas caíram MESMO
// no mesmo instante. Sem ela, um empate que não acontecesse deixaria a asserção
// verde sem haver nada para desempatar.
//
// Desde 28/11/2026 quem decide ESTE par (entrega e pagamento) é a regra do dia, que
// põe a entrega antes do resto. O desempate derivada antes de gravada entre DUAS
// entregas no mesmo instante é conferido no bloco "no mesmo dia", logo abaixo.
$tra_mesmo_dt = lanca_transacao($dt_entrega_velha, 'pagamento', $con_rede, $con_t, 3.00,
                                'pagamento no instante da entrega');
$ext5 = extrato_do_cestante($usr_t);
$ext5 = is_array($ext5) ? $ext5 : array();

$seq = array();
foreach ($ext5 as $l) if ($l['dt'] === $dt_entrega_velha) $seq[] = $l['situacao'];

verifica("no empate de data a derivada vem antes da gravada",
    count($seq) === 2 && $seq === array('derivado', 'gravado'),
    "sequencia em $dt_entrega_velha = " . json_encode($seq));


// NO MESMO DIA, A ENTREGA ANTES DO PAGAMENTO. Em produção a entrega leva a hora de
// cha_dt_entrega, gravada às 23:59:59, e o pagamento leva a data do fato, às 00:00.
// Ordenando por data e hora, o pagamento do dia da entrega saía primeiro, e o saldo
// corrido mostrava um crédito que nunca existiu (retorno da equipe em 28/11/2026). As
// horas aqui imitam as de produção de propósito: com hora igual, o desempate que já
// existia bastava e o teste passaria pelo motivo errado. Cestante próprio, para não
// mexer nas contagens do $usr_t.
$md_usr = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Teste Mesmo Dia','tmesmodia','teste-mesmo-dia@dev.local','x','0',1)");
$md_con = conta_do_cestante($md_usr, true);

// 01/06: entrega ainda a confirmar (derivada) e um pagamento no mesmo dia.
$md_cha_der = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, '2014-06-01 23:59:59', '2014-05-20 10:00:00', '2014-05-28 10:00:00', 0.10, '2014-07-01 10:00:00')");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($md_cha_der, 1, 2)");
$md_ped = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($md_usr, 1, 1, $md_cha_der, '1')");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($md_ped, 1, 5, 2)");
$md_pag5 = lanca_transacao('2014-06-01 00:00:00', 'pagamento', $con_rede, $md_con, 5.00, 'md pagamento 5');
// No MESMO INSTANTE da derivada, a entrega já congelada de outra chamada do dia (Secos e
// Frescos do mesmo dia, uma fechada e a outra não). Entre as duas quem decide não é a
// regra do dia, que as põe no mesmo grupo, e sim o desempate derivada antes de gravada.
$md_cha_c0 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (2, '2014-06-01 23:59:59', '2014-05-20 10:00:00', '2014-05-28 10:00:00', 0.10, '2014-07-01 10:00:00')");
$md_deb3 = lanca_transacao('2014-06-01 23:59:59', 'debito_entrega', $md_con, $con_rede, 3.00, 'entrega',
                           array('cha' => $md_cha_c0));

// 07/06: pagamentos e um ajuste registrados ANTES das entregas, que é o caso de quem
// lança o pagamento e só depois fecha a chamada. Duas chamadas no mesmo dia, como Secos
// e Frescos de 12/09; os débitos congelados não precisam de pedido, porque o que se
// confere aqui é a ordem, e o rótulo sai da chamada.
$md_cha_c1 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, '2014-06-07 23:59:59', '2014-05-27 10:00:00', '2014-06-04 10:00:00', 0.10, '2014-07-07 10:00:00')");
$md_cha_c2 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (2, '2014-06-07 23:59:59', '2014-05-27 10:00:00', '2014-06-04 10:00:00', 0.10, '2014-07-07 10:00:00')");
$md_pag30 = lanca_transacao('2014-06-07 00:00:00', 'pagamento', $con_rede, $md_con, 30.00, 'md pagamento 30');
$md_aju   = lanca_transacao('2014-06-07 00:00:00', 'ajuste',    $con_rede, $md_con,  1.00, 'md ajuste 1');
$md_pag20 = lanca_transacao('2014-06-07 00:00:00', 'pagamento', $con_rede, $md_con, 20.00, 'md pagamento 20');
$md_deb45 = lanca_transacao('2014-06-07 23:59:59', 'debito_entrega', $md_con, $con_rede, 45.00, 'entrega',
                            array('cha' => $md_cha_c1));
$md_deb7  = lanca_transacao('2014-06-07 23:59:59', 'debito_entrega', $md_con, $con_rede,  7.00, 'entrega',
                            array('cha' => $md_cha_c2));

$md_ext = extrato_do_cestante($md_usr);
$md_ext = is_array($md_ext) ? $md_ext : array();

$md_dia1 = array(); $md_dia7 = array();
$md_saldo_fim1 = null; $md_saldo_deb45 = null; $md_ultima7 = null;
foreach ($md_ext as $l)
{
    $dia = substr($l['dt'], 0, 10);
    if ($dia === '2014-06-01') { $md_dia1[] = $l['situacao'] . '/' . $l['tipo']; $md_saldo_fim1 = $l['saldo']; }
    if ($dia === '2014-06-07')
    {
        $md_dia7[] = (int)$l['tra_id'];
        $md_ultima7 = $l;
        if ((int)$l['tra_id'] === (int)$md_deb45) $md_saldo_deb45 = $l['saldo'];
    }
}

verifica("no mesmo dia, a entrega a confirmar vem antes do pagamento",
    count($md_dia1) === 3 && $md_dia1[2] === 'gravado/pagamento'
    && in_array('derivado/', array_slice($md_dia1, 0, 2), true),
    "01/06 = " . json_encode($md_dia1));

verifica("no mesmo instante, a entrega a confirmar vem antes da congelada",
    count($md_dia1) === 3 && array_slice($md_dia1, 0, 2) === array('derivado/', 'gravado/debito_entrega'),
    "01/06 = " . json_encode($md_dia1));

$md_esperado7 = array((int)$md_deb45, (int)$md_deb7, (int)$md_pag30, (int)$md_aju, (int)$md_pag20);
verifica("no mesmo dia, as entregas congeladas vêm antes, mesmo registradas depois",
    $md_dia7 === $md_esperado7,
    "07/06 = " . json_encode($md_dia7) . " · esperado = " . json_encode($md_esperado7));

// −45 −7 +30 +1 +20 = −1: o fim do dia é o mesmo nas duas ordens. O que muda é o meio,
// e por isso a linha da entrega é conferida junto com a última.
verifica("o saldo da entrega é o de antes do dia menos ela, e o do último pagamento é o do fim do dia",
    $md_saldo_fim1 !== null && $md_saldo_deb45 !== null && $md_ultima7 !== null
    && abs($md_saldo_deb45 - round($md_saldo_fim1 - 45.00, 2)) < 0.005
    && abs($md_ultima7['saldo'] - round($md_saldo_fim1 - 1.00, 2)) < 0.005,
    "fim de 01/06 = " . var_export($md_saldo_fim1, true)
        . " · entrega de 45 = " . var_export($md_saldo_deb45, true)
        . " · última de 07/06 = " . var_export($md_ultima7 ? $md_ultima7['saldo'] : null, true));

$md_acum = 0.0;
$md_bate = (count($md_ext) === 8);
foreach ($md_ext as $l)
{
    $md_acum = round($md_acum + $l['valor'], 2);
    if (abs($l['saldo'] - $md_acum) > 0.005) $md_bate = false;
}
verifica("o saldo de cada linha continua sendo a soma de tudo até ela",
    $md_bate, "linhas = " . count($md_ext) . " · " . json_encode(array_map(function($l){
        return array('dt' => $l['dt'], 'valor' => $l['valor'], 'saldo' => $l['saldo']); }, $md_ext)));

$md_ult = ultimo_pagamento($md_ext);
verifica("o último pagamento continua o último registrado",
    $md_ult !== null && (int)$md_ult['tra_id'] === (int)$md_pag20,
    "último = " . var_export($md_ult ? $md_ult['tra_id'] : null, true) . " · esperado = " . $md_pag20);


// Consulta que NÃO RODA não pode virar extrato vazio: vazio diria ao cestante que
// ele está quite. São DUAS consultas, e cada uma tem a sua alavanca.
//
// Primeira: a do débito derivado. ONLY_FULL_GROUP_BY recusa exatamente ela — o
// GROUP BY é por cha_id e a lista traz colunas não agregadas — e não toca na
// consulta de lançamentos, que não agrupa nada. O sql_mode é restaurado ANTES da
// asserção: uma falha no meio deixaria a sessão adulterada para tudo que vem
// depois.
$sql_mode_antes_ext = valor_escalar("SELECT @@SESSION.sql_mode");
executa_sql("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY'");
$ext_sem_derivado = extrato_do_cestante($usr_t);
executa_sql("SET SESSION sql_mode = " . prep_para_bd((string)$sql_mode_antes_ext));

// O === é obrigatório: em PHP array() == null é VERDADEIRO, e com == a asserção
// passaria também contra a versão que devolve lista vazia.
verifica("debito derivado recusado pelo servidor devolve null, nao extrato vazio",
    $ext_sem_derivado === null, var_export($ext_sem_derivado, true));

// Segunda: a de lançamentos gravados. A alavanca é a mesma TEMPORARY TABLE
// `contas` sem con_id usada no bloco de cima — ela recusa o JOIN em contas desta
// consulta (ERROR 1054) e NÃO toca em debitos_derivados, que não olha para contas.
// Por isso este bloco prova a guarda da segunda consulta sozinha: a primeira
// responde normalmente e mesmo assim o extrato tem de sair null, em vez de sair
// com os derivados e sem os pagamentos — que é o extrato que cobra a mais.
//
// CREATE e DROP TEMPORARY TABLE não fazem COMMIT implícito, então a transação que
// envolve o fixture sobrevive. A sombra é derrubada ANTES das asserções.
executa_sql("CREATE TEMPORARY TABLE contas (
    con_tipo  varchar(10) NOT NULL,
    con_usr   mediumint(6) unsigned DEFAULT NULL,
    con_nuc   mediumint(6) unsigned DEFAULT NULL,
    con_forn  mediumint(6) unsigned DEFAULT NULL,
    con_nome  varchar(120) DEFAULT NULL,
    con_chave varchar(30)  DEFAULT NULL) ENGINE=InnoDB");

$sombra_ext_de_pe  = (executa_sql("SELECT con_tipo FROM contas") !== false);
$derivado_na_sombra = debitos_derivados($usr_t);
$ext_sem_gravado    = extrato_do_cestante($usr_t);

executa_sql("DROP TEMPORARY TABLE contas");

// Guarda do fixture, e ao mesmo tempo a prova de que as duas alavancas atingem
// consultas DIFERENTES: com a sombra de pé o débito derivado continua respondendo.
verifica("com a sombra de pe o debito derivado ainda responde",
    $sombra_ext_de_pe && is_array($derivado_na_sombra) && count($derivado_na_sombra) > 0,
    "sombra = " . var_export($sombra_ext_de_pe, true)
        . " · derivados = " . var_export($derivado_na_sombra, true));

verifica("consulta de lancamentos recusada devolve null, nao extrato so com derivados",
    $ext_sem_gravado === null, var_export($ext_sem_gravado, true));

$ext_restaurado = extrato_do_cestante($usr_t);
verifica("derrubada a sombra, o extrato volta a sair inteiro",
    is_array($ext_restaurado) && count($ext_restaurado) === count($ext5),
    "linhas = " . (is_array($ext_restaurado) ? count($ext_restaurado) : var_export($ext_restaurado, true))
        . " · esperado = " . count($ext5));


// Cestante SEM conta não é cestante sem extrato: ele tem entrega e ainda não pagou
// nada. "Não tem conta" é uma resposta; "a consulta não rodou" é a ausência de
// uma. É por isso que o recorte do extrato é o con_usr do JOIN, e não um con_id
// vindo de conta_do_cestante(), cujo null junta os dois casos num só.
//
// $usr_t2 tem pedido entregue na mesma chamada de $usr_t e nunca ganhou conta —
// as tentativas de criar uma para ele, lá em cima, foram todas recusadas. A
// contagem exata em 1 também segura o recorte por cestante: sem ele, os
// lançamentos de $usr_t apareceriam aqui.
$conta_do_t2 = conta_do_cestante($usr_t2);
$ext_t2 = extrato_do_cestante($usr_t2);

verifica("cestante sem conta tem extrato com os derivados, e nao null",
    $conta_do_t2 === null && is_array($ext_t2) && count($ext_t2) === 1
    && $ext_t2[0]['situacao'] === 'derivado' && $ext_t2[0]['tra_id'] === null,
    "conta = " . var_export($conta_do_t2, true) . " · extrato = " . json_encode($ext_t2));


// O nome do tipo de produto entra no histórico por concatenação, e prodt_nome vem
// de um LEFT JOIN. NULL não chega aqui — cha_prodt é NOT NULL com FK para
// produtotipos, então o par sempre casa. O que chega é nome EM BRANCO: prodt_nome
// é NOT NULL, mas com sql_mode vazio um '' entra sem reclamação. Concatenado seco
// viraria 'entrega ' com espaço solto e sem dizer de quê.
//
// O nome volta ao original ANTES das asserções: entre a adulteração e a restauração
// não pode haver nada que possa falhar. produtotipos não está na contagem de
// tabelas do runner — e não adiantaria estar, porque o runner conta linhas e isto
// é mudança de valor. Quem desfaz é a restauração aqui e o rollback do fim.
$prodt_nome_antes = valor_escalar("SELECT prodt_nome FROM produtotipos WHERE prodt_id = 1");
executa_sql("UPDATE produtotipos SET prodt_nome = '' WHERE prodt_id = 1");
$ext_sem_nome = extrato_do_cestante($usr_t);
executa_sql("UPDATE produtotipos SET prodt_nome = " . prep_para_bd((string)$prodt_nome_antes)
            . " WHERE prodt_id = 1");

$hist_sem_nome = null; $dt_sem_nome = null;
foreach ((is_array($ext_sem_nome) ? $ext_sem_nome : array()) as $l)
    if ($l['situacao'] === 'derivado') { $hist_sem_nome = $l['historico']; $dt_sem_nome = $l['dt']; break; }

verifica("tipo de produto sem nome nao deixa espaco solto: fica so a data",
    $dt_sem_nome !== null && $hist_sem_nome === 'entrega de ' . date('d/m', strtotime($dt_sem_nome)),
    var_export($hist_sem_nome, true));

verifica("o nome do tipo de produto foi devolvido ao original",
    valor_escalar("SELECT prodt_nome FROM produtotipos WHERE prodt_id = 1") === $prodt_nome_antes,
    var_export(valor_escalar("SELECT prodt_nome FROM produtotipos WHERE prodt_id = 1"), true));


// `cha` nos extras de lanca_transacao vale para QUALQUER tipo, não só para
// debito_entrega: um pagamento pode muito bem ser registrado contra a chamada a
// que se refere. Só o DÉBITO materializa a entrega, então só ele apaga a linha
// derivada — e é por isso que o filtro por tra_tipo existe.
//
// Sem esse filtro, um pagamento com chamada faria a dívida daquela entrega SUMIR
// do extrato: o cestante pagaria e o débito desapareceria junto, em vez de os dois
// aparecerem. É a cobrança a MENOS, gêmea da cobrança a mais que a deduplicação
// evita — e nenhum dos outros testes a pega, porque toda transação com chamada
// criada até aqui é debito_entrega.
//
// A contagem ANTES é a guarda do fixture: prova que havia mesmo uma linha derivada
// para se perder.
$ext_antes_pag_cha = extrato_do_cestante($usr_t);
$ext_antes_pag_cha = is_array($ext_antes_pag_cha) ? $ext_antes_pag_cha : array();

$derivada_velha_antes = 0;
foreach ($ext_antes_pag_cha as $l)
    if ($l['situacao'] === 'derivado' && $l['cha'] == $cha_velha) $derivada_velha_antes++;

$tra_pag_cha = lanca_transacao($agora_bd, 'pagamento', $con_rede, $con_t, 2.00,
                               'pagamento com chamada', array('cha' => $cha_velha));
$ext6 = extrato_do_cestante($usr_t);
$ext6 = is_array($ext6) ? $ext6 : array();

$derivada_velha_depois = 0;
$gravada_com_cha_velha = 0;
foreach ($ext6 as $l)
{
    if ($l['situacao'] === 'derivado' && $l['cha'] == $cha_velha) $derivada_velha_depois++;
    if ($l['situacao'] === 'gravado'  && $l['cha'] == $cha_velha) $gravada_com_cha_velha++;
}

verifica("pagamento com chamada nao apaga o debito derivado dela",
    $tra_pag_cha > 0 && $derivada_velha_antes === 1 && $derivada_velha_depois === 1
    && $gravada_com_cha_velha === 1,
    "derivada antes = $derivada_velha_antes · depois = $derivada_velha_depois"
        . " · gravada com a mesma chamada = $gravada_com_cha_velha");

// tra_historico é NULLABLE no banco. Uma transação nascida por lanca_transacao()
// nunca chega a NULL — o histórico passa por prep_para_bd() e um null vira '' —,
// então a linha com NULL de verdade vem por INSERT direto, que é o que uma carga
// ou uma correção à mão faz.
//
// O lado DERIVADO do extrato sempre monta uma string; o GRAVADO repassava o que
// viesse do banco. Sem normalizar, o mesmo campo sai com dois tipos diferentes na
// mesma lista, e quem descobriria seria a tela da Task 6.
//
// As duas pernas vão juntas para a base continuar coerente para
// transacoes_desbalanceadas().
$tra_sem_hist = insere("INSERT INTO transacoes (tra_dt, tra_tipo, tra_historico, tra_usr_registro)
    VALUES ('2021-05-05 07:00:00','ajuste',NULL,0)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_sem_hist, $con_t, 1.00)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_sem_hist, $con_rede, -1.00)");

// Guarda do fixture: prova que o NULL chegou mesmo ao banco. Sem ela, um INSERT que
// gravasse '' deixaria a asserção verde sem haver o que normalizar.
$hist_nulo_no_banco = (valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = "
    . (int)$tra_sem_hist) === null);

$ext7 = extrato_do_cestante($usr_t);
$ext7 = is_array($ext7) ? $ext7 : array();

$achou_sem_hist   = false;
$hist_da_sem_hist = null;
foreach ($ext7 as $l)
    if ($l['tra_id'] === (int)$tra_sem_hist) { $achou_sem_hist = true; $hist_da_sem_hist = $l['historico']; }

verifica("historico nulo no banco sai como string, igual ao lado derivado",
    $hist_nulo_no_banco && $achou_sem_hist && is_string($hist_da_sem_hist),
    "nulo no banco = " . var_export($hist_nulo_no_banco, true)
        . " · achou a linha = " . var_export($achou_sem_hist, true)
        . " · historico = " . var_export($hist_da_sem_hist, true));


// Duas chamadas com o MESMO cha_dt_entrega. debitos_derivados() ordenava só pela
// data, sem desempate, e o servidor é livre para devolver os empates na ordem que
// quiser: medido na cópia de produção, o cestante 379 tem 411 linhas derivadas com
// 88 datas empatadas, e a mesma consulta devolveu TRÊS ordens diferentes em três
// corridas sobre dados que não mudaram.
//
// O extrato repassa isso fielmente — o comparador devolve 0 no empate e o usort é
// estável —, então a coluna `saldo` daquelas linhas mudava a cada leitura, para o
// mesmo cestante e os mesmos dados. O saldo final comuta, então não é erro de
// dinheiro; é um extrato que não se repete, e a Task 6 vai pôr isso numa tela.
//
// O conserto é o desempate por cha_id dentro de debitos_derivados(), que serve a
// TODOS os chamadores de uma vez; a estabilidade do usort carrega o extrato de
// graça. Desempatar no comparador do extrato consertaria só o extrato.
//
// Honestidade sobre o que esta asserção prova: sem o desempate ela só falha quando
// o servidor resolver devolver a outra ordem, o que não é garantido numa corrida.
// Quem a prova carregadora é a mutação `ORDER BY c.cha_dt_entrega, c.cha_id DESC`,
// determinística, que a derruba na hora.
$cha_gemea = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, " . prep_para_bd($dt_entrega_velha) . ", '2014-05-20 10:00:00', '2014-05-28 10:00:00', 0.10, '2014-07-01 10:00:00')");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_gemea, 1, 2)");
$ped_gemeo = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t, 1, 1, $cha_gemea, '1')");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES ($ped_gemeo, 1, 5, 2)");

$deb_gemeo = debitos_derivados($usr_t);
$deb_gemeo = is_array($deb_gemeo) ? $deb_gemeo : array();

// Guarda do fixture: sem DUAS linhas na mesma data não existe empate para desempatar.
$empatadas = array();
foreach ($deb_gemeo as $d) if ($d['cha_dt_entrega'] === $dt_entrega_velha) $empatadas[] = (int)$d['cha_id'];

// A lista inteira, e não só o par: a chave (data, cha_id) com o id preenchido à
// esquerda ordena como texto na mesma ordem em que o SQL a ordena por (data, id).
$chave_derivada = array();
foreach ($deb_gemeo as $d)
    $chave_derivada[] = $d['cha_dt_entrega'] . '#' . str_pad((string)$d['cha_id'], 10, '0', STR_PAD_LEFT);
$chave_ordenada = $chave_derivada;
sort($chave_ordenada);

verifica("debito derivado desempata a data pelo cha_id, e nao pela sorte do servidor",
    count($empatadas) === 2 && $empatadas === array((int)$cha_velha, (int)$cha_gemea)
    && $chave_derivada === $chave_ordenada,
    "empatadas = " . json_encode($empatadas) . " · esperado = "
        . json_encode(array((int)$cha_velha, (int)$cha_gemea))
        . " · chaves = " . json_encode($chave_derivada));

// O extrato herda o desempate de graça: o comparador devolve 0 entre duas derivadas
// de mesma data e o usort preserva a ordem de inserção, que é a da consulta.
$ext8 = extrato_do_cestante($usr_t);
$ext8 = is_array($ext8) ? $ext8 : array();

$ordem_derivadas_empatadas = array();
foreach ($ext8 as $l)
    if ($l['situacao'] === 'derivado' && $l['dt'] === $dt_entrega_velha)
        $ordem_derivadas_empatadas[] = (int)$l['cha'];

verifica("o extrato herda o desempate: derivadas de mesma data saem em ordem de chamada",
    $ordem_derivadas_empatadas === array((int)$cha_velha, (int)$cha_gemea),
    "ordem = " . json_encode($ordem_derivadas_empatadas) . " · esperado = "
        . json_encode(array((int)$cha_velha, (int)$cha_gemea)));


echo "\npermissao\n";

// $_SESSION não é privado deste bloco. lanca_transacao lê $_SESSION['usr.id'] para
// gravar tra_usr_registro (financeiro.inc.php:23), e a coluna NÃO tem chave
// estrangeira — conferido no SHOW CREATE TABLE transacoes. Sessão deixada suja aqui
// faria o bloco "caminho de producao", que roda depois do rollback e grava de
// verdade na cópia de produção, carimbar um id de usuário que o rollback acabou de
// apagar, sem o banco reclamar. Snapshot e restauração, como no sql_mode acima.
$sessao_antes = $_SESSION;

// DESDE 05/12/2026 A REDE NÃO DEPENDE DO BETA TESTER. A versão antiga de Finanças saiu, e quem
// tem Responsável Finanças ou Administrador alcança o módulo com ou sem o papel. A regra mora em
// financas_da_rede_na_sessao() — sessão logada E um dos dois papéis —, e alcanca_todo_nucleo() e
// pode_ver_financas_da_rede() perguntam a ela. O Beta Tester ficou só com o que ainda abre aos
// poucos (o próprio Saldo fora dos núcleos abertos), em beta_tester_na_sessao().
//
// O administrador continua sendo o caso que decide: verifica_seguranca() valida qualquer chamada
// vinda de PAP_ADM sem sequer olhar o parâmetro (common.inc.php:103-110), então a trava do módulo
// não pode depender dela. Quem segura a porta agora são as NEGATIVAS deste bloco: sem papel, só
// com o Beta, e papel sem sessão.
//
// As três perguntas de uma vez: a regra, a régua de todo núcleo e a das telas da Rede. Se uma
// delas ficar para trás numa mudança, a resposta é 'divergem', e o teste diz qual caso.
$rede_inteira = function () {
    $a = financas_da_rede_na_sessao(); $b = alcanca_todo_nucleo(); $c = pode_ver_financas_da_rede();
    return ($a === $b && $b === $c) ? $a : 'divergem';
};
$tem_bts = function_exists('beta_tester_na_sessao');
$_SESSION[PAP_BETA_TESTER]   = false;
$_SESSION[PAP_RESP_FINANCAS] = true;
$_SESSION[PAP_RESP_NUCLEO]   = false;
$_SESSION[PAP_ADM]           = false;
$_SESSION['usr.id']          = $usr_t;
$_SESSION['usr.nuc']         = 1;

verifica("sem beta tester, financas alcanca a Rede", $rede_inteira() === true, var_export($rede_inteira(), true));
verifica("... e o papel de financas nao vira Beta Tester", $tem_bts && beta_tester_na_sessao() === false);

$_SESSION[PAP_RESP_FINANCAS] = false;
$_SESSION[PAP_ADM]           = true;
verifica("sem beta tester, o administrador alcanca a Rede", $rede_inteira() === true, var_export($rede_inteira(), true));

// E a pergunta feita à função que as telas de extrato chamam. A sessão é do próprio $usr_t, mas
// o ramo "o próprio" não responde aqui: sem Beta e com o núcleo 1 fora da lista do Saldo aberto,
// ele nega — quem abre é o papel.
//
// Desde 04/12/2026 o próprio extrato (Saldo) abre também sem Beta Tester para os cestantes dos núcleos de
// SALDO_NUCLEOS (settings.php). Este bloco roda com o núcleo 1 na sessão, que não pode estar na lista.
verifica("pre-condicao: o nucleo 1 nao esta entre os que tem o Saldo aberto (SALDO_NUCLEOS)",
    !function_exists('nucleos_com_saldo_aberto') || !in_array(1, nucleos_com_saldo_aberto(), true));
verifica("sem beta tester, o administrador alcanca a conta de qualquer cestante",
    pode_ver_conta_de($usr_t) === true);

// O SALDO NÃO VEM JUNTO. Ele segue abrindo núcleo a núcleo (SALDO_NUCLEOS): o papel de finanças
// alcança qualquer extrato pelas telas da Rede, mas não ganha o item Saldo num núcleo que ainda
// não abriu.
verifica("o papel de financas nao abre o proprio Saldo fora dos nucleos abertos",
    pode_ver_o_proprio_saldo() === false);

$_SESSION[PAP_ADM] = false;

// AS NEGATIVAS. Sem papel nenhum, a sessão é do próprio $usr_t: o ramo "o próprio" responderia
// true se o núcleo 1 estivesse na lista do Saldo aberto — e não está.
verifica("logado sem papel nenhum, ninguem alcanca a Rede", $rede_inteira() === false, var_export($rede_inteira(), true));
verifica("sem beta tester nem o proprio cestante alcanca a propria conta",
    pode_ver_conta_de($usr_t) === false);

// Agora com o papel do beta, e com TODO papel de negócio DESLIGADO. Medido antes: a mutação que
// trocava `!empty($_SESSION['usr.id'])` por um termo de papel só era pega de lado, pelos testes
// de pode_ver_conta_de(); estes casos falam da própria função.
$_SESSION[PAP_BETA_TESTER]   = true;
$_SESSION[PAP_RESP_FINANCAS] = false;
$_SESSION[PAP_RESP_NUCLEO]   = false;
$_SESSION[PAP_ADM]           = false;
verifica("beta tester e sessao logada bastam para o Beta: sem papel de negocio nenhum, abre",
    $tem_bts && beta_tester_na_sessao() === true);
verifica("beta tester sozinho nao alcanca a Rede", $rede_inteira() === false, var_export($rede_inteira(), true));

// O OUTRO termo do E: papel sem sessão não é usuário — é o que sobra numa sessão meio montada,
// e nada abre para isso. Medido antes: a mutação que apagava `&& !empty($_SESSION['usr.id'])`
// sobrevivia às 96 asserções. Vale para o Beta e para a Rede.
$usr_id_guardado = $_SESSION['usr.id'];
unset($_SESSION['usr.id']);
verifica("beta tester sem sessao logada nao abre",
    $tem_bts && beta_tester_na_sessao() === false);
$_SESSION[PAP_RESP_FINANCAS] = true;
$_SESSION[PAP_ADM]           = true;
verifica("financas e administrador sem sessao logada nao alcancam a Rede", $rede_inteira() === false,
    var_export($rede_inteira(), true));
$_SESSION[PAP_RESP_FINANCAS] = false;
$_SESSION[PAP_ADM]           = false;
$_SESSION['usr.id'] = $usr_id_guardado;

$_SESSION[PAP_RESP_FINANCAS] = false;
$_SESSION[PAP_RESP_NUCLEO]   = false;
$_SESSION[PAP_ADM]           = false;
$_SESSION['usr.id']          = $usr_t;
verifica("cestante alcanca o proprio extrato",
    pode_ver_conta_de($usr_t) === true);

verifica("cestante nao alcanca o extrato de outro",
    pode_ver_conta_de($usr_t + 99999) === false);

// Escopo por núcleo conferido no banco, e não no que veio na URL. A sessão é de
// OUTRO usuário de propósito: com usr.id igual ao alvo, o ramo "o próprio"
// responderia antes e o vínculo de núcleo não seria exercitado.
//
// RESPONSÁVEL POR NÚCLEO, mesmo com Beta Tester, não alcança mais o cestante do núcleo: as
// finanças do núcleo são do papel Responsável Finanças do Núcleo. O próprio extrato (Saldo) continua
// aberto pelo Beta Tester.
$_SESSION[PAP_RESP_NUCLEO] = true;
$_SESSION['usr.id']        = $usr_t2;
$_SESSION['usr.nuc']       = 1;                 // $usr_t nasce com usr_nuc = 1
verifica("responsavel de nucleo com beta NAO alcanca o cestante do seu nucleo",
    pode_ver_conta_de($usr_t) === false);
$_SESSION['usr.id'] = $usr_t;
verifica("responsavel de nucleo com beta continua vendo o proprio extrato (Saldo)",
    pode_ver_conta_de($usr_t) === true);

// O PAPEL NOVO alcança o cestante do próprio núcleo, e sem Beta Tester. O resto deste bloco
// (outro núcleo, consulta recusada, entrada inválida) passa a exercitar o caminho dele.
$_SESSION[PAP_RESP_NUCLEO]          = false;
$_SESSION[PAP_BETA_TESTER]          = false;
$_SESSION[PAP_RESP_FINANCAS_NUCLEO] = true;
$_SESSION['usr.id']                 = $usr_t2;
verifica("responsavel financas do nucleo, sem beta, alcanca o cestante do seu nucleo",
    pode_ver_conta_de($usr_t) === true);

$_SESSION['usr.nuc'] = 2;
verifica("responsavel financas do nucleo nao alcanca o cestante de outro nucleo",
    pode_ver_conta_de($usr_t) === false);
// Beta Tester junto não alarga o papel: continua só o próprio núcleo (e o próprio extrato, Saldo).
$_SESSION[PAP_BETA_TESTER] = true;
verifica("... e nem com Beta Tester junto",
    pode_ver_conta_de($usr_t) === false);
$_SESSION[PAP_BETA_TESTER] = false;

// A polaridade da falha aqui é a INVERSA da do resto do módulo: consulta que não
// roda resulta em acesso NEGADO. A alavanca é a sombra de TEMPORARY TABLE já usada
// no extrato, agora sobre usuarios e sem a coluna usr_id — o SELECT da função passa
// a ser recusado (ERROR 1054) sem que nada mais na sessão mude.
$_SESSION['usr.nuc'] = 1;
executa_sql("CREATE TEMPORARY TABLE usuarios (
    usr_nuc mediumint(6) unsigned DEFAULT NULL) ENGINE=InnoDB");

$sombra_usr_de_pe = (executa_sql("SELECT usr_id FROM usuarios") === false);
$pode_com_sombra  = pode_ver_conta_de($usr_t);

executa_sql("DROP TEMPORARY TABLE usuarios");

verifica("consulta recusada NEGA o acesso, em vez de conceder",
    $sombra_usr_de_pe && $pode_com_sombra === false,
    "sombra de pe = " . var_export($sombra_usr_de_pe, true)
        . " · pode = " . var_export($pode_com_sombra, true));

verifica("derrubada a sombra, o responsavel volta a alcancar o seu nucleo",
    pode_ver_conta_de($usr_t) === true);

// usr_id chega da URL como texto. Com o sql_mode vazio deste servidor, texto colado
// num id NÃO é recusado pelo banco: medido nesta cópia, `usr_id = '1 abc'` devolve a
// linha do usr_id 1, com warning 1292 e mais nada. Por isso a recusa é na entrada da
// função, antes de a consulta existir.
verifica("usr_id que nao e inteiro positivo e recusado na entrada",
    pode_ver_conta_de("$usr_t abc") === false
    && pode_ver_conta_de("1 OR 1=1") === false
    && pode_ver_conta_de("") === false
    && pode_ver_conta_de("0") === false
    && pode_ver_conta_de("-1") === false);

// ?usr_id[]=1 entrega ARRAY a request_get, e esse caso precisa de alavanca própria:
// sem a recusa por tipo, o retorno continua false — o que quebra é o silêncio, porque
// (string)array() emite "Array to string conversion" e segue. Warning é justamente o
// que o smoke.sh reprova na varredura das páginas, então a asserção olha para o aviso
// e não só para o retorno.
$aviso_array = '';
set_error_handler(function ($n, $s) use (&$aviso_array) { $aviso_array = $s; return true; });
$pode_array = pode_ver_conta_de(array($usr_t));
restore_error_handler();

verifica("usr_id em array e recusado sem emitir aviso",
    $pode_array === false && $aviso_array === '',
    "pode = " . var_export($pode_array, true) . " · aviso = " . var_export($aviso_array, true));

$_SESSION = $sessao_antes;

// Não é o `===` contra a própria variável que acabou de ser atribuída — esse não
// falharia nunca. O que se afirma é que a sessão voltou a ser a de uma corrida em
// CLI, sem usuário e sem papel: falha se alguém mover o snapshot para depois da
// primeira atribuição, ou apagar a restauração. Quem confere o efeito lá na frente
// é a asserção de tra_usr_registro, no bloco "caminho de producao".
verifica("o bloco de permissao devolveu a sessao ao que era",
    !isset($_SESSION['usr.id']) && !isset($_SESSION[PAP_BETA_TESTER]),
    "sessao = " . json_encode($_SESSION));


echo "\nresumo da tela\n";

// A tela não pode afirmar NADA sobre o saldo quando a consulta não rodou. É o motivo
// de o resumo devolver um estado, e não um saldo que possa ser nulo: `null < -0.005`
// e `null > 0.005` são os dois falsos, então um saldo nulo caindo na cadeia de
// comparações sairia pelo ramo final e a tela imprimiria "em dia" para quem deve.
//
// A alavanca é a de sempre: ONLY_FULL_GROUP_BY recusa a consulta agrupada de
// debitos_derivados() e extrato_do_cestante() sai null. Restaurado ANTES da asserção,
// para uma falha no meio não deixar a sessão adulterada.
$sql_mode_antes_resumo = valor_escalar("SELECT @@SESSION.sql_mode");
executa_sql("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY'");
$ext_indisponivel = extrato_do_cestante($usr_t);
executa_sql("SET SESSION sql_mode = " . prep_para_bd((string)$sql_mode_antes_resumo));

$resumo_indisponivel = resumo_do_extrato($ext_indisponivel);

verifica("extrato indisponivel nao vira saldo, e muito menos 'em dia'",
    $ext_indisponivel === null
    && $resumo_indisponivel['estado'] === 'indisponivel'
    && $resumo_indisponivel['saldo'] === null,
    "extrato = " . var_export($ext_indisponivel, true)
        . " · resumo = " . json_encode($resumo_indisponivel));

// Lista vazia é o CONTRÁRIO de null: a consulta rodou e não há o que mostrar. É a
// única entrada em que "em dia" é a resposta certa.
$resumo_vazio = resumo_do_extrato(array());
verifica("extrato vazio, esse sim, e 'em dia' com saldo zero",
    $resumo_vazio['estado'] === 'em_dia' && $resumo_vazio['saldo'] === 0.0,
    json_encode($resumo_vazio));

// O saldo do resumo é o da ÚLTIMA linha, que é onde extrato_do_cestante() deixa o
// acumulado. Sobre o extrato real do fixture, não sobre lista inventada.
$ext_real    = extrato_do_cestante($usr_t);
$ext_real    = is_array($ext_real) ? $ext_real : array();
$ultima      = count($ext_real) ? $ext_real[count($ext_real) - 1] : null;
$resumo_real = resumo_do_extrato($ext_real);

verifica("o resumo leva o saldo da ultima linha do extrato",
    $ultima !== null && $resumo_real['saldo'] === $ultima['saldo'],
    "linhas = " . count($ext_real) . " · resumo = " . json_encode($resumo_real)
        . " · ultima = " . json_encode($ultima));

// Os três estados de saldo, cada um com a sua fronteira. Meio centavo é o que separa
// "em dia" de dívida: o saldo chega de round(...,2) em round(...,2), então nenhuma
// linha alcançável cai dentro da faixa — ela existe para o zero, não para arredondar.
verifica("saldo negativo e devedor, positivo e credor, zero e em dia",
    resumo_do_extrato(array(array('saldo' => -10.0)))['estado'] === 'devedor'
    && resumo_do_extrato(array(array('saldo' =>  10.0)))['estado'] === 'credor'
    && resumo_do_extrato(array(array('saldo' =>   0.0)))['estado'] === 'em_dia'
    && resumo_do_extrato(array(array('saldo' => -0.004)))['estado'] === 'em_dia'
    && resumo_do_extrato(array(array('saldo' => -0.01)))['estado'] === 'devedor');

// A tela não afirma nada sobre dinheiro numa conta que ela não confirmou existir. É a
// mesma família do contrato de null, por outra porta: lá era "a consulta foi recusada",
// aqui é "a consulta rodou e não achou linha nenhuma". Antes desta rodada,
// ?usr_id=9999999 respondia HTTP 200 com o rótulo "em dia" e nome em branco — saldo
// zero porque não há lançamento de um id que não existe, o que é bem diferente de
// alguém estar quite.
//
// São TRÊS estados, e nenhum par deles pode se confundir: existe · não existe · não deu
// para perguntar. A busca é a mesma de conta_do_cestante(): só usr_id, sem usr_archive
// e sem papel, porque quem responde "existe" aqui não é quem decide quem pode ver — isso
// já passou pelo pode_ver_conta_de().
$cst_ok = cestante_da_conta($usr_t);
verifica("cestante que existe volta com estado ok e o nome que a tela mostra",
    $cst_ok['estado'] === 'ok' && $cst_ok['nome'] === 'tconta',
    json_encode($cst_ok));

// Um id que não existe. O + 99999 sai do alcance dos fixtures desta corrida sem depender
// de um literal que um dia pode virar linha de verdade na cópia de produção.
$cst_nao = cestante_da_conta($usr_t + 99999);
verifica("cestante que nao existe e 'inexistente', e nao um nome vazio",
    $cst_nao['estado'] === 'inexistente' && $cst_nao['nome'] === null,
    json_encode($cst_nao));

// O ID DO NÚCLEO, além do nome: o "voltar para Pagamentos Cestantes" do extrato abre a lista do
// núcleo da pessoa quando o histórico do navegador não leva de volta a ela (por exemplo, depois
// de gravar um ajuste no próprio extrato).
$nuc_de_usr_t = (int)valor_escalar("SELECT usr_nuc FROM usuarios WHERE usr_id = " . (int)$usr_t);
verifica("cestante que existe volta com o id do nucleo dele",
    $nuc_de_usr_t > 0 && isset($cst_ok['nuc_id']) && $cst_ok['nuc_id'] === $nuc_de_usr_t,
    json_encode($cst_ok) . " esperado nuc_id=" . $nuc_de_usr_t);
verifica("cestante que nao existe volta sem nucleo (nuc_id null)",
    array_key_exists('nuc_id', $cst_nao) && $cst_nao['nuc_id'] === null, json_encode($cst_nao));

// A mesma sombra de TEMPORARY TABLE do bloco de permissão: sem a coluna usr_nome_curto o
// SELECT é recusado (ERROR 1054) e o estado tem de ser 'indisponivel'. Se ele virasse
// 'inexistente', a tela recusaria a conta dizendo que ela não existe justamente quando o
// banco não deu resposta — trocando "não sei" por "não tem".
executa_sql("CREATE TEMPORARY TABLE usuarios (
    usr_id mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");

$sombra_nome_de_pe = (executa_sql("SELECT usr_nome_curto FROM usuarios") === false);
$cst_sem_banco     = cestante_da_conta($usr_t);

executa_sql("DROP TEMPORARY TABLE usuarios");

verifica("consulta recusada e 'indisponivel', nunca 'inexistente'",
    $sombra_nome_de_pe && $cst_sem_banco['estado'] === 'indisponivel'
    && $cst_sem_banco['nome'] === null,
    "sombra de pe = " . var_export($sombra_nome_de_pe, true)
        . " · resultado = " . json_encode($cst_sem_banco));

verifica("derrubada a sombra, o cestante volta a ser encontrado",
    cestante_da_conta($usr_t)['estado'] === 'ok');


echo "\npagamento\n";

// O pagamento credita o cestante e debita quem recebeu o dinheiro. As contas de
// destino deste fixture já nasceram no bloco "contas": $con_nuc_t é núcleo,
// $con_forn_t é produtor, $con_a e $con_b são da Rede. $con_t é a conta do
// cestante $usr_t — e é justamente ela que NÃO pode ser destino.

// saldo_da_conta() era a última da família a devolver 0.0 quando a consulta não roda —
// indistinguível de conta zerada. A alavanca é a sombra de TEMPORARY TABLE que o resto da
// suíte já usa, agora sobre `lancamentos` e sem a coluna lan_valor: o SUM é recusado
// (ERROR 1054) sem que mais nada mude.
//
// A asserção é `=== null` de propósito. Escrita como `!$saldo`, ela passaria também
// contra a versão defeituosa, porque 0.0 é falsy — é o mesmo cuidado que o teste de
// conta_do_cestante() já documenta.
$saldo_real = saldo_da_conta($con_t);

executa_sql("CREATE TEMPORARY TABLE lancamentos (
    lan_id  int(10) unsigned NOT NULL,
    lan_tra int(10) unsigned NOT NULL,
    lan_con mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");

$sombra_lan_de_pe = (executa_sql("SELECT lan_valor FROM lancamentos") === false);
$saldo_sem_banco  = saldo_da_conta($con_t);

executa_sql("DROP TEMPORARY TABLE lancamentos");

// Guarda do fixture: sem ela o teste ficaria verde por não haver o que quebrar.
verifica("a sombra sem lan_valor faz o servidor recusar a soma do saldo",
    $sombra_lan_de_pe, var_export($sombra_lan_de_pe, true));

verifica("saldo de consulta recusada e null, e nao conta zerada",
    $saldo_sem_banco === null, var_export($saldo_sem_banco, true));

verifica("derrubada a sombra, o saldo volta a ser o mesmo float de antes",
    is_float($saldo_real) && saldo_da_conta($con_t) === $saldo_real,
    "antes = " . var_export($saldo_real, true)
        . " · depois = " . var_export(saldo_da_conta($con_t), true));


$destinos = contas_de_destino();

verifica("nucleo, produtor e rede entram na lista de destinos, com rotulo",
    is_array($destinos)
    && isset($destinos[$con_nuc_t]) && trim($destinos[$con_nuc_t]) !== ''
    && isset($destinos[$con_forn_t]) && trim($destinos[$con_forn_t]) !== ''
    && isset($destinos[$con_a]) && trim($destinos[$con_a]) !== '',
    json_encode(is_array($destinos) ? array_slice($destinos, 0, 6, true) : $destinos));

// É o defeito que o brief da tarefa trazia: o `<select>` da tela oferece só os
// destinos legítimos, mas um POST carrega qualquer con_id. Com a conta de OUTRO
// cestante como destino, o lançamento debitaria a conta dele — e as duas pernas
// continuariam somando zero. Razão íntegro e errado, que nenhum invariante pega.
verifica("conta de cestante nao aparece entre os destinos",
    is_array($destinos) && !isset($destinos[$con_t]),
    "con_t = " . var_export($con_t, true));

// Duas contas com o MESMO rótulo, que é o caso que a revisão da branch mediu: a conta
// principal da Rede já existe ($con_rede, criada por conta_da_rede() com con_chave), e
// cria_conta() aceita uma segunda 'Rede Ecológica' — con_nome não tem UNIQUE, e não deve
// ter, porque é rótulo e não identidade. Sem desempate, as duas viram <option> idênticos
// na tela que move dinheiro, e quem escolhe a errada credita uma conta que NÃO é a
// contraparte dos débitos de entrega.
//
// A asserção olha para os dois lados da regra: as repetidas ficam diferentes entre si e
// cada uma carrega o próprio con_id, e a NÃO repetida continua limpa. Sem a segunda
// metade, uma versão que carimbasse #con_id em toda linha passaria verde.
// O nome sai do banco, e não de um literal: um teste do bloco de identidade renomeia a
// conta da Rede à mão, de propósito, para provar que a busca é por con_chave. Literal
// aqui daria dois nomes DIFERENTES e o teste ficaria verde sem duplicata nenhuma.
// A CONTA DE RESULTADO NAO E DESTINO. Estes testes usavam $con_rede (a principal, de
// con_chave) como contraparte de repasse e como destino, por conveniencia — mas ela e a
// contraparte que acumula custo e divida, nao um lugar onde dinheiro fica. A tela nunca
// a ofereceu depois da correcao, e o fixture passa a refletir producao: $con_a e uma
// conta da Rede SEM chave, que e o que a lista de destinos de fato oferece.
$nome_da_rede = valor_escalar("SELECT con_nome FROM contas WHERE con_id = " . (int)$con_a);
$con_rede_dup = cria_conta('rede', array('con_nome' => $nome_da_rede));
$dest_dup     = contas_de_destino();

verifica("rotulo repetido ganha desempate visivel nas DUAS contas, e o unico fica limpo",
    is_numeric($con_rede_dup) && $con_rede_dup != $con_rede && is_array($dest_dup)
    && $dest_dup[$con_rede] !== $dest_dup[$con_rede_dup]
    && strpos($dest_dup[$con_a], '#' . $con_a) !== false
    && strpos($dest_dup[$con_rede_dup], '#' . $con_rede_dup) !== false
    && strpos($dest_dup[$con_nuc_t], '#') === false,
    "nome no banco=" . json_encode($nome_da_rede)
        . " rede=" . json_encode(isset($dest_dup[$con_a]) ? $dest_dup[$con_a] : null)
        . " dup=" . json_encode(isset($dest_dup[$con_rede_dup]) ? $dest_dup[$con_rede_dup] : null)
        . " nucleo=" . json_encode(isset($dest_dup[$con_nuc_t]) ? $dest_dup[$con_nuc_t] : null));

// Some com a duplicata: o resto do bloco conta destinos e lançamentos, e uma conta a mais
// deixada para trás mudaria número alheio.
executa_sql("DELETE FROM contas WHERE con_id = " . (int)$con_rede_dup);

verifica("desfeita a duplicata, o rotulo da conta da Rede volta a ficar limpo",
    strpos(contas_de_destino()[$con_a], '#') === false);

$saldo_antes_cest = saldo_da_conta($con_t);
$saldo_antes_nuc  = saldo_da_conta($con_nuc_t);

$tra_p = registra_pagamento($usr_t, '2026-08-10 09:00:00', 30.00, $con_nuc_t,
                            'http://exemplo/comprovante', 'pago na entrega');

verifica("registra_pagamento devolve o id da transacao",
    is_numeric($tra_p) && $tra_p > 0, var_export($tra_p, true));

verifica("o pagamento credita o cestante",
    round(saldo_da_conta($con_t) - $saldo_antes_cest, 2) == 30.00,
    "variacao = " . (saldo_da_conta($con_t) - $saldo_antes_cest));

verifica("o pagamento debita a conta de destino",
    round(saldo_da_conta($con_nuc_t) - $saldo_antes_nuc, 2) == -30.00,
    "variacao = " . (saldo_da_conta($con_nuc_t) - $saldo_antes_nuc));

verifica("o comprovante, a observacao e o tipo ficam guardados",
    valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_p) === 'http://exemplo/comprovante'
    && valor_escalar("SELECT tra_obs FROM transacoes WHERE tra_id = " . (int)$tra_p) === 'pago na entrega'
    && valor_escalar("SELECT tra_tipo FROM transacoes WHERE tra_id = " . (int)$tra_p) === 'pagamento');

// Pagamento direto ao produtor: quem recebeu o dinheiro foi ele, e é ele que fica
// devendo à Rede. O destino é escolha de quem lança, não consequência do núcleo.
$saldo_antes_forn = saldo_da_conta($con_forn_t);
registra_pagamento($usr_t, '2026-08-10 09:00:00', 20.00, $con_forn_t, '', '');

verifica("pagamento direto a produtor debita o produtor",
    round(saldo_da_conta($con_forn_t) - $saldo_antes_forn, 2) == -20.00,
    "variacao = " . (saldo_da_conta($con_forn_t) - $saldo_antes_forn));

// A contagem de lançamentos na MESMA asserção é o que torna o teste real: sem ela,
// uma versão que devolvesse null DEPOIS de gravar passaria verde.
//
// $usr_t3 nasceu no bloco "contas" e nunca ganhou conta — as tentativas de lá foram
// todas recusadas —, então a conta dele nasce aqui, só para ser oferecida como
// destino ilegítimo.
$con_t3    = conta_do_cestante($usr_t3, true);
$lan_antes = (int)valor_escalar("SELECT COUNT(*) FROM lancamentos");

verifica("conta de cestante nao recebe pagamento, e nada e gravado",
    registra_pagamento($usr_t, '2026-08-10 09:00:00', 30.00, $con_t3, '', '') === null
    && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos") === $lan_antes,
    "con_t3 = " . var_export($con_t3, true)
        . " · lancamentos antes = $lan_antes · depois = " . valor_escalar("SELECT COUNT(*) FROM lancamentos"));

verifica("con_id que nao existe nao recebe pagamento, e nada e gravado",
    registra_pagamento($usr_t, '2026-08-10 09:00:00', 30.00, $con_t3 + 999999, '', '') === null
    && registra_pagamento($usr_t, '2026-08-10 09:00:00', 30.00, 'abc', '', '') === null
    && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos") === $lan_antes);

// pg_destino[0][] entrega ARRAY onde se espera escalar, e no PHP 8 `isset($a[$k])` com
// $k array é TypeError, não false — medido no container. Sem a recusa por tipo, a tela
// de pagamentos cai inteira por causa de um nome de campo no POST, e a alavanca deste
// teste é essa queda: sem a guarda, a suíte morre aqui em vez de ficar vermelha.
verifica("destino que chega como array e recusado, e nao derruba a pagina",
    registra_pagamento($usr_t, '2026-08-10 09:00:00', 30.00, array($con_nuc_t), '', '') === null
    && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos") === $lan_antes);

// Conta arquivada é conta que a administração tirou de circulação. Ela continua
// existindo — e o saldo dela continua contando —, mas não é mais oferecida nem
// aceita. Devolve a coluna ao original ANTES das asserções.
executa_sql("UPDATE contas SET con_archive = 1 WHERE con_id = " . (int)$con_forn_t);
$destinos_arq  = contas_de_destino();
$pag_arquivado = registra_pagamento($usr_t, '2026-08-10 09:00:00', 15.00, $con_forn_t, '', '');
executa_sql("UPDATE contas SET con_archive = 0 WHERE con_id = " . (int)$con_forn_t);

verifica("conta arquivada sai da lista e nao recebe pagamento",
    is_array($destinos_arq) && !isset($destinos_arq[$con_forn_t])
    && $pag_arquivado === null
    && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos") === $lan_antes,
    "pagamento = " . var_export($pag_arquivado, true));

$destinos_desarq = contas_de_destino();
verifica("desarquivada, a conta volta a ser destino",
    is_array($destinos_desarq) && isset($destinos_desarq[$con_forn_t]));

// A polaridade de contas_de_destino(), que o brief deixava em aberto: consulta
// recusada devolve NULL, e lista vazia quer dizer "não há destino cadastrado" —
// que é o estado da cópia de produção hoje, com `contas` zerada. A tela diz coisas
// diferentes para cada um, e por isso os dois não podem se confundir.
//
// A alavanca é uma TEMPORARY TABLE sem nuc_id sobre `nucleos`, e NÃO a sombra de
// `contas` usada nos outros blocos. A escolha é o teste: sombreando `contas`, quem
// recusa o pagamento é conta_do_cestante(), que cai na mesma sombra, e a guarda
// daqui fica sem alavanca — medido, a versão que aceita o destino quando a lista
// não vem sobreviveu às 125 asserções. Com a sombra em `nucleos`, o LEFT JOIN de
// contas_de_destino() é recusado (ERROR 1054) e todo o resto continua de pé: se a
// guarda cair, o pagamento é gravado de verdade, e a contagem pega.
$lan_antes_sombra = (int)valor_escalar("SELECT COUNT(*) FROM lancamentos");

executa_sql("CREATE TEMPORARY TABLE nucleos (
    nuc_nome_curto varchar(100) NOT NULL) ENGINE=InnoDB");

$sombra_dest_de_pe  = (executa_sql("SELECT nuc_id FROM nucleos") === false);
$conta_ainda_de_pe  = (conta_do_cestante($usr_t) == $con_t);
$destinos_sem_banco = contas_de_destino();
$pag_sem_banco      = registra_pagamento($usr_t, '2026-08-10 09:00:00', 30.00, $con_nuc_t, '', '');

executa_sql("DROP TEMPORARY TABLE nucleos");

// Guarda do fixture: sem ela o teste ficaria verde por não haver o que quebrar — e a
// segunda metade é o que separa esta sombra da de `contas`.
verifica("a sombra sem nuc_id recusa so a lista de destinos, e nao a busca de conta",
    $sombra_dest_de_pe && $conta_ainda_de_pe,
    "sombra de pe = " . var_export($sombra_dest_de_pe, true)
        . " · conta de pe = " . var_export($conta_ainda_de_pe, true));

verifica("consulta recusada devolve null, e nao lista vazia de destinos",
    $destinos_sem_banco === null, var_export($destinos_sem_banco, true));

// Sem lista não há contra o que conferir o destino, e destino não conferido é o
// defeito inteiro. A alavanca é a versão que "conserta" a tela deixando passar
// quando a lista não vem: essa grava, e a contagem a pega.
verifica("sem a lista de destinos nao se grava pagamento nenhum",
    $pag_sem_banco === null
    && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos") === $lan_antes_sombra,
    "pagamento = " . var_export($pag_sem_banco, true)
        . " · lancamentos antes = $lan_antes_sombra · depois = "
        . valor_escalar("SELECT COUNT(*) FROM lancamentos"));

// O pagamento tem de aparecer no extrato e mover o saldo PARA CIMA — é a regra de
// sinal do módulo, e é o teste que a segura: trocar as pernas em registra_pagamento
// faz o saldo afundar, e as duas pernas continuam somando zero.
$resumo_antes  = resumo_do_extrato(extrato_do_cestante($usr_t));
$tra_ext       = registra_pagamento($usr_t, '2026-08-11 09:00:00', 7.00, $con_nuc_t, '', '');
$extrato_pos   = extrato_do_cestante($usr_t);
$resumo_depois = resumo_do_extrato($extrato_pos);

verifica("o pagamento sobe o saldo do cestante, na regra de sinal do modulo",
    is_numeric($tra_ext) && $tra_ext > 0
    && round($resumo_depois['saldo'] - $resumo_antes['saldo'], 2) == 7.00,
    "antes = " . var_export($resumo_antes['saldo'], true)
        . " · depois = " . var_export($resumo_depois['saldo'], true));

$linha_pag = null;
foreach ((is_array($extrato_pos) ? $extrato_pos : array()) as $l)
    if ($l['tra_id'] === (int)$tra_ext) { $linha_pag = $l; break; }

verifica("o pagamento aparece no extrato como lancamento gravado",
    $linha_pag !== null && $linha_pag['situacao'] === 'gravado'
    && $linha_pag['valor'] == 7.00 && $linha_pag['cha'] === null,
    json_encode($linha_pag));


// --- leitura do formulário em lote -------------------------------------------
//
// A tela não tem alavanca automática nenhuma, então a leitura do POST mora numa
// função para poder ter uma. O que se testa aqui é o que o addendum chama de A5 —
// os arrays do POST não são fonte de verdade sobre a própria forma — mais a data,
// que é um caminho para derrubar a página.

$dt_ok = date('d/m/Y');

$lote_ok = linhas_de_pagamento(array(
    'pg_usr'         => array($usr_t, $usr_t3),
    'pg_dt'          => array($dt_ok, $dt_ok),
    'pg_valor'       => array('30,00', ''),
    'pg_destino'     => array($con_nuc_t, $con_nuc_t),
    'pg_comprovante' => array('pix', ''),
));

verifica("a linha preenchida e lida e a em branco e pulada sem virar recusa",
    count($lote_ok['linhas']) === 1 && $lote_ok['ignoradas'] === 0
    && $lote_ok['linhas'][0]['usr'] == $usr_t
    && $lote_ok['linhas'][0]['valor'] == 30.00
    && $lote_ok['linhas'][0]['dt'] === date('Y-m-d')
    && $lote_ok['linhas'][0]['comprovante'] === 'pix',
    json_encode($lote_ok));

// sizeof() sobre string lança TypeError no PHP 8: um POST com pg_usr=1, escalar em
// vez de array, derrubaria a tela inteira. Aqui não há linha para ler, e ponto.
$lote_escalar = linhas_de_pagamento(array(
    'pg_usr'     => '1',
    'pg_dt'      => $dt_ok,
    'pg_valor'   => '30,00',
    'pg_destino' => (string)$con_nuc_t,
));

verifica("POST sem a forma de lote nao vira linha nenhuma, e nao derruba a pagina",
    $lote_escalar['linhas'] === array() && $lote_escalar['ignoradas'] === 0,
    json_encode($lote_escalar));

// Arrays paralelos de tamanhos diferentes: o índice que falta vira linha
// malformada, e linha malformada se pula — não se adivinha.
$lote_torto = linhas_de_pagamento(array(
    'pg_usr'     => array($usr_t, $usr_t3),
    'pg_dt'      => array($dt_ok),
    'pg_valor'   => array('30,00'),
    'pg_destino' => array($con_nuc_t),
));

verifica("indice que falta num dos arrays vira linha ignorada, nao adivinhada",
    count($lote_torto['linhas']) === 1 && $lote_torto['ignoradas'] === 1,
    json_encode($lote_torto));

// A data é caminho de queda, e não só de erro: date_format(false, ...) é TypeError
// no PHP 8, e date_create_from_format devolve false para "ontem". Já '30/02/2026'
// é pior — ele PARSEIA e escorrega para 02/03, então a conferência olha os avisos,
// e não só o retorno.
$lote_data = linhas_de_pagamento(array(
    'pg_usr'     => array($usr_t, $usr_t, $usr_t),
    'pg_dt'      => array('ontem', '30/02/2026', $dt_ok . 'abc'),
    'pg_valor'   => array('30,00', '30,00', '30,00'),
    'pg_destino' => array($con_nuc_t, $con_nuc_t, $con_nuc_t),
));

verifica("data que nao e data vira linha ignorada, e nao derruba a pagina",
    $lote_data['linhas'] === array() && $lote_data['ignoradas'] === 3,
    json_encode($lote_data));

// Valor: o que não vira número positivo não vira lançamento. '1.234,56' entra
// porque é como a Rede escreve dinheiro; sem o tratamento do separador de milhar,
// formata_numero_para_mysql() devolveria '1,234.56', que não é número.
$lote_valor = linhas_de_pagamento(array(
    'pg_usr'     => array($usr_t, $usr_t, $usr_t, $usr_t),
    'pg_dt'      => array($dt_ok, $dt_ok, $dt_ok, $dt_ok),
    'pg_valor'   => array('0', '-5', 'trinta', '1.234,56'),
    'pg_destino' => array($con_nuc_t, $con_nuc_t, $con_nuc_t, $con_nuc_t),
));

verifica("valor que nao e numero positivo e ignorado, e o separador de milhar passa",
    count($lote_valor['linhas']) === 1 && $lote_valor['ignoradas'] === 3
    && $lote_valor['linhas'][0]['valor'] == 1234.56,
    json_encode($lote_valor));

// pg_destino[0][] entrega ARRAY onde se espera escalar. Sem a recusa por tipo, o
// valor seguiria para dentro de registra_pagamento e o (string) de algum ponto
// adiante emitiria "Array to string conversion" — aviso é o que o smoke.sh reprova.
$aviso_lote = '';
set_error_handler(function ($n, $s) use (&$aviso_lote) { $aviso_lote = $s; return true; });
$lote_array = linhas_de_pagamento(array(
    'pg_usr'     => array(array($usr_t)),
    'pg_dt'      => array($dt_ok),
    'pg_valor'   => array('30,00'),
    'pg_destino' => array($con_nuc_t),
));
restore_error_handler();

verifica("campo que chega como array e ignorado sem emitir aviso",
    $lote_array['linhas'] === array() && $lote_array['ignoradas'] === 1 && $aviso_lote === '',
    json_encode($lote_array) . " · aviso = " . var_export($aviso_lote, true));


// --- quem pode lançar --------------------------------------------------------
//
// A trava da tela mora numa função pela mesma razão da leitura do POST: escrita
// solta dentro do conta_pagamentos.php, nenhum teste a alcança. Snapshot e
// restauração da sessão como no bloco de permissão — lanca_transacao lê
// $_SESSION['usr.id'], e o bloco "caminho de producao" confere que ele saiu limpo.
$sessao_antes_pag = $_SESSION;

$_SESSION[PAP_BETA_TESTER]   = false;
$_SESSION[PAP_RESP_FINANCAS] = false;
$_SESSION[PAP_RESP_NUCLEO]   = false;
$_SESSION[PAP_ADM]           = true;
$_SESSION['usr.id']          = $usr_t;
$_SESSION['usr.nuc']         = 1;

// Desde 05/12/2026 o administrador lança sem Beta Tester: a Rede saiu do beta. Ele continua
// sendo o caso que decide, porque é ele que verifica_seguranca() valida sem olhar o parâmetro
// (common.inc.php:103-110) — e quem segura a porta são as negativas logo abaixo.
verifica("o administrador lanca pagamento, sem beta tester",
    pode_lancar_pagamento() === true);

$_SESSION[PAP_ADM] = false;
verifica("logado sem papel nenhum nao lanca pagamento",
    pode_lancar_pagamento() === false);

$_SESSION[PAP_BETA_TESTER] = true;
verifica("beta tester sozinho nao lanca pagamento",
    pode_lancar_pagamento() === false);

$_SESSION[PAP_ADM] = true;
verifica("beta tester mais administrador lanca",
    pode_lancar_pagamento() === true);

$_SESSION[PAP_ADM]         = false;
$_SESSION[PAP_RESP_NUCLEO] = true;
// Responsável por Núcleo não lança mais: as finanças do núcleo são do papel novo.
verifica("beta tester mais responsavel de nucleo NAO lanca",
    pode_lancar_pagamento() === false);

// O papel novo lança, e sem Beta Tester, no núcleo da sessão.
$pg_guarda = array($_SESSION[PAP_BETA_TESTER], isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null,
                   isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : null);
$_SESSION[PAP_RESP_NUCLEO]          = false;
$_SESSION[PAP_BETA_TESTER]          = false;
$_SESSION[PAP_RESP_FINANCAS_NUCLEO] = true;
$_SESSION['usr.id']                 = $usr_t;
$_SESSION['usr.nuc']                = 1;
verifica("responsavel financas do nucleo lanca, mesmo sem beta tester",
    pode_lancar_pagamento() === true);
$_SESSION[PAP_RESP_FINANCAS_NUCLEO] = false;
list($_SESSION[PAP_BETA_TESTER], $_SESSION['usr.id'], $_SESSION['usr.nuc']) = $pg_guarda;

$_SESSION[PAP_RESP_NUCLEO]   = false;
$_SESSION[PAP_RESP_FINANCAS] = true;
verifica("beta tester mais responsavel financas lanca",
    pode_lancar_pagamento() === true);

// O cestante comum com Beta passa por beta_tester_na_sessao() — vê o próprio extrato — e
// não passa por aqui. É a distinção entre as duas funções, e sem este caso a lista de
// papéis poderia sumir inteira sem nenhum teste reclamar.
$_SESSION[PAP_RESP_FINANCAS] = false;
verifica("cestante comum ve o proprio extrato, mas nao lanca pagamento",
    function_exists('beta_tester_na_sessao') && beta_tester_na_sessao() === true
    && pode_lancar_pagamento() === false);

$_SESSION = $sessao_antes_pag;

verifica("o bloco de pagamento devolveu a sessao ao que era",
    !isset($_SESSION['usr.id']) && !isset($_SESSION[PAP_BETA_TESTER]),
    "sessao = " . json_encode($_SESSION));

// ---------------------------------------------------------------------------
echo "\nedicao da descricao de um lancamento\n";
// ---------------------------------------------------------------------------

// lanca_transacao() carimba tra_usr_registro a partir da sessao, entao o bloco
// precisa de um usr.id — e precisa DEVOLVER a sessao como estava, senao um teste
// mais adiante ve usuario de fixture onde nao devia. Ja aconteceu.
$sessao_usr_antes = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null;
$_SESSION['usr.id'] = $usr_t;
$tra_ed = lanca_transacao('2026-03-01 10:00:00', 'pagamento', $con_nuc_t, $con_t, 33.00,
    'texto original', array('comprovante' => 'http://original.example/a.pdf'));

verifica("fixture da edicao foi lancado",
    is_numeric($tra_ed) && $tra_ed > 0, var_export($tra_ed, true));

$saldo_antes_ed = saldo_da_conta($con_t);

verifica("editar a descricao devolve true",
    edita_descricao_transacao($tra_ed, 'texto corrigido', 'http://novo.example/b.pdf') === true);

verifica("o texto e o comprovante mudaram",
    valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_ed) === 'texto corrigido'
    && valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_ed) === 'http://novo.example/b.pdf');

// O ponto da funcao: editar descricao NAO pode mexer em dinheiro.
verifica("o saldo NAO muda ao editar a descricao",
    abs(saldo_da_conta($con_t) - $saldo_antes_ed) < 0.001,
    "antes=$saldo_antes_ed depois=" . saldo_da_conta($con_t));

verifica("as duas pernas continuam somando zero",
    !in_array((int)$tra_ed, array_map('intval', transacoes_desbalanceadas()), true));

// O rastro e a razao de a funcao existir: sem ele a edicao ficaria invisivel, e a
// linha continuaria dizendo que foi registrada por quem a criou, na data original.
verifica("o rastro registra quem editou e quando",
    (int)valor_escalar("SELECT tra_usr_alteracao FROM transacoes WHERE tra_id = " . (int)$tra_ed) === (int)$usr_t
    && valor_escalar("SELECT tra_dt_alteracao FROM transacoes WHERE tra_id = " . (int)$tra_ed) !== null);

verifica("lancamento nao editado tem o rastro NULO",
    valor_escalar("SELECT tra_dt_alteracao FROM transacoes WHERE tra_id = " . (int)$tra_p) === null);

verifica("tra_id invalido nao grava nada",
    edita_descricao_transacao(0, 'x', 'y') === false
    && edita_descricao_transacao('abc', 'x', 'y') === false);

// UPDATE recusado pelo servidor: executa_sql devolve false e a funcao tem de dizer
// false. Sombreia transacoes com uma TEMPORARY sem as colunas.
executa_sql("CREATE TEMPORARY TABLE transacoes (tra_id int)");
$disse_ok = edita_descricao_transacao($tra_ed, 'nao devia gravar', 'x');
executa_sql("DROP TEMPORARY TABLE transacoes");

verifica("UPDATE recusado NAO e relatado como sucesso",
    $disse_ok === false,
    var_export($disse_ok, true));

verifica("e o texto continua o de antes",
    valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_ed) === 'texto corrigido');

// NAO HA TESTE para o outro retorno de executa_sql, e a razao vale registrar.
//
// executa_sql (common.inc.php:389) devolve o INTEIRO 0 quando nao ha conexao, e
// `0 !== false` e VERDADEIRO — foi por isso que a funcao passou a exigir `=== true`.
// Mas esse caminho e INALCANCAVEL aqui: edita_descricao_transacao() chama
// prep_para_bd() antes de executa_sql(), e prep_para_bd faz
// mysqli_real_escape_string($conn_link, ...), que no PHP 8 LANCA com conexao nula.
// Tentei a alavanca e o processo morre em common.inc.php:221, sem chegar ao UPDATE.
//
// Ou seja: `=== true` e a comparacao certa e continua, mas o fail-open que ela fecha
// nao era explotavel nesta funcao. Registrado assim em vez de fingir que ha guarda.

// cestante_da_transacao(): quem chama precisa dela para aplicar pode_ver_conta_de().
verifica("cestante_da_transacao acha o dono da conta",
    cestante_da_transacao($tra_ed) === (int)$usr_t,
    var_export(cestante_da_transacao($tra_ed), true));

verifica("transacao inexistente nao tem dono",
    cestante_da_transacao(99999999) === null);

if ($sessao_usr_antes === null) unset($_SESSION['usr.id']);
else                            $_SESSION['usr.id'] = $sessao_usr_antes;

// ---------------------------------------------------------------------------
echo "\nadministracao de contas\n";
// ---------------------------------------------------------------------------

// cria_contas_que_faltam() e idempotente por construcao: cria_conta() esbarra na
// UNIQUE de con_nuc/con_forn. A segunda passada tem de criar ZERO.
$criadas_1 = cria_contas_que_faltam();
$criadas_2 = cria_contas_que_faltam();

verifica("cria_contas_que_faltam cria na primeira passada",
    is_int($criadas_1) && $criadas_1 > 0, var_export($criadas_1, true));

verifica("e cria ZERO na segunda — idempotente",
    $criadas_2 === 0, var_export($criadas_2, true));

// Nucleo arquivado nao ganha conta: nao e destino valido, e a conta seria lixo.
verifica("nucleo arquivado nao ganha conta",
    (int)valor_escalar("SELECT COUNT(*) FROM contas c JOIN nucleos n ON n.nuc_id = c.con_nuc
                        WHERE c.con_tipo = 'nucleo' AND n.nuc_archive = 1") === 0);

verifica("produtor arquivado nao ganha conta",
    (int)valor_escalar("SELECT COUNT(*) FROM contas c JOIN fornecedores f ON f.forn_id = c.con_forn
                        WHERE c.con_tipo = 'produtor' AND f.forn_archive = 1") === 0);

// renomear muda o rotulo e SO o rotulo
$con_ren = cria_conta('rede', array('con_nome' => 'Rede Teste Renomear', 'con_chave' => 'rede_teste_ren'));
verifica("renomear devolve true e troca o rotulo",
    renomeia_conta($con_ren, 'Rede (conta Fulana)') === true
    && valor_escalar("SELECT con_nome FROM contas WHERE con_id = " . (int)$con_ren) === 'Rede (conta Fulana)');

verifica("renomear NAO mexe no tipo nem na chave",
    valor_escalar("SELECT con_tipo FROM contas WHERE con_id = " . (int)$con_ren) === 'rede'
    && valor_escalar("SELECT con_chave FROM contas WHERE con_id = " . (int)$con_ren) === 'rede_teste_ren');

// rotulo em branco vira <option> invisivel numa tela que move dinheiro
verifica("nome vazio e recusado",
    renomeia_conta($con_ren, '') === false && renomeia_conta($con_ren, '   ') === false);

verifica("con_id invalido e recusado",
    renomeia_conta(0, 'x') === false && arquiva_conta('abc', true) === false);

// arquivar tira dos destinos sem apagar
$antes_arq = count((array)contas_de_destino());
verifica("arquivar devolve true", arquiva_conta($con_ren, true) === true);

verifica("conta arquivada sai da lista de destinos",
    count((array)contas_de_destino()) === $antes_arq - 1,
    "antes=$antes_arq depois=" . count((array)contas_de_destino()));

verifica("mas a conta continua existindo",
    (int)valor_escalar("SELECT COUNT(*) FROM contas WHERE con_id = " . (int)$con_ren) === 1);

verifica("desarquivar traz de volta",
    arquiva_conta($con_ren, false) === true
    && count((array)contas_de_destino()) === $antes_arq);

// ---------------------------------------------------------------------------
echo "\ndestinos repartidos em grupos\n";
// ---------------------------------------------------------------------------

// GUARDA ESTRUTURAL, e nao teste discriminante: hoje contas_de_destino() ACHATA o
// que contas_de_destino_por_grupo() devolve, entao as duas sao iguais por construcao
// e esta assercao nao tem como falhar — conferido por mutacao, injetar conta fantasma
// no grupo faz a plana herda-la junto.
//
// Fica porque o dia em que alguem separar as duas em consultas independentes, ela
// passa a valer: e a plana que registra_pagamento() usa para validar o destino do
// POST, e divergencia entre elas seria a tela oferecendo o que a fronteira recusa.
$g_sem  = contas_de_destino_por_grupo();
$p_sem  = contas_de_destino();
$ids_g  = array();
foreach ((array)$g_sem as $grupo) foreach ($grupo['contas'] as $cid => $r) $ids_g[] = $cid;
$ids_p = array_keys((array)$p_sem);
sort($ids_g); sort($ids_p);

verifica("agrupada e plana tem exatamente as mesmas contas",
    $ids_g === $ids_p,
    "agrupada=" . count($ids_g) . " plana=" . count($ids_p));

verifica("nenhum grupo vem vazio",
    count(array_filter((array)$g_sem, function ($x) { return !count($x['contas']); })) === 0);

// Com nucleo em foco, o caixa DELE sai num grupo proprio, antes dos outros nucleos.
$g_foco = contas_de_destino_por_grupo(21);
$titulos = array();
foreach ((array)$g_foco as $grupo) $titulos[] = $grupo['titulo'];

verifica("com nucleo em foco aparece o grupo 'Nucleo deste painel'",
    in_array('Núcleo deste painel', $titulos, true),
    implode(' | ', $titulos));

verifica("sem nucleo em foco NAO aparece esse grupo",
    !in_array('Núcleo deste painel', array_map(function ($x) { return $x['titulo']; }, (array)$g_sem), true));

// A tela de pagamentos so lembra destino do nucleo em foco e das contas da Rede, e decide
// pela CHAVE do grupo: produtor lembrado viraria o destino de todo mundo.
$chave_de = array();
foreach ((array)$g_foco as $grupo) $chave_de[$grupo['titulo']] = isset($grupo['chave']) ? $grupo['chave'] : null;
verifica("cada grupo de destino traz uma chave estavel, alem do titulo",
    (!isset($chave_de['Núcleo deste painel']) || $chave_de['Núcleo deste painel'] === 'nucleo_em_foco')
 && (!isset($chave_de['Contas da Rede'])      || $chave_de['Contas da Rede'] === 'rede')
 && count(array_filter(array_keys($chave_de), function ($t) use ($chave_de) {
        return strpos($t, 'Produtores') === 0 && $chave_de[$t] !== 'produtores'; })) === 0
 && count(array_filter($chave_de, function ($c) { return $c === null; })) === 0,
    json_encode($chave_de));

// A ORDEM DOS GRUPOS E A ORDEM EM QUE A PESSOA PROCURA, e o primeiro lugar e do nucleo
// dela. O cestante entrega o dinheiro a quem responde pelo proprio nucleo na esmagadora
// maioria das vezes; as contas da Rede vinham no topo e punham a opcao mais rara acima
// da mais comum, numa lista em que a primeira ja vem selecionada.
$pos_rede = array_search('Contas da Rede', $titulos, true);
$pos_foco = array_search('Núcleo deste painel', $titulos, true);
// os produtores vêm em blocos por tipo ("Produtores · Secos"…), depois dos outros; atrás
// deles só pode vir o bloco da conta de passagem, que é o último quando existe
$pos_prod = false;
foreach ($titulos as $i => $t) if (strpos($t, 'Produtores') === 0) { $pos_prod = $i; break; }
$so_produtor_depois = ($pos_prod !== false);
// a exceção é achada pela CHAVE do bloco, e não pelo título, que é texto de tela e muda
$chaves_ordem = array();
foreach ((array)$g_foco as $grupo) $chaves_ordem[] = isset($grupo['chave']) ? $grupo['chave'] : null;
if ($pos_prod !== false)
    foreach (array_slice($titulos, $pos_prod) as $i => $t)
        if (strpos($t, 'Produtores') !== 0
            && !(isset($chaves_ordem[$pos_prod + $i]) && $chaves_ordem[$pos_prod + $i] === 'passagem'
                 && $pos_prod + $i === count($titulos) - 1))
            $so_produtor_depois = false;
verifica("ordem: nucleo da pessoa, Rede, outros, produtores por ultimo",
    $pos_foco !== false && $pos_rede !== false && $pos_prod !== false
    && $pos_foco < $pos_rede && $pos_rede < $pos_prod && $so_produtor_depois,
    implode(' | ', $titulos));

// SEM nucleo em foco a Rede volta a ser o primeiro: ali nao ha "o nucleo desta tela",
// e a conta da Rede e o destino mais provavel.
$tit_sem = array_map(function ($x) { return $x['titulo']; }, (array)$g_sem);
verifica("sem nucleo em foco, as contas da Rede vem primeiro",
    array_search('Contas da Rede', $tit_sem, true) === 0, implode(' | ', $tit_sem));

// PRODUTORES POR TIPO. O bloco único "Produtores" trazia os 85 produtores com conta em
// ordem alfabética; agora cada tipo de produto do cadastro do fornecedor tem o seu bloco,
// em ordem alfabética do tipo (os parecidos ficam juntos), e quem não tem tipo vai para o
// último. A tela de pagamentos e o caixa do núcleo desenham estes blocos.
$forn_pt_a = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (12, 'zz teste tipo a', 'Teste Tipo A', 0)");
$forn_pt_b = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (4, 'zz teste tipo b', 'Teste Tipo B', 0)");
$forn_pt_s = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (-1, 'zz teste sem tipo', 'Teste Sem Tipo', 0)");
$con_pt_a = (int)cria_conta('produtor', array('con_forn' => $forn_pt_a));
$con_pt_b = (int)cria_conta('produtor', array('con_forn' => $forn_pt_b));
$con_pt_s = (int)cria_conta('produtor', array('con_forn' => $forn_pt_s));

// A ASSOCIAÇÃO NÃO É DESTINO (05/12/2026, pedido da coordenação): o tipo de produto "Associação" é a cota de
// associação, e não produtor a quem se paga. Sai de todas as listas de destino — a do cestante, a de Pagamentos e a
// do caixa do núcleo, que nascem da mesma consulta — e o servidor recusa o pagamento para ela.
$tipo_assoc = valor_escalar("SELECT prodt_id FROM produtotipos WHERE TRIM(prodt_nome) = 'Associação' LIMIT 1");
if (!$tipo_assoc) $tipo_assoc = insere("INSERT INTO produtotipos (prodt_nome) VALUES ('Associação')");
$forn_assoc = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (" . (int)$tipo_assoc . ", 'zz teste associacao', 'Teste Associacao', 0)");
$con_assoc = (int)cria_conta('produtor', array('con_forn' => $forn_assoc));
$plana_assoc = contas_de_destino();
$tit_assoc = array_map(function ($g) { return $g['titulo']; }, (array)contas_de_destino_por_grupo());
$prod_assoc = contas_de_destino_do_tipo('produtor');
$pg_assoc = $con_assoc ? registra_pagamento($usr_t, '2026-10-15 00:00:00', 5.00, $con_assoc, '', '', 'cota de teste') : 'sem conta';
verifica("a Associação não é destino: fora da lista plana, dos blocos e da lista de produtores, e o pagamento para ela é recusado",
    $con_assoc > 0 && is_array($plana_assoc) && !isset($plana_assoc[$con_assoc])
    && !in_array('Produtores · Associação', $tit_assoc, true)
    && is_array($prod_assoc) && !isset($prod_assoc[$con_assoc]) && isset($prod_assoc[$con_pt_a]) && !$pg_assoc,
    json_encode(array($tit_assoc, $pg_assoc)));

$g_pt = (array)contas_de_destino_por_grupo();
$bloco_de = array(); $tit_todos = array(); $tit_prod = array(); $grupos_prod = array();
foreach ($g_pt as $grupo)
{
    $tit_todos[] = $grupo['titulo'];
    if ($grupo['chave'] === 'produtores') { $tit_prod[] = $grupo['titulo']; $grupos_prod[] = $grupo; }
    foreach ($grupo['contas'] as $cid => $r) $bloco_de[(int)$cid] = $grupo['titulo'];
}
$tipo_nome = function ($id) { return (string)valor_escalar("SELECT prodt_nome FROM produtotipos WHERE prodt_id = $id"); };
$bloco = function ($cid) use ($bloco_de) { return isset($bloco_de[$cid]) ? $bloco_de[$cid] : null; };

verifica("produtor aparece no bloco do seu tipo",
    $bloco($con_pt_a) === 'Produtores · ' . $tipo_nome(12) && $bloco($con_pt_b) === 'Produtores · ' . $tipo_nome(4),
    var_export(array($bloco($con_pt_a), $bloco($con_pt_b)), true));
verifica("produtor sem tipo vai para o último bloco de produtor",
    $bloco($con_pt_s) === 'Produtores · sem tipo' && end($tit_prod) === 'Produtores · sem tipo',
    var_export($bloco($con_pt_s), true) . ' · último de produtor: ' . var_export(end($tit_prod), true));

// a ordem alfabética dos tipos é a do banco, que sabe ordenar com acento
$esperado = array();
$res_tp = executa_sql("SELECT DISTINCT pt.prodt_nome FROM contas c JOIN fornecedores f ON f.forn_id = c.con_forn
                         JOIN produtotipos pt ON pt.prodt_id = f.forn_prodt
                        WHERE c.con_tipo = 'produtor' AND c.con_archive = 0 AND f.forn_archive = 0
                          AND TRIM(pt.prodt_nome) <> 'Associação'
                        ORDER BY pt.prodt_nome");   // a cota de associação não é destino (05/12/2026)
while ($res_tp && ($l = mysqli_fetch_row($res_tp))) $esperado[] = 'Produtores · ' . trim($l[0]);
$esperado[] = 'Produtores · sem tipo';
verifica("os blocos de produtor vêm em ordem alfabética do tipo, e o sem tipo por último",
    $tit_prod === $esperado, implode(' | ', $tit_prod));
verifica("não sobra bloco chamado só Produtores", !in_array('Produtores', $tit_todos, true));

$tem_pt = function_exists('produtores_por_tipo');
verifica("a lista de produtores do caixa do núcleo é a dos blocos de produtor",
    $tem_pt && produtores_por_tipo() === $grupos_prod,
    $tem_pt ? count((array)produtores_por_tipo()) . ' blocos' : 'produtores_por_tipo() não existe');


// CONTA DE PASSAGEM: custo da Rede pago por um núcleo (a Urca paga o apoio logístico) ou
// por um cestante. Quem pagou registra para ela (repasse no caixa do núcleo, pagamento em
// Pagamentos Cestantes), e as finanças da Rede lançam a despesa com rateio saindo dela. As
// contas 1 e 2 ficam iguais ao banco, sem o par de passagem que só existia no sistema.
$forn_pas = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (-1, 'zz teste chave', 'Teste Chave Reservada', 0)");
// Com a conta já criada (a cópia de produção depois da migração), a recusa viria da UNIQUE
// de con_chave, e não da reserva: o teste passaria pelo motivo errado. Por isso a chave da
// conta que já existe sai do caminho, dentro da transação, e volta logo depois.
$con_pas_existente = (int)valor_escalar("SELECT con_id FROM contas WHERE con_chave = 'rede_passagem'");
if ($con_pas_existente) executa_sql("UPDATE contas SET con_chave = NULL WHERE con_id = $con_pas_existente");
$n_contas_pas = (int)valor_escalar("SELECT COUNT(*) FROM contas");
$recusou_pas = cria_conta('produtor', array('con_forn' => $forn_pas, 'con_chave' => 'rede_passagem')) === null;
$sobrou_pas  = (int)valor_escalar("SELECT COUNT(*) FROM contas") - $n_contas_pas;
if ($con_pas_existente) executa_sql("UPDATE contas SET con_chave = 'rede_passagem' WHERE con_id = $con_pas_existente");
$reservadas = chaves_reservadas();
verifica("a chave da conta de passagem é só de conta da Rede",
    $recusou_pas && $sobrou_pas === 0
    && isset($reservadas['rede_passagem']) && $reservadas['rede_passagem'] === 'rede',
    'recusou=' . var_export($recusou_pas, true) . ' contas a mais=' . $sobrou_pas);

$con_pas = cria_conta('rede', array('con_nome' => 'Conta de passagem (custos da Rede pagos por núcleo ou cestante)', 'con_chave' => 'rede_passagem'));
if (!$con_pas) $con_pas = valor_escalar("SELECT con_id FROM contas WHERE con_chave = 'rede_passagem'");
$con_pas = (int)$con_pas;

$g_pas = (array)contas_de_destino_por_grupo(21);
$na_rede = false; $no_bloco = false;
foreach ($g_pas as $grupo)
{
    if ($grupo['titulo'] === 'Contas da Rede' && isset($grupo['contas'][$con_pas])) $na_rede = true;
    if (isset($grupo['chave']) && $grupo['chave'] === 'passagem' && isset($grupo['contas'][$con_pas])) $no_bloco = true;
}
// O bloco se chama "Pagamento de despesa da Rede" e vem LOGO ANTES dos produtores (05/12/2026; era "Outro
// destino", no fim). O informe do cestante tem a sua própria ordem (o produtor numa opção só, antes da
// despesa da Rede). O bloco é achado pela chave, e não pelo título; o seguinte tem de ser o primeiro dos
// produtores.
$i_pas = null;
foreach (array_values($g_pas) as $i => $grupo) if (isset($grupo['chave']) && $grupo['chave'] === 'passagem') $i_pas = $i;
$g_pas_l = array_values($g_pas);
verifica("a conta de passagem fica num bloco próprio, \"Pagamento de despesa da Rede\", logo antes dos produtores, fora das Contas da Rede",
    $con_pas > 0 && $no_bloco && !$na_rede && $i_pas !== null
    && $g_pas_l[$i_pas]['titulo'] === 'Pagamento de despesa da Rede' && count($g_pas_l[$i_pas]['contas']) === 1
    && isset($g_pas_l[$i_pas + 1]['chave']) && $g_pas_l[$i_pas + 1]['chave'] === 'produtores'
    && count(array_filter(array_slice($g_pas_l, 0, $i_pas), function ($x) { return $x['chave'] === 'produtores'; })) === 0,
    json_encode(array_map(function ($x) { return $x['titulo']; }, $g_pas)));
// A tela de pagamentos lembra o destino só nas chaves 'nucleo_em_foco' e 'rede', e o padrão é
// a primeira conta do bloco "Contas da Rede": fora dele e com outra chave, a passagem nunca
// vira o destino de quem só aperta Enter.
// O grupo é achado pela CONTA (05/12/2026): olhar o último grupo deixou de dizer algo quando a passagem foi para
// antes dos produtores.
$grupo_do_pas = null;
foreach ($g_pas as $grupo) if (isset($grupo['contas'][$con_pas])) $grupo_do_pas = $grupo;
verifica("a conta de passagem não vira destino lembrado",
    is_array($grupo_do_pas) && isset($grupo_do_pas['chave'])
    && !in_array($grupo_do_pas['chave'], array('nucleo_em_foco', 'rede'), true),
    var_export(is_array($grupo_do_pas) && isset($grupo_do_pas['chave']) ? $grupo_do_pas['chave'] : null, true));

// o fluxo inteiro: 30 de um cestante, 50 de um núcleo, despesa de 80 com rateio; zera
$nuc_pas = null;
foreach (array_keys((array)quotas_de_rateio()) as $n) { $nuc_pas = (int)$n; break; }
if ($nuc_pas !== null && !conta_do_nucleo($nuc_pas)) cria_conta('nucleo', array('con_nuc' => $nuc_pas));
// a diferença, e não o saldo absoluto: a conta real pode ter pendência numa cópia de produção
$saldo_pas_antes = saldo_da_conta($con_pas);
// DESPESA DA REDE PEDE DESCRIÇÃO (05/12/2026): o pagamento que vai para a conta de passagem é uma despesa da Rede paga
// por alguém, e a Rede só o casa com a despesa se souber o que foi pago. Sem descrição, não registra — em qualquer
// caminho, porque a regra mora em registra_pagamento().
$tem_fdd = function_exists('falta_descricao_da_despesa_da_rede');
verifica("despesa da Rede sem descrição: na passagem, texto vazio, só espaços ou não-texto falta; com texto, ou outro destino, não",
    $tem_fdd && falta_descricao_da_despesa_da_rede($con_pas, '') && falta_descricao_da_despesa_da_rede((string)$con_pas, '   ')
    && falta_descricao_da_despesa_da_rede($con_pas, null) && falta_descricao_da_despesa_da_rede($con_pas, array('x'))
    && !falta_descricao_da_despesa_da_rede($con_pas, 'táxi') && !falta_descricao_da_despesa_da_rede($con_ren, ''));
$tra_antes_fdd = (int)valor_escalar("SELECT COUNT(*) FROM transacoes");
$sem_desc_fdd = registra_pagamento($usr_t, '2026-10-15 00:00:00', 30.00, $con_pas, '', '', '');
$espacos_fdd  = registra_pagamento($usr_t, '2026-10-15 00:00:00', 30.00, $con_pas, '', '', '   ');
verifica("pagamento para a conta de passagem sem descrição não é registrado",
    $tem_fdd && !$sem_desc_fdd && !$espacos_fdd && (int)valor_escalar("SELECT COUNT(*) FROM transacoes") === $tra_antes_fdd);
$tra_pas_c = registra_pagamento($usr_t, '2026-10-15 00:00:00', 30.00, $con_pas, '', '', 'despesa da Rede paga pelo cestante (teste)');
$tra_pas_n = ($nuc_pas === null) ? null : lanca_movimento_nucleo($nuc_pas, 'repasse', '2026-10-15', 50.00, $con_pas,
    array('historico' => 'repasse para o apoio logístico (teste)'));
$tra_pas_d = lanca_despesa_da_rede('2026-10-15', 'logistica', 80.00, $con_pas, 'apoio logístico pago por núcleo e cestante',
    sugere_rateio(80.00, 'igual'));
$saldo_pas_depois = saldo_da_conta($con_pas);
verifica("pagamento de cestante, repasse de núcleo e despesa da Rede usam a conta de passagem, e o que entra é o que sai",
    $tra_pas_c && $tra_pas_n && $tra_pas_d && $saldo_pas_antes !== null && $saldo_pas_depois !== null
    && abs((float)$saldo_pas_depois - (float)$saldo_pas_antes) < 0.005,
    var_export(array($tra_pas_c, $tra_pas_n, $tra_pas_d, $saldo_pas_antes, $saldo_pas_depois), true));

verifica("a conta de passagem aparece em Contas da Rede, com o extrato dela",
    array_key_exists($con_pas, (array)contas_de_caixa_da_rede()));

// A CONTA DE PASSAGEM NÃO É CAIXA. O "total em caixa" é o que se confere com os bancos, e ela
// não é banco: sai dele e aparece no que está pendurado, como "a casar". Também não recebe
// receita (rendimento) nem paga produtor.
$tem_cp = function_exists('conta_de_passagem');
verifica("conta_de_passagem() acha a conta pela chave",
    $tem_cp && conta_de_passagem() === $con_pas, $tem_cp ? var_export(conta_de_passagem(), true) : 'não existe');

$pos_pas_a = posicao_da_rede();
$tra_pas_r = ($nuc_pas === null) ? null : lanca_movimento_nucleo($nuc_pas, 'repasse', '2026-10-16', 50.00, $con_pas,
    array('historico' => 'repasse para um custo da Rede (teste)'));
$pos_pas_d = posicao_da_rede();
$pas_no_caixa = false;
foreach ((array)(is_array($pos_pas_d) ? $pos_pas_d['caixa']['contas'] : array()) as $c)
    if ((int)$c['con_id'] === $con_pas) $pas_no_caixa = true;
$casar = function ($pos) {
    return (is_array($pos) && isset($pos['pendurado']['passagem_a_casar'])) ? (float)$pos['pendurado']['passagem_a_casar'] : null;
};
// o núcleo repassou 50 para pagar um custo da Rede: o dinheiro saiu (o total em caixa cai 50) e
// fica a casar até a despesa da Rede ser lançada
verifica("a conta de passagem não entra no total em caixa: o que ela tem aparece como a casar",
    $tra_pas_r && is_array($pos_pas_a) && is_array($pos_pas_d) && !$pas_no_caixa
    && $casar($pos_pas_a) !== null && $casar($pos_pas_d) !== null
    && abs(($casar($pos_pas_d) - $casar($pos_pas_a)) - 50.00) < 0.005
    && abs(($pos_pas_d['caixa']['total'] - $pos_pas_a['caixa']['total']) + 50.00) < 0.005,
    var_export(array('no_caixa' => $pas_no_caixa, 'casar' => array($casar($pos_pas_a), $casar($pos_pas_d)),
        'total' => array(is_array($pos_pas_a) ? $pos_pas_a['caixa']['total'] : null, is_array($pos_pas_d) ? $pos_pas_d['caixa']['total'] : null)), true));

verifica("receita (rendimento) não entra na conta de passagem",
    lanca_receita_da_rede('2026-10-16', $con_pas, 10.00, 'rendimento teste') === null);

$forn_pas_p = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (-1, 'zz teste pago da passagem', 'Teste Pago da Passagem', 0)");
$con_pas_p = (int)cria_conta('produtor', array('con_forn' => $forn_pas_p));
verifica("pagamento a produtor não sai da conta de passagem",
    $con_pas_p > 0 && lanca_pagamento_a_produtor_da_rede('2026-10-16', $con_pas_p, 10.00, $con_pas, 'teste', '') === null);

// O AJUSTE DA CONTA DE PASSAGEM mora na linha "a casar" do Caixa da Rede, e precisa do id dela:
// a posição o devolve junto, para a tela não procurar a conta uma segunda vez.
verifica("a posição da Rede devolve o id da conta de passagem, para o ajuste",
    is_array($pos_pas_d) && isset($pos_pas_d['pendurado']['passagem_con_id'])
    && (int)$pos_pas_d['pendurado']['passagem_con_id'] === $con_pas,
    var_export(is_array($pos_pas_d) && isset($pos_pas_d['pendurado']['passagem_con_id']) ? $pos_pas_d['pendurado']['passagem_con_id'] : null, true));

// SEM A CONTA DE PASSAGEM (instalação sem a migração), tudo como antes: a chave sai do caminho
// dentro da transação, e uma conta de banco recebe receita e paga produtor normalmente.
$con_banco_pas = (int)cria_conta('rede', array('con_nome' => 'Rede Banco Teste Passagem'));
executa_sql("UPDATE contas SET con_chave = NULL WHERE con_id = $con_pas");
$id_sem_pas  = conta_de_passagem();
$pos_sem_pas = posicao_da_rede();
$rec_sem_pas = lanca_receita_da_rede('2026-10-17', $con_banco_pas, 1.00, 'rendimento sem passagem');
$pg_sem_pas  = lanca_pagamento_a_produtor_da_rede('2026-10-17', $con_pas_p, 1.00, $con_banco_pas, 'sem passagem', '');
executa_sql("UPDATE contas SET con_chave = 'rede_passagem' WHERE con_id = $con_pas");
verifica("sem a conta de passagem, tudo funciona como antes",
    $id_sem_pas === 0 && is_array($pos_sem_pas) && abs((float)$pos_sem_pas['pendurado']['passagem_a_casar']) < 0.005
    && $rec_sem_pas && $pg_sem_pas,
    var_export(array($id_sem_pas, $rec_sem_pas, $pg_sem_pas), true));

// CUSTO DA REDE PAGO PELO NÚCLEO é tipo próprio no caixa do núcleo ("O que foi"), e não um
// repasse para uma conta técnica: o nome da conta, com "ou cestante", levou alguém a registrar ali
// o que um cestante pagou. Por trás é um repasse para a conta de passagem, com quem recebeu
// gravado, e a conta vem da chave, nunca do formulário.
$pas_antes_cr = saldo_da_conta($con_pas);
$tra_cr = ($nuc_pas === null) ? null : lanca_movimento_nucleo($nuc_pas, 'custo_rede', '2026-10-18', 30.00, $con_banco_pas,
    array('favorecido' => 'Beltrano', 'historico' => 'apoio logístico de outubro'));
$pernas_cr = $tra_cr ? pernas_de($tra_cr) : array();
verifica("custo da Rede pago pelo núcleo vira repasse para a conta de passagem, com quem recebeu",
    $tra_cr && valor_escalar("SELECT tra_tipo FROM transacoes WHERE tra_id = " . (int)$tra_cr) === 'repasse'
    && valor_escalar("SELECT tra_favorecido FROM transacoes WHERE tra_id = " . (int)$tra_cr) === 'Beltrano'
    && isset($pernas_cr[$con_pas]) && abs($pernas_cr[$con_pas] + 30.00) < 0.005 && !isset($pernas_cr[$con_banco_pas])
    && abs((saldo_da_conta($con_pas) - $pas_antes_cr) + 30.00) < 0.005,
    var_export(array($tra_cr, $pernas_cr), true));

// CUSTO DA REDE PEDE DESCRIÇÃO (05/12/2026), como o pagamento de cestante para a passagem: a Rede só casa o custo com
// a despesa se souber o que foi pago. Vale para todo lançamento do caixa que cai na conta de passagem.
$tra_antes_crd = (int)valor_escalar("SELECT COUNT(*) FROM transacoes");
$cr_sem_desc = ($nuc_pas === null) ? 'sem núcleo'
    : lanca_movimento_nucleo($nuc_pas, 'custo_rede', '2026-10-18', 7.00, $con_banco_pas, array('favorecido' => 'Beltrano'));
$cr_espacos  = ($nuc_pas === null) ? 'sem núcleo'
    : lanca_movimento_nucleo($nuc_pas, 'custo_rede', '2026-10-18', 7.00, $con_banco_pas, array('historico' => '   '));
$rp_sem_desc = ($nuc_pas === null) ? 'sem núcleo'
    : lanca_movimento_nucleo($nuc_pas, 'repasse', '2026-10-18', 7.00, $con_pas);
verifica("custo da Rede pago pelo núcleo (ou repasse para a passagem) sem descrição é recusado, e nada é gravado",
    $cr_sem_desc === null && $cr_espacos === null && $rp_sem_desc === null
    && (int)valor_escalar("SELECT COUNT(*) FROM transacoes") === $tra_antes_crd,
    var_export(array($cr_sem_desc, $cr_espacos, $rp_sem_desc), true));

// Sem a conta de passagem (a chave fora do lugar), o custo da Rede é recusado, e a conta de banco
// mandada junto não vira destino no lugar dela. Com a chave de volta, o mesmo lançamento passa: é
// a falta da conta que recusa, e não o tipo.
$banco_antes_sem = saldo_da_conta($con_banco_pas);
executa_sql("UPDATE contas SET con_chave = NULL WHERE con_id = $con_pas");
$tra_cr_sem = ($nuc_pas === null) ? 'sem núcleo'
            : lanca_movimento_nucleo($nuc_pas, 'custo_rede', '2026-10-18', 5.00, $con_banco_pas, array('historico' => 'custo da Rede de teste'));
$banco_depois_sem = saldo_da_conta($con_banco_pas);
executa_sql("UPDATE contas SET con_chave = 'rede_passagem' WHERE con_id = $con_pas");
$tra_cr_volta = ($nuc_pas === null) ? null
              : lanca_movimento_nucleo($nuc_pas, 'custo_rede', '2026-10-18', 5.00, $con_banco_pas, array('historico' => 'custo da Rede de teste'));
verifica("sem a conta de passagem, o custo da Rede pago pelo núcleo é recusado sem cair no banco mandado junto, e com ela de volta passa",
    $tra_cr_sem === null && abs($banco_depois_sem - $banco_antes_sem) < 0.005 && $tra_cr_volta,
    var_export(array($tra_cr_sem, $tra_cr_volta), true));

// ARQUIVADA, a conta de passagem também não recebe custo da Rede: os outros caminhos (repasse
// comum, pagamento de cestante, despesa da Rede) já a recusam pela lista de destinos, e o Caixa da
// Rede deixa conta arquivada de fora — o dinheiro sairia do total sem aparecer no "a casar". A
// conta de banco mandada junto não pode virar destino no lugar dela.
$pas_antes_arq   = saldo_da_conta($con_pas);
$banco_antes_arq = saldo_da_conta($con_banco_pas);
executa_sql("UPDATE contas SET con_archive = 1 WHERE con_id = $con_pas");
$tra_cr_arq = ($nuc_pas === null) ? 'sem núcleo'
            : lanca_movimento_nucleo($nuc_pas, 'custo_rede', '2026-10-18', 6.00, $con_banco_pas, array('historico' => 'custo da Rede de teste'));
executa_sql("UPDATE contas SET con_archive = 0 WHERE con_id = $con_pas");
verifica("com a conta de passagem arquivada, o custo da Rede pago pelo núcleo é recusado, e nada cai no banco mandado junto",
    $tra_cr_arq === null
    && abs(saldo_da_conta($con_pas) - $pas_antes_arq) < 0.005
    && abs(saldo_da_conta($con_banco_pas) - $banco_antes_arq) < 0.005,
    var_export($tra_cr_arq, true));

$tem_rep = function_exists('contas_da_rede_para_repasse');
$lista_rep = $tem_rep ? contas_da_rede_para_repasse() : null;
verifica("a lista de contas do repasse comum não tem a conta de passagem",
    is_array($lista_rep) && !isset($lista_rep[$con_pas]) && isset($lista_rep[$con_banco_pas]),
    $tem_rep ? json_encode(array_keys((array)$lista_rep)) : 'contas_da_rede_para_repasse() não existe');

// NO EXTRATO DO CAIXA DO NÚCLEO, repasse para a conta de passagem vem marcado como custo da Rede
// pago pelo núcleo, tenha sido lançado pelo tipo próprio ou como repasse comum (os de antes do tipo
// existir, sem quem recebeu): a tela mostra a linha com o nome escolhido em "O que foi", e não o
// nome da conta, que cita também o cestante. Repasse para banco não vem marcado. A marca sai da
// conta do outro lado, e não de como a linha foi lançada.
$tra_rp_banco = ($nuc_pas === null) ? null : lanca_movimento_nucleo($nuc_pas, 'repasse', '2026-10-18', 7.00, $con_banco_pas, array());
$marca_cr = array();
foreach ((array)($nuc_pas === null ? null : extrato_do_nucleo($nuc_pas)) as $l)
    $marca_cr[$l['tra_id']] = array_key_exists('custo_rede', $l) ? $l['custo_rede'] : 'sem a chave';
$quero_cr = array((int)$tra_cr => true, (int)$tra_pas_n => true, (int)$tra_rp_banco => false);
$ok_cr = $tra_cr && $tra_pas_n && $tra_rp_banco;
foreach ($quero_cr as $id_cr => $quero) $ok_cr = $ok_cr && array_key_exists($id_cr, $marca_cr) && $marca_cr[$id_cr] === $quero;
verifica("no extrato do núcleo, repasse para a conta de passagem vem como custo da Rede (com ou sem quem recebeu), e para banco não",
    $ok_cr, json_encode(array_intersect_key($marca_cr, $quero_cr)));

// NO EXTRATO DO CESTANTE e na resposta do salvar em Pagamentos Cestantes, o pagamento para a conta
// de passagem tem como destino "Custo da Rede pago pelo cestante": o nome da conta cita também o
// núcleo, e fica para as telas da Rede. Destino de banco continua com o nome da conta.
$dest_c = 'linha não achada';
foreach ((array)extrato_do_cestante($usr_t) as $l)
    if (isset($l['tra_id']) && (int)$l['tra_id'] === (int)$tra_pas_c) $dest_c = $l['contraparte'];
verifica("no extrato do cestante, o pagamento para a conta de passagem tem como destino o custo da Rede pago pelo cestante",
    $tra_pas_c && $dest_c === 'Custo da Rede pago pelo cestante', var_export($dest_c, true));

$planos_t = contas_de_destino();
$tem_rd   = function_exists('rotulo_de_destino_do_cestante');
verifica("a resposta do salvar diz 'Custo da Rede pago pelo cestante' para a conta de passagem, e o nome da conta para banco",
    $tem_rd && is_array($planos_t) && isset($planos_t[$con_banco_pas])
    && rotulo_de_destino_do_cestante($con_pas, $planos_t) === 'Custo da Rede pago pelo cestante'
    && rotulo_de_destino_do_cestante($con_banco_pas, $planos_t) === $planos_t[$con_banco_pas]
    && rotulo_de_destino_do_cestante(-1, $planos_t) === '',
    $tem_rd ? json_encode(array(rotulo_de_destino_do_cestante($con_pas, (array)$planos_t))) : 'rotulo_de_destino_do_cestante() não existe');

// NO FLUXO DE CAIXA DO NÚCLEO, o custo da Rede pago pelo núcleo tem linha própria, logo abaixo do
// repasse à Rede, que fica só com o que foi para as contas de banco: é o que se confere com o
// extrato do banco. A linha vem da conta do outro lado, como no extrato do caixa, e por isso o
// repasse comum para a conta de passagem (os de antes do tipo) também vai para ela. Os valores
// esperados saem de uma soma direta, pela conta do outro lado, do caixa do núcleo em outubro.
$fx_pas = ($nuc_pas === null) ? null : fluxo_de_caixa_mensal($nuc_pas, 2026);
$fx_linha = array();
foreach ((array)($fx_pas ? $fx_pas['linhas'] : array()) as $l) $fx_linha[$l['chave']] = $l;
$caixa_pas = ($nuc_pas === null) ? 0 : (int)conta_do_nucleo($nuc_pas);
$em_out = "l.lan_con = $caixa_pas AND t.tra_tipo = 'repasse' AND t.tra_dt >= '2026-10-01' AND t.tra_dt < '2026-11-01'";
$quer_custo = round((float)valor_escalar("SELECT IFNULL(SUM(l.lan_valor),0) FROM lancamentos l JOIN transacoes t ON t.tra_id = l.lan_tra
    WHERE $em_out AND EXISTS (SELECT 1 FROM lancamentos o WHERE o.lan_tra = t.tra_id AND o.lan_con = $con_pas)"), 2);
$quer_rep = round((float)valor_escalar("SELECT IFNULL(SUM(l.lan_valor),0) FROM lancamentos l JOIN transacoes t ON t.tra_id = l.lan_tra
    WHERE $em_out AND NOT EXISTS (SELECT 1 FROM lancamentos o WHERE o.lan_tra = t.tra_id AND o.lan_con = $con_pas)"), 2);
verifica("no fluxo de caixa do núcleo, o custo da Rede pago pelo núcleo tem linha própria, e o repasse à Rede fica só com o que foi para banco",
    isset($fx_linha['custo_rede'], $fx_linha['repasse'])
    && $fx_linha['custo_rede']['bloco'] === 'repasses' && $fx_linha['custo_rede']['rotulo'] === 'custo da Rede pago pelo núcleo'
    && $quer_custo >= 80.00 && $quer_rep >= 7.00
    && abs($fx_linha['custo_rede']['meses'][10] - $quer_custo) < 0.005
    && abs($fx_linha['repasse']['meses'][10] - $quer_rep) < 0.005,
    json_encode(array('custo' => isset($fx_linha['custo_rede']) ? $fx_linha['custo_rede']['meses'][10] : 'sem a linha',
                      'repasse' => isset($fx_linha['repasse']) ? $fx_linha['repasse']['meses'][10] : 'sem a linha',
                      'quer_custo' => $quer_custo, 'quer_rep' => $quer_rep)));

// E OS TOTAIS NÃO MUDAM: a separação só troca a linha onde o valor aparece. As saídas de outubro
// batem com a soma direta do caixa, o saldo do fim do ano bate com o saldo da conta, e a linha
// nova fica logo abaixo do repasse à Rede.
$sai_out = round((float)valor_escalar("SELECT IFNULL(SUM(l.lan_valor),0) FROM lancamentos l JOIN transacoes t ON t.tra_id = l.lan_tra
    WHERE l.lan_con = $caixa_pas AND l.lan_valor > 0 AND t.tra_dt >= '2026-10-01' AND t.tra_dt < '2026-11-01'"), 2);
$ordem_fx = array();
foreach ((array)($fx_pas ? $fx_pas['linhas'] : array()) as $l) $ordem_fx[] = $l['chave'];
$pos_rep_fx = array_search('repasse', $ordem_fx, true);
verifica("no fluxo de caixa do núcleo, os totais continuam os do caixa, e o custo da Rede vem logo abaixo do repasse à Rede",
    $fx_pas && $sai_out > 0 && abs($fx_pas['saidas'][10] - $sai_out) < 0.005
    && abs($fx_pas['saldo_acumulado'][12] + (float)saldo_da_conta($caixa_pas)) < 0.005
    && $pos_rep_fx !== false && array_search('custo_rede', $ordem_fx, true) === $pos_rep_fx + 1,
    json_encode(array('saidas_out' => $fx_pas ? $fx_pas['saidas'][10] : null, 'quer' => $sai_out,
                      'saldo_fim' => $fx_pas ? $fx_pas['saldo_acumulado'][12] : null, 'conta' => saldo_da_conta($caixa_pas),
                      'ordem' => $ordem_fx)));

// EM CONTAS DA REDE, na aba da conta de passagem, a linha do custo da Rede pago pelo núcleo traz
// quem recebeu: é o que quem casa o "a casar" confere com a despesa da Rede.
$ext_pas = extrato_da_conta_da_rede($con_pas, '2026-10-01', '2026-11-01');
$fav_pas = 'linha não achada';
foreach ((array)($ext_pas ? $ext_pas['linhas'] : array()) as $l)
    if ((int)$l['tra_id'] === (int)$tra_cr) $fav_pas = array_key_exists('favorecido', $l) ? $l['favorecido'] : 'sem a chave';
verifica("em Contas da Rede, a linha do custo da Rede pago pelo núcleo traz quem recebeu",
    $fav_pas === 'Beltrano', var_export($fav_pas, true));


// ---------------------------------------------------------------------------
echo "\ncomprovante como link\n";
// ---------------------------------------------------------------------------

verifica("http e https viram link",
    comprovante_como_link('http://exemplo.org/a.pdf') === 'http://exemplo.org/a.pdf'
    && comprovante_como_link('https://drive.google.com/file/d/abc/view') === 'https://drive.google.com/file/d/abc/view');

// O que este teste protege: virar href sem conferir o esquema aceitaria
// javascript:..., e um clique executaria script escolhido por quem lancou o
// pagamento. Lista de PERMISSAO, nao de bloqueio.
$hostis = array(
    'javascript:alert(1)',
    'JavaScript:alert(1)',
    'data:text/html;base64,PHNjcmlwdD4=',
    'vbscript:msgbox(1)',
    'file:///etc/passwd',
    '//exemplo.org/sem-esquema',
);
$virou_link = array();
foreach ($hostis as $h) if (comprovante_como_link($h) !== '') $virou_link[] = $h;

verifica("esquema que nao e http/https nunca vira link",
    count($virou_link) === 0,
    "viraram link: " . implode(' | ', $virou_link));

verifica("texto comum nao vira link",
    comprovante_como_link('recibo 4432 do caderno') === ''
    && comprovante_como_link('') === '' && comprovante_como_link(null) === '');

// Aspas e sinais de marcacao fora, para o valor nao escapar do atributo href.
verifica("url com aspas ou marcacao nao vira link",
    comprovante_como_link('https://x.org/a" onmouseover="alert(1)') === ''
    && comprovante_como_link('https://x.org/<script>') === '');

// ---------------------------------------------------------------------------
echo "\nCaixa do nucleo: as quatro pernas (spec 4)\n";
// ---------------------------------------------------------------------------

// Le as pernas de uma transacao como con_id => valor. O invariante do modulo e que
// somem zero; cada teste abaixo confere ALEM disso QUAL conta ficou com QUAL sinal,
// porque somar zero e verdade tambem quando as duas pernas estao trocadas — e
// trocadas elas dizem o contrario do que aconteceu.
function pernas_de($tra_id)
{
    $res = executa_sql("SELECT lan_con, lan_valor FROM lancamentos WHERE lan_tra = " . (int)$tra_id);
    $p = array();
    if ($res) while ($row = mysqli_fetch_array($res, MYSQLI_ASSOC))
        $p[(int)$row['lan_con']] = round((float)$row['lan_valor'], 2);
    return $p;
}

// cria_contas_que_faltam(), exercitada acima, ja abriu conta para TODO nucleo ativo —
// inclusive os de fixture. Entao aqui se procura primeiro: cria_conta devolveria null
// pela UNIQUE de con_nuc, e $con_caixa vazio faria as pernas serem lidas pela chave "".
$con_caixa = conta_do_nucleo($nuc_livre[3]);
if (!$con_caixa)
    $con_caixa = cria_conta('nucleo', array('con_nuc' => $nuc_livre[3], 'con_nome' => 'Caixa Teste'));

verifica("o caixa de teste existe (guarda do fixture: sem ele nada abaixo pode falhar)",
    $con_caixa > 0, var_export($con_caixa, true));

verifica("conta_do_nucleo acha a conta do nucleo",
    conta_do_nucleo($nuc_livre[3]) == $con_caixa,
    "esperado $con_caixa, veio " . var_export(conta_do_nucleo($nuc_livre[3]), true));

verifica("conta_do_nucleo devolve null para nucleo sem conta",
    conta_do_nucleo(99999999) === null,
    var_export(conta_do_nucleo(99999999), true));

// DESPESA — saiu dinheiro do caixa para alguem que NAO tem conta no sistema: o
// motorista. A outra perna vai para a conta de contrapartida, e nao para a Rede: dizer
// que a Rede assumiu o custo era verdade no modelo antigo e deixou de ser quando a
// despesa virou custo do proprio nucleo, medido no resultado.
$con_contra = conta_de_contrapartida();
$tra_desp = lanca_movimento_nucleo($nuc_livre[3], 'despesa', '2026-08-01 10:00:00', 45.00,
    null, array('categoria' => 'passagens', 'historico' => 'passagem do motorista',
                'favorecido' => 'Seu Sicrano'));
$p = pernas_de($tra_desp);
verifica("despesa: caixa +45 e contrapartida -45, sem tocar na Rede",
    $tra_desp && isset($p[$con_caixa]) && $p[$con_caixa] == 45.00
             && isset($p[$con_contra]) && $p[$con_contra] == -45.00
             && !isset($p[$con_a]),
    "tra=" . var_export($tra_desp, true) . " pernas=" . json_encode($p));

verifica("e guarda QUEM recebeu, que nao tem conta e nao teria onde ficar",
    valor_escalar("SELECT tra_favorecido FROM transacoes WHERE tra_id = " . (int)$tra_desp) === 'Seu Sicrano',
    var_export(valor_escalar("SELECT tra_favorecido FROM transacoes WHERE tra_id = " . (int)$tra_desp), true));

// A conta escolhida no POST e IGNORADA em despesa, nao recusada — a tela nao oferece o
// campo, mas um POST antigo ou forjado ainda pode trazer um. Recusar repetiria o erro
// do mv_categoria: campo que a tela nao mostra derrubando lancamento legitimo.
$tra_ign = lanca_movimento_nucleo($nuc_livre[3], 'despesa', '2026-08-01 11:00:00', 5.00,
    $con_forn_t, array('categoria' => 'outros'));
$p_ign = pernas_de($tra_ign);
verifica("conta mandada numa despesa e ignorada, e o lancamento acontece",
    $tra_ign && isset($p_ign[$con_contra]) && !isset($p_ign[$con_forn_t]),
    json_encode($p_ign));

verifica("despesa grava a categoria",
    valor_escalar("SELECT tra_categoria FROM transacoes WHERE tra_id = " . (int)$tra_desp) === 'passagens',
    var_export(valor_escalar("SELECT tra_categoria FROM transacoes WHERE tra_id = " . (int)$tra_desp), true));

// REPASSE — as MESMAS pernas da despesa, de proposito. O que separa os dois e o
// tra_tipo, e e por isso que a categoria existe: sem ela o relatorio nao conseguiria
// dizer se o dinheiro foi gasto ou entregue.
$tra_rep = lanca_movimento_nucleo($nuc_livre[3], 'repasse', '2026-08-02 10:00:00', 300.00,
    $con_a, array('historico' => 'repasse da entrega de julho'));
$p = pernas_de($tra_rep);
verifica("repasse: nucleo +300 e rede -300, mesmas pernas da despesa",
    $tra_rep && $p[$con_caixa] == 300.00 && $p[$con_a] == -300.00,
    "tra=" . var_export($tra_rep, true) . " pernas=" . json_encode($p));

verifica("repasse NAO tem categoria",
    valor_escalar("SELECT tra_categoria FROM transacoes WHERE tra_id = " . (int)$tra_rep) === null,
    var_export(valor_escalar("SELECT tra_categoria FROM transacoes WHERE tra_id = " . (int)$tra_rep), true));

// PAGAMENTO A PRODUTOR — o nucleo paga direto, encurtando a transferencia bancaria.
$tra_pp = lanca_movimento_nucleo($nuc_livre[3], 'pagamento_produtor', '2026-08-03 10:00:00', 120.00,
    $con_forn_t, array('historico' => 'pago direto na entrega'));
$p = pernas_de($tra_pp);
verifica("pagamento a produtor: nucleo +120 e produtor -120",
    $tra_pp && $p[$con_caixa] == 120.00 && $p[$con_forn_t] == -120.00,
    "tra=" . var_export($tra_pp, true) . " pernas=" . json_encode($p));

// OUTRA RECEITA — entrou dinheiro no caixa, de quem tambem nao tem conta: doacao,
// rendimento. Unica das quatro em que o caixa cresce, e por decisao do time ela e
// receita DO NUCLEO, entrando no equilibrio dele.
$tra_rec = lanca_movimento_nucleo($nuc_livre[3], 'receita', '2026-08-04 10:00:00', 60.00,
    null, array('historico' => 'doacao de cestante'));
$p = pernas_de($tra_rec);
verifica("outra receita: caixa -60 e contrapartida +60 (o caixa cresce)",
    $tra_rec && $p[$con_caixa] == -60.00 && $p[$con_contra] == 60.00
             && !isset($p[$con_a]),
    "tra=" . var_export($tra_rec, true) . " pernas=" . json_encode($p));

verifica("as quatro somam zero, como toda transacao do modulo",
    count(transacoes_desbalanceadas()) === 0,
    json_encode(transacoes_desbalanceadas()));

// ---------------------------------------------------------------------------
echo "\nCaixa do nucleo: o que NAO pode virar lancamento\n";
// ---------------------------------------------------------------------------

verifica("tipo que nao existe e recusado",
    lanca_movimento_nucleo($nuc_livre[3], 'saque', '2026-08-05 10:00:00', 10.00, $con_a) === null);

verifica("despesa SEM categoria e recusada",
    lanca_movimento_nucleo($nuc_livre[3], 'despesa', '2026-08-05 10:00:00', 10.00, $con_a) === null);

verifica("despesa com categoria inventada e recusada",
    lanca_movimento_nucleo($nuc_livre[3], 'despesa', '2026-08-05 10:00:00', 10.00, $con_a,
        array('categoria' => 'churrasco')) === null);

// O formulario manda mv_categoria em TODO lancamento — esconder o campo com
// display:none nao impede o envio. Recusar por isso rejeitava todo repasse feito pela
// tela. O que a guarda precisa garantir e que categoria nao seja GRAVADA fora de
// despesa; a assercao e essa, e nao a recusa.
// Num caixa DIFERENTE do que o bloco do extrato confere, senao esta linha entraria
// naquela contagem e o teste de "as quatro formas" passaria a medir cinco.
$tra_cat_ign = lanca_movimento_nucleo($nuc_livre[2], 'repasse', '2026-08-05 10:00:00', 10.00,
    $con_a, array('categoria' => 'passagens'));

verifica("categoria fora de despesa e IGNORADA, e o lancamento acontece",
    $tra_cat_ign > 0, var_export($tra_cat_ign, true));

verifica("e nao fica gravada: tra_categoria segue NULL",
    valor_escalar("SELECT tra_categoria FROM transacoes WHERE tra_id = " . (int)$tra_cat_ign) === null,
    var_export(valor_escalar("SELECT tra_categoria FROM transacoes WHERE tra_id = " . (int)$tra_cat_ign), true));

// A contraparte e a fronteira: sem esta guarda um POST forjado lancaria despesa
// contra a conta de um cestante, tirando dele dinheiro que ele nao gastou.
verifica("contraparte que nao esta em contas_de_destino e recusada (conta de cestante)",
    lanca_movimento_nucleo($nuc_livre[3], 'repasse', '2026-08-05 10:00:00', 10.00, $con_t) === null);

verifica("repasse contra conta de PRODUTOR e recusado",
    lanca_movimento_nucleo($nuc_livre[3], 'repasse', '2026-08-05 10:00:00', 10.00, $con_forn_t) === null);

verifica("pagamento a produtor contra conta da REDE e recusado",
    lanca_movimento_nucleo($nuc_livre[3], 'pagamento_produtor', '2026-08-05 10:00:00', 10.00, $con_a) === null);

verifica("contraparte igual a propria conta do nucleo e recusada",
    lanca_movimento_nucleo($nuc_livre[3], 'repasse', '2026-08-05 10:00:00', 10.00, $con_caixa) === null);

// pg_destino[] no POST entrega ARRAY onde se espera escalar; no PHP 8 isso e
// TypeError dentro do isset(), e a tela cairia inteira por causa de um nome de campo.
verifica("contraparte em ARRAY nao derruba a pagina, so recusa",
    lanca_movimento_nucleo($nuc_livre[3], 'repasse', '2026-08-05 10:00:00', 10.00, array(1)) === null);

verifica("valor zero e negativo sao recusados",
    lanca_movimento_nucleo($nuc_livre[3], 'repasse', '2026-08-05 10:00:00', 0, $con_a) === null
    && lanca_movimento_nucleo($nuc_livre[3], 'repasse', '2026-08-05 10:00:00', -5, $con_a) === null);

verifica("nucleo SEM conta e recusado",
    lanca_movimento_nucleo(99999999, 'repasse', '2026-08-05 10:00:00', 10.00, $con_a) === null);

// Nenhuma das recusas acima pode ter deixado meia transacao gravada.
verifica("nenhuma recusa gravou transacao pela metade",
    count(transacoes_desbalanceadas()) === 0
    && valor_escalar("SELECT COUNT(DISTINCT lan_tra) FROM lancamentos WHERE lan_con = " . (int)$con_caixa) == 5,
    "desbalanceadas=" . json_encode(transacoes_desbalanceadas())
        . " no caixa=" . var_export(valor_escalar("SELECT COUNT(DISTINCT lan_tra) FROM lancamentos WHERE lan_con = " . (int)$con_caixa), true));

// ---------------------------------------------------------------------------
echo "\nCaixa do nucleo: categorias e extrato\n";
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
echo "\nCaixa do nucleo: o POST que o FORMULARIO manda, e nao so a forma da API\n";
// ---------------------------------------------------------------------------

// ESTE bloco existe por causa de um defeito que passou por 210 testes verdes.
//
// A tela esconde o campo Categoria quando o tipo nao e despesa — mas display:none NAO
// impede o envio, entao o navegador manda mv_categoria em TODO lancamento. Os testes
// acima chamam a funcao com os campos que aquele tipo usa, que e a forma da API, e
// nunca a forma que o formulario produz. Resultado: repasse pela tela era recusado
// sempre, e nenhuma assercao via.
//
// A regra que fica: quando existe uma TELA chamando, teste tambem a chamada QUE ELA FAZ.
$caixa_form = conta_do_nucleo($nuc_livre[1]);
if (!$caixa_form)
    $caixa_form = cria_conta('nucleo', array('con_nuc' => $nuc_livre[1], 'con_nome' => 'Caixa Formulario'));

verifica("o caixa deste bloco existe (guarda do fixture)", $caixa_form > 0, var_export($caixa_form, true));

foreach (array('despesa' => $con_a, 'repasse' => $con_a,
               'receita' => $con_a, 'pagamento_produtor' => $con_forn_t) as $tipo_form => $contra)
{
    // exatamente o que a tela monta: categoria SEMPRE, historico e comprovante sempre
    $tra_form = lanca_movimento_nucleo($nuc_livre[1], $tipo_form, '2026-08-06 10:00:00', 25.00,
        $contra, array('categoria' => 'outros', 'historico' => 'como o formulario manda',
                       'comprovante' => ''));

    verifica("$tipo_form aceita o POST completo do formulario",
        $tra_form > 0, var_export($tra_form, true));

    // e a categoria so fica gravada onde ela significa alguma coisa
    $cat_form = valor_escalar("SELECT tra_categoria FROM transacoes WHERE tra_id = " . (int)$tra_form);
    verifica("$tipo_form grava categoria so quando e despesa",
        $tipo_form === 'despesa' ? ($cat_form === 'outros') : ($cat_form === null),
        var_export($cat_form, true));
}

// ---------------------------------------------------------------------------
echo "\ncontraparte: para onde o dinheiro foi\n";
// ---------------------------------------------------------------------------

// O extrato dizia que houve um pagamento e nao dizia para onde. A tela de edicao do
// cestante precisa mostrar isso porque a conta NAO se edita: quem corrige a descricao
// tem de poder conferir o destino antes de decidir se o caso e de ajuste.
$tra_dest = registra_pagamento($usr_t, '2026-08-07', 40.00, $con_nuc_t, '', '');
$ext_dest = extrato_do_cestante($usr_t);
$linha_dest = null;
foreach ((array)$ext_dest as $l) if ($l['tra_id'] === $tra_dest) $linha_dest = $l;

verifica("o extrato do cestante traz a conta de destino do pagamento",
    $linha_dest !== null && $linha_dest['contraparte'] === 'Núcleo ' . valor_escalar(
        "SELECT nuc_nome_curto FROM nucleos WHERE nuc_id = " . (int)$nuc_livre[2]),
    var_export($linha_dest ? $linha_dest['contraparte'] : null, true));

verifica("e o tipo, para a tela nao chamar de 'destino' o que destino nao e",
    $linha_dest !== null && $linha_dest['tipo'] === 'pagamento',
    var_export($linha_dest ? $linha_dest['tipo'] : null, true));

// Linha DERIVADA nao e lancamento e nao tem outro lado. A chave existe assim mesmo,
// para a tela nao ter de testar a situacao antes de ler — mesma regra de 'comprovante'.
$derivada = null;
foreach ((array)$ext_dest as $l) if ($l['situacao'] === 'derivado') { $derivada = $l; break; }
verifica("linha derivada tem a chave contraparte, vazia",
    $derivada !== null && array_key_exists('contraparte', $derivada) && $derivada['contraparte'] === '',
    $derivada === null ? 'sem linha derivada no fixture' : var_export($derivada['contraparte'], true));

// O prefixo importa: sem ele "Urca" (nucleo) se confunde com uma conta da Rede chamada
// "Urca", e as duas apareceriam identicas na tela de edicao.
verifica("o rotulo leva o prefixo do tipo, como na lista de destinos",
    rotulo_de_contraparte(array('contra_tipo' => 'nucleo',   'nuc_nome_curto'  => 'Urca')) === 'Núcleo Urca'
 && rotulo_de_contraparte(array('contra_tipo' => 'produtor', 'forn_nome_curto' => 'Bionatur')) === 'Produtor Bionatur'
 && rotulo_de_contraparte(array('contra_tipo' => 'cestante', 'usr_nome_curto'  => 'Sicrano')) === 'Sicrano'
 && rotulo_de_contraparte(array('contra_tipo' => 'rede',     'contra_nome'     => 'Rede Ecológica 1')) === 'Rede Ecológica 1');

// Coluna ausente e o caso normal, nao excecao: cada consulta traz so o que precisa, e
// ler chave inexistente sairia como warning no meio da tela.
verifica("coluna ausente nao vira warning nem texto inventado",
    rotulo_de_contraparte(array()) === ''
 && rotulo_de_contraparte(array('contra_tipo' => 'nucleo')) === 'Núcleo ');

$so_rede = contas_de_destino_do_tipo('rede');
$so_forn = contas_de_destino_do_tipo('produtor');
$todas_d = contas_de_destino();

verifica("contas_de_destino_do_tipo('rede') traz a conta da Rede e nenhum produtor",
    is_array($so_rede) && isset($so_rede[$con_a]) && !isset($so_rede[$con_forn_t]),
    "rede=$con_a forn=$con_forn_t · " . json_encode(array_keys((array)$so_rede)));

verifica("contas_de_destino_do_tipo('produtor') traz o produtor e nenhuma conta da Rede",
    is_array($so_forn) && isset($so_forn[$con_forn_t]) && !isset($so_forn[$con_a]));

// Herda o recorte de contas_de_destino(), e nao um SELECT proprio: e essa heranca que
// mantem as regras de arquivamento e o desempate de rotulo valendo nas duas.
verifica("o filtro por tipo e SUBCONJUNTO da lista de destinos, nunca acrescenta",
    is_array($so_rede) && is_array($so_forn) && is_array($todas_d)
    && count(array_diff_key($so_rede, $todas_d)) === 0
    && count(array_diff_key($so_forn, $todas_d)) === 0);

verifica("os rotulos sao os MESMOS da lista completa",
    is_array($so_rede) && isset($so_rede[$con_a]) && $so_rede[$con_a] === $todas_d[$con_a],
    var_export(isset($so_rede[$con_a]) ? $so_rede[$con_a] : null, true));

verifica("tipo que nao existe devolve lista vazia, e nao null",
    contas_de_destino_do_tipo('marciano') === array());

$cats = categorias_de_despesa();
verifica("as seis categorias da planilha estao la",
    is_array($cats) && count($cats) === 6
    && isset($cats['passagens'], $cats['expediente'], $cats['motorista'],
             $cats['entregas'], $cats['bancarias'], $cats['outros']),
    json_encode(array_keys((array)$cats)));

$ext = extrato_do_nucleo($nuc_livre[3]);
verifica("o extrato do nucleo traz os cinco lancamentos",
    is_array($ext) && count($ext) === 5,
    "veio " . var_export(is_array($ext) ? count($ext) : $ext, true));

// Saldo corrente somado linha a linha, como no extrato do cestante: 45 + 300 + 120 - 60.
verifica("o saldo corrente fecha em 410,00",
    is_array($ext) && count($ext) === 5 && round(end($ext)['saldo'], 2) == 410.00,
    is_array($ext) && $ext ? "saldo final = " . var_export(end($ext)['saldo'], true) : 'sem extrato');

verifica("o extrato vem em ordem cronologica",
    is_array($ext) && count($ext) === 5
    && $ext[0]['dt'] <= $ext[1]['dt'] && $ext[1]['dt'] <= $ext[2]['dt']
    && $ext[2]['dt'] <= $ext[3]['dt'] && $ext[3]['dt'] <= $ext[4]['dt'],
    is_array($ext) ? json_encode(array_map(function ($l) { return $l['dt']; }, $ext)) : 'sem extrato');

verifica("a linha de despesa carrega QUEM recebeu",
    is_array($ext) && $ext[0]['favorecido'] === 'Seu Sicrano',
    is_array($ext) && isset($ext[0]) ? var_export($ext[0]['favorecido'], true) : 'sem extrato');

// Em repasse e pagamento a produtor o favorecido E a conta, e nao se grava duas vezes.
verifica("linha sem favorecido devolve string vazia, e nao null",
    is_array($ext) && $ext[2]['favorecido'] === '',
    is_array($ext) && isset($ext[2]) ? var_export($ext[2]['favorecido'], true) : '?');

verifica("a linha de despesa carrega a categoria legivel",
    is_array($ext) && $ext[0]['tipo'] === 'despesa' && $ext[0]['categoria'] === 'passagens',
    is_array($ext) && isset($ext[0]) ? json_encode($ext[0]) : 'sem extrato');

// CONTRATO: consulta que nao roda devolve null, nunca lista vazia — "nao deu para
// perguntar" lido como "o caixa esta vazio" e a mentira que este modulo existe para
// nao contar. Mesma sombra de TEMPORARY TABLE que o resto da suite usa.
executa_sql("CREATE TEMPORARY TABLE lancamentos (
    lan_id  int(10) unsigned NOT NULL,
    lan_tra int(10) unsigned NOT NULL,
    lan_con mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_de_pe   = (executa_sql("SELECT lan_valor FROM lancamentos") === false);
$ext_sem_banco  = extrato_do_nucleo($nuc_livre[3]);
executa_sql("DROP TEMPORARY TABLE lancamentos");

verifica("a sombra sem lan_valor faz o servidor recusar o extrato do nucleo",
    $sombra_de_pe, var_export($sombra_de_pe, true));

verifica("extrato de consulta recusada e null, e nao caixa vazio",
    $ext_sem_banco === null, var_export($ext_sem_banco, true));

verifica("derrubada a sombra, o extrato volta com as cinco linhas",
    is_array(extrato_do_nucleo($nuc_livre[3])) && count(extrato_do_nucleo($nuc_livre[3])) === 5);

// ---------------------------------------------------------------------------
echo "\nnucleo em foco: a regra mora numa funcao so\n";
// ---------------------------------------------------------------------------

// A spec exige escopo por nucleo IMPOSTO, nao sugerido. Com duas telas de caixa a
// regra passaria a existir em duas copias, e e assim que uma delas fica para tras.
$papeis_guardados = array(
    PAP_RESP_FINANCAS => isset($_SESSION[PAP_RESP_FINANCAS]) ? $_SESSION[PAP_RESP_FINANCAS] : null,
    PAP_ADM           => isset($_SESSION[PAP_ADM])           ? $_SESSION[PAP_ADM]           : null,
    PAP_RESP_NUCLEO   => isset($_SESSION[PAP_RESP_NUCLEO])   ? $_SESSION[PAP_RESP_NUCLEO]   : null,
    PAP_BETA_TESTER   => isset($_SESSION[PAP_BETA_TESTER])   ? $_SESSION[PAP_BETA_TESTER]   : null,
    PAP_RESP_FINANCAS_NUCLEO => isset($_SESSION[PAP_RESP_FINANCAS_NUCLEO]) ? $_SESSION[PAP_RESP_FINANCAS_NUCLEO] : null,
);
$sessao_guardada = array(
    'usr.id'  => isset($_SESSION['usr.id'])  ? $_SESSION['usr.id']  : null,
    'usr.nuc' => isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : null,
);

function sessao_de_teste($papeis, $nuc)
{
    // A LISTA TEM DE CONTER TODO PAPEL QUE ALGUM TESTE LIGA. Ela é fixa, e papel que
    // falta aqui não é limpo entre um teste e o seguinte: fica ligado e o teste de
    // baixo passa por um motivo que não é o dele. PAP_RESP_ENTREGA e PAP_RESP_FINANCAS_NUCLEO
    // estão na lista pelo mesmo motivo: nenhum teste herda papel do anterior.
    foreach (array(PAP_RESP_FINANCAS, PAP_ADM, PAP_RESP_NUCLEO,
                   PAP_RESP_ENTREGA, PAP_BETA_TESTER, PAP_RESP_FINANCAS_NUCLEO,
                   PAP_ACOMPANHA_PRODUTOR, PAP_RESP_MUTIRAO, PAP_RESP_PEDIDO, PAP_ACOMPANHA_RELATORIOS) as $p)
        unset($_SESSION[$p]);
    // os filtros lembrados entre as abas também não passam de um teste para o seguinte
    unset($_SESSION['fin_nuc_pref'], $_SESSION['fin_mes_pref'], $_SESSION['fin_dia_pref']);
    foreach ($papeis as $p) $_SESSION[$p] = 1;
    $_SESSION['usr.id']  = 1;
    $_SESSION['usr.nuc'] = $nuc;
}

// responsavel financas do nucleo (sem Beta Tester): o pedido da URL nao entra na conta, nunca
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_livre[3]);

verifica("resp. financas do nucleo sem pedir nada cai no proprio nucleo",
    nucleo_do_caixa_em_foco("") === (int)$nuc_livre[3],
    var_export(nucleo_do_caixa_em_foco(""), true));

verifica("resp. financas do nucleo pedindo OUTRO nucleo continua no proprio",
    nucleo_do_caixa_em_foco((string)$nuc_livre[2]) === (int)$nuc_livre[3],
    "pediu $nuc_livre[2], veio " . var_export(nucleo_do_caixa_em_foco((string)$nuc_livre[2]), true));

verifica("pedido em ARRAY nao derruba nada, so e ignorado",
    nucleo_do_caixa_em_foco(array(9)) === (int)$nuc_livre[3]);

// financas: escolhe, e a escolha ainda passa por pode_lancar_no_caixa
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_livre[3]);

verifica("financas alcanca o nucleo que pedir",
    nucleo_do_caixa_em_foco((string)$nuc_livre[2]) === (int)$nuc_livre[2],
    var_export(nucleo_do_caixa_em_foco((string)$nuc_livre[2]), true));

// sessão nova: o pedido acima virou o lembrado, e esta asserção é sobre quem não pediu nada e não
// tem núcleo lembrado
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_livre[3]);
verifica("financas sem pedir nada cai no nucleo da propria sessao",
    nucleo_do_caixa_em_foco("") === (int)$nuc_livre[3]);

// O NÚCLEO LEMBRADO ENTRE AS ABAS, como a chamada em Entregas: o que se pediu numa aba vale para as
// outras. Só para quem alcança todo núcleo, e só se o lembrado ainda está na lista de caixas.
nucleo_do_caixa_em_foco((string)$nuc_livre[2]);
verifica("financas: o nucleo pedido vira o lembrado", nucleo_lembrado() === (string)$nuc_livre[2],
    var_export(nucleo_lembrado(), true));
verifica("financas sem pedir nada abre no nucleo lembrado", nucleo_do_caixa_em_foco("") === (int)$nuc_livre[2],
    var_export(nucleo_do_caixa_em_foco(""), true));
$_SESSION['fin_nuc_pref'] = '999999';
verifica("lembrado que saiu da lista cai no nucleo da sessao, sem recusa",
    nucleo_do_caixa_em_foco("") === (int)$nuc_livre[3], var_export(nucleo_do_caixa_em_foco(""), true));
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_livre[3]);
$_SESSION['fin_nuc_pref'] = (string)$nuc_livre[2];
verifica("resp. financas do nucleo ignora o lembrado", nucleo_do_caixa_em_foco("") === (int)$nuc_livre[3]
    && nucleo_lembrado_valido() === '');
lembra_nucleo('abc'); lembra_nucleo(0); lembra_nucleo('-3');
verifica("nucleo invalido nao se grava", nucleo_lembrado() === (string)$nuc_livre[2], var_export(nucleo_lembrado(), true));

// RESPONSAVEL ENTREGA NAO ALCANCA MAIS AS FINANCAS. Com o papel Responsavel Financas do
// Nucleo, o dinheiro de cada nucleo e de quem o tem; corrigir entrega nao e corrigir
// dinheiro. A regra mora em alcanca_todo_nucleo(), e estas asercoes sao a alavanca dela.
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_ENTREGA), $nuc_livre[3]);

verifica("resp. entrega, mesmo com Beta Tester, nao tem nucleo em foco",
    nucleo_do_caixa_em_foco((string)$nuc_livre[2]) === "" && nucleo_do_caixa_em_foco("") === "",
    var_export(nucleo_do_caixa_em_foco((string)$nuc_livre[2]), true));

verifica("resp. entrega nao lanca no caixa de nucleo nenhum, nem no proprio",
    pode_lancar_no_caixa($nuc_livre[2]) === false && pode_lancar_no_caixa($nuc_livre[3]) === false
    && pode_lancar_pagamento() === false);

// A FRONTEIRA DA REDE NAO SE MOVEU. Alcancar todo nucleo nao e alcancar o dinheiro da
// Rede: fechar chamada, lancar despesa central e mexer em quota continuam sendo de
// RESP_FINANCAS. Sem esta asercao, alguem que amanha acrescentar um papel em
// alcanca_todo_nucleo() abriria as duas portas achando que abriu uma.
verifica("resp. entrega NAO alcanca as telas da Rede",
    pode_ver_financas_da_rede() === false);

// SEM BETA TESTER, Responsavel Entrega tambem nao alcanca nada — e, desde o papel
// Responsavel Financas do Nucleo, nem com ele.
sessao_de_teste(array(PAP_RESP_ENTREGA), $nuc_livre[3]);
verifica("resp. entrega SEM Beta Tester nao alcanca nucleo nenhum",
    alcanca_todo_nucleo() === false
    && nucleo_do_caixa_em_foco((string)$nuc_livre[2]) === ""
    && pode_lancar_no_caixa($nuc_livre[2]) === false
    && pode_lancar_pagamento() === false);

// Responsavel por Nucleo, mesmo com Beta Tester, nao alcanca caixa nenhum: nem todo
// nucleo, nem o proprio. As financas do nucleo sao do papel novo.
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_NUCLEO), $nuc_livre[3]);
verifica("resp. de nucleo nao alcanca caixa nenhum, nem o do proprio nucleo",
    alcanca_todo_nucleo() === false
    && pode_lancar_no_caixa($nuc_livre[2]) === false
    && pode_lancar_no_caixa($nuc_livre[3]) === false
    && nucleo_do_caixa_em_foco("") === ""
    && pode_lancar_pagamento() === false);

// O PAPEL NOVO, sem Beta Tester: as financas do proprio nucleo, e so elas.
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_livre[3]);
verifica("o papel novo esta no codigo, com o nome exato da migracao",
    $papel_fin_nuc_no_codigo && PAP_RESP_FINANCAS_NUCLEO === 'Responsável Finanças do Núcleo');
verifica("resp. financas do nucleo, sem Beta, cuida das financas do proprio nucleo e de nenhum outro",
    pode_ver_financas_do_nucleo() === true
    && pode_lancar_no_caixa($nuc_livre[3]) === true && pode_lancar_no_caixa($nuc_livre[2]) === false
    && alcanca_todo_nucleo() === false);
verifica("resp. financas do nucleo, sem Beta, nao ve as telas da Rede nem o Saldo pelo Beta",
    pode_ver_financas_da_rede() === false
    && function_exists('beta_tester_na_sessao') && beta_tester_na_sessao() === false);

// com Beta Tester junto, continua preso ao proprio nucleo e fora das telas da Rede
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS_NUCLEO), $nuc_livre[3]);
verifica("resp. financas do nucleo com Beta continua so no proprio nucleo e fora da Rede",
    alcanca_todo_nucleo() === false && pode_lancar_no_caixa($nuc_livre[2]) === false
    && nucleo_do_caixa_em_foco((string)$nuc_livre[2]) === (int)$nuc_livre[3]
    && pode_ver_financas_da_rede() === false);

// nucleo da sessao invalido, ou sessao sem usuario: nada. A sessao vem do login, mas a
// funcao nao confia nela.
$tem_nfs = function_exists('nucleo_das_financas_da_sessao');
$ok_nuc_ruim = $tem_nfs;
foreach (array('', '0', 'abc', '3 OR 1=1', array(3), null) as $nuc_ruim)
{
    sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_ruim);
    $ok_nuc_ruim = $ok_nuc_ruim && nucleo_das_financas_da_sessao() === 0
        && pode_lancar_pagamento() === false && nucleo_do_caixa_em_foco("") === ""
        && pode_lancar_no_caixa($nuc_livre[3]) === false;
}
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_livre[3]);
unset($_SESSION['usr.id']);
$ok_nuc_ruim = $ok_nuc_ruim && nucleo_das_financas_da_sessao() === 0;
verifica("resp. financas do nucleo com nucleo da sessao invalido, ou sem usuario, nao alcanca nada",
    $ok_nuc_ruim, $tem_nfs ? '' : 'nucleo_das_financas_da_sessao() nao existe');

// DESDE 05/12/2026 FINANCAS ALCANCA SEM BETA TESTER: o nucleo pedido entra em foco. Quem segura a
// porta e o caso seguinte: sessao sem papel nenhum nao tem nucleo em foco, nem o que pedir.
sessao_de_teste(array(PAP_RESP_FINANCAS), $nuc_livre[3]);
verifica("financas, sem Beta Tester, poe em foco o nucleo pedido",
    nucleo_do_caixa_em_foco((string)$nuc_livre[2]) === (int)$nuc_livre[2],
    var_export(nucleo_do_caixa_em_foco((string)$nuc_livre[2]), true));
sessao_de_teste(array(), $nuc_livre[3]);
verifica("sem papel nenhum nao ha nucleo em foco, nem o pedido",
    nucleo_do_caixa_em_foco((string)$nuc_livre[2]) === "",
    var_export(nucleo_do_caixa_em_foco((string)$nuc_livre[2]), true));

// cestante comum nao opera caixa de ninguem
sessao_de_teste(array(PAP_BETA_TESTER), $nuc_livre[3]);
verifica("sessao sem papel de negocio nao alcanca caixa nenhum",
    nucleo_do_caixa_em_foco("") === "");

// ---------------------------------------------------------------------------
echo "\nfluxo de caixa mensal\n";
// ---------------------------------------------------------------------------

sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_livre[3]);

// Caixa proprio, para o fluxo nao somar os lancamentos dos outros blocos.
$nuc_fx = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive)
    VALUES ('nucfluxo', 'Nucleo do fluxo', 0)");
$con_fx = cria_conta('nucleo', array('con_nuc' => $nuc_fx, 'con_nome' => 'Caixa Fluxo'));
$usr_fx = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Cestante Fluxo','fluxo','fluxo@teste.local','x','0'," . (int)$nuc_fx . ")");

verifica("o caixa do fluxo existe (guarda do fixture)", $con_fx > 0, var_export($con_fx, true));

// ANO ANTERIOR: entra 100 e nao sai nada. Vira saldo de abertura de 2026.
registra_pagamento($usr_fx, '2025-12-10', 100.00, $con_fx, '', '');

// 2026: janeiro entra 1.000; fevereiro gasta 45 de passagem, 500 de motorista,
// repassa 300 e recebe 60 de doacao.
registra_pagamento($usr_fx, '2026-01-15', 1000.00, $con_fx, '', '');
lanca_movimento_nucleo($nuc_fx, 'despesa', '2026-02-03', 45.00,  $con_a, array('categoria' => 'passagens'));
lanca_movimento_nucleo($nuc_fx, 'despesa', '2026-02-10', 500.00, $con_a, array('categoria' => 'motorista'));
lanca_movimento_nucleo($nuc_fx, 'repasse', '2026-02-20', 300.00, $con_a);
lanca_movimento_nucleo($nuc_fx, 'receita', '2026-02-25', 60.00,  $con_a);

$fx = fluxo_de_caixa_mensal($nuc_fx, 2026);

verifica("o fluxo devolve os doze meses",
    is_array($fx) && isset($fx['meses']) && count($fx['meses']) === 12,
    is_array($fx) ? json_encode(array_keys($fx)) : var_export($fx, true));

verifica("o saldo de abertura vem do que sobrou do ano anterior",
    is_array($fx) && round($fx['saldo_anterior'], 2) == 100.00,
    is_array($fx) ? var_export($fx['saldo_anterior'], true) : '?');

// ENTRADAS aparecem como valor POSITIVO no relatorio, embora a perna do caixa seja
// negativa: quem le uma prestacao de contas le "entrou 1.000", nao "-1.000".
verifica("janeiro: entrou 1.000 e nao saiu nada",
    is_array($fx) && round($fx['entradas'][1], 2) == 1000.00 && round($fx['saidas'][1], 2) == 0.00,
    is_array($fx) ? "entradas=" . $fx['entradas'][1] . " saidas=" . $fx['saidas'][1] : '?');

verifica("fevereiro: entrou 60 de doacao e sairam 845",
    is_array($fx) && round($fx['entradas'][2], 2) == 60.00
                  && round($fx['saidas'][2], 2) == 845.00,
    is_array($fx) ? "entradas=" . $fx['entradas'][2] . " saidas=" . $fx['saidas'][2] : '?');

function linha_do_fluxo($fx, $chave)
{
    foreach ((array)$fx['linhas'] as $l) if ($l['chave'] === $chave) return $l;
    return null;
}

verifica("cada categoria de despesa e uma linha propria",
    ($l = linha_do_fluxo($fx, 'despesa:passagens')) && round($l['meses'][2], 2) == 45.00
 && ($l = linha_do_fluxo($fx, 'despesa:motorista')) && round($l['meses'][2], 2) == 500.00
 && ($l = linha_do_fluxo($fx, 'despesa:outros'))    && round($l['meses'][2], 2) == 0.00);

// A escolha que voce confirmou: repasse NAO e custo do nucleo, e somado as despesas
// tornaria a linha de despesa incomparavel entre nucleos.
verifica("repasse fica FORA do bloco de despesas",
    ($l = linha_do_fluxo($fx, 'repasse')) && $l['bloco'] === 'repasses'
 && ($d = linha_do_fluxo($fx, 'despesa:motorista')) && $d['bloco'] === 'despesas');

verifica("o total de despesas do mes nao inclui o repasse",
    is_array($fx) && round($fx['total_despesas'][2], 2) == 545.00,
    is_array($fx) ? var_export($fx['total_despesas'][2], true) : '?');

verifica("saldo do mes = entrou - saiu",
    is_array($fx) && round($fx['saldo_mes'][1], 2) == 1000.00
                  && round($fx['saldo_mes'][2], 2) == -785.00,
    is_array($fx) ? "jan=" . $fx['saldo_mes'][1] . " fev=" . $fx['saldo_mes'][2] : '?');

// O acumulado tem de bater com o proprio caixa: e o mesmo dinheiro, contado de dois
// jeitos. Se divergirem, um dos dois esta mentindo e nao da para saber qual.
verifica("o acumulado de dezembro bate com o saldo da conta",
    is_array($fx) && round($fx['saldo_acumulado'][12], 2) == round(-saldo_da_conta($con_fx), 2),
    is_array($fx) ? "fluxo=" . $fx['saldo_acumulado'][12] . " conta=" . (-saldo_da_conta($con_fx)) : '?');

verifica("o acumulado de janeiro ja inclui a abertura",
    is_array($fx) && round($fx['saldo_acumulado'][1], 2) == 1100.00,
    is_array($fx) ? var_export($fx['saldo_acumulado'][1], true) : '?');

// CATEGORIA APOSENTADA. lanca_movimento_nucleo() recusa categoria fora da lista, mas a
// lista e do CODIGO e a categoria fica gravada no banco: no dia em que alguem renomear
// ou remover uma das seis, as despesas antigas passam a ter categoria que o codigo nao
// conhece. Elas nao podem sair do bloco de despesas, porque o valor delas ja esta no
// total de despesas — e detalhe que nao soma o proprio total e o defeito que faz um
// relatorio financeiro perder a confianca de quem o le.
$con_rede_fx = conta_da_rede();
lanca_transacao('2026-03-05', 'despesa', $con_rede_fx, $con_fx, 77.00, 'categoria aposentada',
    array('categoria' => 'combustivel'));

$fx2 = fluxo_de_caixa_mensal($nuc_fx, 2026);

$linha_velha = linha_do_fluxo($fx2, 'despesa:combustivel');
verifica("despesa de categoria aposentada vira linha propria",
    $linha_velha !== null && round($linha_velha['meses'][3], 2) == 77.00,
    var_export($linha_velha, true));

verifica("e fica no bloco de DESPESAS, nao em 'outros'",
    $linha_velha !== null && $linha_velha['bloco'] === 'despesas',
    $linha_velha ? var_export($linha_velha['bloco'], true) : '?');

// A verificacao que amarra tudo: o que a tela mostra no total tem de ser a soma do que
// ela mostra nas linhas. Sem isto o bloco fecha errado sem nada reclamar.
$soma_detalhe = 0.0;
foreach ((array)$fx2['linhas'] as $l)
    if ($l['bloco'] === 'despesas') $soma_detalhe = round($soma_detalhe + $l['meses'][3], 2);

verifica("as linhas de despesa somam exatamente o total de despesas do mes",
    round($soma_detalhe, 2) == round($fx2['total_despesas'][3], 2),
    "detalhe=$soma_detalhe total=" . $fx2['total_despesas'][3]);

// Ano sem movimento nao e erro: e um ano sem movimento.
$fx_vazio = fluxo_de_caixa_mensal($nuc_fx, 2019);
verifica("ano sem lancamento devolve doze meses zerados, e nao null",
    is_array($fx_vazio) && round($fx_vazio['entradas'][6], 2) == 0.00
                        && round($fx_vazio['saldo_anterior'], 2) == 0.00,
    var_export($fx_vazio === null ? null : $fx_vazio['saldo_anterior'], true));

verifica("nucleo sem caixa devolve null, e nao um relatorio zerado",
    fluxo_de_caixa_mensal(99999999, 2026) === null);

// CONTRATO da familia: consulta que nao roda devolve null. Num relatorio de dinheiro,
// "nao deu para perguntar" exibido como "nao houve movimento" e a mentira de sempre.
executa_sql("CREATE TEMPORARY TABLE lancamentos (
    lan_id  int(10) unsigned NOT NULL,
    lan_tra int(10) unsigned NOT NULL,
    lan_con mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_fx = (executa_sql("SELECT lan_valor FROM lancamentos") === false);
$fx_sem_bd = fluxo_de_caixa_mensal($nuc_fx, 2026);
executa_sql("DROP TEMPORARY TABLE lancamentos");

verifica("a sombra sem lan_valor faz o servidor recusar o fluxo", $sombra_fx);
verifica("fluxo de consulta recusada e null, e nao ano sem movimento",
    $fx_sem_bd === null, var_export($fx_sem_bd, true));

// devolve a sessao ao estado em que estava, senao os testes seguintes herdam papeis
foreach ($papeis_guardados as $p => $v) { if ($v === null) unset($_SESSION[$p]); else $_SESSION[$p] = $v; }
foreach ($sessao_guardada as $k => $v)  { if ($v === null) unset($_SESSION[$k]); else $_SESSION[$k] = $v; }


// ---------------------------------------------------------------------------
echo "\nrateio: quotas\n";
// ---------------------------------------------------------------------------

// Nucleos de fixture com os tres tipos mais um sentinela, para as contas serem
// conferiveis sem depender de quantos nucleos a copia de producao tem hoje.
$tipo_id = array();
foreach (array('Semanal', 'Quinzenal', 'Mensal') as $nome_tipo)
    $tipo_id[$nome_tipo] = valor_escalar("SELECT nuct_id FROM nucleotipos WHERE nuct_nome = '$nome_tipo'");

verifica("os tres tipos de nucleo existem no fixture",
    $tipo_id['Semanal'] && $tipo_id['Quinzenal'] && $tipo_id['Mensal'],
    json_encode($tipo_id));

verifica("a quota padrao mora no TIPO, como dado e nao como lista em PHP",
    valor_escalar("SELECT nuct_quota_rateio FROM nucleotipos WHERE nuct_id = " . (int)$tipo_id['Semanal']) == 4.0
 && valor_escalar("SELECT nuct_quota_rateio FROM nucleotipos WHERE nuct_id = " . (int)$tipo_id['Quinzenal']) == 2.0
 && valor_escalar("SELECT nuct_quota_rateio FROM nucleotipos WHERE nuct_id = " . (int)$tipo_id['Mensal']) == 1.0);

$quotas_antes = quotas_de_rateio();
verifica("quotas_de_rateio devolve nucleo => quota",
    is_array($quotas_antes) && count($quotas_antes) > 0,
    var_export($quotas_antes === null ? null : count($quotas_antes), true));

// sentinela: existe como nucleo, nao entra no rateio
$nuc_sent = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive, nuc_nuct, nuc_quota_rateio)
    VALUES ('nucsent','Sentinela de teste',0," . (int)$tipo_id['Semanal'] . ",0.0)");
$quotas = quotas_de_rateio();
verifica("nucleo com quota 0 fica FORA da lista, mesmo sendo semanal",
    is_array($quotas) && !isset($quotas[$nuc_sent]),
    json_encode(array_keys((array)$quotas)));

// excecao por nucleo: popular paga meia quota
$nuc_pop = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive, nuc_nuct, nuc_quota_rateio)
    VALUES ('nucpop','Popular de teste',0," . (int)$tipo_id['Mensal'] . ",0.5)");
$quotas = quotas_de_rateio();
verifica("a excecao do nucleo manda sobre o padrao do tipo",
    is_array($quotas) && isset($quotas[$nuc_pop]) && (float)$quotas[$nuc_pop] == 0.5,
    var_export(isset($quotas[$nuc_pop]) ? $quotas[$nuc_pop] : null, true));

// nucleo arquivado nao rateia: nao ha entrega para ele
$nuc_arq = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive, nuc_nuct)
    VALUES ('nucarq','Arquivado de teste',1," . (int)$tipo_id['Semanal'] . ")");
$quotas = quotas_de_rateio();
verifica("nucleo arquivado nao entra no rateio",
    is_array($quotas) && !isset($quotas[$nuc_arq]));

// ---------------------------------------------------------------------------
echo "\nrateio: as duas regras, e a sobra\n";
// ---------------------------------------------------------------------------

$quotas = quotas_de_rateio();
$n      = count($quotas);
$soma_q = array_sum($quotas);

// REGRA IGUAL: a quota nao entra na conta. E a regra dos custos fixos da Rede —
// hospedagem custa o mesmo tendo o nucleo uma ou quatro entregas por mes.
$sug_ig = sugere_rateio(1000.00, 'igual');
verifica("regra IGUAL divide pelo NUMERO de nucleos, nao pelas quotas",
    is_array($sug_ig) && count($sug_ig) === $n
    && abs(reset($sug_ig) - floor(1000.00 / $n * 100) / 100) < 0.005,
    "n=$n primeiro=" . var_export(reset($sug_ig), true));

verifica("na regra IGUAL todos recebem o mesmo valor",
    is_array($sug_ig) && count(array_unique(array_map('strval', $sug_ig))) === 1,
    json_encode(array_unique(array_map('strval', (array)$sug_ig))));

// REGRA POR QUOTA: proporcional as entregas. Semanal paga 4x o que o mensal paga.
$sug_q = sugere_rateio(2530.00, 'quota');
verifica("regra QUOTA e proporcional: quem tem 4 paga 4x quem tem 1",
    is_array($sug_q) && isset($quotas[$nuc_pop])
    && abs($sug_q[$nuc_pop] - floor(2530.00 * 0.5 / $soma_q * 100) / 100) < 0.005,
    "soma_quotas=$soma_q popular=" . var_export(isset($sug_q[$nuc_pop]) ? $sug_q[$nuc_pop] : null, true));

// A SOBRA FICA COM A REDE. Truncar em vez de arredondar garante isso sempre: a soma
// atribuida nunca passa do total, entao nenhum nucleo e cobrado por centavo que a
// divisao nao produziu. Arredondando, a soma poderia ULTRAPASSAR o gasto real.
verifica("a soma atribuida nunca passa do valor da despesa",
    is_array($sug_ig) && array_sum($sug_ig) <= 1000.00 + 0.0001
 && is_array($sug_q)  && array_sum($sug_q)  <= 2530.00 + 0.0001,
    "igual=" . array_sum((array)$sug_ig) . " quota=" . array_sum((array)$sug_q));

verifica("e a sobra e de centavos, nao de reais",
    is_array($sug_q) && (2530.00 - array_sum($sug_q)) < 1.00,
    "sobra=" . (2530.00 - array_sum((array)$sug_q)));

verifica("regra que nao existe devolve null, e nao um rateio inventado",
    sugere_rateio(100.00, 'por_simpatia') === null);

verifica("valor zero ou negativo nao gera rateio",
    sugere_rateio(0, 'igual') === null && sugere_rateio(-5, 'quota') === null);

// ---------------------------------------------------------------------------
echo "\ndespesa da Rede: lancamento mais atribuicao\n";
// ---------------------------------------------------------------------------

$cats_rede = categorias_de_despesa_da_rede();
verifica("as seis areas da Rede estao la",
    is_array($cats_rede) && count($cats_rede) === 6
    && isset($cats_rede['mutirao'], $cats_rede['logistica'], $cats_rede['pedidos'],
             $cats_rede['financas'], $cats_rede['sistemas'], $cats_rede['admin']),
    json_encode(array_keys((array)$cats_rede)));

$con_origem = cria_conta('rede', array('con_nome' => 'Rede Origem Teste', 'con_chave' => 'rede_origem_teste'));
if (!$con_origem) $con_origem = valor_escalar("SELECT con_id FROM contas WHERE con_chave = 'rede_origem_teste'");
$con_rede_pr = conta_da_rede();

$rateio_confirmado = sugere_rateio(302.68, 'igual');
$tra_rede = lanca_despesa_da_rede('2026-04-05', 'sistemas', 302.68, $con_origem,
    'Hospedagem, dominio e resp. sistemas', $rateio_confirmado);

verifica("a despesa da Rede vira transacao",
    $tra_rede > 0, var_export($tra_rede, true));

verifica("com as duas pernas: a conta de origem entrega o dinheiro, a Rede assume o custo",
    ($p = pernas_de($tra_rede)) && round($p[$con_origem], 2) == 302.68
                                && round($p[$con_rede_pr], 2) == -302.68,
    json_encode(pernas_de($tra_rede)));

verifica("e guarda a categoria da area",
    valor_escalar("SELECT tra_categoria FROM transacoes WHERE tra_id = " . (int)$tra_rede) === 'sistemas');

verifica("a atribuicao fica em `rateios`, uma linha por nucleo",
    valor_escalar("SELECT COUNT(*) FROM rateios WHERE rat_tra = " . (int)$tra_rede) == count($rateio_confirmado),
    var_export(valor_escalar("SELECT COUNT(*) FROM rateios WHERE rat_tra = " . (int)$tra_rede), true));

// O PONTO DA DECISAO: rateio e ATRIBUICAO, nao divida. Se ele virasse lancamento, o
// saldo do nucleo mudaria — e o caixa deixaria de significar "quanto tenho em caixa",
// que foi o pedido que abriu esta conversa.
$saldo_nuc_antes = saldo_da_conta($con_caixa);
lanca_despesa_da_rede('2026-04-06', 'admin', 60.00, $con_origem, 'Despesas bancarias',
    sugere_rateio(60.00, 'igual'));

verifica("rateio NAO mexe no saldo de caixa de nucleo nenhum",
    saldo_da_conta($con_caixa) == $saldo_nuc_antes,
    "antes=$saldo_nuc_antes depois=" . saldo_da_conta($con_caixa));

verifica("e nao quebra o invariante: toda transacao continua somando zero",
    count(transacoes_desbalanceadas()) === 0,
    json_encode(transacoes_desbalanceadas()));

// ---------------------------------------------------------------------------
echo "\ndespesa da Rede: o que e recusado\n";
// ---------------------------------------------------------------------------

verifica("categoria fora das seis areas e recusada",
    lanca_despesa_da_rede('2026-04-07', 'churrasco', 10.00, $con_origem, 'x',
        sugere_rateio(10.00, 'igual')) === null);

verifica("conta de origem que nao e da Rede e recusada",
    lanca_despesa_da_rede('2026-04-07', 'admin', 10.00, $con_forn_t, 'x',
        sugere_rateio(10.00, 'igual')) === null);

// Quem lanca pode AJUSTAR a sugestao — foi decisao explicita que o rateio e sempre
// confirmado a mao. Mas ajustar para mais do que a Rede gastou criaria custo do nada.
$ajustado_demais = sugere_rateio(100.00, 'igual');
$primeiro = array_keys($ajustado_demais);
$ajustado_demais[$primeiro[0]] = 100000.00;
verifica("atribuir MAIS do que a despesa custou e recusado",
    lanca_despesa_da_rede('2026-04-07', 'admin', 100.00, $con_origem, 'x', $ajustado_demais) === null);

// Atribuir MENOS e legitimo: a sobra fica com a Rede, por decisao registrada.
$ajustado_a_menos = array($nuc_pop => 10.00);
$tra_menos = lanca_despesa_da_rede('2026-04-08', 'admin', 100.00, $con_origem, 'so um nucleo', $ajustado_a_menos);
verifica("atribuir MENOS e aceito: a sobra fica com a Rede",
    $tra_menos > 0 && valor_escalar("SELECT COUNT(*) FROM rateios WHERE rat_tra = " . (int)$tra_menos) == 1,
    var_export($tra_menos, true));

verifica("nucleo que nao rateia nao pode receber atribuicao",
    lanca_despesa_da_rede('2026-04-09', 'admin', 10.00, $con_origem, 'x',
        array($nuc_sent => 10.00)) === null);

verifica("valor negativo em atribuicao e recusado",
    lanca_despesa_da_rede('2026-04-09', 'admin', 10.00, $con_origem, 'x',
        array($nuc_pop => -10.00)) === null);

// ---------------------------------------------------------------------------
echo "\nrateio: o que o nucleo ve\n";
// ---------------------------------------------------------------------------

$vistos = rateios_do_nucleo($nuc_pop, '2026-04-01', '2026-05-01');
verifica("o nucleo ve os rateios do periodo, com de onde vieram",
    is_array($vistos) && count($vistos) >= 2
    && isset($vistos[0]['historico'], $vistos[0]['categoria'], $vistos[0]['valor'], $vistos[0]['dt']),
    is_array($vistos) ? json_encode($vistos[0]) : var_export($vistos, true));

verifica("fora do periodo nao aparece",
    is_array($f = rateios_do_nucleo($nuc_pop, '2027-01-01', '2027-02-01')) && count($f) === 0,
    var_export($f, true));

// CONTRATO da familia: consulta que nao roda devolve null, nao "nenhum rateio".
executa_sql("CREATE TEMPORARY TABLE rateios (
    rat_tra int(10) unsigned NOT NULL, rat_nuc mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_rat = (executa_sql("SELECT rat_valor FROM rateios") === false);
$rat_sem_bd = rateios_do_nucleo($nuc_pop, '2026-04-01', '2026-05-01');
executa_sql("DROP TEMPORARY TABLE rateios");

verifica("a sombra sem rat_valor faz o servidor recusar a consulta", $sombra_rat);
verifica("rateio de consulta recusada e null, e nao lista vazia",
    $rat_sem_bd === null, var_export($rat_sem_bd, true));


// ---------------------------------------------------------------------------
echo "\nresultado do nucleo: o ponto de equilibrio\n";
// ---------------------------------------------------------------------------

// Nucleo, cestantes e chamadas proprios: a conta so e conferivel se nada da copia de
// producao entrar nela.
$nuc_res = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive, nuc_nuct)
    VALUES ('nucresult','Nucleo do resultado',0," . (int)$tipo_id['Mensal'] . ")");
$con_res = cria_conta('nucleo', array('con_nuc' => $nuc_res, 'con_nome' => 'Caixa Resultado'));

$usr_assoc = insere("INSERT INTO usuarios (usr_nome_completo,usr_nome_curto,usr_email,usr_senha,usr_archive,usr_nuc)
    VALUES ('Associado','assoc','assoc@teste.local','x','0'," . (int)$nuc_res . ")");
$usr_nao   = insere("INSERT INTO usuarios (usr_nome_completo,usr_nome_curto,usr_email,usr_senha,usr_archive,usr_nuc)
    VALUES ('Nao associado','naoassoc','naoassoc@teste.local','x','0'," . (int)$nuc_res . ")");

$forn_res  = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1,'fornres','Fornecedor do resultado',0)");

// produto com compra 10, venda 10 (sem margem para associado) e venda_margem 13
$prod_res = insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900001,1," . (int)$forn_res . ",'Produto resultado','kg',10.00,10.00,13.00,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
$prod_res_id = 900001;

// produto de ASSOCIACAO: 60 de venda, 0 de compra (a Rede fica com tudo)
$prodt_assoc = valor_escalar("SELECT prodt_id FROM produtotipos WHERE prodt_nome LIKE 'Associa%'");
$prod_ass = insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900002," . (int)$prodt_assoc . "," . (int)$forn_res . ",'Anuidade','un',0.00,60.00,60.00,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
$prod_ass_id = 900002;

verifica("o fixture do resultado esta de pe",
    $con_res > 0 && $prodt_assoc > 0, "conta=$con_res prodt_assoc=" . var_export($prodt_assoc, true));

// chamada de PRODUTOS em maio/2026, com taxa de 5%
$cha_prod = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-05-10 23:59:59','2026-05-01 00:00:00','2026-05-05 23:59:59',0.05)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_prod . "," . (int)$prod_res_id . ",1)");

// chamada de ASSOCIACAO no mesmo mes, sem taxa
$cha_ass = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (" . (int)$prodt_assoc . ",'2026-05-12 23:59:59','2026-05-01 00:00:00','2026-05-08 23:59:59',0.00)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_ass . "," . (int)$prod_ass_id . ",1)");

// ASSOCIADO leva 10 unidades: paga 10 x 10 = 100, mais 5% = 5 de taxa
$ped_a = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_prod . "," . (int)$usr_assoc . "," . (int)$nuc_res . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_a . "," . (int)$prod_res_id . ",10,10)");

// NAO ASSOCIADO leva 10: paga 10 x 13 = 130; margem = (13 - 10) x 10 = 30
$ped_n = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_prod . "," . (int)$usr_nao . "," . (int)$nuc_res . ",1,'0')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_n . "," . (int)$prod_res_id . ",10,10)");

// ANUIDADE do associado: 60
$ped_ass = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_ass . "," . (int)$usr_assoc . "," . (int)$nuc_res . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_ass . "," . (int)$prod_ass_id . ",1,1)");

// DESPESA PROPRIA do nucleo: motorista, 40
lanca_movimento_nucleo($nuc_res, 'despesa', '2026-05-15', 40.00, $con_a, array('categoria' => 'motorista'));

// OUTRA RECEITA do proprio nucleo: doacao de 25. Por decisao do time, ela conta para o
// equilibrio do nucleo — quem consegue doacao esta de fato em melhor situacao.
lanca_movimento_nucleo($nuc_res, 'receita', '2026-05-20', 25.00, null,
    array('historico' => 'doacao de cestante'));

// RATEIO: 12 carimbados neste nucleo
lanca_despesa_da_rede('2026-05-02', 'sistemas', 300.00, $con_origem, 'Sistemas de maio',
    array($nuc_res => 12.00));

$r = resultado_do_nucleo($nuc_res, 2026, 5);

verifica("a anuidade entra na receita do nucleo",
    is_array($r) && round($r['receita']['associacao'], 2) == 60.00,
    is_array($r) ? var_export($r['receita'], true) : var_export($r, true));

verifica("a taxa de 5% do associado entra, e e sobre o valor entregue",
    is_array($r) && round($r['receita']['taxa'], 2) == 5.00,
    is_array($r) ? var_export($r['receita']['taxa'], true) : '?');

verifica("a margem do nao associado sai de prod_valor_venda_margem",
    is_array($r) && round($r['receita']['margem_nao_associado'], 2) == 30.00,
    is_array($r) ? var_export($r['receita']['margem_nao_associado'], true) : '?');

verifica("o associado nao gera margem de produto quando venda = compra",
    is_array($r) && round($r['receita']['margem_produto'], 2) == 0.00,
    is_array($r) ? var_export($r['receita']['margem_produto'], true) : '?');

verifica("a doacao entra como receita propria do nucleo",
    is_array($r) && round($r['receita']['outras'], 2) == 25.00,
    is_array($r) ? var_export($r['receita'], true) : '?');

verifica("receita total = 60 + 5 + 30 + 25",
    is_array($r) && round($r['receita']['total'], 2) == 120.00,
    is_array($r) ? var_export($r['receita']['total'], true) : '?');

// A assercao que amarra as duas pontas: o total tem de ser a soma das PARTES, e nao um
// numero calculado a parte. Sem ela, uma linha nova na receita — foi o caso de 'outras'
// — entra no total sem entrar na conta que a tela mostra.
$soma_partes = 0.0;
foreach ($r['receita'] as $k => $v) if ($k !== 'total') $soma_partes = round($soma_partes + $v, 2);

verifica("o total da receita e exatamente a soma das linhas que a compoem",
    round($soma_partes, 2) == round($r['receita']['total'], 2),
    "partes=$soma_partes total=" . $r['receita']['total']);

verifica("a despesa propria do nucleo entra no custo, por categoria",
    is_array($r) && round($r['custo']['proprias']['motorista'], 2) == 40.00
                 && round($r['custo']['total_proprias'], 2) == 40.00,
    is_array($r) ? json_encode($r['custo']['proprias']) : '?');

verifica("o rateio entra no custo, e vem aberto por despesa da Rede",
    is_array($r) && round($r['custo']['total_rateio'], 2) == 12.00
                 && count($r['custo']['rateio']) === 1
                 && $r['custo']['rateio'][0]['categoria'] === 'sistemas',
    is_array($r) ? json_encode($r['custo']['rateio']) : '?');

// FUNDO DE RESERVA: 2 dos 5% da taxa sobre o pedido do associado ficam guardados para imprevistos
// da Rede e não pagam o mês. Aqui, 2% de 100 = 2. Não sai do não associado, da anuidade nem da
// doação: se saísse, passaria de 2.
verifica("o fundo de reserva e 2% do pedido do associado (2 dos 5% da taxa): 2% de 100 = 2",
    is_array($r) && isset($r['fundo_reserva']) && round($r['fundo_reserva'], 2) == 2.00,
    is_array($r) ? var_export(isset($r['fundo_reserva']) ? $r['fundo_reserva'] : 'sem a chave', true) : '?');

verifica("resultado = receita - fundo de reserva - custo = 120 - 2 - 52",
    is_array($r) && round($r['resultado'], 2) == 66.00,
    is_array($r) ? var_export($r['resultado'], true) : '?');

// O sinal e o que a tela vai dizer em palavras, entao tem de ser inequivoco.
verifica("resultado positivo se diz superavitario",
    is_array($r) && $r['situacao'] === 'superavitario', is_array($r) ? $r['situacao'] : '?');

// Mesmo nucleo, mes SEM nada: zero em tudo, e nao null.
$r0 = resultado_do_nucleo($nuc_res, 2026, 7);
verifica("mes sem movimento devolve zeros, e nao null",
    is_array($r0) && round($r0['receita']['total'], 2) == 0.00
                  && isset($r0['fundo_reserva']) && round($r0['fundo_reserva'], 2) == 0.00
                  && round($r0['resultado'], 2) == 0.00
                  && $r0['situacao'] === 'equilibrio',
    var_export($r0 === null ? null : $r0['situacao'], true));

// Mes so com custo e deficitario — o caso que o time disse ser comum e OK. Junho tem
// so a despesa, e nenhuma entrega: e o retrato do nucleo que nao se paga.
lanca_movimento_nucleo($nuc_res, 'despesa', '2026-06-10', 80.00, null,
    array('categoria' => 'motorista', 'favorecido' => 'motorista de junho'));

$r_def = resultado_do_nucleo($nuc_res, 2026, 6);
verifica("mes com custo e sem receita se diz deficitario",
    is_array($r_def) && round($r_def['resultado'], 2) == -80.00
    && $r_def['situacao'] === 'deficitario',
    is_array($r_def) ? $r_def['situacao'] . ' ' . $r_def['resultado'] : '?');

// Chamada com taxa MENOR que 2% (não existe hoje: Frescos e Secos usam 5%, Associação e Campanha,
// 0%): a reserva não passa da própria taxa, senão tiraria do núcleo o que ele não arrecadou.
$cha_1pc = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-08-10 23:59:59','2026-08-01 00:00:00','2026-08-05 23:59:59',0.01)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_1pc . "," . (int)$prod_res_id . ",1)");
$ped_1pc = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_1pc . "," . (int)$usr_assoc . "," . (int)$nuc_res . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_1pc . "," . (int)$prod_res_id . ",10,10)");
$r_1pc = resultado_do_nucleo($nuc_res, 2026, 8);
verifica("com taxa abaixo de 2%, o fundo de reserva nao passa da propria taxa",
    is_array($r_1pc) && isset($r_1pc['fundo_reserva'])
    && round($r_1pc['receita']['taxa'], 2) == 1.00 && round($r_1pc['fundo_reserva'], 2) == 1.00,
    is_array($r_1pc) ? json_encode(array($r_1pc['receita']['taxa'], isset($r_1pc['fundo_reserva']) ? $r_1pc['fundo_reserva'] : 'sem a chave')) : '?');

verifica("nucleo que nao existe devolve null",
    resultado_do_nucleo(99999999, 2026, 5) === null);

verifica("mes fora de 1..12 devolve null",
    resultado_do_nucleo($nuc_res, 2026, 13) === null
 && resultado_do_nucleo($nuc_res, 2026, 0) === null);

// CONTRATO da familia. Aqui a sombra vai sobre `rateios`, que e a perna nova.
executa_sql("CREATE TEMPORARY TABLE rateios (
    rat_tra int(10) unsigned NOT NULL, rat_nuc mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_res = (executa_sql("SELECT rat_valor FROM rateios") === false);
$r_sem_bd = resultado_do_nucleo($nuc_res, 2026, 5);
executa_sql("DROP TEMPORARY TABLE rateios");

verifica("a sombra sem rat_valor faz o servidor recusar o resultado", $sombra_res);
verifica("resultado de consulta recusada e null, e nao um nucleo em equilibrio",
    $r_sem_bd === null, var_export($r_sem_bd, true));


// ---------------------------------------------------------------------------
echo "\ndespesas da Rede: lista e reajuste do rateio\n";
// ---------------------------------------------------------------------------

$lista = despesas_da_rede('2026-04-01', '2026-05-01');
verifica("a lista traz as despesas da Rede do periodo",
    is_array($lista) && count($lista) >= 3,
    is_array($lista) ? count($lista) : var_export($lista, true));

// A sobra aparece de proposito: rateio incompleto viraria custo que ninguem ve, e
// resultado de nucleo bom demais.
$so_um = null;
foreach ((array)$lista as $l) if ($l['historico'] === 'so um nucleo') $so_um = $l;
verifica("a lista mostra quanto sobrou para a Rede em cada despesa",
    $so_um !== null && round($so_um['valor'], 2) == 100.00
                    && round($so_um['rateado'], 2) == 10.00
                    && round($so_um['sobra'], 2) == 90.00,
    var_export($so_um, true));

// A CONTA DE RESULTADO DA REDE NAO E DESTINO DE NADA. Ela e do tipo 'rede', entao
// entrava na lista de destinos — e vinha PRIMEIRO, o que a tornava a opcao
// pre-selecionada de todo pagamento de cestante e de todo repasse de nucleo. Dinheiro
// registrado ali entraria no resultado sem passar por caixa nenhum, e o saldo de quem de
// fato esta com o dinheiro nunca fecharia.
$principal = conta_da_rede();
verifica("a conta de resultado da Rede nao aparece entre os destinos",
    is_array($dest_sem = contas_de_destino()) && !isset($dest_sem[$principal]),
    "principal=$principal · na lista=" . var_export(isset($dest_sem[$principal]), true));

// E as contas de dinheiro CONTINUAM la — a exclusao e de uma so, pela chave.
verifica("mas as contas de dinheiro da Rede continuam sendo destino",
    isset($dest_sem[$con_origem]),
    json_encode(array_keys((array)$dest_sem)));

// Como registra_pagamento() valida o destino contra essa lista, a recusa vem de graca.
verifica("pagamento de cestante para a conta de resultado e recusado",
    registra_pagamento($usr_t, '2026-04-20', 10.00, $principal, '', '') === null);

// Idem o repasse do nucleo, que exige conta do tipo 'rede' E presenca na lista.
verifica("repasse de nucleo para a conta de resultado e recusado",
    lanca_movimento_nucleo($nuc_t, 'repasse', '2026-04-20', 10.00, $principal) === null);

// COMPROVANTE DA DESPESA, opcional de verdade: a despesa se lanca quando se monta o mes,
// e o extrato aparece depois. Exigir na criacao faria inventar algo, ou adiar o
// lancamento — e lancamento adiado e o que nao acontece.
//
// Data de HOJE porque o teste da correcao adiante depende da janela de edicao, e a
// janela e sobre o mes gravado. (O $dt_agora do bloco da janela nasce mais abaixo.)
$dt_hoje_comp = date('Y-m-d');
$tra_sc = lanca_despesa_da_rede($dt_hoje_comp, 'admin', 80.00, $con_origem, 'sem comprovante', array());
verifica("despesa nasce sem comprovante, e o campo fica NULL",
    $tra_sc !== null
 && valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_sc) === null);

$tra_cc = lanca_despesa_da_rede($dt_hoje_comp, 'admin', 80.00, $con_origem, 'com comprovante', array(),
    'https://banco.exemplo/e/7');
verifica("e aceita comprovante na criacao, quando ja se tem",
    valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_cc)
    === 'https://banco.exemplo/e/7');

// E ELE CHEGA DEPOIS, pela correcao — que e o caminho normal.
verifica("a correcao preenche o comprovante que faltava",
    edita_despesa_da_rede($tra_sc, $dt_hoje_comp, 'admin', 80.00, $con_origem, 'sem comprovante',
        array(), 'https://banco.exemplo/e/9') === true
 && valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_sc)
    === 'https://banco.exemplo/e/9');

// Apagar tem de ser possivel: comprovante colado errado nao pode ficar preso. E vazio
// grava NULL, nao string vazia — "ainda nao veio" e "veio em branco" seriam iguais na
// tela, mas so a primeira e verdade.
verifica("e apaga quando se manda vazio, gravando NULL",
    edita_despesa_da_rede($tra_sc, $dt_hoje_comp, 'admin', 80.00, $con_origem, 'x', array(), '') === true
 && valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_sc) === null);

// E a lista devolve, para a tela mostrar o link e o formulario pre-preencher.
$com_comp = null;
foreach ((array)despesas_da_rede(date('Y-m-01'), date('Y-m-01', strtotime('+1 month'))) as $l)
    if ($l['tra_id'] === (int)$tra_cc) $com_comp = $l;
verifica("a lista devolve o comprovante de cada despesa",
    $com_comp !== null && $com_comp['comprovante'] === 'https://banco.exemplo/e/7',
    var_export($com_comp === null ? null : $com_comp['comprovante'], true));

// A REGRA DE RATEIO NAO FICA GRAVADA — so o resultado dela. Como sugere_rateio() e
// deterministica, a regra se descobre perguntando a ela o que cada uma daria.
verifica("a regra se descobre a partir do rateio gravado",
    regra_do_rateio(300.00, sugere_rateio(300.00, 'igual')) === 'igual'
 && regra_do_rateio(300.00, sugere_rateio(300.00, 'quota')) === 'quota',
    "igual->" . regra_do_rateio(300.00, sugere_rateio(300.00, 'igual'))
    . " quota->" . regra_do_rateio(300.00, sugere_rateio(300.00, 'quota')));

// '' QUANDO NAO DA PARA SABER, e isso nao e falha: rateio ajustado a mao perdeu a regra,
// e chutar uma faria a tela afirmar uma escolha que ninguem fez.
$mao = sugere_rateio(300.00, 'igual');
$um_nuc = array_keys($mao)[0];
$mao[$um_nuc] = round($mao[$um_nuc] + 7.00, 2);
verifica("rateio ajustado a mao nao finge ter regra",
    regra_do_rateio(300.00, $mao) === '', var_export(regra_do_rateio(300.00, $mao), true));

// A divisão vazia é a regra do fundo (Sem Rateio, 05/12/2026); null é leitura que falhou, e continua sem regra.
verifica("rateio vazio é a regra do fundo de reserva", regra_do_rateio(300.00, array()) === 'fundo');
verifica("rateio que não foi lido (null) continua sem regra", regra_do_rateio(300.00, null) === '');

// Atribuicao so para UM nucleo nao veio de sugestao nenhuma: as duas espalham por todos.
verifica("rateio parcial nao e confundido com sugestao",
    regra_do_rateio(300.00, array($um_nuc => 300.00)) === '');

// SEM RATEIO (USA FUNDO DA REDE), 05/12/2026: a regra 'fundo' é a divisão vazia — nenhum núcleo paga, a despesa sai
// do fundo de reserva. Ela se descobre de volta pela divisão vazia; null (leitura que falhou) não é divisão vazia.
$tem_pf = function_exists('despesa_paga_pelo_fundo');
verifica("fundo: a sugestão é a divisão vazia", sugere_rateio(300.00, 'fundo') === array());
verifica("fundo: valor que não é positivo continua recusado", sugere_rateio(0, 'fundo') === null && sugere_rateio(-5, 'fundo') === null);
verifica("fundo: o critério é nenhum núcleo com parte", $tem_pf && despesa_paga_pelo_fundo(array('rateado' => 0.0))
    && !despesa_paga_pelo_fundo(array('rateado' => 0.01)) && !despesa_paga_pelo_fundo(array()) && !despesa_paga_pelo_fundo(null));

// No banco, em julho de 2026 (mês sem outra despesa da Rede na suíte). O resultado dos núcleos não pode mexer.
$pos_nuc = function ($pf_n) { $pf_x = resultado_do_nucleo($pf_n, 2026, 7); return is_array($pf_x) ? array($pf_x['custo']['total_rateio'], $pf_x['resultado']) : null; };
$antes_nuc = array(); foreach (array_keys((array)quotas_de_rateio()) as $pf_n) $antes_nuc[$pf_n] = $pos_nuc($pf_n);
$tra_fundo = lanca_despesa_da_rede('2026-07-10', 'admin', 1800.00, $con_origem, 'fundo: freezer de teste', sugere_rateio(1800.00, 'fundo'));
verifica("fundo: a despesa entra sem nenhuma linha de rateio", is_numeric($tra_fundo) && rateio_da_despesa($tra_fundo) === array());
verifica("fundo: a regra se descobre de volta", is_numeric($tra_fundo) && regra_do_rateio(1800.00, rateio_da_despesa($tra_fundo)) === 'fundo');
$mexeu = array();
foreach ($antes_nuc as $pf_n => $pf_a) { $pf_d = $pos_nuc($pf_n); if ($pf_a === null || $pf_d === null || abs($pf_d[0] - $pf_a[0]) >= 0.005 || abs($pf_d[1] - $pf_a[1]) >= 0.005) $mexeu[] = $pf_n; }
verifica("fundo: nenhum núcleo muda de rateio nem de resultado", is_numeric($tra_fundo) && count($antes_nuc) > 0 && !$mexeu, json_encode($mexeu));

// A correção, dentro da janela (hoje): manter, trocar para IGUAL, voltar para Sem Rateio.
$tra_fh = lanca_despesa_da_rede($dt_hoje_comp, 'admin', 90.00, $con_origem, 'fundo: correção de teste', sugere_rateio(90.00, 'fundo'));
verifica("fundo: corrigir mantendo a divisão, com valor novo, continua sem rateio", is_numeric($tra_fh)
    && edita_despesa_da_rede($tra_fh, $dt_hoje_comp, 'admin', 120.00, $con_origem, 'fundo: correção de teste', rateio_escalado($tra_fh, 120.00)) === true
    && rateio_da_despesa($tra_fh) === array());
verifica("fundo: corrigir para IGUAL refaz o rateio", is_numeric($tra_fh)
    && edita_despesa_da_rede($tra_fh, $dt_hoje_comp, 'admin', 120.00, $con_origem, 'fundo: correção de teste', sugere_rateio(120.00, 'igual')) === true
    && regra_do_rateio(120.00, rateio_da_despesa($tra_fh)) === 'igual');
verifica("fundo: corrigir de IGUAL para Sem Rateio zera", is_numeric($tra_fh)
    && edita_despesa_da_rede($tra_fh, $dt_hoje_comp, 'admin', 120.00, $con_origem, 'fundo: correção de teste', sugere_rateio(120.00, 'fundo')) === true
    && rateio_da_despesa($tra_fh) === array());

// O QUE O FUNDO PAGOU. No mês, para o Equilíbrio: a despesa sem rateio entra; a dividida à mão só para um núcleo
// não (nenhum núcleo com parte, e não "este núcleo sem parte"). No ano, para o Caixa: fundo + centavos = a sobra.
$tra_outro = lanca_despesa_da_rede('2026-07-11', 'admin', 50.00, $con_origem, 'fundo: só um núcleo', array($um_nuc => 50.00));
$tem_dpf = function_exists('despesas_pagas_pelo_fundo');
$fj = $tem_dpf ? despesas_pagas_pelo_fundo(2026, 7) : 'sem a função';
$ids_fj = is_array($fj) ? array_map(function ($pf_l) { return $pf_l['tra_id']; }, $fj) : array();
verifica("fundo do mês: lista a despesa sem rateio", is_array($fj) && in_array((int)$tra_fundo, $ids_fj, true));
verifica("fundo do mês: a dividida à mão só para um núcleo não entra", is_numeric($tra_outro) && is_array($fj) && !in_array((int)$tra_outro, $ids_fj, true));
// O mês vazio é um mês PASSADO, 01/2025, antes de toda despesa da Rede. Um mês à frente (era 01/2027) recebe as
// despesas que a suíte grava com a data de hoje quando ela roda naquele mês, e o teste ficaria vermelho sem defeito
// nenhum (revisão final, 05/12/2026). A contagem direta no banco diz que o mês está mesmo vazio.
$pf_jan25 = (int)valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_tipo = 'despesa_rede' AND tra_dt >= '2025-01-01' AND tra_dt < '2025-02-01'");
verifica("fundo do mês: mês sem despesa do fundo é lista vazia", $tem_dpf && $pf_jan25 === 0 && despesas_pagas_pelo_fundo(2025, 1) === array());
verifica("fundo do mês: mês que não existe é null", $tem_dpf && despesas_pagas_pelo_fundo(2026, 13) === null && despesas_pagas_pelo_fundo(2026, 0) === null);

executa_sql("CREATE TEMPORARY TABLE rateios (
    rat_tra int(10) unsigned NOT NULL, rat_nuc mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$fj_sem_bd = $tem_dpf ? despesas_pagas_pelo_fundo(2026, 7) : 'sem a função';
executa_sql("DROP TEMPORARY TABLE rateios");
verifica("fundo do mês: consulta recusada é null, e não lista vazia", $fj_sem_bd === null, var_export($fj_sem_bd, true));

$pf_F = 0.0; $pf_C = 0.0;
foreach ((array)despesas_da_rede('2026-07-01 00:00:00', '2026-08-01 00:00:00') as $pf_l)
    if (despesa_paga_pelo_fundo($pf_l)) $pf_F = round($pf_F + $pf_l['valor'], 2); else $pf_C = round($pf_C + $pf_l['sobra'], 2);
$pf_rr  = resultado_da_rede(2026);
$pf_jul = is_array($pf_rr) ? $pf_rr['meses'][7] : null;
verifica("ano: o que o fundo pagou em julho é a soma das despesas sem rateio",
    $pf_jul !== null && isset($pf_jul['pago_pelo_fundo']) && abs($pf_jul['pago_pelo_fundo'] - $pf_F) < 0.005 && $pf_F >= 1800.00, json_encode($pf_jul));
verifica("ano: o fundo mais os centavos dá a sobra de sempre", $pf_jul !== null && abs($pf_jul['sobra'] - round($pf_F + $pf_C, 2)) < 0.005);
$soma_meses = 0.0;
if (is_array($pf_rr)) foreach ($pf_rr['meses'] as $pf_x) $soma_meses = round($soma_meses + (isset($pf_x['pago_pelo_fundo']) ? $pf_x['pago_pelo_fundo'] : 0), 2);
verifica("ano: o total do ano soma o fundo dos meses",
    is_array($pf_rr) && isset($pf_rr['ano_total']['pago_pelo_fundo']) && abs($pf_rr['ano_total']['pago_pelo_fundo'] - $soma_meses) < 0.005);

// A ORDEM: por AREA, na sequencia que a caixa de selecao oferece, e depois por
// descricao. Por data as mesmas linhas apareciam embaralhadas todo mes, e a lista e
// conferida contra a planilha da Rede, que agrupa por area.
$ordem_cats = array_keys(categorias_de_despesa_da_rede());
$pos = array();
foreach ((array)$lista as $k => $l) $pos[] = array_search($l['categoria'], $ordem_cats, true);

$em_ordem = true;
for ($k = 1; $k < count($pos); $k++) if ($pos[$k] < $pos[$k-1]) $em_ordem = false;

verifica("a lista vem agrupada por area, na ordem da caixa de selecao",
    $em_ordem, json_encode(array_map(function ($l) { return $l['categoria']; }, (array)$lista)));

// e dentro da area, pela descricao
$dentro_ok = true;
for ($k = 1; $k < count($lista); $k++)
    if ($lista[$k]['categoria'] === $lista[$k-1]['categoria']
        && strcasecmp($lista[$k]['historico'], $lista[$k-1]['historico']) < 0) $dentro_ok = false;

verifica("e dentro de cada area, pela descricao",
    $dentro_ok, json_encode(array_map(function ($l) {
        return $l['categoria'] . '/' . $l['historico']; }, (array)$lista)));

// DE ONDE O DINHEIRO SAIU, por despesa. E o que "repetir o mes anterior" usa para
// pre-preencher a conta de cada linha: a mesma despesa costuma sair sempre da mesma
// conta, e reescolher doze vezes e convite a errar numa.
$com_origem = null;
foreach ((array)$lista as $l) if ($l['historico'] === 'so um nucleo') $com_origem = $l;
verifica("a lista diz de qual conta cada despesa saiu",
    $com_origem !== null && (int)$com_origem['origem'] === (int)$con_origem,
    "origem=" . var_export($com_origem === null ? null : $com_origem['origem'], true)
    . " esperado " . (int)$con_origem);

// A CONTA QUE PAGOU, PELO NOME: a tela de Despesas da Rede mostra numa coluna de qual conta
// o dinheiro saiu. O nome vem do cadastro da conta, e não da descrição: uma observação de
// quem pagou escrita na descrição aparecia no equilíbrio de todos os núcleos.
$nome_origem = valor_escalar("SELECT con_nome FROM contas WHERE con_id = " . (int)$con_origem);
verifica("a lista traz o nome da conta que pagou cada despesa",
    $com_origem !== null && $nome_origem !== null && isset($com_origem['origem_nome'])
        && (string)$com_origem['origem_nome'] === (string)$nome_origem,
    "origem_nome=" . var_export($com_origem === null ? null
        : (isset($com_origem['origem_nome']) ? $com_origem['origem_nome'] : 'ausente'), true)
    . " esperado " . var_export($nome_origem, true));

// Período passado e vazio (01/2025): um período à frente receberia as despesas que a suíte grava com a data de hoje.
verifica("fora do periodo nao entra",
    is_array($v = despesas_da_rede('2025-01-01', '2025-02-01')) && count($v) === 0);

// TRES PERNAS. lanca_transacao so escreve duas, e e o unico a escrever em `lancamentos`
// — mas o schema aceita tres, e tres somando zero podem ter DUAS negativas. Se a leitura
// do valor fosse pelo SINAL, a juncao duplicaria a linha e o valor sairia dobrado.
//
// Isso nao seria detalhe: este valor e o TETO do rateio, e lido para mais deixaria
// carimbar nos nucleos mais do que a Rede gastou. Por isso a leitura e pela CONTA.
$tra_3 = insere("INSERT INTO transacoes (tra_dt, tra_tipo, tra_historico, tra_categoria, tra_usr_registro)
    VALUES ('2026-04-20 00:00:00','despesa_rede','tres pernas','admin',0)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_3, " . (int)$con_rede_pr . ", -100.00)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_3, " . (int)$con_t . ", -50.00)");
insere("INSERT INTO lancamentos (lan_tra, lan_con, lan_valor) VALUES ($tra_3, " . (int)$con_origem . ", 150.00)");

$l3 = null;
foreach ((array)despesas_da_rede('2026-04-01','2026-05-01') as $l)
    if ($l['tra_id'] === (int)$tra_3) $l3 = $l;

verifica("com tres pernas o valor sai da conta que carrega o custo, e nao dobrado",
    $l3 !== null && round($l3['valor'], 2) == 100.00,
    var_export($l3, true));

verifica("e a linha aparece UMA vez, nao duas",
    count(array_filter((array)despesas_da_rede('2026-04-01','2026-05-01'),
        function ($x) use ($tra_3) { return $x['tra_id'] === (int)$tra_3; })) === 1);

// o teto do rateio segue o mesmo numero: 100, nao 150 nem 200
verifica("o teto do rateio e o valor da perna de custo",
    redefine_rateio($tra_3, array($nuc_pop => 100.00)) === true
 && redefine_rateio($tra_3, array($nuc_pop => 100.01)) === false,
    json_encode(rateio_da_despesa($tra_3)));

// Esta fixture viola o invariante do modulo DE PROPOSITO — ele exige exatamente duas
// pernas, e ela tem tres. Deixa-la de pe faria toda assercao posterior sobre o
// invariante falhar por causa dela, apontando para o lugar errado.
executa_sql("DELETE FROM rateios WHERE rat_tra = " . (int)$tra_3);
executa_sql("DELETE FROM lancamentos WHERE lan_tra = " . (int)$tra_3);
executa_sql("DELETE FROM transacoes WHERE tra_id = " . (int)$tra_3);

verifica("e a fixture de tres pernas se limpa, para o invariante seguir conferivel",
    count(transacoes_desbalanceadas()) === 0,
    json_encode(transacoes_desbalanceadas()));

// ---------------------------------------------------------------------------
// A Rede paga produtor direto — nao e despesa, e nao se rateia.
//
// A Rede quita o que JA DEVE pelo produto entregue. O custo dele ja foi para quem o
// recebeu, no debito do cestante; rateando, cada nucleo seria cobrado de novo pelo mesmo
// produto. Por isso funcao propria, e nao mais uma area de despesa.
$saldo_forn_antes = saldo_da_conta($con_forn_t);
$saldo_orig_antes = saldo_da_conta($con_origem);

$tra_pp = lanca_pagamento_a_produtor_da_rede('2026-04-15', $con_forn_t, 250.00, $con_origem,
    'pagamento do mel de marco');

verifica("a Rede consegue pagar um produtor direto da conta dela",
    $tra_pp !== null, var_export($tra_pp, true));

// As pernas sao as mesmas do caixa do nucleo, trocando o caixa pela conta da Rede: quem
// segurava o dinheiro passa a segurar menos, e a conta do produtor registra o recebido.
verifica("as pernas sao produtor -250 e conta de origem +250",
    round(saldo_da_conta($con_forn_t) - $saldo_forn_antes, 2) == -250.00
 && round(saldo_da_conta($con_origem) - $saldo_orig_antes, 2) ==  250.00,
    "produtor=" . round(saldo_da_conta($con_forn_t) - $saldo_forn_antes, 2)
    . " origem=" . round(saldo_da_conta($con_origem) - $saldo_orig_antes, 2));

verifica("e a transacao tem exatamente duas pernas somando zero",
    count(transacoes_desbalanceadas()) === 0,
    json_encode(transacoes_desbalanceadas()));

// O ponto INTEIRO da funcao separada: nenhum nucleo carrega isto.
verifica("nao grava rateio nenhum: pagar produtor nao e custo a repartir",
    is_array($r_pp = rateio_da_despesa($tra_pp)) && count($r_pp) === 0,
    var_export($r_pp, true));

verifica("e nao aparece entre as despesas da Rede do mes",
    count(array_filter((array)despesas_da_rede('2026-04-01','2026-05-01'),
        function ($x) use ($tra_pp) { return $x['tra_id'] === (int)$tra_pp; })) === 0,
    json_encode(array_map(function ($x) { return $x['tra_id']; },
        (array)despesas_da_rede('2026-04-01','2026-05-01'))));

// A posicao do produtor soma o que caiu na conta dele sem olhar tipo nenhum, entao o
// pagamento da Rede abate o mesmo saldo que o pagamento de nucleo abateria.
$pos_pp = posicao_dos_produtores('2026-04-01', '2026-05-01');
$linha_pp = null;
foreach ((array)$pos_pp as $x) if ((int)$x['forn_id'] === (int)$forn_livre[2]) $linha_pp = $x;
verifica("e a posicao do produtor ja conta esse pagamento, sem precisar saber quem pagou",
    $linha_pp !== null && round($linha_pp['pago'], 2) == 250.00,
    var_export($linha_pp, true));

// O TIPO DO PRODUTOR em A Pagar Produtores (05/12/2026): o do cadastro (forn_prodt), o mesmo dos blocos "Produtores ·
// tipo" dos seletores de pagamento. Sem tipo no cadastro (-1): ''. A consulta dos tipos que não roda deixa o tipo null
// e não derruba a posição: os valores são o que a tela existe para mostrar.
$tipo_pp = function ($pos, $forn) {
    foreach ((array)$pos as $x) if ((int)$x['forn_id'] === (int)$forn) return array_key_exists('tipo', $x) ? $x['tipo'] : 'sem a chave tipo';
    return 'sem a linha';
};
$prodt_pp_antes = (int)valor_escalar("SELECT forn_prodt FROM fornecedores WHERE forn_id = " . (int)$forn_livre[2]);
$nome_prodt_12  = trim((string)valor_escalar("SELECT prodt_nome FROM produtotipos WHERE prodt_id = 12"));
executa_sql("UPDATE fornecedores SET forn_prodt = 12 WHERE forn_id = " . (int)$forn_livre[2]);
$t_pp = $tipo_pp(posicao_dos_produtores('2026-04-01', '2026-05-01'), $forn_livre[2]);
verifica("a posicao traz o tipo do produtor, o do cadastro", $nome_prodt_12 !== '' && $t_pp === $nome_prodt_12, var_export($t_pp, true));
executa_sql("UPDATE fornecedores SET forn_prodt = -1 WHERE forn_id = " . (int)$forn_livre[2]);
$t_pp = $tipo_pp(posicao_dos_produtores('2026-04-01', '2026-05-01'), $forn_livre[2]);
verifica("produtor sem tipo no cadastro: tipo vazio", $t_pp === '', var_export($t_pp, true));
executa_sql("UPDATE fornecedores SET forn_prodt = " . $prodt_pp_antes . " WHERE forn_id = " . (int)$forn_livre[2]);
executa_sql("CREATE TEMPORARY TABLE produtotipos (x int) ENGINE=InnoDB");
$pos_sem_tipos = posicao_dos_produtores('2026-04-01', '2026-05-01');
executa_sql("DROP TEMPORARY TABLE produtotipos");
$linha_sem_tipos = null;
foreach ((array)$pos_sem_tipos as $x) if ((int)$x['forn_id'] === (int)$forn_livre[2]) $linha_sem_tipos = $x;
verifica("a consulta dos tipos que nao roda deixa o tipo null, e a posicao segue com os valores",
    is_array($pos_sem_tipos) && $linha_sem_tipos !== null && array_key_exists('tipo', $linha_sem_tipos)
    && $linha_sem_tipos['tipo'] === null && round($linha_sem_tipos['pago'], 2) == 250.00,
    var_export($linha_sem_tipos, true));
$t_pp = $tipo_pp(posicao_dos_produtores('2026-04-01', '2026-05-01'), $forn_livre[2]);
verifica("com a tabela de volta, o tipo volta", $t_pp === trim((string)valor_escalar("SELECT prodt_nome FROM produtotipos WHERE prodt_id = " . $prodt_pp_antes)), var_export($t_pp, true));

// A COR DA FALTA DO MES em A Pagar Produtores: amarelo quando ainda falta pagar o que o mes pediu,
// verde quando se pagou mais do que as entregas do mes (pagamento de entrega de outro mes,
// adiantamento ou produtor errado), e o fundo de sempre no zero. Centavo de arredondamento e zero.
// As classes sao da propria tela, e nao as do Bootstrap: a linha do produtor aberto ja e azul (info),
// e uma celula com classe de cor do Bootstrap que venha antes do info na folha perde a cor dentro dela.
$cor = function_exists('classe_da_falta_no_mes') ? 'classe_da_falta_no_mes' : function () { return null; };
verifica("falta positiva no mes: classe falta-a-pagar (amarelo)", $cor(100.00) === 'falta-a-pagar', var_export($cor(100.00), true));
verifica("falta negativa no mes: classe falta-pago-a-mais (verde)", $cor(-50.00) === 'falta-pago-a-mais', var_export($cor(-50.00), true));
verifica("falta zero, ou de menos de meio centavo, fica com o fundo de sempre",
    $cor(0.0) === '' && $cor(0.004) === '' && $cor(-0.004) === '',
    var_export(array($cor(0.0), $cor(0.004), $cor(-0.004)), true));

// DE ONDE VEIO, PARA ONDE FOI: a coluna "Veio de / foi para" do extrato das contas da Rede diz o
// sentido em cada celula, pelo sinal do valor, para quem ve a tela pela primeira vez nao ter de
// perguntar se e "de" ou "para". Na despesa o que informa e a area; receita, ajuste e abertura nao
// tem de quem.
$ponta = function_exists('outra_ponta_no_extrato_da_rede') ? 'outra_ponta_no_extrato_da_rede'
       : function () { return null; };
$esperado = array(
    'o que entrou veio DE alguem (repasse do nucleo)'      => array(array('repasse', 2.00, 'Núcleo Exemplo', ''), array('sentido' => 'de', 'nome' => 'Núcleo Exemplo')),
    'o que saiu foi PARA alguem (pagamento a produtor)'    => array(array('pagamento_produtor', -3.00, 'Produtor Exemplo', ''), array('sentido' => 'para', 'nome' => 'Produtor Exemplo')),
    'transferencia que sai: para a outra conta'            => array(array('transferencia_rede', -0.50, 'Rede Ecológica 2', ''), array('sentido' => 'para', 'nome' => 'Rede Ecológica 2')),
    'transferencia que entra: da outra conta'              => array(array('transferencia_rede', 0.50, 'Rede Ecológica 1', ''), array('sentido' => 'de', 'nome' => 'Rede Ecológica 1')),
    'despesa da Rede: para a area (e nao o Resultado)'     => array(array('despesa_rede', -1.00, 'Resultado', 'Logística'), array('sentido' => 'para a área', 'nome' => 'Logística')),
    'despesa que volta (estorno): da area'                 => array(array('despesa_rede', 1.00, 'Resultado', 'Logística'), array('sentido' => 'da área', 'nome' => 'Logística')),
    'despesa sem area conhecida: celula vazia'             => array(array('despesa_rede', -1.00, 'Resultado', ''), array('sentido' => '', 'nome' => '')),
    'receita da Rede: nao ha de quem'                      => array(array('receita_rede', 5.00, 'Resultado', ''), array('sentido' => '', 'nome' => '')),
    'ajuste: vazio'                                        => array(array('ajuste', -5.00, 'Resultado', ''), array('sentido' => '', 'nome' => '')),
    'abertura: vazio'                                      => array(array('abertura', 100.00, 'Resultado', ''), array('sentido' => '', 'nome' => '')),
    'sem contraparte: vazio, sem um "de" solto'            => array(array('repasse', 2.00, '', ''), array('sentido' => '', 'nome' => '')),
    'valor zero: o nome, sem sentido'                      => array(array('repasse', 0.0, 'Núcleo Exemplo', ''), array('sentido' => '', 'nome' => 'Núcleo Exemplo')),
);
foreach ($esperado as $caso => $par) {
    $obtido = call_user_func_array($ponta, $par[0]);
    verifica("veio de / foi para: " . $caso, $obtido === $par[1], var_export($obtido, true));
}

// QUANTO A POSICAO LE DO BANCO. Ela filtra pela data da entrega, mas chamadas nao tem indice
// nessa data, e o MySQL 5.6 comecava a juncao pelos fornecedores: lia toda a chamadaprodutos
// desde 2013, uma vez por versao de produto, para jogar quase tudo fora na ultima juncao. Na
// producao eram ~1,6 s por chamada, duas por abertura de A Pagar Produtores (504 em 02/12/2026).
// Comecando pelas chamadas do periodo, le so as entregas dele.
$linhas_lidas = function () {
	$s = 0;
	$res = executa_sql("SHOW SESSION STATUS LIKE 'Handler_read%'");
	while ($res && ($r = mysqli_fetch_array($res, MYSQLI_NUM))) $s += (int)$r[1];
	return $s;
};
$lidas_antes = $linhas_lidas();
posicao_dos_produtores('2026-04-01', '2026-05-01');
$lidas = $linhas_lidas() - $lidas_antes;
verifica("a posicao dos produtores le so as entregas do periodo (menos de 100 mil linhas do banco)",
    $lidas < 100000, "linhas lidas: $lidas");
// A ORDEM NAO PODE DEPENDER DAS ESTATISTICAS. Aqui o otimizador ja comeca pelas chamadas, e a
// contagem acima passa; na producao, com as estatisticas velhas, ele comecava pelos fornecedores.
// Duas execucoes de ANALYZE TABLE seguidas chegaram a dar planos opostos. A consulta fixa a ordem.
$sql_ar = function_exists('sql_a_receber_dos_produtores') ? sql_a_receber_dos_produtores('2026-04-01', '2026-05-01') : '';
verifica("o a receber dos produtores comeca pelas chamadas do periodo e fixa a ordem da juncao (STRAIGHT_JOIN)",
    strpos($sql_ar, 'STRAIGHT_JOIN') !== false && preg_match('/FROM\s+chamadas\s+c\s+JOIN\s+chamadaprodutos\s+cp/', $sql_ar) === 1,
    $sql_ar);
// E AS CHAMADAS DO PERIODO SAEM POR INDICE (bd/migracao-indice-data-entrega.sql). Sem ele, o
// primeiro passo da juncao le a tabela inteira; com ele, so as chamadas das datas pedidas. Serve
// tambem aos outros filtros por data da entrega.
$idx_dt = valor_escalar("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE()
    AND table_name = 'chamadas' AND column_name = 'cha_dt_entrega' AND seq_in_index = 1");
verifica("chamadas tem indice na data da entrega", (int)$idx_dt >= 1, "indices com cha_dt_entrega na frente: $idx_dt");
$plano = executa_sql("EXPLAIN " . $sql_ar);
$plano_c = $plano ? mysqli_fetch_array($plano, MYSQLI_ASSOC) : null;
verifica("e a consulta do a receber usa esse indice no primeiro passo (range, e nao a tabela inteira)",
    $plano_c && $plano_c['table'] === 'c' && $plano_c['type'] === 'range', var_export($plano_c, true));

// COMPROVANTE, como no pagamento de cestante: e o que transforma "consta que pagamos" em
// "aqui esta". Quem cobra de novo por engano e justamente quem nao achou o registro.
$tra_comp = lanca_pagamento_a_produtor_da_rede('2026-04-17', $con_forn_t, 15.00, $con_origem,
    'com comprovante', 'https://banco.exemplo/extrato/123');
verifica("o pagamento guarda o comprovante que a tela coleta",
    $tra_comp !== null
 && valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_comp)
    === 'https://banco.exemplo/extrato/123',
    var_export(valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_comp), true));

// Opcional de verdade: pagamento em dinheiro nao tem link, e exigir um faria inventar.
$tra_scomp = lanca_pagamento_a_produtor_da_rede('2026-04-17', $con_forn_t, 15.00, $con_origem, 'sem');
verifica("sem comprovante o campo fica NULL, e nao string vazia",
    $tra_scomp !== null
 && valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_scomp) === null,
    var_export(valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$tra_scomp), true));

// ---- o que NAO pode virar pagamento ----
verifica("valor zero ou negativo nao vira pagamento",
    lanca_pagamento_a_produtor_da_rede('2026-04-15', $con_forn_t, 0, $con_origem, 'x') === null
 && lanca_pagamento_a_produtor_da_rede('2026-04-15', $con_forn_t, -5, $con_origem, 'x') === null);

// Pagar produtor da conta de um cestante tiraria dele dinheiro que ele nao gastou.
verifica("a origem tem de ser conta da REDE, nao de cestante nem de produtor",
    lanca_pagamento_a_produtor_da_rede('2026-04-15', $con_forn_t, 10.00, $con_forn_t, 'x') === null
 && lanca_pagamento_a_produtor_da_rede('2026-04-15', $con_forn_t, 10.00, $con_t, 'x') === null);

// O destino e a conta de um produtor. Mandar a conta da Rede faria a Rede pagar a si
// mesma, e o saldo do produtor seguiria dizendo que ela deve.
verifica("o destino tem de ser conta de PRODUTOR",
    lanca_pagamento_a_produtor_da_rede('2026-04-15', $con_origem, 10.00, $con_origem, 'x') === null
 && lanca_pagamento_a_produtor_da_rede('2026-04-15', $con_t, 10.00, $con_origem, 'x') === null);

// Array onde se espera escalar e TypeError dentro do isset() no PHP 8: a tela inteira
// cairia por causa de um `origem[]` no POST. Mesma guarda das irmas.
verifica("array no lugar de conta e recusa, e nao pagina em branco",
    lanca_pagamento_a_produtor_da_rede('2026-04-15', array($con_forn_t), 10.00, $con_origem, 'x') === null
 && lanca_pagamento_a_produtor_da_rede('2026-04-15', $con_forn_t, 10.00, array($con_origem), 'x') === null);

// Descricao vazia nao deixa a linha do extrato muda.
$tra_pp2 = lanca_pagamento_a_produtor_da_rede('2026-04-16', $con_forn_t, 10.00, $con_origem, '   ');
verifica("descricao em branco vira o rotulo padrao, e nao linha sem texto",
    $tra_pp2 !== null
 && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_pp2)
    === 'pagamento a produtor',
    var_export(valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_pp2), true));


// ---------------------------------------------------------------------------
// A JANELA: despesa recente se conserta digitando de novo; velha, so com ajuste.
//
// Dois meses, e nao trinta dias: quem fecha o mes trabalha nos primeiros dias do
// seguinte, e trinta dias fechariam a porta no dia 1o.
verifica("despesa deste mes e do mes passado sao editaveis",
    despesa_da_rede_editavel(date('Y-m-d')) === true
 && despesa_da_rede_editavel(date('Y-m-d', strtotime('first day of last month'))) === true);

// O ULTIMO DIA FORA DA JANELA, calculado em duas etapas de proposito: PHP le
// 'first day of last month -1 day' como 'first day of last month' e ignora o resto —
// devolve o dia 1o, nao o dia anterior a ele. A primeira versao deste teste caiu nisso.
//
// Medido num dia DEPOIS da correção na avaliação (que abre tudo até 31/12/2026): é a janela de
// sempre que este teste confere, e ela conta a partir do dia passado em $hoje_pos.
$hoje_pos          = '2027-03-15';
$primeiro_editavel = strtotime('first day of last month', strtotime($hoje_pos));
$ultimo_congelado  = date('Y-m-d', strtotime('-1 day', $primeiro_editavel));

verifica("despesa de dois meses atras ja esta congelada",
    despesa_da_rede_editavel($ultimo_congelado, $hoje_pos) === false
 && despesa_da_rede_editavel('2019-06-01', $hoje_pos) === false,
    "primeiro editavel = " . date('Y-m-d', $primeiro_editavel)
    . " · ultimo congelado = " . $ultimo_congelado);

verifica("data invalida nao abre a janela",
    despesa_da_rede_editavel('') === false && despesa_da_rede_editavel('nao e data') === false);

// ---- a edicao no lugar ----
$dt_agora  = date('Y-m-d');
$tra_ed = lanca_despesa_da_rede($dt_agora, 'sistemas', 300.00, $con_origem, 'antes da correcao',
    array($nuc_pop => 100.00));
verifica("fixture da edicao: a despesa nasce", $tra_ed !== null, var_export($tra_ed, true));

$saldo_orig_ed = saldo_da_conta($con_origem);

verifica("corrige valor, area, descricao e rateio de uma vez",
    edita_despesa_da_rede($tra_ed, $dt_agora, 'admin', 250.00, $con_origem,
        'depois da correcao', array($nuc_pop => 50.00)) === true);

$lin_ed = null;
foreach ((array)despesas_da_rede(date('Y-m-01'), date('Y-m-01', strtotime('+1 month'))) as $l)
    if ($l['tra_id'] === (int)$tra_ed) $lin_ed = $l;

verifica("a lista ja mostra o valor, a area e a descricao novos",
    $lin_ed !== null && round($lin_ed['valor'],2) == 250.00
 && $lin_ed['categoria'] === 'admin' && $lin_ed['historico'] === 'depois da correcao',
    var_export($lin_ed, true));

// O RATEIO E REFEITO JUNTO: fracao do valor, e o antigo deixaria a despesa sem fechar.
verifica("e o rateio foi refeito com o valor novo",
    ($r_ed = rateio_da_despesa($tra_ed)) && count($r_ed) === 1 && round($r_ed[$nuc_pop],2) == 50.00,
    json_encode($r_ed));

// AS PERNAS acompanham: 300 viraram 250, e a conta de origem sente a diferenca.
verifica("as duas pernas foram reescritas pelo valor novo",
    round(saldo_da_conta($con_origem) - $saldo_orig_ed, 2) == -50.00,
    "delta = " . round(saldo_da_conta($con_origem) - $saldo_orig_ed, 2));

verifica("e a transacao segue com duas pernas somando zero",
    count(transacoes_desbalanceadas()) === 0, json_encode(transacoes_desbalanceadas()));

// O CARIMBO: sem ele a linha continuaria dizendo que foi registrada por quem a criou,
// com o valor de outra pessoa.
verifica("a edicao carimba quando foi alterada",
    valor_escalar("SELECT tra_dt_alteracao FROM transacoes WHERE tra_id = " . (int)$tra_ed) !== null);

// ---- o que a edicao NAO pode fazer ----
//
// FORA DA JANELA. A trava e conferida no BANCO, com a data que esta gravada — a tela
// esconde o botao, mas o POST chega igual.
$tra_velha = lanca_despesa_da_rede('2019-06-05', 'admin', 100.00, $con_origem, 'velha', array());
executa_sql("UPDATE transacoes SET tra_dt = '2019-06-05 00:00:00' WHERE tra_id = " . (int)$tra_velha);
verifica("despesa velha NAO se edita, mesmo com o POST chegando",
    edita_despesa_da_rede($tra_velha, '2019-06-05', 'admin', 999.00, $con_origem, 'x', array(), null, false, $hoje_pos) === false
 && round((float)valor_escalar("SELECT -lan_valor FROM lancamentos WHERE lan_tra = " . (int)$tra_velha
        . " AND lan_con = " . (int)conta_da_rede()), 2) == 100.00);

verifica("transacao que NAO e despesa da Rede nao se edita por aqui",
    edita_despesa_da_rede($tra_pp, $dt_agora, 'admin', 10.00, $con_origem, 'x', array()) === false);

verifica("valor nao positivo, area inexistente e origem que nao e da Rede sao recusados",
    edita_despesa_da_rede($tra_ed, $dt_agora, 'admin',  0.00, $con_origem, 'x', array()) === false
 && edita_despesa_da_rede($tra_ed, $dt_agora, 'churrasco', 10.00, $con_origem, 'x', array()) === false
 && edita_despesa_da_rede($tra_ed, $dt_agora, 'admin', 10.00, $con_forn_t, 'x', array()) === false);

// O teto do rateio segue o valor NOVO, e nao o antigo.
verifica("rateio maior que o valor novo e recusado, e nada e gravado pela metade",
    edita_despesa_da_rede($tra_ed, $dt_agora, 'admin', 40.00, $con_origem, 'x',
        array($nuc_pop => 40.01)) === false
 && ($r2 = rateio_da_despesa($tra_ed)) && round($r2[$nuc_pop],2) == 50.00,
    json_encode(isset($r2) ? $r2 : null));


// ---- reajuste ----
$antes_rat = rateio_da_despesa($tra_rede);
verifica("rateio_da_despesa devolve nucleo => valor",
    is_array($antes_rat) && count($antes_rat) > 0,
    var_export($antes_rat === null ? null : count($antes_rat), true));

verifica("reajustar substitui o conjunto inteiro",
    redefine_rateio($tra_rede, array($nuc_pop => 5.00)) === true
    && ($d = rateio_da_despesa($tra_rede)) && count($d) === 1
    && round($d[$nuc_pop], 2) == 5.00,
    json_encode(rateio_da_despesa($tra_rede)));

// A despesa em si NAO muda: para corrigir dinheiro lanca-se outra, como no resto do
// modulo. O que se corrige aqui e para quem o custo foi apontado.
verifica("o reajuste nao mexe no valor nem nas pernas da despesa",
    ($p = pernas_de($tra_rede)) && round($p[$con_origem], 2) == 302.68,
    json_encode(pernas_de($tra_rede)));

verifica("reajustar para mais do que a despesa custou e recusado",
    redefine_rateio($tra_rede, array($nuc_pop => 999999.00)) === false
    && count((array)rateio_da_despesa($tra_rede)) === 1,
    json_encode(rateio_da_despesa($tra_rede)));

verifica("reajustar para um nucleo que nao rateia e recusado",
    redefine_rateio($tra_rede, array($nuc_sent => 5.00)) === false);

// So despesa da Rede tem rateio: apontar custo num pagamento de cestante seria carimbar
// no nucleo dinheiro que nao e custo de ninguem.
verifica("transacao que nao e despesa da Rede nao aceita rateio",
    redefine_rateio($tra_desp, array($nuc_pop => 5.00)) === false);

verifica("transacao que nao existe nao aceita rateio",
    redefine_rateio(99999999, array($nuc_pop => 5.00)) === false);

// Esvaziar e legitimo: a Rede absorve tudo.
verifica("rateio pode ser esvaziado, e ai a Rede absorve a despesa inteira",
    redefine_rateio($tra_rede, array()) === true
    && count((array)rateio_da_despesa($tra_rede)) === 0);


// ---------------------------------------------------------------------------
echo "\nquota: gravada no banco, sugerida pelo tipo\n";
// ---------------------------------------------------------------------------

$lista_q = nucleos_e_quotas();
verifica("a lista traz nucleo, tipo, sugestao do tipo e quota que vale",
    is_array($lista_q) && count($lista_q) > 0
    && isset($lista_q[0]['nome'], $lista_q[0]['tipo'], $lista_q[0]['sugerida'], $lista_q[0]['vale']),
    is_array($lista_q) ? json_encode($lista_q[0]) : var_export($lista_q, true));

function quota_de($lista, $nuc)
{
    foreach ((array)$lista as $l) if ($l['nuc_id'] === (int)$nuc) return $l;
    return null;
}

// O nucleo popular do bloco anterior tem 0,5 gravado, contra 1 sugerido pelo tipo
// Mensal. As duas aparecem separadas para quem edita saber do que esta discordando.
$q_pop = quota_de($lista_q, $nuc_pop);
verifica("quando ha quota propria, ela e a que vale — e a sugestao continua visivel",
    $q_pop !== null && $q_pop['propria'] == 0.5 && $q_pop['sugerida'] == 1.0
                    && $q_pop['vale'] == 0.5,
    var_export($q_pop, true));

// Nucleo que ninguem tocou ainda: quota propria nula, e vale a do tipo.
$nuc_novo = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive, nuc_nuct)
    VALUES ('nucsemquota','Sem quota definida',0," . (int)$tipo_id['Semanal'] . ")");
$q_novo = quota_de(nucleos_e_quotas(), $nuc_novo);
verifica("nucleo que nunca passou pela tela vale a sugestao do tipo",
    $q_novo !== null && $q_novo['propria'] === null && $q_novo['vale'] == 4.0,
    var_export($q_novo, true));

// ARQUIVADO aparece, marcado: se voltar a ativo tem de reaparecer com a quota que tinha,
// e escondido a quota ressurgiria sem ninguem ter olhado para ela.
$q_arq = quota_de(nucleos_e_quotas(), $nuc_arq);
verifica("nucleo arquivado aparece na lista, marcado como arquivado",
    $q_arq !== null && $q_arq['arquivado'] === true,
    var_export($q_arq, true));

// ---- gravar ----
verifica("gravar torna a quota explicita, e ela passa a mandar",
    define_quotas_de_rateio(array($nuc_novo => 2.0)) === true
    && ($q = quota_de(nucleos_e_quotas(), $nuc_novo)) && $q['propria'] == 2.0 && $q['vale'] == 2.0,
    json_encode(quota_de(nucleos_e_quotas(), $nuc_novo)));

verifica("e o rateio passa a usar a quota gravada, nao a do tipo",
    ($qs = quotas_de_rateio()) && isset($qs[$nuc_novo]) && $qs[$nuc_novo] == 2.0,
    var_export(isset($qs[$nuc_novo]) ? $qs[$nuc_novo] : null, true));

// ZERO nao e ausencia de quota: e "este nucleo NAO rateia", que e o caso de Logistica e
// Mutirao. Por isso zero e valor valido, e nao motivo de recusa.
verifica("zero e valor valido, e tira o nucleo do rateio",
    define_quotas_de_rateio(array($nuc_novo => 0)) === true
    && !isset(((array)quotas_de_rateio())[$nuc_novo]));

verifica("varias de uma vez",
    define_quotas_de_rateio(array($nuc_novo => 4.0, $nuc_pop => 0.5)) === true
    && ($qs = quotas_de_rateio()) && $qs[$nuc_novo] == 4.0 && $qs[$nuc_pop] == 0.5);

// ---- o que e recusado ----
// A soma das quotas e o divisor de TODO MUNDO: uma quota invalida no meio da lista
// mudaria o rateio de todos os outros. Por isso confere tudo antes de gravar nada.
$antes_pop = ((array)quotas_de_rateio())[$nuc_pop];
verifica("quota negativa e recusada, e NENHUMA da leva e gravada",
    define_quotas_de_rateio(array($nuc_pop => 3.0, $nuc_novo => -1)) === false
    && ((array)quotas_de_rateio())[$nuc_pop] == $antes_pop,
    "antes=$antes_pop depois=" . ((array)quotas_de_rateio())[$nuc_pop]);

verifica("quota que nao e numero e recusada",
    define_quotas_de_rateio(array($nuc_pop => 'quatro')) === false);

verifica("id que nao e id e recusado",
    define_quotas_de_rateio(array('abc' => 1.0)) === false
 && define_quotas_de_rateio(array(0 => 1.0)) === false);

verifica("quota absurda e recusada",
    define_quotas_de_rateio(array($nuc_pop => 1000)) === false);

verifica("entrada que nao e array e recusada",
    define_quotas_de_rateio('tudo 4') === false);

// Lista vazia e recusa, e nao sucesso silencioso: vinda da tela significa formulario
// truncado, e responder "gravadas" a um POST que nao gravou nada e a mentira de sempre.
// Nao ha acao legitima de gravar zero quotas — para tirar um nucleo do rateio, grava-se 0.
verifica("lista vazia e recusada, e nao devolve sucesso sem gravar nada",
    define_quotas_de_rateio(array()) === false);


// ---------------------------------------------------------------------------
echo "\nestoque: produto parado e ativo, nao prejuizo\n";
// ---------------------------------------------------------------------------

// Chamada de secos propria, com produto de compra 8 e venda 10 — a diferenca entre os
// dois precos e o que este bloco confere: estoque se avalia pelo que a Rede DESEMBOLSOU.
$prod_est = insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900003,1," . (int)$forn_res . ",'Secos do estoque','kg',8.00,10.00,13.00,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
$prod_est_id = 900003;

$cha_est = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-09-12 23:59:59','2026-09-01 00:00:00','2026-09-08 23:59:59',0.00)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_est . "," . (int)$prod_est_id . ",1)");

$con_estoque = conta_de_estoque();
$con_rede_est = conta_da_rede();

verifica("a conta de estoque existe e nao e destino de pagamento",
    $con_estoque > 0 && !isset(((array)contas_de_destino())[$con_estoque]),
    var_export($con_estoque, true));

// ESTOCOU: entrou 10 e sobraram 30 (antes 20, depois 50). Variacao +30 unidades.
executa_sql("INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes, est_prod_qtde_depois)
    VALUES (" . (int)$cha_est . "," . (int)$prod_est_id . ",20,50)");

// SALDO MEDIDO POR DIFERENCA, e nao em absoluto. A conta de estoque e UMA so no sistema
// inteiro, e a copia local pode ter lancamento anterior — foi o que aconteceu: um
// `estoque_abertura` sobrou de um teste manual e derrubou seis assercoes que afirmavam
// valores absolutos. E a mesma licao do TEST-2, em outra conta.
$est0 = round(-saldo_da_conta($con_estoque), 2);
function estoque_desde($base) { global $con_estoque; return round(-saldo_da_conta($con_estoque) - $base, 2); }

// ABERTURA: 20 unidades ja guardadas antes de o modulo comecar a lancar. Sem isso a
// conta guardaria so a soma das variacoes — o quanto o estoque MUDOU, e nao quanto vale.
//
// A abertura so acontece quando a conta esta VAZIA, entao aqui ela e exercitada pelo
// contrato de recusa: com lancamento anterior, devolve 0 e nao mexe em nada.
$ja_tinha = ($est0 != 0.0 || valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_con = " . (int)$con_estoque) > 0);
$ab = lanca_abertura_do_estoque($cha_est);

verifica("a abertura lanca o que ja estava guardado, ou recusa se a conta ja tem historia",
    $ja_tinha ? ($ab === 0 && estoque_desde($est0) == 0.00)
              : ($ab > 0   && estoque_desde($est0) == 160.00),
    "ja_tinha=" . var_export($ja_tinha, true) . " ab=" . var_export($ab, true)
        . " delta=" . estoque_desde($est0));

verifica("abrir duas vezes nao dobra o estoque",
    lanca_abertura_do_estoque($cha_est) === 0
    && estoque_desde($est0) == ($ja_tinha ? 0.00 : 160.00));

// DUAS CORRENTES. Secos e Secos Bimestral tem estoques independentes — a chamada
// anterior de uma Secos e a Secos anterior, nunca a Bimestral. Cada uma abre a sua.
//
// Guardando pela CONTA em vez de pela corrente, abrir a primeira trancava a segunda para
// sempre, e o estoque inicial dela nunca entrava: a conta ficava a menos, em silencio.
$prodt_bim = valor_escalar("SELECT prodt_id FROM produtotipos WHERE prodt_nome LIKE 'Secos Bime%'");
if ($prodt_bim)
{
    $cha_bim = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
        VALUES (" . (int)$prodt_bim . ",'2026-09-19 23:59:59','2026-09-01 00:00:00','2026-09-15 23:59:59',0.00)");
    executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
        VALUES (" . (int)$cha_bim . "," . (int)$prod_est_id . ",1)");
    executa_sql("INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes, est_prod_qtde_depois)
        VALUES (" . (int)$cha_bim . "," . (int)$prod_est_id . ",7,7)");

    $antes_bim = round(-saldo_da_conta($con_estoque), 2);
    $ab_bim = lanca_abertura_do_estoque($cha_bim);

    verifica("a outra corrente abre a SUA abertura, mesmo com a primeira ja aberta",
        $ab_bim > 0 && round(-saldo_da_conta($con_estoque) - $antes_bim, 2) == 56.00,
        "ab=" . var_export($ab_bim, true)
            . " delta=" . round(-saldo_da_conta($con_estoque) - $antes_bim, 2));

    verifica("e abrir a mesma corrente duas vezes continua nao dobrando",
        lanca_abertura_do_estoque($cha_bim) === 0);
}

// daqui para baixo o ponto de partida e o que a abertura deixou
$est1 = round(-saldo_da_conta($con_estoque), 2);

$v = valor_do_estoque_da_chamada($cha_est);
verifica("o estoque e avaliado a preco de COMPRA, nao de venda",
    is_array($v) && round($v['antes'],2) == 160.00 && round($v['depois'],2) == 400.00
                 && round($v['variacao'],2) == 240.00,
    var_export($v, true));

$tra_est = lanca_estoque_da_chamada($cha_est);
$p = pernas_de($tra_est);
verifica("estocar move valor para o estoque e MELHORA a posicao da Rede",
    $tra_est && round($p[$con_estoque],2) == -240.00 && round($p[$con_rede_est],2) == 240.00,
    "tra=" . var_export($tra_est,true) . " pernas=" . json_encode($p));

verifica("e o estoque sobe 240: as 30 unidades que sobraram, a 8",
    estoque_desde($est1) == 240.00, var_export(estoque_desde($est1), true));

// IDEMPOTENTE: rodar de novo sem mudanca nao lanca nada.
verifica("rodar de novo sem mudanca nao lanca nada",
    lanca_estoque_da_chamada($cha_est) === 0,
    var_export(lanca_estoque_da_chamada($cha_est), true));

verifica("e o saldo continua o mesmo",
    estoque_desde($est1) == 240.00);

// CORRECAO: alguem conferiu e o estoque final era 45, nao 50. Lanca so a DIFERENCA —
// reescrever o lancamento anterior apagaria o que ja foi conferido.
executa_sql("UPDATE estoque SET est_prod_qtde_depois = 45
    WHERE est_cha = " . (int)$cha_est . " AND est_prod = " . (int)$prod_est_id);

$tra_corr = lanca_estoque_da_chamada($cha_est);
$p2 = pernas_de($tra_corr);
verifica("correcao lanca so a diferenca, e nao reescreve o que ja estava",
    $tra_corr > 0 && round($p2[$con_estoque],2) == 40.00 && round($p2[$con_rede_est],2) == -40.00,
    json_encode($p2));

verifica("a correcao devolve 40, deixando a variacao em 200: 25 unidades a 8",
    estoque_desde($est1) == 200.00, var_export(estoque_desde($est1), true));

// CONSUMIU: chamada seguinte comeca com 45 e termina com 5.
$cha_est2 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-10-10 23:59:59','2026-10-01 00:00:00','2026-10-05 23:59:59',0.00)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_est2 . "," . (int)$prod_est_id . ",1)");
executa_sql("INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes, est_prod_qtde_depois)
    VALUES (" . (int)$cha_est2 . "," . (int)$prod_est_id . ",45,5)");

$tra_cons = lanca_estoque_da_chamada($cha_est2);
$p3 = pernas_de($tra_cons);
verifica("consumir estoque devolve o valor e PIORA a posicao da Rede — o custo se realiza",
    $tra_cons && round($p3[$con_estoque],2) == 320.00 && round($p3[$con_rede_est],2) == -320.00,
    json_encode($p3));

verifica("e o estoque cai 320: as 40 unidades consumidas, a 8",
    estoque_desde($est1) == -120.00, var_export(estoque_desde($est1), true));

// SEM VARIACAO nao e erro: e chamada que nao mexeu no estoque.
$cha_est3 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-11-14 23:59:59','2026-11-01 00:00:00','2026-11-10 23:59:59',0.00)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_est3 . "," . (int)$prod_est_id . ",1)");
executa_sql("INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes, est_prod_qtde_depois)
    VALUES (" . (int)$cha_est3 . "," . (int)$prod_est_id . ",5,5)");

verifica("chamada sem variacao de estoque nao gera lancamento",
    lanca_estoque_da_chamada($cha_est3) === 0);

// Chamada SEM linha de estoque nenhuma: o normal para Frescos, que nao se guarda.
$cha_sem = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-12-12 23:59:59','2026-12-01 00:00:00','2026-12-08 23:59:59',0.00)");
verifica("chamada sem estoque nenhum devolve zero, e nao erro",
    lanca_estoque_da_chamada($cha_sem) === 0
    && ($z = valor_do_estoque_da_chamada($cha_sem)) && round($z['variacao'],2) == 0.00,
    var_export($z, true));

verifica("chamada que nao existe devolve null",
    valor_do_estoque_da_chamada(99999999) === null
 && lanca_estoque_da_chamada(99999999) === null);

// O INVARIANTE do modulo continua: toda transacao soma zero.
verifica("os lancamentos de estoque somam zero, como todos os outros",
    count(transacoes_desbalanceadas()) === 0,
    json_encode(transacoes_desbalanceadas()));

// A soma de tudo que foi lancado tem de bater com o estoque que existe HOJE nas
// chamadas tocadas — e o mesmo dinheiro contado de dois jeitos.
// A conta segue as duas chamadas: +25 unidades numa, -40 na outra, dando -15 a 8.
verifica("o movimento das duas chamadas soma o que elas de fato mexeram",
    estoque_desde($est1) == round(-15 * 8.00, 2), var_export(estoque_desde($est1), true));

// CONTRATO da familia: consulta que nao roda devolve null.
executa_sql("CREATE TEMPORARY TABLE estoque (
    est_cha mediumint(6) unsigned NOT NULL, est_prod mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_est = (executa_sql("SELECT est_prod_qtde_antes FROM estoque") === false);
$v_sem_bd = valor_do_estoque_da_chamada($cha_est);
executa_sql("DROP TEMPORARY TABLE estoque");

verifica("a sombra sem as colunas faz o servidor recusar", $sombra_est);
verifica("valor de consulta recusada e null, e nao estoque zerado",
    $v_sem_bd === null, var_export($v_sem_bd, true));


// ---------------------------------------------------------------------------
echo "\nfechamento da chamada: ver antes de confirmar\n";
// ---------------------------------------------------------------------------

// cha_est3 (14/11/2026) tem estoque 5 -> 5: variacao zero e nada lancado.
// cha_sem  (12/12/2026) nao tem linha de estoque nenhuma.
// As duas nao devem entrar na fila — nao ha o que fechar nelas.
$fila = chamadas_a_fechar('2026-09-01', '2027-01-01');

function na_fila($fila, $cha) {
    foreach ((array)$fila as $f) if ($f['cha_id'] === (int)$cha) return $f;
    return null;
}

verifica("a fila traz o que ha para fechar, com o pendente aberto",
    is_array($fila) && ($f = na_fila($fila, $cha_est2)) !== null
    && isset($f['estoque']['antes'], $f['estoque']['depois'], $f['estoque']['falta']),
    is_array($fila) ? json_encode($fila) : var_export($fila, true));

// Chamada ja lancada aparece MARCADA como fechada, e nao some: quem confere precisa ver
// que ela foi tratada, senao a ausencia se confunde com esquecimento.
verifica("chamada ja lancada aparece marcada como fechada",
    ($f = na_fila($fila, $cha_est2)) && $f['fechada'] === true
                                     && abs($f['estoque']['falta']) < 0.005,
    var_export($f, true));

verifica("chamada sem variacao e sem lancamento fica FORA da fila",
    na_fila($fila, $cha_est3) === null && na_fila($fila, $cha_sem) === null);

// AS DE FORA DA FILA CONTINUAM ACHAVEIS PELO PRAZO (05/12/2026). O Fechamento passou a ser a unica tela
// que muda o prazo de registro, e chamada sem nada registrado nao entra na fila: com o prazo vencido, ela
// ficaria presa — o prazo tranca o registro, e sem registro ela nunca entraria. Por isso a tela lista a
// parte as chamadas do mes ainda sem nada a fechar, so com o prazo.
$tem_snf = function_exists('chamadas_sem_nada_a_fechar');
$snf = $tem_snf ? chamadas_sem_nada_a_fechar('2026-09-01', '2027-01-01', $fila) : null;
$snf_sem = is_array($snf) ? na_fila($snf, $cha_sem) : null;
verifica("as chamadas sem nada a fechar sao achadas, com a entrega e o prazo",
    is_array($snf) && na_fila($snf, $cha_est3) !== null && $snf_sem !== null
    && $snf_sem['dt'] === '2026-12-12 23:59:59' && array_key_exists('prazo', $snf_sem)
    && is_string($snf_sem['tipo']) && $snf_sem['tipo'] !== '',
    var_export($snf, true));
verifica("e quem esta na fila nao se repete ali, nem a chamada de outro periodo",
    is_array($snf) && na_fila($snf, $cha_est2) === null
    && is_array($snf_out = chamadas_sem_nada_a_fechar('2026-12-01', '2027-01-01', $fila))
    && na_fila($snf_out, $cha_est3) === null && na_fila($snf_out, $cha_sem) !== null);
verifica("fila que nao montou nao vira lista vazia",
    $tem_snf && chamadas_sem_nada_a_fechar('2026-09-01', '2027-01-01', null) === null);
// consulta que nao roda devolve null: a sombra de produtotipos sem a coluna do nome
executa_sql("CREATE TEMPORARY TABLE produtotipos (prodt_id smallint(2) unsigned NOT NULL) ENGINE=InnoDB");
$snf_sem_bd = $tem_snf ? chamadas_sem_nada_a_fechar('2026-09-01', '2027-01-01', array()) : 'sem a funcao';
executa_sql("DROP TEMPORARY TABLE produtotipos");
verifica("consulta que nao roda devolve null, e nao lista vazia", $snf_sem_bd === null, var_export($snf_sem_bd, true));

// PENDENTE de verdade: uma chamada nova, com estoque e sem lancamento.
$cha_pend = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1,'2026-10-24 23:59:59','2026-10-01 00:00:00','2026-10-20 23:59:59',0.00, NOW() - INTERVAL 5 DAY)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_pend . "," . (int)$prod_est_id . ",1)");
executa_sql("INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes, est_prod_qtde_depois)
    VALUES (" . (int)$cha_pend . "," . (int)$prod_est_id . ",5,20)");

$f = na_fila(chamadas_a_fechar('2026-09-01','2027-01-01'), $cha_pend);
verifica("chamada com estoque e sem lancamento entra como PENDENTE, com o valor a lancar",
    $f !== null && $f['fechada'] === false && round($f['estoque']['falta'],2) == 120.00
                && round($f['estoque']['lancado'],2) == 0.00,
    var_export($f, true));

// O PRAZO CONTABIL e o que autoriza congelar: antes dele os insumos ainda mudam.
verifica("a fila diz se a chamada ja e congelavel",
    $f !== null && $f['congelavel'] === true, var_export($f['congelavel'], true));

$cha_cedo = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1,'2026-12-05 23:59:59','2026-12-01 00:00:00','2026-12-03 23:59:59',0.00, NOW() + INTERVAL 30 DAY)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_cedo . "," . (int)$prod_est_id . ",1)");
executa_sql("INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes, est_prod_qtde_depois)
    VALUES (" . (int)$cha_cedo . "," . (int)$prod_est_id . ",1,9)");

$fc = na_fila(chamadas_a_fechar('2026-09-01','2027-01-01'), $cha_cedo);
verifica("chamada com prazo contabil no futuro aparece, mas NAO congelavel",
    $fc !== null && $fc['congelavel'] === false && $fc['fechada'] === false,
    var_export($fc, true));

// Depois de fechar, a mesma chamada muda de estado na fila — e o valor pendente zera.
lanca_estoque_da_chamada($cha_pend);
$f2 = na_fila(chamadas_a_fechar('2026-09-01','2027-01-01'), $cha_pend);
verifica("fechar muda o estado na fila e zera o pendente",
    $f2 !== null && $f2['fechada'] === true && abs($f2['estoque']['falta']) < 0.005
                 && round($f2['estoque']['lancado'],2) == 120.00,
    var_export($f2, true));

// A janela vazia tem de ser uma que a base NAO alcance: 2019 tem chamadas reais na copia
// de producao, e a primeira tentativa deste teste passou a mao numa delas.
verifica("periodo sem chamada devolve lista vazia, e nao null",
    is_array($vz = chamadas_a_fechar('2035-01-01','2035-02-01')) && count($vz) === 0,
    var_export($vz, true));

// CONTRATO da familia.
executa_sql("CREATE TEMPORARY TABLE estoque (
    est_cha mediumint(6) unsigned NOT NULL, est_prod mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_f = (executa_sql("SELECT est_prod_qtde_antes FROM estoque") === false);
$f_sem_bd = chamadas_a_fechar('2026-09-01','2027-01-01');
executa_sql("DROP TEMPORARY TABLE estoque");

verifica("a sombra faz o servidor recusar a fila", $sombra_f);
verifica("fila de consulta recusada e null, e nao 'nada a fechar'",
    $f_sem_bd === null, var_export($f_sem_bd, true));


// ---------------------------------------------------------------------------
// O BALANÇO DA CHAMADA TEM SUÍTE PRÓPRIA: scripts/test-balanco.sh.
//
// Ele subiu para produção antes deste módulo — só lê o que Entregas já registra, e
// não depende de tabela nova. As 41 asserções que ficavam aqui foram junto com o
// código, para balanco.inc.php e sua suíte. Mantê-las nos dois lugares faria uma
// mudança no balanço quebrar duas suítes, e quem mexesse perderia tempo procurando
// por que a do financeiro reclamava de algo que não é dela.
//
// O que ESTA suíte ainda prova sobre ele é o encanamento, logo abaixo: que carregar
// financeiro.inc.php basta para as funções do balanço existirem.
// ---------------------------------------------------------------------------
echo "\nbalanco: o encanamento entre os dois modulos\n";

verifica("carregar o financeiro traz junto as funcoes do balanco",
    function_exists('balanco_da_chamada')
 && function_exists('detalhe_do_nucleo_na_chamada')
 && function_exists('abas_entregas'),
    'balanco_da_chamada=' . var_export(function_exists('balanco_da_chamada'), true)
    . ' detalhe=' . var_export(function_exists('detalhe_do_nucleo_na_chamada'), true)
    . ' abas=' . var_export(function_exists('abas_entregas'), true));

// A REDECLARACAO NAO SE TESTA AQUI, e a tentativa anterior era uma tautologia que nao
// media nada. Os dois arquivos definem funcoes; menu.inc.php carrega o financeiro em
// toda pagina e as telas de Entregas carregam o balanco por conta propria. Sem o
// require_once as duas vias juntas derrubam a pagina — foi o estado em que o rebase
// deixou a branch por alguns minutos, e quem pegou foi o smoke, em 9 paginas de uma
// vez. E ele quem cobre isso, porque so uma pagina de verdade exercita as duas vias.


// O RATEIO ABERTO SAI NA MESMA ORDEM da lista de despesas: as duas telas se conferem uma
// contra a outra, e ordens diferentes fariam procurar linha a linha. A clausula mora numa
// funcao so, senao as duas copias divergiriam na primeira area nova.
$rat_ord = rateios_do_nucleo($nuc_pop, '2026-04-01', '2026-05-01');
$ordem_cats2 = array_keys(categorias_de_despesa_da_rede());
$pos2 = array();
foreach ((array)$rat_ord as $l) $pos2[] = array_search($l['categoria'], $ordem_cats2, true);
$ok_ord = true;
for ($k = 1; $k < count($pos2); $k++) if ($pos2[$k] < $pos2[$k-1]) $ok_ord = false;

verifica("o rateio aberto vem agrupado por area, na mesma ordem das despesas",
    $ok_ord, json_encode(array_map(function ($l) { return $l['categoria']; }, (array)$rat_ord)));

$dentro2 = true;
for ($k = 1; $k < count($rat_ord); $k++)
    if ($rat_ord[$k]['categoria'] === $rat_ord[$k-1]['categoria']
        && strcasecmp($rat_ord[$k]['historico'], $rat_ord[$k-1]['historico']) < 0) $dentro2 = false;

verifica("e dentro da area, pela descricao da despesa",
    $dentro2, json_encode(array_map(function ($l) {
        return $l['categoria'] . '/' . $l['historico']; }, (array)$rat_ord)));

// O TOTAL DA DESPESA VEM JUNTO DO RATEIO. So o pedaco nao deixa julgar nada: "82,00 de
// hospedagem" nao diz se e a conta toda ou um oitavo dela, e e a fatia que faz a conversa
// ser outra. O total sai da perna de custo, mesmo lugar de onde despesas_da_rede() le.
$rat_tot = rateios_do_nucleo($nuc_pop, '2026-04-01', '2026-05-01');
$com_total = null;
foreach ((array)$rat_tot as $l) if ($l['total'] !== null && $l['total'] > 0) { $com_total = $l; break; }

verifica("o rateio traz o total da despesa, e nao so a fatia",
    $com_total !== null && $com_total['total'] >= $com_total['valor'],
    json_encode($com_total));

// O total tem de ser o MESMO que a lista de despesas mostra — dois caminhos para o mesmo
// numero divergiriam no primeiro ajuste.
$da_lista = null;
foreach ((array)despesas_da_rede('2026-04-01','2026-05-01') as $x)
    if ($com_total !== null && $x['tra_id'] === $com_total['tra_id']) $da_lista = $x;
verifica("e esse total bate com o da lista de despesas da Rede",
    $da_lista !== null && round($da_lista['valor'],2) == round($com_total['total'],2),
    "rateio=" . ($com_total===null?'?':$com_total['total']) . " lista=" . ($da_lista===null?'?':$da_lista['valor']));


// ---------------------------------------------------------------------------
echo "\nposicao da Rede: onde o dinheiro esta, e o que esta pendurado\n";
// ---------------------------------------------------------------------------

$pos = posicao_da_rede();

verifica("a posicao vem com os dois blocos",
    is_array($pos) && isset($pos['caixa']) && isset($pos['pendurado']),
    var_export(is_array($pos) ? array_keys($pos) : $pos, true));

// O SINAL VIRA PALAVRA: conta que SEGURA dinheiro tem saldo negativo no razao, e sai
// daqui positiva. Sem isso a tela mostraria o contrario do que se fala.
$saldo_cru = saldo_da_conta($con_a);
$na_lista  = null;
foreach ($pos['caixa']['contas'] as $c) if ((int)$c['con_id'] === (int)$con_a) $na_lista = $c;
verifica("conta de dinheiro entra no caixa com o sinal invertido",
    $na_lista !== null && round($na_lista['em_caixa'],2) == round(-$saldo_cru,2),
    "saldo cru=" . var_export($saldo_cru,true) . " em_caixa=" . var_export($na_lista===null?null:$na_lista['em_caixa'],true));

// A CONTA DE RESULTADO FICA FORA DO CAIXA — e o ponto inteiro da separacao. Ela e do tipo
// 'rede' como as outras, mas nao guarda dinheiro: soma-la misturaria "quanto temos" com
// "como estamos".
$principal_pos = conta_da_rede();
$no_caixa = false;
foreach ($pos['caixa']['contas'] as $c) if ((int)$c['con_id'] === (int)$principal_pos) $no_caixa = true;
verifica("a conta de resultado NAO entra no caixa, e sai em campo proprio",
    !$no_caixa && isset($pos['resultado']),
    json_encode(array_map(function($c){ return $c['con_id']; }, $pos['caixa']['contas'])));

// O total e a soma das contas mais o que esta com os nucleos — dinheiro da Rede que so
// esta na mao de outra pessoa.
verifica("o total do caixa soma as contas e o que esta com os nucleos",
    round($pos['caixa']['total'],2)
    == round($pos['caixa']['em_contas'] + $pos['caixa']['nucleos'], 2),
    json_encode($pos['caixa']));

// POR NUCLEO (05/12/2026): o Caixa da Rede abre "com os nucleos" e "cestantes devem" em sublinhas, uma
// por nucleo. As sublinhas tem de fechar com o total da linha, e cada uma tem de bater com a conta feita
// por outro caminho — direto no banco, agrupando as contas do caixa pelo nucleo da conta e as dos
// cestantes que devem pelo nucleo do cadastro. Dois caminhos que concordam sao o que segura a quebra.
$pn_caixa = isset($pos['caixa']['por_nucleo']) ? $pos['caixa']['por_nucleo'] : null;
$pn_devem = isset($pos['pendurado']['devem_por_nucleo']) ? $pos['pendurado']['devem_por_nucleo'] : null;
$soma_lista = function ($l, $k) { $s = 0.0; foreach ((array)$l as $x) $s = round($s + $x[$k], 2); return $s; };
$nomes_em_ordem = function ($l) { $n = array_map(function ($x) { return $x['nome']; }, (array)$l); $o = $n; usort($o, 'strcasecmp'); return $n === $o; };
verifica("o caixa por nucleo fecha com 'com os nucleos'",
    is_array($pn_caixa) && $soma_lista($pn_caixa, 'valor') == round($pos['caixa']['nucleos'], 2),
    var_export($pn_caixa === null ? null : $soma_lista($pn_caixa, 'valor'), true) . ' x ' . $pos['caixa']['nucleos']);
verifica("o que cestantes devem, por nucleo, fecha com o total e com o numero de pessoas",
    is_array($pn_devem) && $soma_lista($pn_devem, 'valor') == round($pos['pendurado']['cestantes_devem'], 2)
    && (int)$soma_lista($pn_devem, 'quantos') === (int)$pos['pendurado']['cestantes_quantos'],
    json_encode($pn_devem));
$direto_caixa = array();
foreach (todas_as_linhas("SELECT c.con_nuc n, -SUM(IFNULL((SELECT SUM(l.lan_valor) FROM lancamentos l WHERE l.lan_con = c.con_id),0)) v
                          FROM contas c WHERE c.con_tipo = 'nucleo' AND c.con_archive = 0 GROUP BY c.con_nuc") as $x)
    $direto_caixa[(int)$x['n']] = round((float)$x['v'], 2);
$da_funcao_caixa = array(); foreach ((array)$pn_caixa as $x) $da_funcao_caixa[(int)$x['nuc_id']] = round($x['valor'], 2);
ksort($direto_caixa); ksort($da_funcao_caixa);
verifica("cada nucleo do caixa bate com o saldo da conta dele, lido direto",
    is_array($pn_caixa) && $da_funcao_caixa == $direto_caixa, json_encode(array($da_funcao_caixa, $direto_caixa)));
// O SALDO DE CADA CESTANTE É O DA TELA SALDO (12/12/2026): o razão da conta MAIS o débito ainda não congelado das
// chamadas que não fecharam. Lido direto: o razão de cada conta de cestante não arquivada, mais debitos_por_congelar();
// quem só tem entrega por congelar (ainda sem conta) entra pelo núcleo do cadastro; conta arquivada fica fora.
$dc_pos = function_exists('debitos_por_congelar') ? debitos_por_congelar() : null;
$nuc_de = array();
foreach (todas_as_linhas("SELECT usr_id, IFNULL(usr_nuc, 0) n FROM usuarios") as $x) $nuc_de[(int)$x['usr_id']] = (int)$x['n'];
$tem_direto = array(); $arquivada_direto = array();
foreach (todas_as_linhas("SELECT c.con_usr u, c.con_archive a,
                            IFNULL((SELECT SUM(l.lan_valor) FROM lancamentos l WHERE l.lan_con = c.con_id),0) s
                          FROM contas c WHERE c.con_tipo = 'cestante'") as $x)
{
    $u_d = (int)$x['u'];
    if ((int)$x['a'] === 1) { $arquivada_direto[$u_d] = true; continue; }
    $tem_direto[$u_d] = array(isset($nuc_de[$u_d]) ? $nuc_de[$u_d] : 0,
                              round(-(float)$x['s'] + (is_array($dc_pos) && isset($dc_pos[$u_d]) ? $dc_pos[$u_d] : 0.0), 2));
}
foreach ((array)$dc_pos as $u_d => $v_d)
    if (!isset($tem_direto[$u_d]) && !isset($arquivada_direto[$u_d]))
        $tem_direto[$u_d] = array(isset($nuc_de[$u_d]) ? $nuc_de[$u_d] : 0, round($v_d, 2));
$direto_devem = array(); $direto_cred = array();
foreach ($tem_direto as $x)
{
    if ($x[1] > 0.005)
    {
        if (!isset($direto_devem[$x[0]])) $direto_devem[$x[0]] = array(0.0, 0);
        $direto_devem[$x[0]] = array(round($direto_devem[$x[0]][0] + $x[1], 2), $direto_devem[$x[0]][1] + 1);
    }
    else if ($x[1] < -0.005)
    {
        if (!isset($direto_cred[$x[0]])) $direto_cred[$x[0]] = array(0.0, 0);
        $direto_cred[$x[0]] = array(round($direto_cred[$x[0]][0] - $x[1], 2), $direto_cred[$x[0]][1] + 1);
    }
}
$da_funcao_devem = array(); foreach ((array)$pn_devem as $x) $da_funcao_devem[(int)$x['nuc_id']] = array(round($x['valor'], 2), (int)$x['quantos']);
ksort($direto_devem); ksort($da_funcao_devem);
verifica("cada nucleo de 'cestantes devem' bate com o saldo do Saldo de cada devedor (razao + por congelar), lido direto",
    is_array($pn_devem) && is_array($dc_pos) && $da_funcao_devem == $direto_devem, json_encode(array($da_funcao_devem, $direto_devem)));
// "cestantes com credito" tambem abre por nucleo: o credito e o saldo do Saldo, quando positivo.
$pn_cred = isset($pos['pendurado']['credito_por_nucleo']) ? $pos['pendurado']['credito_por_nucleo'] : null;
verifica("o credito dos cestantes, por nucleo, fecha com o total e com o numero de pessoas",
    is_array($pn_cred) && $soma_lista($pn_cred, 'valor') == round($pos['pendurado']['cestantes_credito'], 2)
    && (int)$soma_lista($pn_cred, 'quantos') === (int)$pos['pendurado']['credito_quantos'] && $nomes_em_ordem($pn_cred),
    json_encode($pn_cred));
$da_funcao_cred = array(); foreach ((array)$pn_cred as $x) $da_funcao_cred[(int)$x['nuc_id']] = array(round($x['valor'], 2), (int)$x['quantos']);
ksort($direto_cred); ksort($da_funcao_cred);
verifica("cada nucleo de 'cestantes com credito' bate com o saldo do Saldo de cada credor, lido direto",
    is_array($pn_cred) && is_array($dc_pos) && $da_funcao_cred == $direto_cred, json_encode(array($da_funcao_cred, $direto_cred)));
verifica("as duas listas vem em ordem de nome, e todo nucleo tem nome",
    is_array($pn_caixa) && is_array($pn_devem) && $nomes_em_ordem($pn_caixa) && $nomes_em_ordem($pn_devem)
    && !in_array('', array_map(function ($x) { return trim((string)$x['nome']); }, array_merge($pn_caixa, $pn_devem)), true));

// DEVEDOR E CREDOR CONTADOS SEPARADAMENTE: a soma liquida esconderia que ha gente devendo
// enquanto outra tem credito, e sao duas conversas.
verifica("cestante que deve e cestante com credito nao se anulam",
    $pos['pendurado']['cestantes_devem'] >= 0
 && $pos['pendurado']['cestantes_credito'] >= 0
 && $pos['pendurado']['cestantes_quantos'] >= 0,
    json_encode($pos['pendurado']));

// O a pagar aos produtores NAO sai do razao — e derivado. Tem de bater com a tela que ja
// mostra isso, senao sao dois caminhos para o mesmo numero.
$prod_pos = posicao_dos_produtores(DATA_CORTE_FINANCEIRO, '2200-01-01 00:00:00', true);   // o acumulado conta a abertura
$soma_prod = 0.0;
foreach ((array)$prod_pos as $x) if ($x['saldo'] > 0.005) $soma_prod = round($soma_prod + $x['saldo'], 2);
verifica("o a pagar aos produtores bate com posicao_dos_produtores()",
    round($pos['pendurado']['produtores_a_pagar'],2) == $soma_prod,
    "posicao=" . $pos['pendurado']['produtores_a_pagar'] . " direto=" . $soma_prod);

// POR PRODUTOR (05/12/2026): "a pagar a produtores" abre em sublinhas, uma por produtor a quem a Rede deve.
// Cada uma é o saldo dele em posicao_dos_produtores(), a soma é o total da linha, e são tantas quantas
// a contagem de produtores que a linha já mostra.
$pp = isset($pos['pendurado']['a_pagar_por_produtor']) ? $pos['pendurado']['a_pagar_por_produtor'] : null;
$direto_pp = array(); foreach ((array)$prod_pos as $x) if ($x['saldo'] > 0.005) $direto_pp[(int)$x['forn_id']] = round($x['saldo'], 2);
$da_funcao_pp = array(); foreach ((array)$pp as $x) $da_funcao_pp[(int)$x['forn_id']] = round($x['valor'], 2);
ksort($direto_pp); ksort($da_funcao_pp);
verifica("a pagar por produtor: cada um bate com o saldo dele, a soma com o total e a contagem com a da linha",
    is_array($pp) && $da_funcao_pp == $direto_pp && $soma_lista($pp, 'valor') == round($pos['pendurado']['produtores_a_pagar'], 2)
    && count($pp) === (int)$pos['pendurado']['produtores_quantos'] && $nomes_em_ordem($pp),
    json_encode(array($da_funcao_pp, $direto_pp)));

// PAGO ALÉM DO CONFIRMADO, POR PRODUTOR (05/12/2026): a linha abre como a do a pagar. Cada sublinha é o
// quanto a Rede pagou a mais a um produtor — o saldo negativo dele em posicao_dos_produtores(), sem o
// sinal, que a tela mostra o valor absoluto —, a soma é o total da linha e são tantas quantas a contagem.
// Os pagamentos a produtor dos testes de cima deixam pelo menos um pago a mais; lista vazia não prova nada.
$ap = isset($pos['pendurado']['adiantado_por_produtor']) ? $pos['pendurado']['adiantado_por_produtor'] : null;
$direto_ap = array(); foreach ((array)$prod_pos as $x) if ($x['saldo'] < -0.005) $direto_ap[(int)$x['forn_id']] = round(-$x['saldo'], 2);
$da_funcao_ap = array(); foreach ((array)$ap as $x) $da_funcao_ap[(int)$x['forn_id']] = round($x['valor'], 2);
ksort($direto_ap); ksort($da_funcao_ap);
verifica("pago a mais por produtor: cada um bate com o saldo dele sem o sinal, a soma com o total e a contagem com a da linha",
    is_array($ap) && count($ap) >= 1 && $da_funcao_ap == $direto_ap
    && $soma_lista($ap, 'valor') == round($pos['pendurado']['produtores_adiantado'], 2)
    && count($ap) === (int)$pos['pendurado']['adiantado_quantos'] && $nomes_em_ordem($ap),
    json_encode(array($da_funcao_ap, $direto_ap)));

// CONTRATO: consulta que nao roda e null, e nao um retrato de zeros — numa tela que
// resume dinheiro, zero e uma afirmacao.
executa_sql("CREATE TEMPORARY TABLE contas (con_id mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_pos = (executa_sql("SELECT con_tipo FROM contas") === false);
$pos_sem_bd = posicao_da_rede();
executa_sql("DROP TEMPORARY TABLE contas");

verifica("a sombra faz o servidor recusar a posicao", $sombra_pos);
verifica("posicao de consulta recusada e null, e nao um retrato zerado",
    $pos_sem_bd === null, var_export($pos_sem_bd, true));


// ---------------------------------------------------------------------------
echo "\nresultado da Rede: a operacao inteira se paga?\n";
// ---------------------------------------------------------------------------

$rr = resultado_da_rede(2026);

verifica("o ano vem com os doze meses",
    is_array($rr) && count($rr['meses']) === 12 && isset($rr['ano_total']),
    var_export(is_array($rr) ? count($rr['meses']) : $rr, true));

verifica("ano fora de faixa e recusado",
    resultado_da_rede(1500) === null && resultado_da_rede(3000) === null);

// A DATA DE CORTE MANDA, e aqui nao e detalhe: a receita sai de `pedidos`, que existe
// desde 2013, e o custo sai do razao, que comeca no corte. Sem a trava, todo mes anterior
// aparecia com receita cheia e custo zero — lucrativo por falta de dado, que e o pior
// tipo de numero numa tela de desempenho. Medido na base: o ano saltava de deficit para
// um superavit de cinco digitos so por incluir os meses que o razao nao alcanca.
$mes_do_corte = (int)substr(DATA_CORTE_FINANCEIRO, 5, 2);
$ano_do_corte = (int)substr(DATA_CORTE_FINANCEIRO, 0, 4);

verifica("mes anterior ao corte vem marcado, e mes de dentro nao",
    $rr['meses'][1]['antes_do_corte'] === ($ano_do_corte == 2026 && 1 < $mes_do_corte)
 && $rr['meses'][12]['antes_do_corte'] === false,
    "corte=" . DATA_CORTE_FINANCEIRO . " jan=" . var_export($rr['meses'][1]['antes_do_corte'],true));

// E ele NAO entra no total do ano: somar receita sem o custo dela daria um ano melhor do
// que foi.
$soma_pos_corte = 0.0;
foreach ($rr['meses'] as $x) if (!$x['antes_do_corte']) $soma_pos_corte = round($soma_pos_corte + $x['resultado'], 2);
verifica("o total do ano ignora os meses anteriores ao corte",
    round($rr['ano_total']['resultado'],2) == $soma_pos_corte,
    "ano=" . $rr['ano_total']['resultado'] . " soma pos-corte=" . $soma_pos_corte);

// Ano inteiro antes do corte: doze meses marcados, e nao um ano de zeros que se leria
// como "nao houve movimento".
$rr_velho = resultado_da_rede($ano_do_corte - 1);
$todos_marcados = true;
foreach ((array)$rr_velho['meses'] as $x) if (!$x['antes_do_corte']) $todos_marcados = false;
verifica("ano inteiro antes do corte vem com os doze meses marcados",
    is_array($rr_velho) && $todos_marcados && round($rr_velho['ano_total']['resultado'],2) == 0.00,
    var_export(is_array($rr_velho) ? $rr_velho['ano_total']['resultado'] : $rr_velho, true));

// A RECEITA E A MESMA do equilibrio do nucleo, sem o recorte de ped_nuc. Entao a de um
// nucleo qualquer tem de caber dentro da da Rede — nunca passar dela.
$rn = resultado_do_nucleo($nuc_pop, 2026, 5);
verifica("a receita de um nucleo cabe dentro da receita da Rede no mesmo mes",
    is_array($rn) && $rr['meses'][5]['associacao'] >= round($rn['receita']['associacao'],2) - 0.005
                  && $rr['meses'][5]['taxa']       >= round($rn['receita']['taxa'],2) - 0.005,
    "rede assoc=" . $rr['meses'][5]['associacao'] . " nucleo assoc=" . (is_array($rn)?$rn['receita']['associacao']:'?'));

// O RATEIO NAO ENTRA NO CUSTO: ele move custo da Rede para os nucleos no papel, e conta-lo
// somaria o mesmo gasto duas vezes. O custo e a despesa da Rede INTEIRA mais a dos nucleos.
foreach ($rr['meses'] as $m => $x)
{
    if (abs($x['custo']) < 0.005) continue;
    verifica("mes $m: custo = despesa dos nucleos + despesa da Rede, sem o rateio",
        round($x['custo'],2) == round($x['despesas_nucleos'] + $x['despesas_rede'], 2),
        json_encode($x));
    break;
}

// A SOBRA, com o fundo de reserva e as receitas da Rede, e a distancia entre este resultado e a
// soma dos resultados dos nucleos, e sai da algebra: nucleo = receita - fundo de reserva -
// propria - rateio; Rede = receita - propria - despesa da Rede. Sem reserva e sem receitas da
// Rede, a diferenca e exatamente despesa da Rede menos rateado, que e o que se confere abaixo.
foreach ($rr['meses'] as $m => $x)
{
    if (abs($x['despesas_rede']) < 0.005) continue;
    verifica("mes $m: a sobra e a despesa da Rede menos o que foi rateado",
        round($x['sobra'],2) == round($x['despesas_rede'] - $x['rateado'], 2),
        json_encode($x));
    break;
}

// O resultado fecha por construcao, e o ano soma os meses.
$soma_res = 0.0;
foreach ($rr['meses'] as $x) $soma_res = round($soma_res + $x['resultado'], 2);
verifica("o total do ano soma os doze meses",
    round($rr['ano_total']['resultado'],2) == $soma_res,
    "ano=" . $rr['ano_total']['resultado'] . " soma=" . $soma_res);

verifica("e cada mes fecha em receita menos custo",
    round($rr['meses'][5]['resultado'],2)
    == round($rr['meses'][5]['receita'] - $rr['meses'][5]['custo'], 2),
    json_encode($rr['meses'][5]));

// CONTRATO: consulta que nao roda e null, e nao um ano de zeros.
executa_sql("CREATE TEMPORARY TABLE rateios (rat_tra mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_rr = (executa_sql("SELECT rat_valor FROM rateios") === false);
$rr_sem_bd = resultado_da_rede(2026);
executa_sql("DROP TEMPORARY TABLE rateios");

verifica("a sombra faz o servidor recusar o resultado da Rede", $sombra_rr);
verifica("resultado de consulta recusada e null, e nao um ano zerado",
    $rr_sem_bd === null, var_export($rr_sem_bd, true));


// ---------------------------------------------------------------------------
echo "\nmaterializacao: o debito derivado vira lancamento\n";
// ---------------------------------------------------------------------------

// Chamada com prazo contabil VENCIDO, dentro da data de corte, com um associado (paga
// taxa) e um nao associado (paga o preco com margem e nao paga taxa).
$cha_mat = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1,'2026-06-20 23:59:59','2026-06-01 00:00:00','2026-06-15 23:59:59',0.05, NOW() - INTERVAL 2 DAY)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_mat . "," . (int)$prod_res_id . ",1)");

// associado: 10 x venda 10 = 100, mais 5% = 105
$ped_m1 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_mat . "," . (int)$usr_assoc . "," . (int)$nuc_res . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_m1 . "," . (int)$prod_res_id . ",10,10)");

// nao associado: 10 x venda_margem 13 = 130, sem taxa
$ped_m2 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_mat . "," . (int)$usr_nao . "," . (int)$nuc_res . ",1,'0')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_m2 . "," . (int)$prod_res_id . ",10,10)");

$prev = debitos_a_materializar($cha_mat);

function linha_mat($prev, $usr) {
    foreach ((array)$prev as $l) if ($l['usr_id'] === (int)$usr) return $l;
    return null;
}

verifica("a previa mostra o que vai ser gravado, sem gravar",
    is_array($prev) && count($prev) === 2
    && ($a = linha_mat($prev, $usr_assoc)) && round($a['valor'],2) == 105.00
    && ($b = linha_mat($prev, $usr_nao))   && round($b['valor'],2) == 130.00,
    is_array($prev) ? json_encode($prev) : var_export($prev, true));

verifica("a taxa e so do associado, como no debito derivado",
    ($a = linha_mat($prev, $usr_assoc)) && round($a['taxa'],2) == 5.00
 && ($b = linha_mat($prev, $usr_nao))   && round($b['taxa'],2) == 0.00);

verifica("e nada foi gravado ainda",
    valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_tipo='debito_entrega' AND tra_cha = " . (int)$cha_mat) == 0);

// ---- materializa ----
$m = materializa_debitos_da_chamada($cha_mat);
verifica("materializa os dois, somando 235",
    is_array($m) && $m['lancados'] === 2 && $m['pulados'] === 0 && round($m['valor'],2) == 235.00,
    var_export($m, true));

$con_assoc = conta_do_cestante($usr_assoc);
$con_rede_m = conta_da_rede();
$tra_m = valor_escalar("SELECT t.tra_id FROM transacoes t JOIN lancamentos l ON l.lan_tra=t.tra_id
    WHERE t.tra_tipo='debito_entrega' AND t.tra_cha = " . (int)$cha_mat . "
      AND l.lan_con = " . (int)$con_assoc);
$p = pernas_de($tra_m);
verifica("as pernas sao cestante -105 e Rede +105",
    round($p[$con_assoc],2) == -105.00 && round($p[$con_rede_m],2) == 105.00,
    json_encode($p));

verifica("e a chamada fica gravada na transacao, para o extrato dizer de onde veio",
    valor_escalar("SELECT tra_cha FROM transacoes WHERE tra_id = " . (int)$tra_m) == $cha_mat);

// O DÉBITO CONGELADO diz a mesma coisa que o derivado dizia: o tipo e a data da entrega.
// No banco ele guarda só "entrega"; o extrato monta o texto pela chamada.
$rot_esperado = 'entrega ' . valor_escalar("SELECT pt.prodt_nome FROM chamadas c JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt WHERE c.cha_id = " . (int)$cha_mat)
              . ' de ' . date('d/m', strtotime(valor_escalar("SELECT cha_dt_entrega FROM chamadas WHERE cha_id = " . (int)$cha_mat)));
$linha_mat = null;
foreach ((array)extrato_do_cestante($usr_assoc) as $l) if ($l['tra_id'] === (int)$tra_m) $linha_mat = $l;
verifica("o debito congelado aparece no extrato com o tipo e a data da entrega",
    $linha_mat !== null && $linha_mat['historico'] === $rot_esperado,
    var_export(array($linha_mat ? $linha_mat['historico'] : null, $rot_esperado), true));

// E NÃO SE EDITA: é a entrega já conferida e congelada, sem descrição nem comprovante
// próprios. A tela esconde o lápis, e a função recusa — o POST chega igual sem lápis.
verifica("o extrato marca o debito congelado como nao editavel, e o pagamento como editavel",
    $linha_mat !== null && $linha_mat['editavel'] === false
 && descricao_se_edita('pagamento') === true && descricao_se_edita('debito_entrega') === false,
    var_export($linha_mat ? $linha_mat['editavel'] ?? 'sem campo' : null, true));
$editou = edita_descricao_transacao($tra_m, 'entrega com troca de produto', 'http://x.example/c.pdf');
verifica("editar a descricao do debito congelado e recusado, e nada muda no banco",
    $editou === false
 && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_m) === 'entrega'
 && valor_escalar("SELECT IFNULL(tra_comprovante, '') FROM transacoes WHERE tra_id = " . (int)$tra_m) === ''
 && valor_escalar("SELECT tra_dt_alteracao FROM transacoes WHERE tra_id = " . (int)$tra_m) === null,
    var_export($editou, true));

// A MESMA CONTA das duas maneiras: o valor materializado tem de bater com o que o debito
// derivado dizia. Se as duas regras divergirem, e aqui que aparece.
verifica("o valor materializado bate com o que o debito derivado calculava",
    ($a = linha_mat($prev, $usr_assoc)) && round($a['valor'],2) == 105.00
    && round(-$p[$con_assoc],2) == round($a['valor'],2));

// ---- idempotencia ----
$m2 = materializa_debitos_da_chamada($cha_mat);
verifica("rodar de novo nao dobra divida de ninguem",
    is_array($m2) && $m2['lancados'] === 0 && $m2['pulados'] === 2,
    var_export($m2, true));

verifica("e o saldo do cestante nao mudou",
    round(saldo_da_conta($con_assoc), 2) == -105.00,
    var_export(saldo_da_conta($con_assoc), true));

// A entrega ja lancada SAI da lista de derivados, senao o cestante veria a mesma entrega
// duas vezes e o saldo dobraria a divida.
$ext_m = extrato_do_cestante($usr_assoc);
$quantas_dessa_cha = 0;
foreach ((array)$ext_m as $l) if ((int)$l['cha'] === (int)$cha_mat) $quantas_dessa_cha++;
verifica("a entrega ja lancada aparece UMA vez no extrato, e nao duas",
    $quantas_dessa_cha === 1, "aparicoes = $quantas_dessa_cha");

// ---- o que e recusado ----
$cha_cedo_m = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1,'2026-06-27 23:59:59','2026-06-01 00:00:00','2026-06-22 23:59:59',0.05, NOW() + INTERVAL 10 DAY)");
verifica("chamada com prazo contabil no futuro NAO materializa",
    materializa_debitos_da_chamada($cha_cedo_m) === null);

$cha_sem_prazo = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-06-28 23:59:59','2026-06-01 00:00:00','2026-06-24 23:59:59',0.05)");
verifica("chamada SEM prazo contabil nao materializa — nao ha o que congelar",
    materializa_debitos_da_chamada($cha_sem_prazo) === null);

// Antes da data de corte a contabilidade nao comecou: materializar ali criaria divida que
// a Rede ja considera resolvida.
$cha_velha_m = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1,'2013-06-20 23:59:59','2013-06-01 00:00:00','2013-06-15 23:59:59',0.05,'2013-07-01 00:00:00')");
verifica("chamada anterior a data de corte nao materializa",
    materializa_debitos_da_chamada($cha_velha_m) === null);

verifica("chamada que nao existe devolve null",
    materializa_debitos_da_chamada(99999999) === null
 && debitos_a_materializar(99999999) === null);

// CONTRATO da familia.
executa_sql("CREATE TEMPORARY TABLE pedidoprodutos (
    pedprod_ped int(10) unsigned NOT NULL, pedprod_prod mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_m = (executa_sql("SELECT pedprod_entregue FROM pedidoprodutos") === false);
$m_sem_bd = debitos_a_materializar($cha_mat);
executa_sql("DROP TEMPORARY TABLE pedidoprodutos");

verifica("a sombra faz o servidor recusar a previa", $sombra_m);
verifica("previa de consulta recusada e null, e nao 'nada a materializar'",
    $m_sem_bd === null, var_export($m_sem_bd, true));

// A fila olha os DOIS lados. A chamada da materializacao nao guarda estoque nenhum, e
// mesmo assim precisa aparecer — o que ela tem a fechar sao os debitos.
$fila_m = chamadas_a_fechar('2026-06-01', '2026-07-01');
$fm = na_fila($fila_m, $cha_mat);

verifica("chamada sem estoque mas com debitos entra na fila",
    $fm !== null && $fm['debitos']['ja_lancados'] === 2 && $fm['debitos']['a_lancar'] === 0,
    var_export($fm, true));

verifica("e aparece como fechada, porque nao sobra nada dos dois lados",
    $fm !== null && $fm['fechada'] === true && abs($fm['estoque']['falta']) < 0.005);

// Chamada nova, com entrega e sem materializar: pendente pelo lado do debito.
$cha_fm = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1,'2026-06-21 23:59:59','2026-06-01 00:00:00','2026-06-16 23:59:59',0.00, NOW() - INTERVAL 1 DAY)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_fm . "," . (int)$prod_res_id . ",1)");
$ped_fm = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_fm . "," . (int)$usr_assoc . "," . (int)$nuc_res . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_fm . "," . (int)$prod_res_id . ",7,7)");

$fp = na_fila(chamadas_a_fechar('2026-06-01','2026-07-01'), $cha_fm);
verifica("chamada com debito por congelar entra como PENDENTE, com quantos e quanto",
    $fp !== null && $fp['fechada'] === false && $fp['debitos']['a_lancar'] === 1
                 && round($fp['debitos']['valor'],2) == 70.00,
    var_export($fp, true));



echo "\najuste: a correcao que nao e receita nem despesa\n";
// ---------------------------------------------------------------------------

// A PALAVRA VIRA SINAL AQUI, e nao na tela: tres telas lancam ajuste, e cada uma com a
// sua conta de cabeca fariam a primeira correcao divergir entre elas.
//
// No razao, conta que SEGURA dinheiro tem saldo negativo, e quem DEVE tambem. Entao
// "entrou dinheiro" e "deve mais" andam para o mesmo lado: para baixo.
verifica("dinheiro que entra no caixa baixa o saldo da conta",
    delta_do_ajuste('nucleo', 'entrou', 120.00) == -120.00,
    var_export(delta_do_ajuste('nucleo', 'entrou', 120.00), true));
verifica("dinheiro que sai do caixa sobe o saldo da conta",
    delta_do_ajuste('rede', 'saiu', 120.00) == 120.00,
    var_export(delta_do_ajuste('rede', 'saiu', 120.00), true));
verifica("cestante que passa a dever mais fica com o saldo mais negativo",
    delta_do_ajuste('cestante', 'deve_mais', 50.00) == -50.00,
    var_export(delta_do_ajuste('cestante', 'deve_mais', 50.00), true));
verifica("cestante que deve menos fica com o saldo menos negativo",
    delta_do_ajuste('cestante', 'deve_menos', 50.00) == 50.00,
    var_export(delta_do_ajuste('cestante', 'deve_menos', 50.00), true));
verifica("sentido que a tela nao oferece nao vira lancamento",
    delta_do_ajuste('nucleo', 'qualquer', 10.00) === null
    && delta_do_ajuste('cestante', 'entrou', 10.00) === null);
verifica("valor zero nao e ajuste",
    delta_do_ajuste('nucleo', 'entrou', 0) === null);

// Nucleo proprio: os testes abaixo perguntam pelo resultado e pelo fluxo do mes, e num
// nucleo ja usado por outro teste a resposta viria misturada.
$nuc_aj = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive)
    VALUES ('nucajuste', 'Nucleo do ajuste', 0)");
$con_aj = cria_conta('nucleo', array('con_nuc' => $nuc_aj, 'con_nome' => 'Caixa do ajuste'));

$tra_aj = lanca_ajuste($con_aj, '2026-09-20 10:00:00', -120.00, 'deposito que ninguem registrou');

verifica("o ajuste grava e move o saldo da conta",
    $tra_aj !== null && round(saldo_da_conta($con_aj), 2) == -120.00,
    "tra=" . var_export($tra_aj, true) . " saldo=" . var_export(saldo_da_conta($con_aj), true));

verifica("a outra perna do ajuste e a conta de Sistema",
    is_array(pernas_de($tra_aj)) && count(pernas_de($tra_aj)) === 2
    && in_array(conta_de_contrapartida(), array_keys(pernas_de($tra_aj))),
    json_encode(pernas_de($tra_aj)));

verifica("o ajuste se grava com tipo proprio",
    valor_escalar("SELECT tra_tipo FROM transacoes WHERE tra_id = " . (int)$tra_aj) === 'ajuste');

verifica("o motivo vira o historico da transacao",
    valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_aj)
        === 'deposito que ninguem registrou');

// AJUSTE SEM MOTIVO E BURACO NA HISTORIA: o numero muda e ninguem sabe por que.
$tras_antes_aj = valor_escalar("SELECT COUNT(*) FROM transacoes");
verifica("ajuste sem motivo e recusado, e nada e gravado",
    lanca_ajuste($con_aj, '2026-09-20 10:00:00', -10.00, '   ') === null
    && valor_escalar("SELECT COUNT(*) FROM transacoes") == $tras_antes_aj);

verifica("ajuste de valor zero e recusado",
    lanca_ajuste($con_aj, '2026-09-20 10:00:00', 0.0, 'motivo') === null);

verifica("ajuste com data no futuro e recusado",
    lanca_ajuste($con_aj, date('Y-m-d H:i:s', time() + 86400), -10.00, 'motivo') === null);

// Antes do corte mora a abertura, que tem funcao propria: se o ajuste tambem pudesse
// cair ali, a mesma correcao teria dois nomes e o extrato perderia a linha do tempo.
// a data sai da CONSTANTE, e nao escrita a mao: a suite roda com o corte deslocado para
// 2014, e uma data fixa aqui testaria o corte de producao, que nao e o que esta valendo
verifica("ajuste antes da data de corte e recusado",
    lanca_ajuste($con_aj, date('Y-m-d H:i:s', strtotime(DATA_CORTE_FINANCEIRO) - 86400),
                 -10.00, 'motivo') === null);

verifica("ajuste em conta que nao existe e recusado",
    lanca_ajuste(99999999, '2026-09-20 10:00:00', -10.00, 'motivo') === null);

// O AJUSTE CORRIGE SALDO E NAO INVENTA RECEITA: o Equilibrio soma so 'despesa' e
// 'receita'. Se alguem um dia incluir 'ajuste' ali, o resultado do nucleo passa a contar
// dinheiro que ninguem gerou — e este teste cai.
$res_aj = resultado_do_nucleo($nuc_aj, 2026, 9);
verifica("o ajuste nao entra no resultado do nucleo, nem como receita nem como custo",
    is_array($res_aj) && round($res_aj['receita']['outras'], 2) == 0.00
    && round($res_aj['custo']['total_proprias'], 2) == 0.00,
    json_encode(is_array($res_aj) ? array($res_aj['receita'], $res_aj['custo']) : $res_aj));

// MAS APARECE NO FLUXO, em bloco proprio: o saldo do caixa mudou, e relatorio de dinheiro
// que engole a linha que explica a mudanca e a mentira que este modulo existe para nao
// contar.
$fx_aj = fluxo_de_caixa_mensal($nuc_aj, 2026);
verifica("o ajuste aparece no fluxo de caixa, fora das linhas fixas",
    is_array($fx_aj) && ($l = linha_do_fluxo($fx_aj, 'ajuste')) !== null
    && $l['bloco'] === 'outros' && round($l['meses'][9], 2) == 120.00,
    json_encode(is_array($fx_aj) ? linha_do_fluxo($fx_aj, 'ajuste') : $fx_aj));

echo "\nquem pode lancar ajuste\n";
// ---------------------------------------------------------------------------

// A sessao volta ao que era no fim deste bloco: o ultimo teste da suite grava DE VERDADE
// e exige sessao sem usuario de fixture, como o comentario dele explica.
$papeis_pa = array();
foreach (array(PAP_RESP_FINANCAS, PAP_ADM, PAP_RESP_NUCLEO, PAP_RESP_ENTREGA, PAP_BETA_TESTER, PAP_RESP_FINANCAS_NUCLEO) as $p)
    $papeis_pa[$p] = isset($_SESSION[$p]) ? $_SESSION[$p] : null;
$sessao_pa = array('usr.id'  => isset($_SESSION['usr.id'])  ? $_SESSION['usr.id']  : null,
                   'usr.nuc' => isset($_SESSION['usr.nuc']) ? $_SESSION['usr.nuc'] : null);

$nuc_pa = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive)
    VALUES ('nucajuste2', 'Nucleo do ajuste 2', 0)");
$con_pa = cria_conta('nucleo', array('con_nuc' => $nuc_pa, 'con_nome' => 'Caixa do ajuste 2'));
$usr_pa = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Cestante do ajuste','cestaj','cestaj@teste.local','x','0'," . (int)$nuc_aj . ")");
$con_cest_pa = conta_do_cestante($usr_pa, true);

sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_aj);
verifica("Financas ajusta qualquer conta",
    pode_lancar_ajuste($con_aj) && pode_lancar_ajuste($con_pa) && pode_lancar_ajuste($con_cest_pa));

sessao_de_teste(array(PAP_BETA_TESTER, PAP_ADM), $nuc_aj);
verifica("Administrador ajusta qualquer conta", pode_lancar_ajuste($con_pa));

// O AJUSTE NO NUCLEO e do papel Responsavel Financas do Nucleo, e sem Beta Tester.
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_aj);
verifica("responsavel financas do nucleo ajusta o proprio caixa", pode_lancar_ajuste($con_aj));
verifica("e os cestantes do proprio nucleo", pode_lancar_ajuste($con_cest_pa));
verifica("mas nao o caixa de outro nucleo", !pode_lancar_ajuste($con_pa));
// a conta da Rede e de quem cuida do dinheiro da Rede: o nucleo enxerga o proprio caixa
verifica("nem as contas da Rede", !pode_lancar_ajuste(conta_da_rede()));
// nem o cestante de outro núcleo: quem recusa é a regra de gravação, e não só a tela
$usr_outro_aj   = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Cestante de outro nucleo','cestout','cestout@teste.local','x','0'," . (int)$nuc_pa . ")");
$con_cest_outro = conta_do_cestante($usr_outro_aj, true);
verifica("nem o cestante de outro nucleo", $con_cest_outro && !pode_lancar_ajuste($con_cest_outro),
    var_export($con_cest_outro, true));

// Responsavel por Nucleo, mesmo com Beta Tester, nao ajusta mais nada.
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_NUCLEO), $nuc_aj);
verifica("responsavel de nucleo com beta nao ajusta caixa nem cestante",
    !pode_lancar_ajuste($con_aj) && !pode_lancar_ajuste($con_cest_pa));

// RESPONSAVEL ENTREGA corrige a entrega de qualquer nucleo, mas ajuste nao e entrega: o
// ajuste fica com quem concilia o dinheiro e com quem cuida das financas do proprio nucleo.
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_ENTREGA), $nuc_aj);
verifica("responsavel de entrega nao ajusta caixa, cestante nem conta da Rede",
    !pode_lancar_ajuste($con_aj) && !pode_lancar_ajuste($con_pa)
    && !pode_lancar_ajuste($con_cest_pa) && !pode_lancar_ajuste(conta_da_rede()));

// Desde 05/12/2026 Finanças ajusta sem Beta Tester; sem papel nenhum, ninguém ajusta.
sessao_de_teste(array(PAP_RESP_FINANCAS), $nuc_aj);
verifica("financas ajusta, sem Beta Tester", pode_lancar_ajuste($con_aj) === true);
sessao_de_teste(array(), $nuc_aj);
verifica("sem papel nenhum ninguem ajusta", !pode_lancar_ajuste($con_aj));

sessao_de_teste(array(PAP_BETA_TESTER), $nuc_aj);
verifica("Beta Tester sozinho nao ajusta", !pode_lancar_ajuste($con_aj));

sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_aj);
verifica("conta que nao existe nao se ajusta", !pode_lancar_ajuste(99999999));

foreach ($papeis_pa as $p => $v) { if ($v === null) unset($_SESSION[$p]); else $_SESSION[$p] = $v; }
foreach ($sessao_pa as $k => $v)  { if ($v === null) unset($_SESSION[$k]); else $_SESSION[$k] = $v; }

echo "\na frase do saldo de abertura\n";
// ---------------------------------------------------------------------------

// Duas telas dizem "nao inclui o saldo de abertura, que ainda esta na planilha", e o
// comentario ao lado promete que a frase some sozinha quando a reconciliacao for
// lancada. Ela era incondicional; agora depende desta pergunta.
//
// A primeira asserção só vale enquanto a copia local nao tiver abertura nenhuma — depois
// do ensaio da carga ela tem, e a pergunta passa a ser sempre verdadeira.
$tinha_abertura = (int)valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_tipo = 'abertura'");
if ($tinha_abertura === 0)
    verifica("sem carga, a tela ainda avisa que falta o saldo de abertura",
        abertura_lancada() === false);

lanca_transacao('2026-08-31 23:59:00', 'abertura', $con_aj, conta_de_contrapartida(),
                10.00, 'saldo de abertura de teste');

verifica("depois da carga, o aviso deixa de valer",
    abertura_lancada() === true);

echo "\ncarga de abertura\n";
// ---------------------------------------------------------------------------

$nuc_ab = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive)
    VALUES ('nucabertura', 'Nucleo da abertura', 0)");
$con_ab = cria_conta('nucleo', array('con_nuc' => $nuc_ab, 'con_nome' => 'Caixa da abertura'));

$tra_ab = lanca_abertura_da_conta($con_ab, -321.45);

// A DATA E O TEXTO sao do modulo, e nao do script de uma passada: e por eles que a tela
// vai explicar o primeiro lancamento de cada conta, e e sobre eles que este teste afirma.
verifica("a abertura lanca com a data, o tipo e o historico do modulo",
    $tra_ab !== null && $tra_ab !== 'ja_tinha'
    && valor_escalar("SELECT tra_tipo FROM transacoes WHERE tra_id = " . (int)$tra_ab) === 'abertura'
    && valor_escalar("SELECT tra_dt FROM transacoes WHERE tra_id = " . (int)$tra_ab) === DT_ABERTURA_FINANCEIRO
    && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_ab) === HISTORICO_ABERTURA,
    var_export($tra_ab, true));

verifica("e o nucleo passa a segurar o dinheiro que a planilha disse",
    round(saldo_da_conta($con_ab), 2) == -321.45,
    var_export(saldo_da_conta($con_ab), true));

verifica("a outra perna da abertura e a conta de Sistema",
    in_array(conta_de_contrapartida(), array_keys(pernas_de($tra_ab))),
    json_encode(pernas_de($tra_ab)));

// RODAR DUAS VEZES NAO DUPLICA: a carga vai ser ensaiada, corrigida e repetida, e uma
// segunda passada dobrando saldo seria descoberta semanas depois, na conciliacao.
verifica("a segunda passada na mesma conta nao lanca nada",
    lanca_abertura_da_conta($con_ab, -321.45) === 'ja_tinha'
    && round(saldo_da_conta($con_ab), 2) == -321.45);

// Conta zerada nao recebe lancamento: linha de zero no extrato nao diz nada e ainda
// sugere que alguem conferiu aquele zero.
$nuc_ab0 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive)
    VALUES ('nucabertura0', 'Nucleo da abertura zero', 0)");
$con_ab0 = cria_conta('nucleo', array('con_nuc' => $nuc_ab0, 'con_nome' => 'Caixa zerado'));
verifica("abertura de valor zero nao vira lancamento",
    lanca_abertura_da_conta($con_ab0, 0.0) === null
    && round(saldo_da_conta($con_ab0), 2) == 0.00);

verifica("cestante com credito abre com saldo positivo",
    ($usr_abc = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
        VALUES ('Cestante com credito','credito','credito@teste.local','x','0'," . (int)$nuc_ab . ")"))
    && lanca_abertura_da_conta(conta_do_cestante($usr_abc, true), 27.35) !== null
    && round(saldo_da_conta(conta_do_cestante($usr_abc, true)), 2) == 27.35);

// CASAMENTO DE NOMES: as planilhas trazem nome curto, e o cadastro tem os dois.
$usr_cx1 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Fulano de Tal','Fulanão','fulano@teste.local','x','0'," . (int)$nuc_ab . ")");
$usr_cx2 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Outro Fulano Pereira','Outro','outro@teste.local','x','0'," . (int)$nuc_ab . ")");

verifica("casa pelo nome curto, sem acento e sem caixa",
    casa_cestante_por_nome($nuc_ab, 'fulanao') === (int)$usr_cx1,
    var_export(casa_cestante_por_nome($nuc_ab, 'fulanao'), true));
verifica("casa pelo comeco do nome completo quando o curto nao bate",
    casa_cestante_por_nome($nuc_ab, 'Outro Fulano') === (int)$usr_cx2,
    var_export(casa_cestante_por_nome($nuc_ab, 'Outro Fulano'), true));
verifica("nome de gente de outro nucleo nao casa",
    casa_cestante_por_nome($nuc_ab0, 'Fulanão') === null);
verifica("nome que nao existe nao casa",
    casa_cestante_por_nome($nuc_ab, 'Ninguem Com Esse Nome') === null);

// EMPATE NAO SE RESOLVE SOZINHO: cobrar a divida de uma pessoa de outra e o pior erro
// que esta carga pode cometer, e o script tem de parar e perguntar.
insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Fulano Segundo','Fulanão','fulano2@teste.local','x','0'," . (int)$nuc_ab . ")");
verifica("dois com o mesmo nome no mesmo nucleo nao casam com ninguem",
    casa_cestante_por_nome($nuc_ab, 'Fulanão') === null);

// PONTO FINAL E ESPACO DOBRADO NAO PODEM DERRUBAR O CASAMENTO. Numa das planilhas o
// cadastro "Beltrano B" aparece como "Beltrano B.", e em outra ha nome com dois espacos no
// meio. Sao diferencas de digitacao, e nao de pessoa.
$usr_cx3 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Beltrano Bastos Rocha','Beltrano B','beltrano@teste.local','x','0'," . (int)$nuc_ab0 . ")");
verifica("ponto final na planilha nao impede o casamento",
    casa_cestante_por_nome($nuc_ab0, 'Beltrano B.') === (int)$usr_cx3,
    var_export(casa_cestante_por_nome($nuc_ab0, 'Beltrano B.'), true));
verifica("espaco dobrado tambem nao",
    casa_cestante_por_nome($nuc_ab0, 'Beltrano  Bastos   Rocha') === (int)$usr_cx3,
    var_export(casa_cestante_por_nome($nuc_ab0, 'Beltrano  Bastos   Rocha'), true));

// arquivado nao e destino: quem saiu da Rede nao recebe saldo de abertura
$usr_arq = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Saiu da Rede','saiu','saiu@teste.local','x','1'," . (int)$nuc_ab0 . ")");
verifica("cestante arquivado nao casa",
    casa_cestante_por_nome($nuc_ab0, 'saiu') === null);

echo "\npagamento rapido: data digitada, saldo na data, repeticao, descricao e desfazer\n";
// ---------------------------------------------------------------------------
// A tela de pagamentos passou a registrar linha a linha, sem recarregar, com o valor ja
// preenchido com o que a pessoa devia na data escolhida no topo. Cada peca nova mora no
// modulo para ter alavanca aqui: a tela so junta.

$sessao_usr_pr = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null;
$_SESSION['usr.id'] = $usr_t;   // quem digita; o cestante e outra pessoa

// ---- data digitada ----
verifica("data digitada vira data do banco, com ou sem zero a esquerda",
    data_digitada('05/09/2026') === '2026-09-05' && data_digitada(' 5/9/2026 ') === '2026-09-05',
    var_export(data_digitada(' 5/9/2026 '), true));
verifica("data impossivel nao escorrega para o mes seguinte",
    data_digitada('30/02/2026') === null && data_digitada('31/09/2026') === null);
// ano de dois digitos parseava como ano 26 e gravava pagamento no ano 0026
verifica("o que nao e data inteira nao vira data",
    data_digitada('') === null && data_digitada('ontem') === null
 && data_digitada('2026-09-05') === null && data_digitada('05/09/26') === null
 && data_digitada(array('05/09/2026')) === null);

// AS TELAS DE DINHEIRO LEEM A DATA COMO O PAGAMENTO. date_create_from_format('d/m/Y')
// sem '!' grava a hora do relógio (o ajuste do dia da entrega saía depois de todos os
// pagamentos do dia) e aceita data impossível: 31/02/2026 virava 03/03/2026 sem aviso.
// A guarda é no texto das telas porque a leitura mora nelas; a regra de data_digitada()
// está nos testes logo acima. O número de chamadas conta os campos de cada tela.
// conta_nucleo.php tem 3: lançar, ajuste e a correção da despesa (correção na avaliação, até 31/12/2026)
// contas_rede.php tem 1, a data de todos os seus lançamentos: transferência, receita e, desde 05/12/2026,
// o ajuste de contabilidade, que saiu do Caixa da Rede (caixa_rede.php não lê data nenhuma).
$telas_data = array('conta_cestante.php' => 1, 'contas_rede.php' => 1, 'conta_nucleo.php' => 3,
                    'despesas_rede.php' => 2, 'contas_produtores.php' => 1, 'fechamento_chamada.php' => 1);
$telas_fora = array();
foreach ($telas_data as $tela => $n)
{
    $fonte = (string)@file_get_contents('/var/www/html/' . $tela);
    // conta só a CHAMADA (atribuição), porque os comentários das telas citam a função
    $chamadas_dd = preg_match_all('/=\s*data_digitada\(/', $fonte);
    if ($fonte === '' || strpos($fonte, "date_create_from_format('d/m/Y'") !== false || $chamadas_dd !== $n)
        $telas_fora[] = $tela . ' (' . $chamadas_dd . ' de ' . $n . ')';
}
verifica("as telas de dinheiro leem a data digitada como o pagamento",
    !count($telas_fora), implode(', ', $telas_fora));

// O ajuste recebe a data sem hora que data_digitada() devolve e grava 00:00, como o
// pagamento: no dia de uma entrega ele fica entre os pagamentos, na ordem de registro.
$tra_aj_dia = lanca_ajuste($con_t, '2026-09-07', 1.00, 'ajuste com data sem hora');
verifica("ajuste com data sem hora grava 00:00",
    $tra_aj_dia && valor_escalar("SELECT tra_dt FROM transacoes WHERE tra_id = " . (int)$tra_aj_dia) === '2026-09-07 00:00:00',
    var_export($tra_aj_dia ? valor_escalar("SELECT tra_dt FROM transacoes WHERE tra_id = " . (int)$tra_aj_dia) : null, true));

// ---- data aceita para pagamento: do corte ate hoje ----
// Antes do corte mora a abertura, que ja conta o que foi pago ate ali; depois de hoje e
// dedo (2062 no lugar de 2026). Ano digitado para tras (2025) cai na primeira trava.
$corte_pr   = substr(DATA_CORTE_FINANCEIRO, 0, 10);
$vespera_pr = date('Y-m-d', strtotime($corte_pr . ' -1 day'));
$amanha_pr  = date('Y-m-d', strtotime('+1 day'));
verifica("pagamento vale do dia do corte ate hoje, inclusive",
    data_aceita_para_pagamento($corte_pr) === true && data_aceita_para_pagamento(date('Y-m-d')) === true);
verifica("antes do corte, ou depois de hoje, nao vale",
    data_aceita_para_pagamento($vespera_pr) === false && data_aceita_para_pagamento($amanha_pr) === false,
    "vespera $vespera_pr · amanha $amanha_pr");
verifica("o que nao e data do banco nao vale",
    data_aceita_para_pagamento('05/09/2026') === false && data_aceita_para_pagamento(null) === false);
$fora_pr = linhas_de_pagamento(array('pg_usr' => array(1, 2), 'pg_valor' => array('10,00', '10,00'),
    'pg_destino' => array('1', '1'),
    'pg_dt' => array(date('d/m/Y', strtotime('+1 day')), date('d/m/Y', strtotime($vespera_pr)))));
verifica("o lote recusa, e conta como recusada, a linha com data fora do prazo",
    count($fora_pr['linhas']) === 0 && $fora_pr['ignoradas'] === 2, json_encode($fora_pr));

// ---- saldo na data ----
// Fora de ordem de proposito: a soma nao pode depender de o extrato vir ordenado.
$ext_pr = array(
    array('dt' => '2026-09-12 00:00:00', 'valor' => -40.00, 'saldo' => -40.00),
    array('dt' => '2026-09-05 00:00:00', 'valor' => -87.50, 'saldo' => -87.50),
    array('dt' => '2026-09-08 15:30:00', 'valor' =>  87.50, 'saldo' =>   0.00),
);
verifica("o saldo na data conta o dia inteiro, inclusive o que entrou a tarde",
    saldo_na_data($ext_pr, '2026-09-08') === 0.0,
    var_export(saldo_na_data($ext_pr, '2026-09-08'), true));
verifica("o que vem depois da data nao entra",
    saldo_na_data($ext_pr, '2026-09-07') === -87.5 && saldo_na_data($ext_pr, '2026-09-11') === 0.0);
verifica("antes da primeira linha o saldo e zero, e depois da ultima e o saldo final",
    saldo_na_data($ext_pr, '2026-09-01') === 0.0 && saldo_na_data($ext_pr, '2026-12-31') === -40.0);
verifica("extrato vazio e saldo zero",
    saldo_na_data(array(), '2026-09-08') === 0.0);
// null e "a consulta nao rodou": virar zero diria que a pessoa esta em dia
verifica("extrato que nao veio nao vira zero, nem data que nao e do banco",
    saldo_na_data(null, '2026-09-08') === null && saldo_na_data($ext_pr, '08/09/2026') === null);

// ---- ultimo pagamento ----
// Com as chamadas fechadas, debito congelado tambem e linha gravada: o ultimo
// LANCAMENTO responderia outra pergunta.
$ext_ult = array(
    array('dt' => '2026-09-05 00:00:00', 'valor' => -87.50, 'tipo' => '',               'situacao' => 'derivado'),
    array('dt' => '2026-09-06 00:00:00', 'valor' =>  87.50, 'tipo' => 'pagamento',      'situacao' => 'gravado'),
    array('dt' => '2026-09-12 00:00:00', 'valor' => -40.00, 'tipo' => 'debito_entrega', 'situacao' => 'gravado'),
    array('dt' => '2026-09-13 00:00:00', 'valor' =>   5.00, 'tipo' => 'ajuste',         'situacao' => 'gravado'),
);
$ult_pr = ultimo_pagamento($ext_ult);
verifica("o ultimo pagamento e o ultimo do tipo pagamento, e nao o ultimo lancamento",
    is_array($ult_pr) && $ult_pr['dt'] === '2026-09-06 00:00:00', json_encode($ult_pr));
verifica("sem pagamento nenhum, nada; e extrato que nao veio tambem nada",
    ultimo_pagamento(array_slice($ext_ult, 2)) === null && ultimo_pagamento(null) === null);

// ---- fixture: dois cestantes sem historia, e o caixa do nucleo de teste como destino ----
$usr_pr  = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Cestante do pagamento rapido','rapido','rapido@teste.local','x','0'," . (int)$nuc_ab . ")");
$usr_pr2 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Outro cestante rapido','rapido2','rapido2@teste.local','x','0'," . (int)$nuc_ab . ")");
$usr_pr3 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Terceiro cestante rapido','rapido3','rapido3@teste.local','x','0'," . (int)$nuc_ab . ")");
$destinos_pr = contas_de_destino();
verifica("o caixa do nucleo de teste e destino valido (pre-condicao do bloco)",
    is_array($destinos_pr) && isset($destinos_pr[$con_ab]));

// ---- repeticao ----
// A janela é de 6 dias para cada lado: 7 é onde cai quem paga o mesmo valor toda semana.
$tra_pr1 = registra_pagamento($usr_pr, '2026-09-05', 87.50, $con_ab, '', '');
verifica("mesmo cestante, mesmo dia e mesmo valor parece repeticao, e aponta o dia",
    $tra_pr1 !== null && pagamento_repetido($usr_pr, '2026-09-05', 87.50) === '2026-09-05');
verifica("valor diferente nao parece",
    pagamento_repetido($usr_pr, '2026-09-05', 80.00) === false);
verifica("um dia depois parece, e aponta o dia do que ja existe",
    pagamento_repetido($usr_pr, '2026-09-06', 87.50) === '2026-09-05'
 && pagamento_repetido($usr_pr, '2026-09-06 10:30:00', 87.50) === '2026-09-05');
verifica("ate seis dias antes ou depois ainda parece",
    pagamento_repetido($usr_pr, '2026-09-11', 87.50) === '2026-09-05'
 && pagamento_repetido($usr_pr, '2026-08-30', 87.50) === '2026-09-05');
verifica("sete dias antes ou depois nao parece: e quem paga o mesmo valor toda semana",
    pagamento_repetido($usr_pr, '2026-09-12', 87.50) === false
 && pagamento_repetido($usr_pr, '2026-08-29', 87.50) === false);
verifica("outro cestante nao parece, nem quem nunca teve conta",
    pagamento_repetido($usr_pr2, '2026-09-05', 87.50) === false);
// credito por ajuste soma do mesmo lado que pagamento: so o TIPO separa os dois
lanca_ajuste(conta_do_cestante($usr_pr2, true), '2026-09-05', 87.50, 'credito de teste');
verifica("ajuste com o mesmo valor no mesmo dia nao conta como pagamento repetido",
    pagamento_repetido($usr_pr2, '2026-09-05', 87.50) === false);
verifica("id ou data que nao servem nao viram suspeita",
    pagamento_repetido('abc', '2026-09-05', 87.50) === false
 && pagamento_repetido(array($usr_pr), '2026-09-05', 87.50) === false
 && pagamento_repetido($usr_pr, '05/09/2026', 87.50) === false);
// dois iguais dentro da janela, e um pagamento com hora no último dia dela
$pr3_ok = registra_pagamento($usr_pr3, '2026-10-10', 30.00, $con_ab, '', '') !== null
       && registra_pagamento($usr_pr3, '2026-10-13', 30.00, $con_ab, '', '') !== null
       && registra_pagamento($usr_pr3, '2026-11-07 18:00:00', 45.00, $con_ab, '', '') !== null;
verifica("com dois iguais na janela, aponta o mais proximo",
    $pr3_ok
 && pagamento_repetido($usr_pr3, '2026-10-11', 30.00) === '2026-10-10'
 && pagamento_repetido($usr_pr3, '2026-10-12', 30.00) === '2026-10-13');
verifica("pagamento com hora no ultimo dia da janela conta, dos dois lados",
    pagamento_repetido($usr_pr3, '2026-11-01', 45.00) === '2026-11-07'
 && pagamento_repetido($usr_pr3, '2026-11-13', 45.00) === '2026-11-07'
 && pagamento_repetido($usr_pr3, '2026-11-14', 45.00) === false);
// o texto da pergunta: com a data do que já existe e, se for outro dia, a distância
verifica("o aviso no mesmo dia diz so a data",
    texto_do_pagamento_repetido('Fulana', 54.43, '2026-10-17', '2026-10-17')
    === "Fulana já tem um pagamento de R$ 54,43 em 17/10/2026. Registrar outro igual?");
verifica("o aviso de outro dia diz a distancia, antes ou depois, no singular e no plural",
    texto_do_pagamento_repetido('Fulana', 54.43, '2026-10-17', '2026-10-18')
    === "Fulana já tem um pagamento de R$ 54,43 em 17/10/2026, 1 dia antes deste. Registrar outro igual?"
 && texto_do_pagamento_repetido('Fulana', 1234.5, '2026-10-20 00:00:00', '2026-10-18')
    === "Fulana já tem um pagamento de R$ 1.234,50 em 20/10/2026, 2 dias depois deste. Registrar outro igual?");
verifica("sem nome, o aviso fala de 'esta pessoa'",
    texto_do_pagamento_repetido('', 10, '2026-10-17', '2026-10-17')
    === "Esta pessoa já tem um pagamento de R$ 10,00 em 17/10/2026. Registrar outro igual?");

// ---- descricao ----
$tra_pr_d = registra_pagamento($usr_pr, '2026-09-19', 10.00, $con_ab, '', '', '  entrega de 19/09 ');
verifica("a descricao digitada vira o historico, sem os espacos das pontas",
    valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_pr_d) === 'entrega de 19/09',
    var_export(valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_pr_d), true));
$tra_pr_b = registra_pagamento($usr_pr, '2026-09-19', 11.00, $con_ab, '', '', '   ');
$tra_pr_s = registra_pagamento($usr_pr, '2026-09-19', 12.00, $con_ab, '', '');
$tra_pr_a = registra_pagamento($usr_pr, '2026-09-19', 13.00, $con_ab, '', '', array('x'));
verifica("descricao em branco, ausente ou que nao e texto continua 'pagamento'",
    valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_pr_b) === 'pagamento'
 && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_pr_s) === 'pagamento'
 && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_pr_a) === 'pagamento');
$tra_pr_l = registra_pagamento($usr_pr, '2026-09-19', 14.00, $con_ab, '', '', str_repeat('ção ', 80));
$hist_l   = (string)valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tra_pr_l);
verifica("descricao longa cabe na coluna sem partir acento ao meio",
    $tra_pr_l !== null && mb_strlen($hist_l, 'UTF-8') <= 200 && mb_check_encoding($hist_l, 'UTF-8')
 && mb_substr($hist_l, 0, 4, 'UTF-8') === 'ção ',
    mb_strlen($hist_l, 'UTF-8') . " caracteres");

// ---- linhas_de_pagamento le a descricao ----
$form_pr = array('pg_usr' => array($usr_pr), 'pg_dt' => array('05/09/2026'),
                 'pg_valor' => array('87,50'), 'pg_destino' => array((string)$con_ab));
$sem_desc = linhas_de_pagamento($form_pr);
$form_pr['pg_descricao'] = array('  entrega 05/09 ');
$com_desc = linhas_de_pagamento($form_pr);
$form_pr['pg_descricao'] = array(array('x'));
$desc_arr = linhas_de_pagamento($form_pr);
$form_pr['pg_descricao'] = 'texto solto';
$desc_str = linhas_de_pagamento($form_pr);
verifica("a descricao do formulario chega limpa na linha, e vazia quando nao vem",
    isset($com_desc['linhas'][0]['descricao'], $sem_desc['linhas'][0]['descricao'])
 && $com_desc['linhas'][0]['descricao'] === 'entrega 05/09' && $sem_desc['linhas'][0]['descricao'] === '',
    json_encode(array($com_desc, $sem_desc)));
verifica("descricao que chega como array, ou como texto solto, nao derruba a linha",
    count($desc_arr['linhas']) === 1 && $desc_arr['linhas'][0]['descricao'] === '' && $desc_arr['ignoradas'] === 0
 && count($desc_str['linhas']) === 1 && $desc_str['linhas'][0]['descricao'] === '',
    json_encode(array($desc_arr, $desc_str)));

// ---- desfazer ----
$con_pr         = conta_do_cestante($usr_pr);
$saldo_pr_antes = saldo_da_conta($con_pr);
$caixa_pr_antes = saldo_da_conta($con_ab);
$tra_pr_x = registra_pagamento($usr_pr, '2026-09-26', 40.00, $con_ab, '', '');

$_SESSION['usr.id'] = $usr_pr2;
verifica("so quem registrou desfaz",
    $tra_pr_x !== null && desfaz_pagamento($tra_pr_x) === false
 && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = " . (int)$tra_pr_x) === 2);
unset($_SESSION['usr.id']);
verifica("sem sessao ninguem desfaz", desfaz_pagamento($tra_pr_x) === false);
$_SESSION['usr.id'] = $usr_t;

verifica("quem registrou desfaz nos primeiros minutos, e o pagamento some inteiro",
    desfaz_pagamento($tra_pr_x) === true
 && (int)valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_id = " . (int)$tra_pr_x) === 0
 && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = " . (int)$tra_pr_x) === 0);
verifica("e os dois saldos voltam ao que eram",
    round(saldo_da_conta($con_pr) - $saldo_pr_antes, 2) == 0.00
 && round(saldo_da_conta($con_ab) - $caixa_pr_antes, 2) == 0.00,
    "cestante " . (saldo_da_conta($con_pr) - $saldo_pr_antes) . " · caixa " . (saldo_da_conta($con_ab) - $caixa_pr_antes));
verifica("desfazer de novo o mesmo pagamento nao faz nada", desfaz_pagamento($tra_pr_x) === false);

// O relogio e o do banco, que carimba tra_dt_registro: o do PHP pode estar adiantado.
$tra_pr_4 = registra_pagamento($usr_pr, '2026-09-26', 41.00, $con_ab, '', '');
executa_sql("UPDATE transacoes SET tra_dt_registro = NOW() - INTERVAL 4 MINUTE WHERE tra_id = " . (int)$tra_pr_4);
$tra_pr_6 = registra_pagamento($usr_pr, '2026-09-26', 42.00, $con_ab, '', '');
executa_sql("UPDATE transacoes SET tra_dt_registro = NOW() - INTERVAL 6 MINUTE WHERE tra_id = " . (int)$tra_pr_6);
verifica("com quatro minutos ainda desfaz; com seis, nao, e o pagamento fica",
    desfaz_pagamento($tra_pr_4) === true && desfaz_pagamento($tra_pr_6) === false
 && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = " . (int)$tra_pr_6) === 2);

$tra_pr_aj = lanca_ajuste($con_pr, '2026-09-26', 5.00, 'ajuste nao se desfaz por aqui');
verifica("so pagamento se desfaz: ajuste recem-lancado continua",
    $tra_pr_aj !== null && desfaz_pagamento($tra_pr_aj) === false
 && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = " . (int)$tra_pr_aj) === 2);
verifica("id que nao e id nao desfaz nada",
    desfaz_pagamento('abc') === false && desfaz_pagamento(array($tra_pr1)) === false
 && desfaz_pagamento(0) === false && desfaz_pagamento(-1) === false && desfaz_pagamento(99999999) === false);

if ($sessao_usr_pr === null) unset($_SESSION['usr.id']);
else                         $_SESSION['usr.id'] = $sessao_usr_pr;

echo "\ncontas da Rede: transferencia, receita e extrato\n";
// ---------------------------------------------------------------------------
// As duas coisas que as contas da Rede fazem e que nenhuma tela registrava: passar dinheiro
// de uma conta para a outra, e receber rendimento. E o extrato de cada conta, que e o que se
// confere contra o banco no fim do mes.

$sessao_usr_cr = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null;
$_SESSION['usr.id'] = $usr_t;

$cr_a = cria_conta('rede', array('con_nome' => 'Conta Rede A teste', 'con_chave' => 'rede_teste_a'));
$cr_b = cria_conta('rede', array('con_nome' => 'Conta Rede B teste', 'con_chave' => 'rede_teste_b'));
$cx_cr = contas_de_caixa_da_rede();
verifica("as contas de caixa da Rede trazem as contas de dinheiro e deixam o Resultado de fora",
    is_array($cx_cr) && isset($cx_cr[$cr_a], $cx_cr[$cr_b]) && !isset($cx_cr[conta_da_rede()]),
    json_encode($cx_cr));

// ---- transferencia ----
$pos_cr0 = posicao_da_rede();
$sa_cr0  = saldo_da_conta($cr_a);
$sb_cr0  = saldo_da_conta($cr_b);
$sr_cr0  = saldo_da_conta(conta_da_rede());

$tr_cr   = lanca_transferencia_da_rede('2026-09-16', $cr_a, $cr_b, 500.00, 'conta A para conta B');
$pos_cr1 = posicao_da_rede();
verifica("transferencia tira de uma conta e poe na outra, pelo mesmo valor",
    $tr_cr !== null
 && round(saldo_da_conta($cr_a) - $sa_cr0, 2) == 500.00
 && round(saldo_da_conta($cr_b) - $sb_cr0, 2) == -500.00,
    "A " . (saldo_da_conta($cr_a) - $sa_cr0) . " · B " . (saldo_da_conta($cr_b) - $sb_cr0));
// Perna trocada passaria nas duas asserções de cima com o sinal invertido em cada conta, e
// por isso a conferência também olha a posição: o dinheiro total da Rede não pode mudar.
verifica("e nao muda nem o dinheiro total da Rede nem o resultado",
    round($pos_cr1['caixa']['em_contas'] - $pos_cr0['caixa']['em_contas'], 2) == 0.00
 && round(saldo_da_conta(conta_da_rede()) - $sr_cr0, 2) == 0.00);
verifica("transferencia tem o tipo proprio e o historico digitado",
    valor_escalar("SELECT tra_tipo FROM transacoes WHERE tra_id = " . (int)$tr_cr) === 'transferencia_rede'
 && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$tr_cr) === 'conta A para conta B');
verifica("transferencia recusa a mesma conta, o Resultado, conta que nao e da Rede e valor nao positivo",
    lanca_transferencia_da_rede('2026-09-16', $cr_a, $cr_a, 10, 'x') === null
 && lanca_transferencia_da_rede('2026-09-16', $cr_a, conta_da_rede(), 10, 'x') === null
 && lanca_transferencia_da_rede('2026-09-16', conta_da_rede(), $cr_a, 10, 'x') === null
 && lanca_transferencia_da_rede('2026-09-16', $cr_a, $con_ab, 10, 'x') === null
 && lanca_transferencia_da_rede('2026-09-16', $cr_a, $cr_b, 0, 'x') === null
 && lanca_transferencia_da_rede('2026-09-16', $cr_a, $cr_b, -5, 'x') === null
 && lanca_transferencia_da_rede('2026-09-16', array($cr_a), $cr_b, 10, 'x') === null);
verifica("transferencia recusa data antes do corte, depois de hoje, ou que nao e data do banco",
    lanca_transferencia_da_rede($vespera_pr, $cr_a, $cr_b, 10, 'x') === null
 && lanca_transferencia_da_rede($amanha_pr, $cr_a, $cr_b, 10, 'x') === null
 && lanca_transferencia_da_rede('16/09/2026', $cr_a, $cr_b, 10, 'x') === null);

// ---- receita ----
$rr_cr_antes = resultado_da_rede(2026);
$sa_cr1 = saldo_da_conta($cr_a);
$sr_cr1 = saldo_da_conta(conta_da_rede());
$rc_cr  = lanca_receita_da_rede('2026-09-30', $cr_a, 9.75, 'rendimento de setembro');
verifica("receita poe dinheiro na conta e credita o resultado da Rede",
    $rc_cr !== null
 && round(saldo_da_conta($cr_a) - $sa_cr1, 2) == -9.75
 && round(saldo_da_conta(conta_da_rede()) - $sr_cr1, 2) == 9.75);
verifica("receita tem o tipo proprio e o historico digitado",
    valor_escalar("SELECT tra_tipo FROM transacoes WHERE tra_id = " . (int)$rc_cr) === 'receita_rede'
 && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$rc_cr) === 'rendimento de setembro');
$rc_cr_sem = lanca_receita_da_rede('2026-09-30', $cr_a, 0.50, '   ');
verifica("receita sem descricao vira 'rendimento'",
    $rc_cr_sem !== null
 && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$rc_cr_sem) === 'rendimento');
verifica("receita recusa o Resultado como destino, conta que nao e da Rede, valor e data fora",
    lanca_receita_da_rede('2026-09-30', conta_da_rede(), 1, 'x') === null
 && lanca_receita_da_rede('2026-09-30', $con_ab, 1, 'x') === null
 && lanca_receita_da_rede('2026-09-30', $cr_a, 0, 'x') === null
 && lanca_receita_da_rede($amanha_pr, $cr_a, 1, 'x') === null
 && lanca_receita_da_rede($vespera_pr, $cr_a, 1, 'x') === null);

// ---- a receita no resultado da Rede: linha propria, e dentro da receita ----
$rr_cr = resultado_da_rede(2026);
verifica("a receita da Rede entra numa linha propria do mes, e soma na receita e no resultado",
    is_array($rr_cr) && is_array($rr_cr_antes)
 && round($rr_cr['meses'][9]['receitas_rede'] - $rr_cr_antes['meses'][9]['receitas_rede'], 2) == 10.25
 && round($rr_cr['meses'][9]['receita'] - $rr_cr_antes['meses'][9]['receita'], 2) == 10.25
 && round($rr_cr['meses'][9]['resultado'] - $rr_cr_antes['meses'][9]['resultado'], 2) == 10.25
 && round($rr_cr['ano_total']['receitas_rede'] - $rr_cr_antes['ano_total']['receitas_rede'], 2) == 10.25,
    is_array($rr_cr) ? json_encode($rr_cr['meses'][9]) : 'null');
verifica("a transferencia nao aparece no resultado",
    round($rr_cr['meses'][9]['custo'] - $rr_cr_antes['meses'][9]['custo'], 2) == 0.00);

// ---- extrato da conta ----
// "tem" no sentido em que se fala: entrada positiva, saida negativa, como posicao_da_rede().
$ext_cr = extrato_da_conta_da_rede($cr_a, '2026-09-01', '2026-10-01');
verifica("o extrato traz as linhas do mes, em ordem, com o saldo corrido e o final",
    is_array($ext_cr) && count($ext_cr['linhas']) === 3
 && $ext_cr['saldo_inicial'] == 0.0
 && $ext_cr['linhas'][0]['tipo'] === 'transferencia_rede' && $ext_cr['linhas'][0]['valor'] == -500.00
 && $ext_cr['linhas'][1]['valor'] == 9.75 && $ext_cr['linhas'][2]['saldo'] == -489.75
 && $ext_cr['saldo_final'] == -489.75,
    json_encode($ext_cr));
verifica("a outra ponta de cada linha aparece no extrato",
    is_array($ext_cr) && $ext_cr['linhas'][0]['contraparte'] === 'Conta Rede B teste'
 && $ext_cr['linhas'][1]['contraparte'] !== '');
$ext_cr_out = extrato_da_conta_da_rede($cr_a, '2026-10-01', '2026-11-01');
verifica("o mes seguinte comeca com o saldo final do anterior",
    is_array($ext_cr_out) && $ext_cr_out['saldo_inicial'] == -489.75 && count($ext_cr_out['linhas']) === 0
 && $ext_cr_out['saldo_final'] == -489.75);
verifica("o extrato so abre conta de caixa da Rede",
    extrato_da_conta_da_rede(conta_da_rede(), '2026-09-01', '2026-10-01') === null
 && extrato_da_conta_da_rede($con_ab, '2026-09-01', '2026-10-01') === null
 && extrato_da_conta_da_rede('abc', '2026-09-01', '2026-10-01') === null);

if ($sessao_usr_cr === null) unset($_SESSION['usr.id']);
else                         $_SESSION['usr.id'] = $sessao_usr_cr;

echo "\nextrato do produtor: entregas e pagamentos, com saldo corrido\n";
// ---------------------------------------------------------------------------
// A Pagar Produtores so mostra totais. O extrato abre um produtor: cada entrega (o que a
// Rede passou a dever) e cada pagamento (quem pagou), em ordem de data, com o saldo. Tem
// de fechar com posicao_dos_produtores(), que e o numero da tela de totais.

$sessao_usr_ex = isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : null;
$_SESSION['usr.id'] = $usr_t;

$forn_ex = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1, 'prodextrato', 'Produtor do extrato', 0)");
$con_ex  = cria_conta('produtor', array('con_forn' => $forn_ex));
$p_ex1   = (int)valor_escalar("SELECT MAX(prod_id) FROM produtos") + 1;
$p_ex2   = $p_ex1 + 1;
foreach (array(array($p_ex1, 'Mel do extrato', 20.00), array($p_ex2, 'Cera do extrato', 5.50)) as $px)
    insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade, prod_valor_compra,
              prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade, prod_multiplo_venda)
            VALUES (" . (int)$px[0] . ", 1, " . (int)$forn_ex . ", '" . $px[1] . "', 'un', " . $px[2] . ", "
            . ($px[2] + 2) . ", " . ($px[2] + 4) . ", '2026-01-01 00:00:00', '2026-12-31 23:59:59', 1)");

$cha_ex1 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, '2026-09-05 10:00:00', '2026-08-25 00:00:00', '2026-09-01 00:00:00', 0.10, '2026-09-09 23:59:00')");
$cha_ex2 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, '2026-09-12 10:00:00', '2026-09-01 00:00:00', '2026-09-08 00:00:00', 0.10, '2026-09-16 23:59:00')");
$cha_ex0 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, '2026-08-08 10:00:00', '2026-07-28 00:00:00', '2026-08-04 00:00:00', 0.10, '2026-08-12 23:59:00')");
// 05/09: 3 x 20,00 + 2 x 5,50 = 71,00. 12/09: 1,5 x 20,00 = 30,00, mais um produto indisponivel
// com quantidade, que nao conta. 08/08: fica antes do inicio pedido ao extrato.
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade, chaprod_recebido_confirmado) VALUES ($cha_ex1, $p_ex1, 2, 3)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade, chaprod_recebido_confirmado) VALUES ($cha_ex1, $p_ex2, 2, 2)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade, chaprod_recebido_confirmado) VALUES ($cha_ex2, $p_ex1, 2, 1.5)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade, chaprod_recebido_confirmado) VALUES ($cha_ex2, $p_ex2, 0, 4)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade, chaprod_recebido_confirmado) VALUES ($cha_ex0, $p_ex1, 2, 7)");

$pg_ex1 = lanca_pagamento_a_produtor_da_rede('2026-09-10', $con_ex, 71.00, $cr_a, 'entrega de 05/09');
$pg_ex2 = lanca_movimento_nucleo($nuc_ab, 'pagamento_produtor', '2026-09-20', 10.00, $con_ex);
verifica("pre-condicao: os dois pagamentos ao produtor de teste foram gravados",
    $pg_ex1 !== null && $pg_ex2 !== null, var_export(array($pg_ex1, $pg_ex2), true));

$ext_ex = extrato_do_produtor($forn_ex, '2026-09-01');
verifica("o extrato traz entregas e pagamentos em ordem de data, com o saldo corrido",
    is_array($ext_ex) && count($ext_ex['linhas']) === 4
 && $ext_ex['linhas'][0]['tipo'] === 'entrega' && $ext_ex['linhas'][0]['valor'] == 71.00 && $ext_ex['linhas'][0]['saldo'] == 71.00
 && $ext_ex['linhas'][1]['tipo'] === 'pagamento_produtor' && $ext_ex['linhas'][1]['valor'] == -71.00 && $ext_ex['linhas'][1]['saldo'] == 0.00
 && $ext_ex['linhas'][2]['tipo'] === 'entrega' && $ext_ex['linhas'][2]['valor'] == 30.00
 && $ext_ex['linhas'][3]['valor'] == -10.00 && $ext_ex['linhas'][3]['saldo'] == 20.00,
    json_encode($ext_ex));
verifica("os totais sao o que ele entregou, o que recebeu e o que falta",
    is_array($ext_ex) && $ext_ex['a_receber'] == 101.00 && $ext_ex['pago'] == 81.00 && $ext_ex['saldo'] == 20.00);
verifica("a entrega diz de que chamada veio, e o pagamento diz quem pagou",
    is_array($ext_ex) && (int)$ext_ex['linhas'][0]['cha'] === (int)$cha_ex1
 && $ext_ex['linhas'][1]['quem'] === 'Conta Rede A teste'
 && $ext_ex['linhas'][3]['quem'] === 'Núcleo nucabertura',
    is_array($ext_ex) ? json_encode(array($ext_ex['linhas'][1]['quem'], $ext_ex['linhas'][3]['quem'])) : 'null');
// O NOME DA ENTREGA é "entrega <tipo>", sem o "de" (05/12/2026): a tela soma a data inteira ao lado,
// "entrega Frescos 28/11/2026".
$tipo_ex1 = valor_escalar("SELECT pt.prodt_nome FROM chamadas c JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt WHERE c.cha_id = " . (int)$cha_ex1);
verifica("o nome da entrega e 'entrega' e o tipo da chamada, sem o 'de'",
    is_array($ext_ex) && $tipo_ex1 !== null && $ext_ex['linhas'][0]['descricao'] === 'entrega ' . $tipo_ex1,
    is_array($ext_ex) ? var_export($ext_ex['linhas'][0]['descricao'], true) : 'null');

// O mesmo numero da tela de totais, pelo mesmo caminho: se um dia uma das duas mudar de
// regra (o que conta como entregue, o que conta como pago), esta asserção acusa.
$pos_ex = null;
foreach ((array)posicao_dos_produtores('2026-09-01 00:00:00', '2200-01-01 00:00:00', true) as $x)
    if ((int)$x['forn_id'] === (int)$forn_ex) $pos_ex = $x;
verifica("o extrato fecha com a posicao do produtor em A Pagar Produtores",
    $pos_ex !== null && is_array($ext_ex)
 && round($pos_ex['a_receber'], 2) == $ext_ex['a_receber'] && round($pos_ex['pago'], 2) == $ext_ex['pago'],
    json_encode($pos_ex));

$ext_ex_tudo = extrato_do_produtor($forn_ex, '2026-08-01');
verifica("o inicio pedido decide o que entra: com agosto, a entrega de 08/08 aparece",
    is_array($ext_ex_tudo) && count($ext_ex_tudo['linhas']) === 5 && $ext_ex_tudo['a_receber'] == 241.00);
verifica("produtor que nao existe, ou id que nao e id, nao tem extrato",
    extrato_do_produtor(99999999, '2026-09-01') === null && extrato_do_produtor('abc', '2026-09-01') === null
 && extrato_do_produtor(array($forn_ex), '2026-09-01') === null && extrato_do_produtor($forn_ex, '01/09/2026') === null);
$forn_vazio = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1, 'prodvazio', 'Produtor sem nada', 0)");
$ext_vazio = extrato_do_produtor($forn_vazio, '2026-09-01');
verifica("produtor sem entrega nem pagamento tem extrato vazio, com zeros",
    is_array($ext_vazio) && count($ext_vazio['linhas']) === 0 && $ext_vazio['saldo'] == 0.0);

// A ABERTURA DO PRODUTOR (05/12/2026): o crédito ou a dívida que a Rede tinha com ele quando a contabilidade começou.
// Entra no extrato que começa no corte, como a primeira linha, e no A Pagar acumulado (desde o corte), mas não na visão
// de um mês: ela não aconteceu em mês nenhum. A posição da Rede usa o mesmo acumulado.
$corte_d   = substr(DATA_CORTE_FINANCEIRO, 0, 10);
$con_vazio = (int)cria_conta('produtor', array('con_forn' => $forn_vazio));
$ab_vazio  = lanca_abertura_da_conta($con_vazio, -140.00);   // a Rede tinha crédito de 140 com ele
verifica("pre-condicao: a abertura do produtor foi lancada", $con_vazio > 0 && is_numeric($ab_vazio) && (int)$ab_vazio > 0, var_export($ab_vazio, true));
$dt_ab_v = valor_escalar("SELECT tra_dt FROM transacoes WHERE tra_id = " . (int)$ab_vazio);
$hi_ab_v = valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$ab_vazio);
verifica("a abertura de produtor tem a data do corte (01/09 na producao), e a descricao diz essa data",
    $dt_ab_v === DATA_CORTE_FINANCEIRO && $hi_ab_v === 'saldo de abertura em ' . date('d/m/Y', strtotime(DATA_CORTE_FINANCEIRO)),
    var_export(array($dt_ab_v, $hi_ab_v), true));
$ext_ab = extrato_do_produtor($forn_vazio, $corte_d);
verifica("o extrato a partir do corte comeca pela abertura, e o saldo corre a partir dela",
    is_array($ext_ab) && count($ext_ab['linhas']) === 1 && $ext_ab['linhas'][0]['tipo'] === 'abertura'
 && $ext_ab['linhas'][0]['valor'] == -140.00 && $ext_ab['linhas'][0]['saldo'] == -140.00
 && $ext_ab['pago'] == 140.00 && $ext_ab['saldo'] == -140.00 && $ext_ab['linhas'][0]['quem'] === '',
    json_encode($ext_ab));
$ext_ab_out = extrato_do_produtor($forn_vazio, date('Y-m-d', strtotime(DT_ABERTURA_FINANCEIRO) + 86400 * 30));
verifica("o extrato que comeca depois da abertura nao a repete", is_array($ext_ab_out) && count($ext_ab_out['linhas']) === 0, json_encode($ext_ab_out));

// Uma abertura de produtor no minuto antes do corte (o jeito das outras contas, 31/08 23:59, e o de antes da decisão de
// 05/12) ainda conta no acumulado. A suíte roda com o corte em 2014, então o caso se monta à mão, no minuto antes dele.
$forn_ab2 = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1, 'prodabertura', 'Produtor com abertura antes do corte', 0)");
$con_ab2  = (int)cria_conta('produtor', array('con_forn' => $forn_ab2));
$tra_ab2  = lanca_transacao(date('Y-m-d H:i:s', strtotime(DATA_CORTE_FINANCEIRO) - 60), 'abertura', $con_ab2, conta_de_contrapartida(), 140.00, HISTORICO_ABERTURA);
verifica("pre-condicao: a abertura do minuto antes do corte foi lancada", $con_ab2 > 0 && (int)$tra_ab2 > 0, var_export($tra_ab2, true));
$ext_ab2 = extrato_do_produtor($forn_ab2, $corte_d);
verifica("datada antes do corte, a abertura entra no extrato que comeca no corte",
    is_array($ext_ab2) && count($ext_ab2['linhas']) === 1 && $ext_ab2['linhas'][0]['tipo'] === 'abertura'
 && $ext_ab2['linhas'][0]['saldo'] == -140.00 && $ext_ab2['linhas'][0]['quem'] === '', json_encode($ext_ab2));
$pos_ab = function ($forn, $de, $ate, $com) {
    foreach ((array)posicao_dos_produtores($de, $ate, $com) as $x) if ((int)$x['forn_id'] === (int)$forn) return $x;
    return null;
};
$acum_ab = $pos_ab($forn_ab2, DATA_CORTE_FINANCEIRO, '2200-01-01 00:00:00', true);
verifica("o A Pagar acumulado conta a abertura de antes do corte como pago",
    $acum_ab !== null && round($acum_ab['pago'], 2) == 140.00 && round($acum_ab['saldo'], 2) == -140.00, json_encode($acum_ab));
verifica("sem pedir a abertura o acumulado nao a ve, nem a visao de um mes",
    $pos_ab($forn_ab2, DATA_CORTE_FINANCEIRO, '2200-01-01 00:00:00', false) === null
 && $pos_ab($forn_vazio, '2026-09-01 00:00:00', '2026-10-01 00:00:00', false) === null);
$adiantado = function ($com) {
    $s = 0.0;
    foreach ((array)posicao_dos_produtores(DATA_CORTE_FINANCEIRO, '2200-01-01 00:00:00', $com) as $x) if ($x['saldo'] < -0.005) $s = round($s - $x['saldo'], 2);
    return $s;
};
$adi_com = $adiantado(true); $adi_sem = $adiantado(false);
$pr_ab = posicao_da_rede();
verifica("o adiantado aos produtores da posicao da Rede conta a abertura (140 a mais que sem ela)",
    is_array($pr_ab) && round($pr_ab['pendurado']['produtores_adiantado'], 2) == $adi_com && round($adi_com - $adi_sem, 2) == 140.00,
    "posicao=" . (is_array($pr_ab) ? $pr_ab['pendurado']['produtores_adiantado'] : 'null') . " com=" . $adi_com . " sem=" . $adi_sem);

if ($sessao_usr_ex === null) unset($_SESSION['usr.id']);
else                         $_SESSION['usr.id'] = $sessao_usr_ex;

// ===========================================================================
// TAXA DO NÚCLEO. As seções entram aqui, em ordem, todas ANTES do rollback.
// ===========================================================================
echo "\ntaxa do nucleo: regra e valores\n";

$v = valores_da_taxa(1.30, array('rede' => 0.05, 'nucleo' => 0.02));
verifica("R$ 1,30 a 5% + 2%: total 0,09, Rede 0,07, nucleo 0,02",
    $v['total'] == 0.09 && $v['rede'] == 0.07 && $v['nucleo'] == 0.02, json_encode($v));
$v0 = valores_da_taxa(1.30, array('rede' => 0.05, 'nucleo' => 0.0));
verifica("sem acrescimo, a conta de hoje",
    $v0['total'] == round(1.30 * 0.05, 2) && $v0['nucleo'] == 0.0, json_encode($v0));
$vp = valores_da_taxa(0.10, array('rede' => 0.05, 'nucleo' => 0.02));
verifica("base pequena: 0,01 / 0,01 / 0,00, nunca negativo",
    $vp['total'] == 0.01 && $vp['rede'] == 0.01 && $vp['nucleo'] == 0.0, json_encode($vp));

$linhas = array(
    array('id' => 5, 'vigencia' => '2027-03-01 10:00:00', 'percentual' => 0.02),
    array('id' => 9, 'vigencia' => '2027-05-01 00:00:00', 'percentual' => 0.03),
    array('id' => 7, 'vigencia' => '2027-05-01 00:00:00', 'percentual' => 0.04),
);
verifica("um segundo antes da vigencia: nenhuma", linha_em_vigor($linhas, '2027-03-01 09:59:59') === null);
$na_exata = linha_em_vigor($linhas, '2027-03-01 10:00:00');
verifica("na vigencia exata, vale", is_array($na_exata) && $na_exata['id'] === 5, json_encode($na_exata));
$no_empate = linha_em_vigor($linhas, '2027-06-01 00:00:00');
verifica("empate na vigencia: vale a de maior id", is_array($no_empate) && $no_empate['id'] === 9, json_encode($no_empate));
$hist = array(101 => $linhas);
verifica("outro nucleo nao herda", taxa_no_historico($hist, 102, '2027-06-01 00:00:00') === 0.0);

$cha = array('cha_taxa_percentual' => '0.05', 'cha_aplica_taxa_nucleo' => '1', 'cha_dt_min' => '2027-03-15 08:00:00');
verifica("associado, chamada que aplica: 5% + 2%",
    taxas_do_pedido($cha, 101, '1', $hist) == array('rede' => 0.05, 'nucleo' => 0.02),
    json_encode(taxas_do_pedido($cha, 101, '1', $hist)));
foreach (array('0', 0, false, '', null) as $nao)
    verifica("nao associado (" . var_export($nao, true) . "): nada",
        taxas_do_pedido($cha, 101, $nao, $hist) == array('rede' => 0.0, 'nucleo' => 0.0));
foreach (array('1', 1, true) as $sim)
    verifica("associado (" . var_export($sim, true) . "): paga",
        taxas_do_pedido($cha, 101, $sim, $hist)['nucleo'] == 0.02);
verifica("chamada que nao aplica: so a da chamada",
    taxas_do_pedido(array_merge($cha, array('cha_aplica_taxa_nucleo' => '0')), 101, '1', $hist)
        == array('rede' => 0.05, 'nucleo' => 0.0));
verifica("vale a abertura: chamada aberta antes da mudanca fica sem acrescimo",
    taxas_do_pedido(array_merge($cha, array('cha_dt_min' => '2027-02-28 08:00:00')), 101, '1', $hist)['nucleo'] === 0.0);
verifica("o percentual inteiro da fracao", percentual_inteiro(0.07) === 7 && percentual_inteiro('0.05') === 5);

// O histórico lido do banco: por núcleo, em vigência crescente, percentual numérico.
$nuc_hist = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive)
    VALUES ('nuchist', 'Nucleo do historico', 0)");
$id_h1 = insere("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES ($nuc_hist, 0.03, '2027-02-01 00:00:00', 1, NOW())");
$id_h0 = insere("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES ($nuc_hist, 0.02, '2027-01-01 00:00:00', 1, NOW())");
$hist_bd = historico_de_taxas_dos_nucleos();
$do_nuc  = (is_array($hist_bd) && isset($hist_bd[(int)$nuc_hist])) ? $hist_bd[(int)$nuc_hist] : null;
verifica("o historico vem do banco por nucleo, em vigencia crescente, com percentual numerico",
    is_array($do_nuc) && count($do_nuc) === 2
    && $do_nuc[0]['id'] === (int)$id_h0 && $do_nuc[0]['percentual'] === 0.02
    && $do_nuc[1]['id'] === (int)$id_h1 && $do_nuc[1]['vigencia'] === '2027-02-01 00:00:00',
    json_encode($do_nuc));
verifica("e a regra resolve sobre ele",
    is_array($hist_bd) && taxa_no_historico($hist_bd, $nuc_hist, '2027-01-15 00:00:00') === 0.02);

// CONTRATO do módulo: consulta recusada é null, e não um histórico vazio — vazio diria
// "nenhum núcleo tem acréscimo", e a tela cobraria a menos sem avisar ninguém.
executa_sql("CREATE TEMPORARY TABLE nucleotaxas (
    nuctx_id int(10) unsigned NOT NULL, nuctx_nuc mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$hist_sem_bd = historico_de_taxas_dos_nucleos();
executa_sql("DROP TEMPORARY TABLE nucleotaxas");
verifica("historico de consulta recusada e null, e nao vazio", $hist_sem_bd === null, var_export($hist_sem_bd, true));

// ---------------------------------------------------------------------------
echo "\ntaxa do nucleo: quem registra e o que se aceita\n";
// ---------------------------------------------------------------------------
// A sessão volta inteira no fim do bloco: a suíte confere, lá embaixo, que o caminho de
// produção não leva usuário de fixture.
$sessao_antes_tx = $_SESSION;

$nuc_tx    = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuctx', 'Nucleo da taxa', 0)");
$nuc_outro = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucoutro', 'Outro nucleo', 0)");
$nuc_arq   = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucarq', 'Nucleo arquivado', 1)");

// Nenhum caso liga Beta Tester: a taxa do núcleo vale para todos desde o primeiro dia.
sessao_de_teste(array(PAP_ADM), $nuc_tx);
verifica("Administrador, sem Beta Tester, define em qualquer nucleo", pode_definir_taxa_do_nucleo($nuc_outro) === true);
verifica("nuc_id que nao e inteiro positivo e recusado",
    !pode_definir_taxa_do_nucleo('abc') && !pode_definir_taxa_do_nucleo('0') && !pode_definir_taxa_do_nucleo(array(1)));
unset($_SESSION['usr.id']);
verifica("sem usuario na sessao, nao", pode_definir_taxa_do_nucleo($nuc_tx) === false);
sessao_de_teste(array(PAP_RESP_FINANCAS), $nuc_tx);
verifica("Responsavel Financas define em qualquer nucleo", pode_definir_taxa_do_nucleo($nuc_outro) === true);
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_tx);
verifica("Responsavel Financas do Nucleo define no proprio", pode_definir_taxa_do_nucleo($nuc_tx) === true);
verifica("... e nao no de outro (nuc_id trocado na URL)", pode_definir_taxa_do_nucleo($nuc_outro) === false);
sessao_de_teste(array(PAP_RESP_NUCLEO), $nuc_tx);
verifica("Responsavel por Nucleo nao define mais, nem no proprio", pode_definir_taxa_do_nucleo($nuc_tx) === false);
sessao_de_teste(array(PAP_RESP_ENTREGA), $nuc_tx);
verifica("Responsavel Entrega nao define", pode_definir_taxa_do_nucleo($nuc_tx) === false);
sessao_de_teste(array(), $nuc_tx);
verifica("sem papel nenhum, nao", pode_definir_taxa_do_nucleo($nuc_tx) === false);

// O que se aceita, como Responsável Finanças do Núcleo do $nuc_tx e com o autor real na sessão.
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_tx);
$_SESSION['usr.id'] = $usr_t;
$MSG_VALOR = "A taxa do núcleo vai de 0% a 10%, em números inteiros.";
$MSG_DATA  = "Escolha agora, ou um dia a partir de amanhã: a taxa só vale para chamadas que ainda vão abrir.";
foreach (array('-1', '11', '1,5', '1.5', '2,0', '', 'dois') as $ruim)
    verifica("valor '$ruim' recusado", registra_taxa_do_nucleo($nuc_tx, $ruim, 'agora') === $MSG_VALOR,
        var_export(registra_taxa_do_nucleo($nuc_tx, $ruim, 'agora'), true));
$hoje   = valor_escalar("SELECT CURDATE()");
$amanha = valor_escalar("SELECT CURDATE() + INTERVAL 1 DAY");
$ontem  = valor_escalar("SELECT CURDATE() - INTERVAL 1 DAY");
foreach (array($hoje, $ontem, '2027-02-30', 'amanha') as $ruim)
    verifica("inicio '$ruim' recusado", registra_taxa_do_nucleo($nuc_tx, '2', $ruim) === $MSG_DATA);
verifica("nuc_id de outro nucleo na URL: recusado",
    registra_taxa_do_nucleo($nuc_outro, '2', 'agora') === "Sem permissão para mudar a taxa deste núcleo.");
verifica("nada foi gravado pelas recusas",
    (int)valor_escalar("SELECT COUNT(*) FROM nucleotaxas WHERE nuctx_nuc IN ($nuc_tx, $nuc_outro)") === 0);

$id_agora = registra_taxa_do_nucleo($nuc_tx, ' 2 ', 'agora');
verifica("' 2 ' agora: 0.02, relogio do banco, autor da sessao",
    is_int($id_agora)
    && (float)valor_escalar("SELECT nuctx_percentual FROM nucleotaxas WHERE nuctx_id = " . (int)$id_agora) == 0.02
    && abs(strtotime(valor_escalar("SELECT nuctx_vigencia FROM nucleotaxas WHERE nuctx_id = " . (int)$id_agora))
           - strtotime(valor_escalar("SELECT NOW()"))) <= 2
    && (int)valor_escalar("SELECT nuctx_usr FROM nucleotaxas WHERE nuctx_id = " . (int)$id_agora) === (int)$usr_t,
    var_export($id_agora, true));
$id_amanha = registra_taxa_do_nucleo($nuc_tx, '03', $amanha);
verifica("'03' para amanha: a partir da meia-noite",
    is_int($id_amanha)
    && valor_escalar("SELECT nuctx_vigencia FROM nucleotaxas WHERE nuctx_id = " . (int)$id_amanha) === "$amanha 00:00:00",
    var_export($id_amanha, true));
verifica("0 e 10 aceitos", is_int(registra_taxa_do_nucleo($nuc_tx, '0', $amanha))
                        && is_int(registra_taxa_do_nucleo($nuc_tx, '10', $amanha)));

$s = situacao_da_taxa_do_nucleo($nuc_tx);
verifica("situacao: 2% em vigor; para amanha vale o ultimo registro (10%); quatro no historico",
    is_array($s) && $s['em_vigor']['id'] === $id_agora && count($s['agendadas']) === 1
    && $s['agendadas'][0]['percentual'] == 0.10 && count($s['historico']) === 4,
    json_encode($s));
verifica("situacao: o historico vem do mais novo para o mais velho, com quem registrou",
    is_array($s) && $s['historico'][3]['id'] === $id_agora && $s['historico'][0]['percentual'] == 0.10
    && $s['historico'][3]['usr_nome_curto'] === 'tconta');

sessao_de_teste(array(PAP_ADM), $nuc_tx);
verifica("nucleo arquivado e recusado", registra_taxa_do_nucleo($nuc_arq, '2', 'agora') === "Este núcleo está arquivado.");
verifica("nucleo inexistente e recusado", registra_taxa_do_nucleo(99999999, '2', 'agora') === "Núcleo não encontrado.");

$_SESSION = $sessao_antes_tx;

// ---------------------------------------------------------------------------
echo "\ntaxa do nucleo: debito\n";
// ---------------------------------------------------------------------------
// Núcleos próprios da seção, com o acréscimo começando antes da abertura da chamada.
$nuc_d2 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucd2', 'Nucleo +2', 0)");
$nuc_d4 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucd4', 'Nucleo +4', 0)");
insere("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES ($nuc_d2, 0.02, NOW() - INTERVAL 20 DAY, 1, NOW())");
insere("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES ($nuc_d4, 0.04, NOW() - INTERVAL 20 DAY, 1, NOW())");

$cha_dn = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil, cha_aplica_taxa_nucleo)
    VALUES (1, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY, 0.05, NOW() + INTERVAL 5 DAY, 1)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_dn, 1, 2)");
$ped_dn = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t, 1, $nuc_d2, $cha_dn, '1')");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue) VALUES ($ped_dn, 1, 2, 2)");
$ped_dn2 = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t2, 0, $nuc_d2, $cha_dn, '1')");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue) VALUES ($ped_dn2, 1, 2, 2)");

function linha_do_debito_tx($deb, $cha)
{
    foreach ((array)$deb as $l) if ((int)$l['cha_id'] === (int)$cha) return $l;
    return null;
}

$e_tx = round(2 * $preco_hoje, 2);
$x_tx = valores_da_taxa($e_tx, array('rede' => 0.05, 'nucleo' => 0.02));

$l_tx = linha_do_debito_tx(debitos_derivados($usr_t), $cha_dn);
verifica("debito derivado com acrescimo: entregue + total de 5% + 2%",
    is_array($l_tx) && $l_tx['valor'] == round($e_tx + $x_tx['total'], 2) && $l_tx['taxa'] == $x_tx['total']
    && isset($l_tx['taxa_rede'], $l_tx['taxa_nucleo'])
    && $l_tx['taxa_rede'] == $x_tx['rede'] && $l_tx['taxa_nucleo'] == $x_tx['nucleo'],
    json_encode($l_tx) . " esperado " . json_encode($x_tx) . " sobre $e_tx");

$l_tx2 = linha_do_debito_tx(debitos_derivados($usr_t2), $cha_dn);
verifica("nao associado nao paga acrescimo",
    is_array($l_tx2) && $l_tx2['taxa'] === 0.0 && isset($l_tx2['taxa_nucleo']) && $l_tx2['taxa_nucleo'] === 0.0,
    json_encode($l_tx2));

$m_tx = linha_mat(debitos_a_materializar($cha_dn), $usr_t);
verifica("a previa do fechamento bate com o derivado, acrescimo incluido",
    is_array($m_tx) && is_array($l_tx) && isset($m_tx['taxa_nucleo'], $m_tx['taxa_rede'])
    && $m_tx['valor'] == $l_tx['valor'] && $m_tx['taxa'] == $l_tx['taxa']
    && $m_tx['taxa_rede'] == $l_tx['taxa_rede'] && $m_tx['taxa_nucleo'] == $l_tx['taxa_nucleo'],
    json_encode($m_tx));

// Foco da revisão 1: quem troca de núcleo com a chamada aberta leva o pedido junto
// (cestante.php:165-170), e o pedido passa ao acréscimo do núcleo novo.
executa_sql("UPDATE pedidos SET ped_nuc = $nuc_d4 WHERE ped_id = $ped_dn");
$x_tx4 = valores_da_taxa($e_tx, array('rede' => 0.05, 'nucleo' => 0.04));
$l_tx4 = linha_do_debito_tx(debitos_derivados($usr_t), $cha_dn);
$m_tx4 = linha_mat(debitos_a_materializar($cha_dn), $usr_t);
verifica("pedido que muda de nucleo leva o acrescimo do nucleo novo",
    is_array($l_tx4) && isset($l_tx4['taxa_nucleo']) && $l_tx4['taxa_nucleo'] == $x_tx4['nucleo']
    && is_array($m_tx4) && isset($m_tx4['taxa_nucleo']) && $m_tx4['taxa_nucleo'] == $x_tx4['nucleo'],
    json_encode($l_tx4) . " / " . json_encode($m_tx4));

executa_sql("UPDATE chamadas SET cha_aplica_taxa_nucleo = 0 WHERE cha_id = $cha_dn");
$l_tx0 = linha_do_debito_tx(debitos_derivados($usr_t), $cha_dn);
verifica("chamada que nao aplica: debito igual ao de hoje",
    is_array($l_tx0) && isset($l_tx0['taxa_nucleo']) && $l_tx0['taxa_nucleo'] === 0.0
    && $l_tx0['valor'] == round($e_tx + round($e_tx * 0.05, 2), 2),
    json_encode($l_tx0));

// O congelado grava o total, acréscimo incluído: o prazo já passou, então materializa.
$cha_dc = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil, cha_aplica_taxa_nucleo)
    VALUES (1, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY, 0.05, NOW() - INTERVAL 1 DAY, 1)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_dc, 1, 2)");
$ped_dc = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($usr_t, 1, $nuc_d2, $cha_dc, '1')");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue) VALUES ($ped_dc, 1, 2, 2)");
$mat_dc = materializa_debitos_da_chamada($cha_dc);
$congelado_dc = valor_escalar("SELECT ABS(l.lan_valor) FROM transacoes t
    JOIN lancamentos l ON l.lan_tra = t.tra_id
    JOIN contas c ON c.con_id = l.lan_con AND c.con_tipo = 'cestante' AND c.con_usr = $usr_t
    WHERE t.tra_tipo = 'debito_entrega' AND t.tra_cha = $cha_dc");
verifica("o debito congelado grava o total com o acrescimo",
    is_array($mat_dc) && $mat_dc['lancados'] === 1 && round((float)$congelado_dc, 2) == round($e_tx + $x_tx['total'], 2),
    var_export($mat_dc, true) . " congelado=" . var_export($congelado_dc, true));

// ---------------------------------------------------------------------------
echo "\ntaxa do nucleo: equilibrio e Rede\n";
// ---------------------------------------------------------------------------
// O mês da entrega vem do banco. A Rede se mede pela DIFERENÇA antes e depois do fixture:
// a cópia de produção pode ter acréscimos de verdade no mesmo mês, e as seções de cima
// também deixaram pedidos com acréscimo nele.
$ano_eq = (int)valor_escalar("SELECT YEAR(NOW() - INTERVAL 3 DAY)");
$mes_eq = (int)valor_escalar("SELECT MONTH(NOW() - INTERVAL 3 DAY)");
$rr_antes_eq = resultado_da_rede($ano_eq);

$nuc_e2 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuce2', 'Nucleo eq +2', 0)");
$nuc_e4 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuce4', 'Nucleo eq +4', 0)");
$nuc_e0 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuce0', 'Nucleo eq sem', 0)");
insere("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES ($nuc_e2, 0.02, NOW() - INTERVAL 20 DAY, 1, NOW())");
insere("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES ($nuc_e4, 0.04, NOW() - INTERVAL 20 DAY, 1, NOW())");

$usr_eq = array();
foreach (array('a', 'b', 'c', 'd') as $s)
    $usr_eq[$s] = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
        VALUES ('Teste Eq $s', 'teq$s', 'teq$s@dev.local', 'x', '0', 1)");

$cha_eq = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil, cha_aplica_taxa_nucleo)
    VALUES (1, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY, 0.05, NOW() + INTERVAL 5 DAY, 1)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_eq, 1, 2)");
foreach (array(array('a', 1, $nuc_e2, 3), array('b', 1, $nuc_e4, 5), array('c', 0, $nuc_e2, 4), array('d', 1, $nuc_e0, 1)) as $p)
{
    list($s, $assoc, $nuc_p, $qtd) = $p;
    $ped_eq = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
        VALUES (" . (int)$usr_eq[$s] . ", $assoc, $nuc_p, $cha_eq, '1')");
    insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
        VALUES ($ped_eq, 1, $qtd, $qtd)");
}

$n2_eq = valores_da_taxa(round(3 * $preco_hoje, 2), array('rede' => 0.05, 'nucleo' => 0.02));
$n4_eq = valores_da_taxa(round(5 * $preco_hoje, 2), array('rede' => 0.05, 'nucleo' => 0.04));

$r_e2 = resultado_do_nucleo($nuc_e2, $ano_eq, $mes_eq);
$rec_e2 = is_array($r_e2) ? $r_e2['receita'] : null;
verifica("equilibrio: a linha nova soma a parte do nucleo, pedido a pedido",
    is_array($rec_e2) && isset($rec_e2['taxa_nucleo']) && $rec_e2['taxa_nucleo'] == $n2_eq['nucleo'],
    json_encode($rec_e2) . " esperado " . $n2_eq['nucleo']);
verifica("a linha da taxa da Rede segue a conta de hoje",
    is_array($rec_e2) && $rec_e2['taxa'] == round(3 * $preco_hoje * 0.05, 2), json_encode($rec_e2));
// O fundo de reserva sai só da taxa da Rede (2 dos 5%); a taxa do núcleo fica inteira com ele, e
// o resultado desconta a reserva.
verifica("o fundo de reserva sai so da taxa da Rede, e a taxa do nucleo fica inteira",
    is_array($r_e2) && isset($r_e2['fundo_reserva']) && $r_e2['fundo_reserva'] == round(3 * $preco_hoje * 0.02, 2)
    && $rec_e2['taxa_nucleo'] == $n2_eq['nucleo']
    && round($r_e2['resultado'], 2) == round($rec_e2['total'] - $r_e2['fundo_reserva'] - $r_e2['custo']['total'], 2),
    json_encode(array(is_array($r_e2) && isset($r_e2['fundo_reserva']) ? $r_e2['fundo_reserva'] : 'sem a chave', $rec_e2)));
$soma_e2 = 0.0;
if (is_array($rec_e2)) foreach ($rec_e2 as $k => $val) if ($k !== 'total') $soma_e2 += $val;
verifica("o total da receita inclui a linha nova",
    is_array($rec_e2) && isset($rec_e2['taxa_nucleo']) && $rec_e2['total'] == round($soma_e2, 2), json_encode($rec_e2));
$r_e0 = resultado_do_nucleo($nuc_e0, $ano_eq, $mes_eq);
verifica("nucleo sem historico: linha zero",
    is_array($r_e0) && isset($r_e0['receita']['taxa_nucleo']) && $r_e0['receita']['taxa_nucleo'] === 0.0,
    is_array($r_e0) ? json_encode($r_e0['receita']) : var_export($r_e0, true));

$rr_eq = resultado_da_rede($ano_eq);
$m_eq  = (is_array($rr_eq) && isset($rr_eq['meses'][$mes_eq])) ? $rr_eq['meses'][$mes_eq] : null;
$m_ant = (is_array($rr_antes_eq) && isset($rr_antes_eq['meses'][$mes_eq])) ? $rr_antes_eq['meses'][$mes_eq] : null;
verifica("Rede: a linha dos nucleos cresce exatamente pela soma das linhas dos nucleos novos",
    is_array($m_eq) && is_array($m_ant) && isset($m_eq['taxa_nucleos'], $m_ant['taxa_nucleos'])
    && round($m_eq['taxa_nucleos'] - $m_ant['taxa_nucleos'], 2) == round($n2_eq['nucleo'] + $n4_eq['nucleo'], 2),
    json_encode($m_eq));
verifica("Rede: a receita do mes conta a linha nova",
    is_array($m_eq) && isset($m_eq['taxa_nucleos'])
    && $m_eq['receita'] == round($m_eq['associacao'] + $m_eq['taxa'] + $m_eq['margem_nao_associado']
        + $m_eq['margem_produto'] + $m_eq['outras'] + $m_eq['receitas_rede'] + $m_eq['taxa_nucleos'], 2),
    json_encode($m_eq));
verifica("Rede: o total do ano tambem traz a linha",
    is_array($rr_eq) && isset($rr_eq['ano_total']['taxa_nucleos']));

// O FUNDO DE RESERVA NÃO SAI DA TAXA DO NÚCLEO, nem quando a taxa da Rede é menor que 2%. Com 5%
// da Rede e +2% do núcleo, uma reserva calculada sobre a soma das taxas daria os mesmos 2% da conta
// certa; com 1% da Rede e +2% do núcleo, a certa é 1% (a taxa da Rede inteira) e a errada seria 2%.
// Nenhuma chamada usa 1% hoje: o caso existe para separar as duas contas.
$nuc_e1 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuce1', 'Nucleo eq 1% +2', 0)");
insere("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES ($nuc_e1, 0.02, NOW() - INTERVAL 20 DAY, 1, NOW())");
$cha_e1 = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil, cha_aplica_taxa_nucleo)
    VALUES (1, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY, 0.01, NOW() + INTERVAL 5 DAY, 1)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_e1, 1, 2)");
$ped_e1 = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES (" . (int)$usr_eq['a'] . ", 1, $nuc_e1, $cha_e1, '1')");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue) VALUES ($ped_e1, 1, 3, 3)");
$n1_eq = valores_da_taxa(round(3 * $preco_hoje, 2), array('rede' => 0.01, 'nucleo' => 0.02));
$r_e1  = resultado_do_nucleo($nuc_e1, $ano_eq, $mes_eq);
verifica("com 1% da Rede e +2% do nucleo, o fundo de reserva e 1% (a taxa da Rede), e a do nucleo fica inteira",
    is_array($r_e1) && isset($r_e1['fundo_reserva']) && $r_e1['fundo_reserva'] == round(3 * $preco_hoje * 0.01, 2)
    && $r_e1['receita']['taxa_nucleo'] == $n1_eq['nucleo'],
    is_array($r_e1) ? json_encode(array($r_e1['fundo_reserva'], $r_e1['receita'])) : var_export($r_e1, true));

// ---------------------------------------------------------------------------
echo "\ntaxa do nucleo: o que as telas imprimem\n";
// ---------------------------------------------------------------------------
verifica("rotulo sem acrescimo e o de hoje",
    rotulo_da_taxa(array('rede' => 0.05, 'nucleo' => 0.0)) === "taxa de 5% para associado");
verifica("rotulo com acrescimo explica a soma",
    rotulo_da_taxa(array('rede' => 0.05, 'nucleo' => 0.02)) === "taxa de 7% para associado (5% da Rede + 2% do núcleo)",
    rotulo_da_taxa(array('rede' => 0.05, 'nucleo' => 0.02)));
$l1 = linhas_da_taxa(100.00, array('rede' => 0.05, 'nucleo' => 0.0));
verifica("sem acrescimo: uma linha, a de hoje",
    count($l1) === 1 && $l1[0]['texto'] === "taxa de 5% para associado" && $l1[0]['valor'] == 5.00, json_encode($l1));
$l2 = linhas_da_taxa(100.00, array('rede' => 0.05, 'nucleo' => 0.02));
verifica("com acrescimo: a da Rede e a do nucleo",
    count($l2) === 2 && $l2[0]['texto'] === "taxa da Rede de 5% para associado" && $l2[0]['valor'] == 5.00
    && $l2[1]['texto'] === "taxa do núcleo de 2% para associado" && $l2[1]['valor'] == 2.00, json_encode($l2));
$l3 = linhas_da_taxa(0.10, array('rede' => 0.05, 'nucleo' => 0.02));
verifica("base pequena: a linha do nucleo aparece com 0,00", count($l3) === 2 && $l3[1]['valor'] == 0.0, json_encode($l3));
verifica("Campanha (0%): uma linha de 0%, como hoje",
    linhas_da_taxa(50.00, array('rede' => 0.0, 'nucleo' => 0.0)) == array(array('texto' => "taxa de 0% para associado", 'valor' => 0.0)));

// ---------------------------------------------------------------------------
echo "\ntaxa do nucleo: historico ilegivel e null em todo consumidor de dinheiro\n";
// ---------------------------------------------------------------------------
// CONTRATO do módulo: sem o histórico, nenhuma conta de dinheiro sai — null, e a tela
// mostra erro. Um consumidor que perdesse o seu `if ($historico === null)` cobraria sem o
// acréscimo, calado. A sombra tira nuctx_percentual, e a leitura do histórico é recusada;
// as outras consultas de cada função rodam normalmente.
executa_sql("CREATE TEMPORARY TABLE nucleotaxas (
    nuctx_id int(10) unsigned NOT NULL, nuctx_nuc mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_deb  = debitos_derivados($usr_t);
$sombra_mat  = debitos_a_materializar($cha_eq);
$sombra_nuc  = resultado_do_nucleo($nuc_e2, $ano_eq, $mes_eq);
$sombra_rede = resultado_da_rede($ano_eq);
$sombra_bal  = balanco_da_chamada($cha_eq);
executa_sql("DROP TEMPORARY TABLE nucleotaxas");
verifica("historico ilegivel: o debito derivado e null", $sombra_deb === null, gettype($sombra_deb));
verifica("historico ilegivel: a previa do fechamento e null", $sombra_mat === null, gettype($sombra_mat));
verifica("historico ilegivel: o equilibrio do nucleo e null", $sombra_nuc === null, gettype($sombra_nuc));
verifica("historico ilegivel: o resultado da Rede e null", $sombra_rede === null, gettype($sombra_rede));
verifica("historico ilegivel: a Conferencia em R\$ e null", $sombra_bal === null, gettype($sombra_bal));
verifica("e com o historico de volta, as cinco respondem",
    is_array(debitos_derivados($usr_t)) && is_array(debitos_a_materializar($cha_eq))
    && is_array(resultado_do_nucleo($nuc_e2, $ano_eq, $mes_eq)) && is_array(resultado_da_rede($ano_eq))
    && is_array(balanco_da_chamada($cha_eq)));


// ============================================================================
// CORREÇÃO NA AVALIAÇÃO (até 31/12/2026): docs/superpowers/specs/2026-11-30-correcao-na-avaliacao-design.md
// ============================================================================
// A sessão é guardada aqui e devolvida no fim do bloco: os testes de permissão abaixo ligam
// papéis, e o "caminho de producao", depois do rollback, confere que nenhum usuário de fixture
// sobrou na sessão.
$sessao_cna = isset($_SESSION) ? $_SESSION : array();

echo "\ncorrecao na avaliacao: esquema\n";
verifica("transacoes tem tra_provisorio, default 0",
    valor_escalar("SELECT COLUMN_DEFAULT FROM information_schema.columns WHERE table_schema = DATABASE()
                   AND table_name = 'transacoes' AND column_name = 'tra_provisorio'") === '0');
verifica("transacoes_historico existe com as 7 colunas",
    (int)valor_escalar("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                        AND table_name = 'transacoes_historico'") === 7);

echo "\ncorrecao na avaliacao: prazo, retrato e historico\n";
$tem_cl = function_exists('correcao_livre');
$tem_rt = function_exists('retrato_da_transacao') && function_exists('grava_historico');

// A despesa da Rede de teste: 100,00 rateados 60/40 entre os dois primeiros núcleos das quotas de
// hoje, saindo de uma conta de origem DESTA seção. A $con_origem de mais acima não serve: no meio
// da suíte há trechos que desfazem a transação e recomeçam, e a conta já não existe aqui.
$con_ori_cna = cria_conta('rede', array('con_nome' => 'Rede Origem Correcao', 'con_chave' => 'rede_origem_correcao'));
if (!$con_ori_cna) $con_ori_cna = valor_escalar("SELECT con_id FROM contas WHERE con_chave = 'rede_origem_correcao'");
$q_cna   = array_keys((array)quotas_de_rateio());
$tra_cna = (count($q_cna) >= 2 && $con_ori_cna)
    ? lanca_despesa_da_rede('2026-10-05', 'sistemas', 100.00, $con_ori_cna, 'Ação de março',
                            array($q_cna[0] => 60.00, $q_cna[1] => 40.00))
    : null;
verifica("fixture: a despesa da Rede de teste foi lancada", $tra_cna > 0, var_export($tra_cna, true));

verifica("prazo: 31/12/2026 ainda vale", $tem_cl && correcao_livre('2026-12-31') === true);
verifica("prazo: 01/01/2027 ja nao vale", $tem_cl && correcao_livre('2027-01-01') === false);
verifica("prazo: sem argumento e o dia de hoje no fuso do app",
    $tem_cl && correcao_livre() === correcao_livre(date('Y-m-d')));
verifica("prazo: data malformada nega", $tem_cl && correcao_livre('31/12/2026') === false
    && correcao_livre(array('2026-12-01')) === false);

$ret = $tem_rt ? retrato_da_transacao($tra_cna) : null;
verifica("retrato traz a transacao, as duas pernas e o rateio",
    $ret && $ret['transacao']['tra_tipo'] === 'despesa_rede' && count($ret['pernas']) === 2 && count($ret['rateios']) === 2,
    var_export($ret, true));
verifica("historico grava e o JSON volta igual, com acento",
    $tem_rt && grava_historico($tra_cna, 'corrigido', $ret, 'teste') === true
    && json_decode((string)valor_escalar("SELECT trh_antes FROM transacoes_historico WHERE trh_tra = " . (int)$tra_cna
                                         . " ORDER BY trh_id DESC LIMIT 1"), true)['transacao']['tra_historico'] === 'Ação de março');
verifica("o retrato vai escapado (\\u00e7), e cabe em utf8mb3",
    strpos((string)valor_escalar("SELECT trh_antes FROM transacoes_historico WHERE trh_tra = " . (int)$tra_cna
                                 . " ORDER BY trh_id DESC LIMIT 1"), chr(92) . 'u00e7') !== false);   // chr(92) é a barra: o texto escapado, e não o ç
verifica("historico guarda o motivo e quem fez",
    valor_escalar("SELECT CONCAT(trh_acao, '|', IFNULL(trh_motivo,''), '|', trh_usr) FROM transacoes_historico WHERE trh_tra = "
                  . (int)$tra_cna . " ORDER BY trh_id DESC LIMIT 1")
    === 'corrigido|teste|' . (int)(isset($_SESSION['usr.id']) ? $_SESSION['usr.id'] : 0));
verifica("historico recusa acao fora da lista", $tem_rt && grava_historico($tra_cna, 'sumiu', $ret) === false);
verifica("retrato de id inexistente e null", $tem_rt && retrato_da_transacao(999999999) === null);
verifica("retrato de id malformado e null", $tem_rt && retrato_da_transacao('1 abc') === null
    && retrato_da_transacao(array(1)) === null);

echo "\ncorrecao na avaliacao: valor que ainda podera ser alterado\n";
// Os núcleos A e B desta seção, cada um com caixa e um cestante. Servem às seções seguintes.
$nuc_a = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuccna_a', 'Nucleo correcao A', 0)");
$nuc_b = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuccna_b', 'Nucleo correcao B', 0)");
$cx_a  = conta_do_nucleo($nuc_a) ?: cria_conta('nucleo', array('con_nuc' => $nuc_a, 'con_nome' => 'Caixa correcao A'));
$cx_b  = conta_do_nucleo($nuc_b) ?: cria_conta('nucleo', array('con_nuc' => $nuc_b, 'con_nome' => 'Caixa correcao B'));
$usr_a1 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Cestante correcao A1','cnaa1','cna-a1@dev.local','x','0'," . (int)$nuc_a . ")");
$usr_b1 = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
    VALUES ('Cestante correcao B1','cnab1','cna-b1@dev.local','x','0'," . (int)$nuc_b . ")");
$con_a1 = conta_do_cestante($usr_a1, true);
$con_b1 = conta_do_cestante($usr_b1, true);
verifica("fixture: nucleos, caixas e cestantes da secao", $nuc_a && $nuc_b && $cx_a && $cx_b && $con_a1 && $con_b1,
    var_export(array($nuc_a, $nuc_b, $cx_a, $cx_b, $con_a1, $con_b1), true));

$prov = function ($id) { return (string)valor_escalar("SELECT tra_provisorio FROM transacoes WHERE tra_id = " . (int)$id); };
$d_prov   = lanca_movimento_nucleo($nuc_a, 'despesa', '2026-10-10 10:00:00', 45.00, null,
                array('categoria' => 'passagens', 'provisorio' => true));
$d_firme  = lanca_movimento_nucleo($nuc_a, 'despesa', '2026-10-11 10:00:00', 30.00, null,
                array('categoria' => 'passagens'));
$rep_prov = lanca_movimento_nucleo($nuc_a, 'repasse', '2026-10-12 10:00:00', 20.00, $con_ori_cna,
                array('provisorio' => true));
$dr_prov  = (count($q_cna) >= 1)
    ? lanca_despesa_da_rede('2026-10-13', 'sistemas', 50.00, $con_ori_cna, 'provisoria', array($q_cna[0] => 50.00), null, true)
    : null;
verifica("fixture: os quatro lancamentos", $d_prov && $d_firme && $rep_prov && $dr_prov,
    var_export(array($d_prov, $d_firme, $rep_prov, $dr_prov), true));
verifica("despesa do nucleo marcada nasce provisoria", $prov($d_prov) === '1');
verifica("despesa do nucleo sem marca nasce 0", $prov($d_firme) === '0');
verifica("repasse ignora a marca", $prov($rep_prov) === '0');
verifica("despesa da Rede marcada nasce provisoria", $prov($dr_prov) === '1');
verifica("despesa da Rede sem marca nasce 0", $prov($tra_cna) === '0');

echo "\ncorrecao na avaliacao: apagar\n";
$tem_ap = function_exists('apagaveis') && function_exists('pode_apagar_lancamento') && function_exists('apaga_lancamento');
$t_pg_cx = registra_pagamento($usr_a1, '2026-10-14 09:00:00', 25.00, $cx_a, null, null);
$t_pg_rd = registra_pagamento($usr_a1, '2026-10-15 09:00:00', 15.00, $con_ori_cna, null, null);
$t_desp  = $d_firme;                      // despesa de A, da seção anterior
$t_rep   = $rep_prov;                     // repasse de A para a conta da Rede da seção
$t_aj    = lanca_ajuste($cx_a, '2026-10-16 10:00:00', 5.00, 'ajuste de teste');
$t_ab    = lanca_abertura_da_conta($con_a1, -10.00);
$t_dr    = $tra_cna;                      // despesa da Rede 60/40
$t_deb   = lanca_transacao('2026-10-17 10:00:00', 'debito_entrega', $con_a1, $con_ori_cna, 12.00, 'entrega teste');
$t_est   = lanca_transacao('2026-10-17 11:00:00', 'estoque', $con_ori_cna, conta_de_contrapartida(), 7.00, 'estoque teste');
$todos_ap = array($t_pg_cx, $t_pg_rd, $t_desp, $t_rep, $t_aj, $t_ab, $t_dr, $t_deb, $t_est);
verifica("fixture: os nove lancamentos de tipos diferentes", count(array_filter($todos_ap, 'is_numeric')) === 9,
    var_export($todos_ap, true));

// Confere o conjunto INTEIRO: quem tem de entrar e, tão importante, quem tem de ficar de fora.
$so_estes = function ($ids) use ($todos_ap, $tem_ap) {
    if (!$tem_ap) return false;
    $a = apagaveis($todos_ap, '2026-12-01');
    foreach ($todos_ap as $t) if (isset($a[$t]) !== in_array($t, $ids)) return false;
    return true;
};

sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_a);
verifica("Rede apaga tudo menos o congelado",
    $so_estes(array($t_pg_cx, $t_pg_rd, $t_desp, $t_rep, $t_aj, $t_ab, $t_dr)));
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_a);
verifica("nucleo A apaga o que e dele, sem abertura nem despesa da Rede",
    $so_estes(array($t_pg_cx, $t_pg_rd, $t_desp, $t_rep, $t_aj)));
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_b);
verifica("nucleo B nao apaga nada de A", $so_estes(array()));
sessao_de_teste(array(), $nuc_a);
verifica("cestante comum nao apaga nada", $so_estes(array()));
sessao_de_teste(array(PAP_BETA_TESTER), $nuc_a);
verifica("so Beta Tester, sem papel de financas, nao apaga nada", $so_estes(array()));

sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_a);
verifica("depois do prazo ninguem apaga", $tem_ap && apagaveis($todos_ap, '2027-01-01') === array());
verifica("pode_apagar_lancamento concorda com apagaveis",
    $tem_ap && pode_apagar_lancamento($t_desp, '2026-12-01') === true && pode_apagar_lancamento($t_deb, '2026-12-01') === false);
verifica("ids malformados sao ignorados",
    $tem_ap && apagaveis(array('1 abc', array(9), -3, 0), '2026-12-01') === array() && apagaveis('nada', '2026-12-01') === array());

// UMA PERNA EM CADA NÚCLEO: o pagamento do cestante de B entrou no caixa de A. Nenhum dos dois núcleos
// alcança sozinho — só a Rede. E conta de cestante sem cadastro conta como de outro núcleo.
$t_viz = registra_pagamento($usr_b1, '2026-10-18 09:00:00', 13.00, $cx_a, null, null);
$con_fant = insere("INSERT INTO contas (con_tipo, con_usr) VALUES ('cestante', 999999990)");
$t_fant = lanca_transacao('2026-10-18 10:00:00', 'pagamento', $cx_a, $con_fant, 3.00, 'pagamento de conta sem cadastro');
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_a);
$viz_a = $tem_ap && pode_apagar_lancamento($t_viz, '2026-12-01');
$fant_a = $tem_ap && pode_apagar_lancamento($t_fant, '2026-12-01');
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_b);
$viz_b = $tem_ap && pode_apagar_lancamento($t_viz, '2026-12-01');
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_a);
$viz_r = $tem_ap && pode_apagar_lancamento($t_viz, '2026-12-01');
verifica("lancamento com perna em dois nucleos: nenhum dos dois apaga, so a Rede",
    $t_viz > 0 && !$viz_a && !$viz_b && $viz_r, var_export(array($t_viz, $viz_a, $viz_b, $viz_r), true));
verifica("conta de cestante sem cadastro conta como de outro nucleo", $t_fant > 0 && !$fant_a);

$con_pas_ap = conta_de_passagem();
$t_pas4 = $con_pas_ap ? lanca_movimento_nucleo($nuc_a, 'repasse', '2026-10-15 12:00:00', 10.00, $con_pas_ap,
    array('historico' => 'repasse para um custo da Rede (teste)')) : null;
if ($t_pas4)   // o mesmo repasse para a conta de passagem que a suíte faz na linha ~2256
    verifica("perna na conta de passagem marca o par",
        $tem_ap && apagaveis(array($t_pas4), '2026-12-01')[$t_pas4]['par_de_passagem'] === true
        && apagaveis(array($t_desp), '2026-12-01')[$t_desp]['par_de_passagem'] === false);

// O AVISO AO EXCLUIR (09/12/2026): a confirmação de excluir um pagamento que veio de um aviso diz o que vai acontecer.
// O aviso do cestante volta a esperar conferência; o do núcleo (o comprovante anexado ao registrar) sai junto, e o que
// já foi ao Drive fica lá. Os dois avisos são postos à mão nos pagamentos desta seção e tirados logo depois, antes de
// os testes abaixo excluírem esses pagamentos.
$pin_ces_ex = insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao, pin_tra, pin_usr_decisao, pin_dt_decisao, pin_origem)
    VALUES (" . (int)$usr_a1 . ", 25.00, '2026-10-13', 'aprovado', " . (int)$t_pg_cx . ", " . (int)$usr_a1 . ", NOW(), 'cestante')");
$pin_nuc_ex = insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao, pin_tra, pin_usr_decisao, pin_dt_decisao, pin_origem)
    VALUES (" . (int)$usr_a1 . ", 15.00, '2026-10-15', 'aprovado', " . (int)$t_pg_rd . ", " . (int)$usr_a1 . ", NOW(), 'nucleo')");
$ap_ex = $tem_ap ? apagaveis(array($t_pg_cx, $t_pg_rd, $t_desp), '2026-12-01') : array();
verifica("pagamento que veio de aviso do cestante: apagaveis traz o aviso, com o que foi informado",
    $pin_ces_ex && isset($ap_ex[$t_pg_cx]['aviso'])
    && $ap_ex[$t_pg_cx]['aviso'] === array('origem' => 'cestante', 'valor' => 25.0, 'dt' => '2026-10-13'),
    var_export(isset($ap_ex[$t_pg_cx]) ? $ap_ex[$t_pg_cx] : null, true));
verifica("pagamento registrado com comprovante anexado: o aviso é do núcleo",
    $pin_nuc_ex && isset($ap_ex[$t_pg_rd]['aviso']['origem']) && $ap_ex[$t_pg_rd]['aviso']['origem'] === 'nucleo',
    var_export(isset($ap_ex[$t_pg_rd]) ? $ap_ex[$t_pg_rd] : null, true));
verifica("lançamento sem aviso não traz aviso", isset($ap_ex[$t_desp]) && !isset($ap_ex[$t_desp]['aviso']));
$tem_txt_ex = function_exists('aviso_ao_excluir');
$txt_ces_ex = $tem_txt_ex ? aviso_ao_excluir(array('origem' => 'cestante', 'valor' => 25.0, 'dt' => '2026-10-13')) : null;
$txt_nuc_ex = $tem_txt_ex ? aviso_ao_excluir(array('origem' => 'nucleo', 'valor' => 15.0, 'dt' => '2026-10-15')) : null;
verifica("o texto do aviso do cestante diz que ele volta para conferência, com o valor e o dia informados",
    is_string($txt_ces_ex) && strpos($txt_ces_ex, 'volta a esperar conferência') !== false
    && strpos($txt_ces_ex, 'veio de um informe do cestante. Ao excluir, o informe volta') !== false
    && strpos($txt_ces_ex, 'R$ 25,00') !== false && strpos($txt_ces_ex, '13/10') !== false, var_export($txt_ces_ex, true));
verifica("o texto do aviso do núcleo diz que o comprovante sai junto e que o que já foi ao Drive fica",
    is_string($txt_nuc_ex) && strpos($txt_nuc_ex, 'comprovante anexado') !== false && strpos($txt_nuc_ex, 'Drive') !== false,
    var_export($txt_nuc_ex, true));
verifica("sem aviso, ou com algo que não é aviso, não há texto",
    $tem_txt_ex && aviso_ao_excluir(null) === null && aviso_ao_excluir('x') === null
    && aviso_ao_excluir(array('origem' => 'outra')) === null && aviso_ao_excluir(array('valor' => 1.0)) === null);
require_once "/var/www/html/correcao.inc.php";   // o botão mora lá; a suíte o carrega de novo mais abaixo
ob_start();
if ($tem_ap) botao_apagar_lancamento($t_pg_cx, 'conta_cestante.php?usr_id=1', false, isset($ap_ex[$t_pg_cx]['aviso']) ? $ap_ex[$t_pg_cx]['aviso'] : null);
$bot_ces_ex = ob_get_clean();
ob_start();
if ($tem_ap) botao_apagar_lancamento($t_desp, 'conta_nucleo.php', false);
$bot_sem_ex = ob_get_clean();
verifica("a confirmação de excluir mostra o texto do aviso, e só quando há aviso",
    is_string($txt_ces_ex) && strpos($bot_ces_ex, h($txt_ces_ex)) !== false && strpos($bot_sem_ex, 'volta a esperar conferência') === false);
executa_sql("DELETE FROM pagamentos_informados WHERE pin_id IN (" . (int)$pin_ces_ex . ", " . (int)$pin_nuc_ex . ")");

$saldo_antes_ap  = saldo_da_conta($con_ori_cna);
$perna_origem_ap = (float)pernas_de($t_dr)[$con_ori_cna];
verifica("apagar a despesa da Rede some com transacao, pernas e rateio",
    $tem_ap && apaga_lancamento($t_dr, 'lançada em dobro', '2026-12-01') === true
    && valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_id = " . (int)$t_dr) === '0'
    && valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = " . (int)$t_dr) === '0'
    && valor_escalar("SELECT COUNT(*) FROM rateios WHERE rat_tra = " . (int)$t_dr) === '0');
$antes_ap = json_decode((string)valor_escalar("SELECT trh_antes FROM transacoes_historico WHERE trh_tra = " . (int)$t_dr
                                              . " AND trh_acao = 'apagado'"), true);
verifica("o historico guarda o retrato com o rateio e o motivo",
    valor_escalar("SELECT trh_motivo FROM transacoes_historico WHERE trh_tra = " . (int)$t_dr . " AND trh_acao = 'apagado'") === 'lançada em dobro'
    && is_array($antes_ap) && count($antes_ap['rateios']) === 2 && count($antes_ap['pernas']) === 2);
verifica("o saldo da conta de origem volta",
    abs(saldo_da_conta($con_ori_cna) - ($saldo_antes_ap - $perna_origem_ap)) < 0.005,
    "antes $saldo_antes_ap, perna $perna_origem_ap, depois " . saldo_da_conta($con_ori_cna));
verifica("apagar de novo o mesmo id da false", $tem_ap && apaga_lancamento($t_dr, null, '2026-12-01') === false);
verifica("congelado nao se apaga nem pela Rede", $tem_ap && apaga_lancamento($t_deb, null, '2026-12-01') === false
    && valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_id = " . (int)$t_deb) === '1');
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_b);
verifica("nucleo vizinho nao apaga, e nada some", $tem_ap && apaga_lancamento($t_pg_cx, null, '2026-12-01') === false
    && valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = " . (int)$t_pg_cx) === '2');
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_a);
verifica("o nucleo dono apaga o pagamento do proprio cestante", $tem_ap && apaga_lancamento($t_pg_cx, null, '2026-12-01') === true
    && valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_id = " . (int)$t_pg_cx) === '0');

echo "\ncorrecao na avaliacao: corrigir despesa do nucleo\n";
$tem_edn = function_exists('edita_despesa_do_nucleo');
$t_d5 = $d_prov;   // despesa de A: 45,00, passagens, com a marca de provisória
$edn  = function () use ($tem_edn) { return $tem_edn ? call_user_func_array('edita_despesa_do_nucleo', func_get_args()) : null; };

sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_a);
verifica("corrige valor, dia e categoria, e as duas pernas mudam juntas",
    $edn($t_d5, '2026-10-20', 52.30, 'expediente', 'motorista', 'valor real', '', false, '2026-12-01') === true
    && pernas_de($t_d5) == array($cx_a => 52.30, conta_de_contrapartida() => -52.30),
    var_export(pernas_de($t_d5), true));
verifica("a marca sai, a categoria muda e os carimbos entram",
    valor_escalar("SELECT CONCAT(tra_provisorio, '|', tra_categoria, '|', tra_favorecido, '|', LEFT(tra_dt, 10), '|',
                   tra_usr_alteracao IS NOT NULL AND tra_dt_alteracao IS NOT NULL) FROM transacoes WHERE tra_id = " . (int)$t_d5)
    === '0|expediente|motorista|2026-10-20|1');
$antes5 = json_decode((string)valor_escalar("SELECT trh_antes FROM transacoes_historico WHERE trh_tra = " . (int)$t_d5
                                            . " AND trh_acao = 'corrigido'"), true);
verifica("o historico guarda o valor e a marca antigos",
    is_array($antes5) && max(array_map(function ($p) { return abs($p['lan_valor']); }, $antes5['pernas'])) == 45.00
    && (string)$antes5['transacao']['tra_provisorio'] === '1');
verifica("a marca volta quando se pede",
    $edn($t_d5, '2026-10-20', 52.30, 'expediente', 'motorista', 'valor real', 'https://ex.org/r', true, '2026-12-01') === true
    && valor_escalar("SELECT CONCAT(tra_provisorio, '|', tra_comprovante) FROM transacoes WHERE tra_id = " . (int)$t_d5) === '1|https://ex.org/r');
verifica("categoria fora da lista recusa", $edn($t_d5, '2026-10-20', 1, 'inventada', '', '', '', false, '2026-12-01') === false);
verifica("valor zero recusa", $edn($t_d5, '2026-10-20', 0, 'passagens', '', '', '', false, '2026-12-01') === false);
verifica("dia no futuro recusa",
    $edn($t_d5, date('Y-m-d', strtotime('+2 days')), 1, 'passagens', '', '', '', false, '2026-12-01') === false);
verifica("dia malformado recusa", $edn($t_d5, '20/10/2026', 1, 'passagens', '', '', '', false, '2026-12-01') === false);
verifica("depois do prazo recusa", $edn($t_d5, '2026-10-20', 1, 'passagens', '', '', '', false, '2027-01-01') === false);
verifica("nao corrige repasse", $edn($t_rep, '2026-10-20', 1, 'passagens', '', '', '', false, '2026-12-01') === false);
verifica("e nada mudou nas recusas", pernas_de($t_d5) == array($cx_a => 52.30, conta_de_contrapartida() => -52.30));
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_b);
verifica("outro nucleo recusa", $edn($t_d5, '2026-10-20', 1, 'passagens', '', '', '', false, '2026-12-01') === false);
$comp_antes_rede = valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$t_d5);
$hist_antes_rede = valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$t_d5);
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_b);
verifica("a Rede corrige despesa de qualquer nucleo",
    $edn($t_d5, '2026-10-21', 50.00, 'passagens', '', '', '', false, '2026-12-01') === true
    && pernas_de($t_d5) == array($cx_a => 50.00, conta_de_contrapartida() => -50.00));
verifica("comprovante vazio grava NULL (antes havia um)", $comp_antes_rede === 'https://ex.org/r'
    && valor_escalar("SELECT tra_comprovante IS NULL FROM transacoes WHERE tra_id = " . (int)$t_d5) === '1');
verifica("descricao vazia volta ao rotulo da categoria (correcao do nucleo)", $hist_antes_rede === 'valor real'
    && valor_escalar("SELECT tra_historico FROM transacoes WHERE tra_id = " . (int)$t_d5) === categorias_de_despesa()['passagens']);

echo "\ncorrecao na avaliacao: despesa da Rede na janela\n";
$tem_re = function_exists('rateio_escalado');
verifica("setembro corrige dentro do prazo", despesa_da_rede_editavel('2026-09-15 10:00:00', '2026-11-30') === true);
verifica("setembro nao corrige depois do prazo", despesa_da_rede_editavel('2026-09-15 10:00:00', '2027-01-01') === false);
verifica("a regra de dois meses continua depois do prazo", despesa_da_rede_editavel('2026-12-10 10:00:00', '2027-01-05') === true);
verifica("antes do corte nao corrige nem dentro do prazo", despesa_da_rede_editavel('2013-12-31 10:00:00', '2026-11-30') === false);

$t_r6 = (count($q_cna) >= 3) ? lanca_despesa_da_rede('2026-09-15', 'sistemas', 100.00, $con_ori_cna, 'rateio 60/40',
            array($q_cna[0] => 60.00, $q_cna[1] => 40.00)) : null;
$t_r3 = (count($q_cna) >= 3) ? lanca_despesa_da_rede('2026-09-16', 'sistemas', 100.00, $con_ori_cna, 'rateio em tres',
            array($q_cna[0] => 33.33, $q_cna[1] => 33.33, $q_cna[2] => 33.34)) : null;
verifica("fixture: as duas despesas da Rede", $t_r6 > 0 && $t_r3 > 0, var_export(array($t_r6, $t_r3), true));
verifica("mesmo valor: rateio gravado intacto",
    $tem_re && rateio_escalado($t_r6, 100.00) == array($q_cna[0] => 60.00, $q_cna[1] => 40.00));
verifica("valor novo: as parcelas escalam",
    $tem_re && rateio_escalado($t_r6, 150.00) == array($q_cna[0] => 90.00, $q_cna[1] => 60.00));
verifica("tres parcelas fecham no centavo",
    $tem_re && abs(array_sum(rateio_escalado($t_r3, 50.00)) - 50.00) < 0.005, $tem_re ? json_encode(rateio_escalado($t_r3, 50.00)) : '');
verifica("rateio de despesa inexistente e null", $tem_re && rateio_escalado(999999999, 10) === null);

sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_a);
$arq_ok = executa_sql("UPDATE nucleos SET nuc_archive = 1 WHERE nuc_id = " . (int)$q_cna[1]) === true;
verifica("nucleo que saiu das quotas nao impede manter a divisao",
    $tem_re && $arq_ok && !isset(((array)quotas_de_rateio())[$q_cna[1]])
    && edita_despesa_da_rede($t_r6, '2026-09-15', 'sistemas', 100.00, $con_ori_cna, 'x', rateio_escalado($t_r6, 100.00),
                             'https://ex.org/c', false, '2026-11-30') === true);
executa_sql("UPDATE nucleos SET nuc_archive = 0 WHERE nuc_id = " . (int)$q_cna[1]);
verifica("o rateio gravado ficou como estava",
    rateio_da_despesa($t_r6) == array($q_cna[0] => 60.00, $q_cna[1] => 40.00), json_encode(rateio_da_despesa($t_r6)));
verifica("o comprovante passado continua gravado",
    valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$t_r6) === 'https://ex.org/c');
verifica("corrigir a despesa da Rede grava historico",
    valor_escalar("SELECT COUNT(*) FROM transacoes_historico WHERE trh_tra = " . (int)$t_r6 . " AND trh_acao = 'corrigido'") === '1');
verifica("a marca entra e sai na despesa da Rede",
    $tem_re && edita_despesa_da_rede($t_r6, '2026-09-15', 'sistemas', 100.00, $con_ori_cna, 'x', rateio_escalado($t_r6, 100.00),
                                     'https://ex.org/c', true, '2026-11-30') === true
    && valor_escalar("SELECT tra_provisorio FROM transacoes WHERE tra_id = " . (int)$t_r6) === '1'
    && edita_despesa_da_rede($t_r6, '2026-09-15', 'sistemas', 100.00, $con_ori_cna, 'x', rateio_escalado($t_r6, 100.00),
                             'https://ex.org/c', false, '2026-11-30') === true
    && valor_escalar("SELECT tra_provisorio FROM transacoes WHERE tra_id = " . (int)$t_r6) === '0');
verifica("depois do prazo, setembro nao se corrige",
    $tem_re && edita_despesa_da_rede($t_r6, '2026-09-15', 'sistemas', 100.00, $con_ori_cna, 'x', rateio_escalado($t_r6, 100.00),
                                     null, false, '2027-01-01') === false);

// DEPOIS DO PRAZO a caixa some do formulário, e a correção chega sem ela: null quer dizer "deixe como
// está". Sem isso, pôr em janeiro o comprovante de uma despesa provisória de dezembro apagaria a marca
// "não confirmado" sem ninguém ter confirmado o valor.
$t_dez = lanca_despesa_da_rede('2026-12-10', 'sistemas', 40.00, $con_ori_cna, 'dezembro provisoria', array($q_cna[0] => 40.00), null, true);
verifica("depois do prazo, corrigir sem a caixa (null) mantem a marca",
    $t_dez > 0 && edita_despesa_da_rede($t_dez, '2026-12-10', 'sistemas', 40.00, $con_ori_cna, 'dezembro provisoria',
                                        rateio_escalado($t_dez, 40.00), 'https://ex.org/janeiro', null, '2027-01-15') === true
    && valor_escalar("SELECT CONCAT(tra_provisorio, '|', tra_comprovante) FROM transacoes WHERE tra_id = " . (int)$t_dez) === '1|https://ex.org/janeiro');

echo "\ncorrecao na avaliacao: corrigir abertura\n";
$tem_ea = function_exists('edita_abertura') && function_exists('sinal_de_exibicao');
// $t_ab: a abertura de a1 (-10,00), da seção "apagar" — e a única que a conta pode ter.
verifica("sinal de exibicao", $tem_ea && sinal_de_exibicao('nucleo') === -1 && sinal_de_exibicao('rede') === -1
    && sinal_de_exibicao('cestante') === 1 && sinal_de_exibicao('produtor') === 1);
verifica("sinal de exibicao desconhecido e null, e o endpoint recusa",
    $tem_ea && sinal_de_exibicao(null) === null && sinal_de_exibicao('sistema') === null && sinal_de_exibicao('') === null);
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_a);
verifica("Rede corrige a abertura e as duas pernas mudam",
    $tem_ea && edita_abertura($t_ab, -300.00, '2026-12-01') === true
    && pernas_de($t_ab) == array($con_a1 => -300.00, conta_de_contrapartida() => 300.00), var_export(pernas_de($t_ab), true));
verifica("a abertura pode trocar de sinal (devia, passa a ter credito)",
    $tem_ea && edita_abertura($t_ab, 25.50, '2026-12-01') === true
    && pernas_de($t_ab) == array($con_a1 => 25.50, conta_de_contrapartida() => -25.50));
verifica("corrigir a abertura grava historico e carimbo",
    valor_escalar("SELECT COUNT(*) FROM transacoes_historico WHERE trh_tra = " . (int)$t_ab . " AND trh_acao = 'corrigido'") === '2'
    && valor_escalar("SELECT tra_usr_alteracao IS NOT NULL AND tra_dt_alteracao IS NOT NULL FROM transacoes WHERE tra_id = " . (int)$t_ab) === '1');
verifica("abertura zero recusa", $tem_ea && edita_abertura($t_ab, 0, '2026-12-01') === false);
verifica("depois do prazo recusa", $tem_ea && edita_abertura($t_ab, -1, '2027-01-01') === false);
verifica("nao corrige o que nao e abertura", $tem_ea && edita_abertura($t_desp, -1, '2026-12-01') === false);
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), $nuc_a);
verifica("o nucleo nao corrige abertura", $tem_ea && edita_abertura($t_ab, -1, '2026-12-01') === false);
verifica("e nada mudou nas recusas", pernas_de($t_ab) == array($con_a1 => 25.50, conta_de_contrapartida() => -25.50),
    var_export(pernas_de($t_ab), true));
verifica("conta_da_abertura acha a conta do outro lado da contrapartida",
    function_exists('conta_da_abertura') && conta_da_abertura($t_ab) === (int)$con_a1
    && conta_da_abertura($t_desp) === null && conta_da_abertura('1 abc') === null);

echo "\ncorrecao na avaliacao: o que as marcas precisam saber\n";
$tem_mk = function_exists('ids_corrigidos') && function_exists('marca_provisoria');
verifica("selo e legenda dentro do prazo", $tem_mk
    && marca_provisoria('2026-12-31') === array('selo' => 'pode ser alterado', 'legenda' => 'inclui valor que ainda poderá ser alterado'));
verifica("selo e legenda depois do prazo", $tem_mk
    && marca_provisoria('2027-01-01') === array('selo' => 'não confirmado', 'legenda' => 'inclui valor não confirmado'));
verifica("ids_corrigidos acha a despesa corrigida, e so ela",
    $tem_mk && isset(ids_corrigidos(array($t_d5, $t_rep))[$t_d5]) && !isset(ids_corrigidos(array($t_d5, $t_rep))[$t_rep]));
verifica("ids_corrigidos com lista vazia ou lixo e vazio", $tem_mk && ids_corrigidos(array()) === array()
    && ids_corrigidos(array('x', -1)) === array() && ids_corrigidos('nada') === array());

// uma despesa provisória de A em outubro, e as duas despesas da Rede de outubro do primeiro núcleo
// das quotas: $dr_prov (provisória, da seção da marca) e uma firme
$d8 = lanca_movimento_nucleo($nuc_a, 'despesa', '2026-10-22 10:00:00', 12.00, null,
          array('categoria' => 'passagens', 'provisorio' => true));
$t_rfirme = lanca_despesa_da_rede('2026-10-23', 'sistemas', 30.00, $con_ori_cna, 'firme', array($q_cna[0] => 30.00));
verifica("fixture: despesa provisoria de A e despesa firme da Rede", $d8 > 0 && $t_rfirme > 0);

$fx8 = fluxo_de_caixa_mensal($nuc_a, 2026);
$l8  = $fx8 ? linha_do_fluxo($fx8, 'despesa:passagens') : null;
verifica("o fluxo marca o mes da despesa provisoria", $l8 && !empty($l8['provisorio'][10]), $l8 ? json_encode($l8['provisorio'] ?? null) : 'sem linha');
verifica("o fluxo nao marca mes sem provisoria", $l8 && isset($l8['provisorio']) && empty($l8['provisorio'][9]));
$l8e = $fx8 ? linha_do_fluxo($fx8, 'despesa:expediente') : null;
verifica("toda linha do fluxo traz a chave provisorio", $l8e && isset($l8e['provisorio']) && $l8e['provisorio'] === array());

$eq8 = resultado_do_nucleo($nuc_a, 2026, 10);
verifica("o equilibrio marca a categoria propria provisoria",
    $eq8 && !empty($eq8['custo']['provisorias']['passagens']) && empty($eq8['custo']['provisorias']['expediente']),
    $eq8 ? json_encode($eq8['custo']['provisorias'] ?? null) : 'null');
$eq8r = resultado_do_nucleo($q_cna[0], 2026, 10);
$lin_p = null; $lin_f = null;
if ($eq8r) foreach ($eq8r['custo']['rateio'] as $l) {
    if ((int)$l['tra_id'] === (int)$dr_prov)   $lin_p = $l;
    if ((int)$l['tra_id'] === (int)$t_rfirme) $lin_f = $l;
}
verifica("o equilibrio marca a linha de rateio provisoria, e so ela",
    $lin_p !== null && $lin_f !== null && ($lin_p['provisorio'] ?? null) === true && ($lin_f['provisorio'] ?? null) === false);
$ext8 = extrato_do_nucleo($nuc_a); $lin8 = null; $lin8f = null;
foreach ((array)$ext8 as $l) { if ((int)$l['tra_id'] === (int)$d8) $lin8 = $l; if ((int)$l['tra_id'] === (int)$t_desp) $lin8f = $l; }
verifica("o extrato do caixa traz a marca em cada linha",
    $lin8 !== null && $lin8f !== null && ($lin8['provisorio'] ?? null) === true && ($lin8f['provisorio'] ?? null) === false);
$dr11 = despesas_da_rede('2026-10-01 00:00:00', '2026-11-01 00:00:00'); $l11p = null; $l11f = null;
foreach ((array)$dr11 as $l) { if ((int)$l['tra_id'] === (int)$dr_prov) $l11p = $l; if ((int)$l['tra_id'] === (int)$t_rfirme) $l11f = $l; }
verifica("a lista de despesas da Rede traz a marca e a data da alteracao",
    $l11p !== null && $l11f !== null && ($l11p['provisorio'] ?? null) === true && ($l11f['provisorio'] ?? null) === false
    && array_key_exists('editado_em', $l11p));

// O resultado mensal do Caixa da Rede soma as despesas dos núcleos e as da Rede: marca o mês que tem
// alguma provisória, em cada uma das duas colunas, e o ano diz se houve alguma (pedido de 30/11).
$rr = resultado_da_rede(2026);
verifica("o resultado da Rede marca o mes com despesa da Rede provisoria, e so ele",
    is_array($rr) && !empty($rr['meses'][10]['provisorio_rede']) && empty($rr['meses'][9]['provisorio_rede']),
    is_array($rr) ? json_encode(array($rr['meses'][9]['provisorio_rede'] ?? null, $rr['meses'][10]['provisorio_rede'] ?? null)) : 'null');
verifica("o resultado da Rede marca o mes com despesa de nucleo provisoria",
    is_array($rr) && !empty($rr['meses'][10]['provisorio_nucleos']));
verifica("e o ano diz se houve alguma, nas duas colunas",
    is_array($rr) && !empty($rr['provisorio_ano']['rede']) && !empty($rr['provisorio_ano']['nucleos']));


$_SESSION = $sessao_cna;   // fim do bloco da correção na avaliação


// ---- arquivados em Pagamentos Cestantes ----
// O cadastro arquivado sumia da lista, e com ele o que a pessoa devia ou movimentava. Passa a
// aparecer, marcado, quando tem saldo no dia da tela ou movimento no mês dele.
echo "\narquivados com saldo ou movimento no mes aparecem em Pagamentos Cestantes\n";
$nuc_arq  = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('Nucleo arq','Nucleo dos arquivados','0')");
$nuc_arq2 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('Nucleo arq 2','Outro nucleo dos arquivados','0')");
$usr_arq = function ($nome, $arquivado, $nuc) {
    return insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
        VALUES ('" . $nome . " de teste','" . $nome . "','" . strtolower(str_replace(' ', '.', $nome)) . "@teste.local','x','"
        . ($arquivado ? 1 : 0) . "'," . (int)$nuc . ")");
};
$a_ativa    = $usr_arq('Arq Ativa',    false, $nuc_arq);
$a_devendo  = $usr_arq('Arq Devendo',  true,  $nuc_arq);
$a_mexeu    = $usr_arq('Arq Mexeu',    true,  $nuc_arq);
$a_antiga   = $usr_arq('Arq Antiga',   true,  $nuc_arq);
$a_vazia    = $usr_arq('Arq Vazia',    true,  $nuc_arq);
$a_derivada = $usr_arq('Arq Derivada', true,  $nuc_arq);
$a_outro    = $usr_arq('Arq Outro',    true,  $nuc_arq2);
$arq_ok = lanca_ajuste(conta_do_cestante($a_devendo, true), '2026-10-15', -80.00, 'associacao de teste') !== null
       && lanca_ajuste(conta_do_cestante($a_mexeu, true),   '2026-11-10', -50.00, 'debito de teste') !== null
       && lanca_ajuste(conta_do_cestante($a_mexeu, true),   '2026-11-12',  50.00, 'credito de teste') !== null
       && lanca_ajuste(conta_do_cestante($a_antiga, true),  '2026-09-10', -30.00, 'debito de teste') !== null
       && lanca_ajuste(conta_do_cestante($a_antiga, true),  '2026-09-20',  30.00, 'credito de teste') !== null
       && lanca_ajuste(conta_do_cestante($a_outro, true),   '2026-10-15', -20.00, 'debito de teste') !== null;
// a derivada não tem conta: só um pedido entregue numa chamada recente, que vira débito derivado
$cha_arq = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
    VALUES (1, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY, 0.10, NOW() + INTERVAL 5 DAY)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_arq, 1, 2)");
$ped_arq = insere("INSERT INTO pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
    VALUES ($a_derivada, 1, $nuc_arq, $cha_arq, '1')");
insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue) VALUES ($ped_arq, 1, 1, 1)");
verifica("fixture dos arquivados: ajustes gravados, e a derivada sem conta mas devendo",
    $arq_ok && conta_do_cestante($a_derivada) === null
    && (float)saldo_na_data(extrato_do_cestante($a_derivada), date('Y-m-d')) < -0.005);

// A derivada depende do dia em que a suíte roda; as listas por mês a deixam de fora.
$nomes_arq = function ($lista) {
    if (!is_array($lista)) return 'null';
    $o = array();
    foreach ($lista as $l) if ($l['usr_nome_curto'] !== 'Arq Derivada') $o[] = $l['usr_nome_curto'] . ($l['arquivado'] ? '*' : '');
    return implode(', ', $o);
};
$l_nov = cestantes_para_pagamentos($nuc_arq, '2026-11-30');
verifica("em 30/11: a ativa, a arquivada que deve e a que mexeu no mes, marcadas, na ordem do nome",
    $nomes_arq($l_nov) === 'Arq Ativa, Arq Devendo*, Arq Mexeu*', $nomes_arq($l_nov));
$l_dez = cestantes_para_pagamentos($nuc_arq, '2026-12-01');
verifica("em dezembro a que zerou e nao mexeu some; a que deve continua",
    $nomes_arq($l_dez) === 'Arq Ativa, Arq Devendo*', $nomes_arq($l_dez));
$l_set = cestantes_para_pagamentos($nuc_arq, '2026-09-15');
verifica("em setembro aparece a que mexeu em setembro, e nao a que so passou a dever em outubro",
    $nomes_arq($l_set) === 'Arq Antiga*, Arq Ativa', $nomes_arq($l_set));
$l_hoje = cestantes_para_pagamentos($nuc_arq, date('Y-m-d'));
$tem_derivada = false;
foreach ((array)$l_hoje as $l) if ((int)$l['usr_id'] === (int)$a_derivada && $l['arquivado'] === true) $tem_derivada = true;
verifica("arquivada sem conta, so com debito derivado, aparece marcada", $tem_derivada, $nomes_arq($l_hoje));
verifica("nucleo ou data que nao servem nao viram lista",
    cestantes_para_pagamentos('abc', '2026-11-30') === null && cestantes_para_pagamentos($nuc_arq, '30/11/2026') === null);
// a alavanca: `usuarios` sombreada por uma temporária sem as colunas — a consulta é recusada
executa_sql("CREATE TEMPORARY TABLE usuarios (x int) ENGINE=InnoDB");
$l_erro = cestantes_para_pagamentos($nuc_arq, '2026-11-30');
executa_sql("DROP TEMPORARY TABLE usuarios");
verifica("consulta que nao roda devolve null, e nao uma lista mais curta", $l_erro === null);
// a segunda alavanca: o extrato de um arquivado que não roda. ONLY_FULL_GROUP_BY recusa o débito
// derivado (agrupa por chamada) e não toca na consulta dos candidatos, que não agrupa nada. Sem a
// trava, o arquivado que deve sairia da lista calado — a lista mais curta que a tela não pode mostrar.
$sql_mode_antes_arq = valor_escalar("SELECT @@SESSION.sql_mode");
executa_sql("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY'");
$l_ext_erro = cestantes_para_pagamentos($nuc_arq, '2026-11-30');
executa_sql("SET SESSION sql_mode = " . prep_para_bd((string)$sql_mode_antes_arq));
verifica("extrato de arquivado que nao roda devolve null, e nao some com a pessoa da lista",
    $l_ext_erro === null, $nomes_arq($l_ext_erro));


// ---- o saldo dito em palavras, em Pagamentos Cestantes ----
echo "\no saldo em palavras: debito, credito, em dia\n";
verifica("quem deve aparece como debito, com o valor sem sinal",
    texto_do_saldo(-40) === "débito R$ 40,00" && texto_do_saldo(-1234.5) === "débito R$ 1.234,50");
verifica("credito e em dia continuam como estavam",
    texto_do_saldo(12.5) === "crédito R$ 12,50" && texto_do_saldo(0.004) === "em dia" && texto_do_saldo(-0.004) === "em dia");
verifica("saldo que nao se calculou nao vira em dia", texto_do_saldo(null) === "não foi possível calcular");


// ---- pagamento informado (etapa 1): o aviso de quem pagou, fora do razão até ser aprovado ----
// Spec: docs/superpowers/specs/2026-11-30-pagamento-informado-design.md
echo "\npagamento informado: esquema\n";
verifica("pagamentos_informados existe com as 17 colunas",
    (int)valor_escalar("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                        AND table_name = 'pagamentos_informados'") === 17);
// A ORIGEM DO AVISO (05/12/2026, bd/migracao-origem-do-aviso.sql): 'cestante', quem pagou informou; 'nucleo', quem
// registrou o pagamento anexou o comprovante, e o aviso já nasceu aprovado.
verifica("a origem do aviso: pin_origem varchar(8), obrigatória, 'cestante' por padrão",
    valor_escalar("SELECT CONCAT(column_type, ' ', is_nullable, ' ', IFNULL(column_default, 'null')) FROM information_schema.columns
                   WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados' AND column_name = 'pin_origem'")
    === 'varchar(8) NO cestante');
// O DESTINO INFORMADO (05/12/2026, bd/migracao-destino-no-informe.sql): o con_id que a pessoa escolheu e o que ela
// pagou, quando é despesa da Rede. As duas aceitam NULL: os avisos de antes não têm.
verifica("o destino e o que pagou: pin_destino como contas.con_id e pin_despesa até 200, os dois aceitando NULL",
    valor_escalar("SELECT GROUP_CONCAT(CONCAT(column_name, ' ', column_type, ' ', is_nullable) ORDER BY ordinal_position SEPARATOR '|')
                   FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados'
                   AND column_name IN ('pin_destino', 'pin_despesa')") === 'pin_destino mediumint(6) unsigned YES|pin_despesa varchar(200) YES');
verifica("o aviso nasce aguardando",
    valor_escalar("SELECT COLUMN_DEFAULT FROM information_schema.columns WHERE table_schema = DATABASE()
                   AND table_name = 'pagamentos_informados' AND column_name = 'pin_situacao'") === 'aguardando');
verifica("comprovantes_temporarios existe com as 4 colunas",
    (int)valor_escalar("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                        AND table_name = 'comprovantes_temporarios'") === 4);

echo "\npagamento informado: quem informa\n";
$sessao_pi  = $_SESSION;
$pap_fin_pi = (int)valor_escalar("SELECT pap_id FROM papeis WHERE pap_nome = " . prep_para_bd(PAP_RESP_FINANCAS_NUCLEO));
$nuc_pa = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucpi_a','Nucleo informado A',0)");
$nuc_pb = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucpi_b','Nucleo informado B',0)");
$cx_pa  = conta_do_nucleo($nuc_pa) ?: cria_conta('nucleo', array('con_nuc' => $nuc_pa, 'con_nome' => 'Caixa informado A'));
$pessoa_pi = function ($curto, $nuc, $arquivada = false) {
    return insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
        VALUES ('" . $curto . " de teste','" . $curto . "','" . $curto . "@teste.local','x','" . ($arquivada ? 1 : 0) . "'," . (int)$nuc . ")");
};
$fin_pa  = $pessoa_pi('pifin', $nuc_pa);                    // cuida das finanças do A
insere("INSERT INTO usuariopapeis (usrp_usr, usrp_pap, usrp_por_usr) VALUES ($fin_pa, $pap_fin_pi, $fin_pa)");
$ces_pa  = $pessoa_pi('pices', $nuc_pa);                    // quem paga, no A
$ces_pb  = $pessoa_pi('picesb', $nuc_pb);                   // quem paga, no B, que não tem ninguém no papel
$ces_arq = $pessoa_pi('picesarq', $nuc_pa, true);
$como_pi = function ($usr, $nuc, $papeis = array()) {      // todos os papéis desligados, depois os pedidos
    foreach (array(PAP_ADM, PAP_RESP_NUCLEO, PAP_RESP_PEDIDO, PAP_RESP_MUTIRAO, PAP_BETA_TESTER, PAP_ACOMPANHA_PRODUTOR,
                   PAP_ACOMPANHA_RELATORIOS, PAP_RESP_ENTREGA, PAP_RESP_FINANCAS, PAP_RESP_FINANCAS_NUCLEO) as $p)
        $_SESSION[$p] = in_array($p, $papeis, true);
    if ($usr === null) unset($_SESSION['usr.id']); else $_SESSION['usr.id'] = $usr;
    $_SESSION['usr.nuc'] = $nuc;
};
verifica("fixture: papel, núcleos, caixa e pessoas", $pap_fin_pi > 0 && $cx_pa && $fin_pa && $ces_pa && $ces_pb && $ces_arq);
// INFORMAR PAGAMENTO SEM LISTA DE NÚCLEOS (13/12/2026, a pedido da coordenação): todo cestante ativo informa, de qualquer
// núcleo, e sem exigir alguém no papel de finanças do núcleo — Finanças valida e aprova depois. A chave INFORMAR_PAGAMENTO
// continua: 'todos', 'beta' (só quem tem Beta Tester) ou desligado.
$tem_pi = function_exists('pode_informar_pagamento');
$pi = function ($chave) use ($tem_pi) { return $tem_pi ? pode_informar_pagamento($chave) : null; };
$como_pi($ces_pa, $nuc_pa);
verifica("chave em todos: o cestante ativo informa", $pi('todos') === true);
verifica("chave vazia ou desconhecida não abre", $pi('') === false && $pi('Todos') === false && $pi('sim') === false);
verifica("chave em beta sem Beta Tester não abre", $pi('beta') === false);
$como_pi($ces_pa, $nuc_pa, array(PAP_BETA_TESTER));
verifica("chave em beta com Beta Tester abre", $pi('beta') === true);
$como_pi(null, $nuc_pa, array(PAP_BETA_TESTER));
verifica("sem sessão não abre", $pi('todos') === false);
$como_pi(999999999, $nuc_pa);
verifica("cadastro que não existe não abre", $pi('todos') === false);
$como_pi($ces_pb, $nuc_pb);
verifica("núcleo sem ninguém no papel de finanças também informa (Finanças aprova)", $pi('todos') === true);
$como_pi($ces_arq, $nuc_pa);
verifica("cadastro arquivado não informa", $pi('todos') === false);
$como_pi($ces_pa, $nuc_pa);
executa_sql("CREATE TEMPORARY TABLE usuarios (x int) ENGINE=InnoDB");
$pi_quebrado = $pi('todos');
executa_sql("DROP TEMPORARY TABLE usuarios");
verifica("consulta que não roda nega", $pi_quebrado === false);
verifica("com a tabela de volta, abre de novo", $pi('todos') === true);
verifica("a lista de núcleos do informe e a nota de teste saíram", !function_exists('nucleos_que_informam')
    && !function_exists('nomes_dos_nucleos_que_informam') && !function_exists('frase_do_teste_do_informar'));
$como_pi($ces_pa, $nuc_pa);

$tem_or = function_exists('origem_do_proprio_site');
verifica("origem do próprio site passa, com e sem porta", $tem_or
    && origem_do_proprio_site('https://pedidos.exemplo.org', '', 'pedidos.exemplo.org')
    && origem_do_proprio_site('http://localhost:8084', '', 'localhost:8084'));
verifica("o esquema não conta: o navegador diz https e o proxy entrega http", $tem_or
    && origem_do_proprio_site('https://localhost:8084', '', 'localhost:8084'));
verifica("outro site, outra porta, host parecido ou origem nula recusa", $tem_or
    && !origem_do_proprio_site('https://outro.org', '', 'pedidos.exemplo.org')
    && !origem_do_proprio_site('https://pedidos.exemplo.org.outro.org', '', 'pedidos.exemplo.org')
    && !origem_do_proprio_site('http://localhost:9999', '', 'localhost:8084')
    && !origem_do_proprio_site('null', '', 'localhost:8084'));
verifica("sem Origin vale o Referer; Origin de fora não é salvo pelo Referer; sem os dois recusa", $tem_or
    && origem_do_proprio_site('', 'http://localhost:8084/informar_pagamento.php', 'localhost:8084')
    && !origem_do_proprio_site('https://outro.org', 'http://localhost:8084/x', 'localhost:8084')
    && !origem_do_proprio_site('', '', 'localhost:8084')
    && !origem_do_proprio_site(array('x'), null, 'localhost:8084'));

verifica("texto informado: sem emoji, espaços juntados, corte pelo caractere", function_exists('texto_informado')
    && texto_informado("  paguei 🌱 a   taxa ", 400) === 'paguei a taxa'
    && texto_informado(str_repeat('á', 401), 400) === str_repeat('á', 400)
    && texto_informado("\xff", 400) === '' && texto_informado(array('x'), 400) === '' && texto_informado(null, 400) === '');
verifica("valor em reais como a Rede escreve", function_exists('valor_digitado_em_reais')
    && valor_digitado_em_reais('80,00') === 80.0 && valor_digitado_em_reais('1.234,56') === 1234.56
    && valor_digitado_em_reais(' 80 ') === 80.0);
verifica("zero, negativo, texto e não-texto não são valor", function_exists('valor_digitado_em_reais')
    && valor_digitado_em_reais('0') === null && valor_digitado_em_reais('-5,00') === null
    && valor_digitado_em_reais('abc') === null && valor_digitado_em_reais('') === null
    && valor_digitado_em_reais(array('80')) === null);
$_SESSION = $sessao_pi;

echo "\npagamento informado: informar, cancelar e a lista\n";
$tem_inf = function_exists('informa_pagamento') && function_exists('cancela_aviso') && function_exists('avisos_do_cestante');
// A etapa 2 desligada de propósito (null, false): o settings.php local pode ter o script do Drive, e estes
// testes são os do aviso sem arquivo. O comprovante tem a seção dele, mais abaixo.
// O DESTINO (05/12/2026): quem informa diz para onde foi o dinheiro, numa lista dele — o caixa do núcleo dele, as
// contas da Rede, a despesa da Rede (a conta de passagem) e os produtores; os outros núcleos não. É obrigatório: os
// testes que não são do destino informam uma conta da Rede ($dest_ok); $dest = false quer dizer "o de sempre".
$tem_dest = function_exists('destinos_do_informe');
$grupos_pa = $tem_dest ? destinos_do_informe($ces_pa) : null;
$primeira_de = function ($grupos, $chave) {
    foreach ((array)$grupos as $g) if ($g['chave'] === $chave) foreach ($g['contas'] as $id => $r) return (string)$id;
    return null;
};
$dest_ok  = $primeira_de($grupos_pa, 'rede');
$dest_pas = $primeira_de($grupos_pa, 'passagem');
$inf = function ($v, $d, $o = '', $dest = false, $desp = null) use ($tem_inf, &$dest_ok) {
    return $tem_inf ? informa_pagamento($v, $d, $o, 'todos', null, false, $dest === false ? $dest_ok : $dest, $desp)
                    : array('ok' => null, 'mensagem' => '');
};
$hoje_br = date('d/m/Y');
$como_pi($ces_pa, $nuc_pa);
$tra_antes_pi = (int)valor_escalar("SELECT COUNT(*) FROM transacoes");
$r1 = $inf('80,00', $hoje_br, '  paguei 🌱 também a taxa ');
$p1 = !empty($r1['ok']) ? (int)$r1['pin_id'] : 0;
verifica("informar grava o aviso aguardando, com a observação limpa", $p1 > 0
    && valor_escalar("SELECT CONCAT(pin_usr,'|',pin_valor,'|',pin_dt,'|',pin_situacao,'|',pin_obs) FROM pagamentos_informados WHERE pin_id = $p1")
       === $ces_pa . '|80.00|' . date('Y-m-d') . '|aguardando|paguei também a taxa', json_encode($r1));
verifica("o aviso não mexe no razão", (int)valor_escalar("SELECT COUNT(*) FROM transacoes") === $tra_antes_pi);
// O FEEDBACK DE 13/12/2026 (a pedido da coordenação): depois de informar, a mensagem diz o valor e quem confirma.
verifica("a mensagem de sucesso diz o valor e quem confirma", is_array($r1) && $r1['mensagem']
    === 'Informe de R$ 80,00 enviado com sucesso. Ele aguarda a verificação de quem cuida das finanças do seu núcleo; o saldo muda depois disso.',
    json_encode($r1, JSON_UNESCAPED_UNICODE));
verifica("valor zero, negativo ou que não é número é recusado",
    $inf('0', $hoje_br)['ok'] === false && $inf('-5,00', $hoje_br)['ok'] === false && $inf('abc', $hoje_br)['ok'] === false);
verifica("dia antes do corte, no futuro ou impossível é recusado",
    $inf('10,00', date('d/m/Y', strtotime(substr(DATA_CORTE_FINANCEIRO, 0, 10) . ' -1 day')))['ok'] === false
    && $inf('10,00', date('d/m/Y', strtotime('+1 day')))['ok'] === false && $inf('10,00', '31/02/2026')['ok'] === false);
$ok4 = true;
for ($i = 1; $i <= 4; $i++) $ok4 = $ok4 && $inf($i . '0,00', $hoje_br)['ok'] === true;
$sexto = $inf('99,00', $hoje_br);
verifica("o sexto aviso aguardando é recusado", $ok4 && $sexto['ok'] === false && strpos($sexto['mensagem'], '5 informes esperando verificação') !== false, json_encode($sexto));
// desde 13/12/2026 o núcleo sem ninguém de finanças também informa (Finanças da Rede aprova); quem não pode é o cadastro arquivado
$como_pi($ces_pb, $nuc_pb);
verifica("o cestante de núcleo sem ninguém de finanças grava o informe", $inf('10,00', $hoje_br)['ok'] === true);
$como_pi($ces_arq, $nuc_pa);
verifica("quem não pode informar (cadastro arquivado) não grava", $inf('10,00', $hoje_br)['ok'] === false);
verifica("cancelar o aviso de outra pessoa não cancela", $tem_inf && cancela_aviso($p1) === false
    && valor_escalar("SELECT pin_situacao FROM pagamentos_informados WHERE pin_id = $p1") === 'aguardando');
insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($p1, 'image/png', 4, 'abcd')");
$como_pi($ces_pa, $nuc_pa);
verifica("quem informou cancela, e a cópia vai junto", $tem_inf && cancela_aviso($p1) === true
    && valor_escalar("SELECT pin_situacao FROM pagamentos_informados WHERE pin_id = $p1") === 'cancelado'
    && (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_temporarios WHERE cpt_pin = $p1") === 0);
verifica("o que não está aguardando não se cancela de novo", $tem_inf && cancela_aviso($p1) === false);
verifica("depois de cancelar, cabe um aviso novo", $inf('99,00', $hoje_br)['ok'] === true);
$l_pa = $tem_inf ? avisos_do_cestante($ces_pa) : null;
verifica("a lista traz os 5 aguardando primeiro e o cancelado depois", is_array($l_pa) && count($l_pa) === 6
    && $l_pa[0]['situacao'] === 'aguardando' && (float)$l_pa[0]['valor'] === 99.0 && $l_pa[5]['situacao'] === 'cancelado', json_encode($l_pa));
$ces_pa2 = $pessoa_pi('pices2', $nuc_pa);
for ($i = 1; $i <= 11; $i++)
    insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao, pin_dt_decisao)
            VALUES ($ces_pa2, $i, '2026-11-01', 'recusado', '2026-11-" . sprintf('%02d', $i) . " 10:00:00')");
$l11 = $tem_inf ? avisos_do_cestante($ces_pa2) : null;
verifica("dos decididos, só os 10 mais recentes", is_array($l11) && count($l11) === 10 && (float)$l11[0]['valor'] === 11.0, json_encode($l11));
verifica("id que não é id não vira consulta", $tem_inf && avisos_do_cestante('1 abc') === null);
$aa = function_exists('aviso_aguardando_de') ? aviso_aguardando_de($ces_pa) : null;
verifica("o aviso aguardando mais recente da pessoa", is_array($aa) && (float)$aa['valor'] === 99.0, json_encode($aa));
verifica("sem aviso aguardando é false", function_exists('aviso_aguardando_de') && aviso_aguardando_de($ces_pa2) === false);
verifica("a linha de quem pagou diz o estado", function_exists('linha_do_aviso_do_cestante')
    && linha_do_aviso_do_cestante(array('situacao' => 'aguardando')) === 'aguardando verificação'
    && linha_do_aviso_do_cestante(array('situacao' => 'recusado', 'dt_decisao' => '2026-11-03 10:00:00',
           'motivo' => 'o valor não confere com o comprovante')) === 'recusado em 03/11: o valor não confere com o comprovante'
    && linha_do_aviso_do_cestante(array('situacao' => 'cancelado', 'dt_decisao' => '2026-11-04 09:00:00')) === 'cancelado em 04/11'
    && linha_do_aviso_do_cestante(array('situacao' => 'aprovado', 'dt_decisao' => '2026-11-16 09:00:00', 'valor' => 120.0,
           'dt' => '2026-11-15', 'tra_valor' => 120.0, 'tra_dt' => '2026-11-15')) === 'confirmado em 16/11'
    && linha_do_aviso_do_cestante(array('situacao' => 'aprovado', 'dt_decisao' => '2026-11-16 09:00:00', 'valor' => 120.0,
           'dt' => '2026-11-15', 'tra_valor' => 110.0, 'tra_dt' => '2026-11-15')) === 'confirmado em 16/11, registrado como R$ 110,00 em 15/11');

// A FAIXA DO SALDO (05/12/2026): os avisos que pedem atenção — aguardando sempre; recusado e confirmado diferente do
// informado até 30 dias; confirmado igual e cancelado nunca.
$aav = function ($s, $dec = null, $extra = array()) {
    return array_merge(array('pin_id' => 1, 'valor' => 50.0, 'dt' => '2026-11-28', 'obs' => null, 'situacao' => $s,
        'motivo' => null, 'dt_registro' => '2026-11-28 10:00:00', 'dt_decisao' => $dec, 'tra_valor' => null, 'tra_dt' => null,
        'tem_copia' => false, 'drive' => null), $extra);
};
$h_aav = '2026-12-05';
$tem_aav = function_exists('avisos_que_pedem_atencao');
$sel = function ($l) use ($tem_aav, $h_aav) { return $tem_aav ? avisos_que_pedem_atencao($l, $h_aav) : 'sem a função'; };
verifica("faixa: aguardando entra sempre, mesmo de meses atrás", count((array)$sel(array($aav('aguardando', null, array('dt' => '2026-01-10'))))) === 1 && $tem_aav);
verifica("faixa: recusado há 30 dias entra; há 31, não",
    count((array)$sel(array($aav('recusado', '2026-11-05 09:00:00')))) === 1 && count((array)$sel(array($aav('recusado', '2026-11-04 09:00:00')))) === 0 && $tem_aav);
verifica("faixa: confirmado com outro valor ou outro dia, até 30 dias, entra",
    count((array)$sel(array($aav('aprovado', '2026-12-01 09:00:00', array('tra_valor' => 40.0, 'tra_dt' => '2026-11-28')),
                            $aav('aprovado', '2026-12-01 09:00:00', array('tra_valor' => 50.0, 'tra_dt' => '2026-11-27'))))) === 2 && $tem_aav);
verifica("faixa: confirmado igual ao informado não entra",
    $tem_aav && count((array)$sel(array($aav('aprovado', '2026-12-01 09:00:00', array('tra_valor' => 50.0, 'tra_dt' => '2026-11-28'))))) === 0);
verifica("faixa: cancelado não entra; vazio, null e o que não é lista dão array()",
    $tem_aav && count((array)$sel(array($aav('cancelado', '2026-12-04 09:00:00')))) === 0 && $sel(array()) === array() && $sel(null) === array() && $sel('x') === array());
$ordem_aav = $sel(array($aav('recusado', '2026-12-02 09:00:00', array('pin_id' => 7)), $aav('aguardando', null, array('pin_id' => 9))));
verifica("faixa: a ordem da lista se mantém", is_array($ordem_aav) && count($ordem_aav) === 2 && $ordem_aav[0]['pin_id'] === 7 && $ordem_aav[1]['pin_id'] === 9);
// A lista dos avisos que não carregou não vira faixa vazia calada (revisão final, 05/12/2026): no Saldo, quem tem aviso
// esperando não tem mais outro lugar onde olhar, e "nenhum aviso" seria a resposta errada a uma pergunta que não rodou.
$tem_fx = function_exists('faixa_de_avisos');
$faixa = function ($a) use ($tem_fx) { if (!$tem_fx) return 'sem a função'; ob_start(); faixa_de_avisos($a); return ob_get_clean(); };
$fx_null = $faixa(null);
verifica("faixa: lista que não carregou diz que não carregou, e não some",
    strpos($fx_null, 'Não foi possível carregar os seus informes de pagamento') !== false && strpos($fx_null, 'hidden-print') !== false, $fx_null);
verifica("faixa: lista vazia não mostra nada", $faixa(array()) === '');
// O feedback de 13/12/2026: o informe aguardando em destaque, num quadro azul com título, e a frase do saldo; o recusado
// e o confirmado diferente seguem na faixa de antes.
$fx2 = $faixa(array($aav('aguardando', null, array('pin_id' => 9, 'valor' => 72.5, 'dt' => '2026-11-03', 'destino_rotulo' => 'Caixa do núcleo A',
                                                    'tem_copia' => true)),
                    $aav('recusado', '2026-12-02 09:00:00', array('pin_id' => 7, 'motivo' => 'não achei o depósito'))));
verifica("faixa: o aguardando num quadro azul com o título Aguardando verificação", strpos($fx2, '<div id="ip-aguardando" class="alert alert-info hidden-print">') !== false
    && strpos($fx2, '<strong>Aguardando verificação</strong>') !== false, $fx2);
verifica("faixa: a linha do aguardando diz valor, dia e para onde, sem repetir o título", strpos($fx2, '<strong>R$ 72,50</strong> de 03/11 &middot; para Caixa do núcleo A') !== false
    && substr_count($fx2, 'aguardando verificação') === 0, $fx2);
verifica("faixa: o comprovante e o cancelar continuam no aguardando", strpos($fx2, 'comprovante_ver.php?pin=9') !== false
    && strpos($fx2, 'class="btn btn-default btn-xs ip-cancelar" data-pin="9"') !== false, $fx2);
verifica("faixa: a frase de que ainda não entra no saldo", strpos($fx2, 'Ainda não entra no saldo, que muda quando o pagamento for confirmado.') !== false, $fx2);
verifica("faixa: o recusado segue na faixa de antes, e o retorno do cancelar aparece uma vez", strpos($fx2, '<div id="ip-faixa" class="well well-sm hidden-print">') !== false
    && strpos($fx2, 'recusado em 02/12: não achei o depósito') !== false && substr_count($fx2, 'id="ip-lista-retorno"') === 1, $fx2);
$fx3 = $faixa(array($aav('recusado', '2026-12-02 09:00:00', array('pin_id' => 7))));
verifica("faixa: sem aguardando, sem o quadro azul", $fx3 !== '' && strpos($fx3, 'ip-aguardando') === false && strpos($fx3, 'Aguardando verificação') === false, $fx3);
$fx4 = $faixa(array($aav('aguardando', null, array('pin_id' => 3)), $aav('aguardando', null, array('pin_id' => 4))));
verifica("faixa: dois aguardando, um quadro só, a frase uma vez e sem a faixa de antes", substr_count($fx4, 'ip-aguardando') === 1
    && substr_count($fx4, 'Ainda não entra no saldo') === 1 && strpos($fx4, 'well well-sm') === false, $fx4);
$pos_caixa_fx4 = strpos($fx4, 'id="ip-aguardando"');
$pos_ret_fx4   = strpos($fx4, 'id="ip-lista-retorno"');
verifica("faixa: só aguardando, o retorno do cancelar está dentro do quadro azul, uma vez", substr_count($fx4, 'id="ip-lista-retorno"') === 1
    && $pos_caixa_fx4 !== false && $pos_ret_fx4 !== false && $pos_ret_fx4 > $pos_caixa_fx4, $fx4);
verifica("o confirmado diferente usa a mesma regra da linha do aviso",
    function_exists('aviso_confirmado_diferente') && aviso_confirmado_diferente($aav('aprovado', 'x', array('tra_valor' => 40.0, 'tra_dt' => '2026-11-28')))
    && !aviso_confirmado_diferente($aav('aprovado', 'x', array('tra_valor' => 50.004, 'tra_dt' => '2026-11-28'))));
$_SESSION = $sessao_pi;

echo "\npagamento informado: o destino\n";
$chaves_de = function ($grupos) { return array_map(function ($g) { return $g['chave']; }, (array)$grupos); };
$pos_de = function ($chaves, $c) { $i = array_search($c, $chaves, true); return $i === false ? -1 : $i; };
$ch_pa = $chaves_de($grupos_pa);
verifica("o destino do informe: o caixa do núcleo, as contas da Rede, a despesa da Rede e os produtores, sem os outros núcleos",
    is_array($grupos_pa) && !in_array('nucleos', $ch_pa, true) && $pos_de($ch_pa, 'nucleo_em_foco') === 0
    && $pos_de($ch_pa, 'rede') > 0 && $pos_de($ch_pa, 'passagem') > $pos_de($ch_pa, 'rede')
    && $pos_de($ch_pa, 'produtores') > $pos_de($ch_pa, 'passagem') && $dest_ok !== null && $dest_pas !== null,
    json_encode($ch_pa));
$grupos_pb = $tem_dest ? destinos_do_informe($ces_pb) : null;
verifica("cestante de núcleo sem caixa: a lista começa nas contas da Rede",
    is_array($grupos_pb) && count($grupos_pb) && $grupos_pb[0]['chave'] === 'rede', json_encode($chaves_de($grupos_pb)));
verifica("pessoa que não existe não tem lista", $tem_dest && destinos_do_informe(999999999) === null);

// Uma pessoa só deste bloco, no núcleo A: os avisos daqui não entram no limite nem nas contas das seções seguintes
// (e saem cancelados no fim).
$ces_pd = $pessoa_pi('picesd', $nuc_pa);
$como_pi($ces_pd, $nuc_pa);
$cx_pb  = conta_do_nucleo($nuc_pb) ?: cria_conta('nucleo', array('con_nuc' => $nuc_pb, 'con_nome' => 'Caixa informado B'));
$avisos_pd = function () use ($ces_pd) { return (int)valor_escalar("SELECT COUNT(*) FROM pagamentos_informados WHERE pin_usr = " . (int)$ces_pd); };
$pin_de = function ($r) { return !empty($r['ok']) ? (int)$r['pin_id'] : 0; };
$coluna = function ($pin, $c) { return valor_escalar("SELECT $c FROM pagamentos_informados WHERE pin_id = " . (int)$pin); };
$d1 = $inf('10,00', $hoje_br, '', $dest_ok);
verifica("informar com uma conta da Rede grava o destino, e o que pagou fica vazio",
    $dest_ok !== null && $pin_de($d1) > 0 && (string)$coluna($pin_de($d1), 'pin_destino') === (string)$dest_ok
    && $coluna($pin_de($d1), 'pin_despesa') === null, json_encode($d1));
$d2 = $inf('11,00', $hoje_br, '', $dest_pas, '  táxi da   logística ');
verifica("a despesa da Rede grava o destino e o que pagou, limpo",
    $pin_de($d2) > 0 && (string)$coluna($pin_de($d2), 'pin_destino') === (string)$dest_pas
    && $coluna($pin_de($d2), 'pin_despesa') === 'táxi da logística', json_encode($d2));
$d3 = $inf('12,00', $hoje_br, '', $dest_ok, 'não é despesa');
verifica("o que pagou, com destino que não é a despesa da Rede, é ignorado",
    $dest_ok !== null && $pin_de($d3) > 0 && (string)$coluna($pin_de($d3), 'pin_destino') === (string)$dest_ok && $coluna($pin_de($d3), 'pin_despesa') === null, json_encode($d3));
$n_pd = $avisos_pd();
$d4 = $inf('13,00', $hoje_br, '', $dest_pas, '   ');
verifica("despesa da Rede sem dizer o que pagou é recusada, e nada é gravado",
    empty($d4['ok']) && $d4['mensagem'] === 'Diga o que você pagou pela Rede.' && $avisos_pd() === $n_pd, json_encode($d4));
$con_arq_pd = cria_conta('rede', array('con_nome' => 'Rede arquivada do informe'));
if ($con_arq_pd) executa_sql("UPDATE contas SET con_archive = 1 WHERE con_id = " . (int)$con_arq_pd);
$recusas = array();
foreach (array('outro núcleo' => (string)$cx_pb, 'arquivada' => (string)$con_arq_pd, 'inventado' => '999999', 'vazio' => '',
               'nulo' => null, 'texto' => 'abc') as $k => $dest)
{
    $r = $inf('14,00', $hoje_br, '', $dest);
    if (!empty($r['ok']) || $r['mensagem'] !== 'Escolha para onde foi o dinheiro.') $recusas[$k] = $r;
}
verifica("destino de outro núcleo, de conta arquivada, inventado, vazio, nulo ou texto é recusado, e nada é gravado",
    $tem_dest && $con_arq_pd && !count($recusas) && $avisos_pd() === $n_pd, json_encode($recusas));
$do_pin = function ($lista, $pin) { foreach ((array)$lista as $a) if ((int)$a['pin_id'] === (int)$pin) return $a; return null; };
$plana = contas_de_destino();
$l1 = $do_pin(avisos_do_cestante($ces_pd), $pin_de($d1));
$l2 = $do_pin(avisos_do_cestante($ces_pd), $pin_de($d2));
verifica("Seus avisos trazem o destino, o que pagou e o rótulo (a despesa da Rede como 'despesa da Rede')",
    $l1 && $l2 && $l1['destino'] === (int)$dest_ok && $l1['despesa'] === null && $l1['destino_rotulo'] === $plana[(int)$dest_ok]
    && $l2['destino'] === (int)$dest_pas && $l2['despesa'] === 'táxi da logística' && $l2['destino_rotulo'] === 'despesa da Rede',
    json_encode(array($l1, $l2)));
$a2 = $do_pin(avisos_aguardando($nuc_pa), $pin_de($d2));
verifica("o bloco de aprovação recebe o destino e o que pagou",
    $a2 && $a2['destino'] === (int)$dest_pas && $a2['despesa'] === 'táxi da logística', json_encode($a2));
// e na aprovação: a despesa da Rede sem descrição não aprova, e o aviso continua esperando
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
$ap_sem_desc = function_exists('aprova_aviso') ? aprova_aviso($pin_de($d2), array('usr' => 0, 'dt' => date('Y-m-d'), 'valor' => 11.00,
    'destino' => (string)$dest_pas, 'comprovante' => '', 'descricao' => '  ')) : null;
verifica("aprovar a despesa da Rede sem descrição é recusado, e o aviso continua esperando",
    is_array($ap_sem_desc) && $ap_sem_desc['estado'] === 'invalido' && $coluna($pin_de($d2), 'pin_situacao') === 'aguardando',
    json_encode($ap_sem_desc));
$como_pi($ces_pd, $nuc_pa);
foreach (array($d1, $d2, $d3) as $r) if ($pin_de($r)) cancela_aviso($pin_de($r));
$como_pi($ces_pa, $nuc_pa);

echo "\npagamento informado: aprovar e recusar\n";
$tem_ap = function_exists('aprova_aviso') && function_exists('recusa_aviso');
$aviso_pi = function ($usr, $valor, $dt, $obs = null) {
    return insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_obs) VALUES ("
        . (int)$usr . ", " . $valor . ", '" . $dt . "', " . ($obs === null ? "NULL" : prep_para_bd($obs)) . ")");
};
$linha_pi = function ($valor, $dt, $destino, $usr = 0) {
    return array('usr' => $usr, 'dt' => $dt, 'valor' => $valor, 'destino' => (string)$destino, 'comprovante' => '', 'descricao' => '');
};
$aprova = function ($pin, $linha, $conf = false) use ($tem_ap) {
    return $tem_ap ? aprova_aviso($pin, $linha, $conf) : array('estado' => null, 'tra_id' => null, 'dia_repetido' => null); };
$recusa = function ($pin, $motivo) use ($tem_ap) { return $tem_ap ? recusa_aviso($pin, $motivo) : array('estado' => null); };
$pgs = function ($usr) { return (int)valor_escalar("SELECT COUNT(*) FROM transacoes t JOIN lancamentos l ON l.lan_tra = t.tra_id
    JOIN contas c ON c.con_id = l.lan_con AND c.con_tipo = 'cestante' WHERE t.tra_tipo = 'pagamento' AND c.con_usr = " . (int)$usr); };
$situacao = function ($pin) { return valor_escalar("SELECT pin_situacao FROM pagamentos_informados WHERE pin_id = " . (int)$pin); };
$ces_ap = $pessoa_pi('piap', $nuc_pa);
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));

$a1   = $aviso_pi($ces_ap, 80.00, '2026-11-28', 'paguei também a taxa');
$r_a1 = $aprova($a1, $linha_pi(80.00, '2026-11-28', $cx_pa, $ces_pb));   // o POST nomeia outra pessoa
$t_a1 = isset($r_a1['tra_id']) ? (int)$r_a1['tra_id'] : 0;
verifica("aprovar vira pagamento de quem informou, com duas pernas e a observação", $r_a1['estado'] === 'aprovado' && $t_a1 > 0
    && (int)valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = $t_a1") === 2
    && cestante_da_transacao($t_a1) === (int)$ces_ap
    && valor_escalar("SELECT tra_obs FROM transacoes WHERE tra_id = $t_a1") === 'paguei também a taxa', json_encode($r_a1));
verifica("o aviso fica aprovado, com o pagamento e quem decidiu",
    valor_escalar("SELECT CONCAT(pin_situacao,'|',pin_tra,'|',pin_usr_decisao,'|',pin_dt_decisao IS NOT NULL)
                   FROM pagamentos_informados WHERE pin_id = $a1") === "aprovado|$t_a1|$fin_pa|1");
verifica("a pessoa nomeada no POST não recebe nada", $pgs($ces_pb) === 0);
verifica("a segunda aprovação do mesmo aviso é recusada e não grava",
    $aprova($a1, $linha_pi(80.00, '2026-11-28', $cx_pa))['estado'] === 'decidido' && $pgs($ces_ap) === 1);

$a2   = $aviso_pi($ces_ap, 50.00, '2026-11-20');
$r_a2 = $aprova($a2, $linha_pi(55.00, '2026-11-21', $cx_pa));
$t_a2 = isset($r_a2['tra_id']) ? (int)$r_a2['tra_id'] : 0;
verifica("os valores corrigidos é que valem, e o aviso guarda o que foi informado", $r_a2['estado'] === 'aprovado'
    && valor_escalar("SELECT DATE(tra_dt) FROM transacoes WHERE tra_id = $t_a2") === '2026-11-21'
    && (float)valor_escalar("SELECT l.lan_valor FROM lancamentos l JOIN contas c ON c.con_id = l.lan_con
                             AND c.con_tipo = 'cestante' WHERE l.lan_tra = $t_a2") === 55.0
    && valor_escalar("SELECT CONCAT(pin_valor,'|',pin_dt) FROM pagamentos_informados WHERE pin_id = $a2") === '50.00|2026-11-20');

$t_mao = registra_pagamento($ces_ap, '2026-10-01', 70.00, $cx_pa, null, null);
$a3    = $aviso_pi($ces_ap, 70.00, '2026-10-07');   // 6 dias depois do lançado à mão
$r_a3  = $aprova($a3, $linha_pi(70.00, '2026-10-07', $cx_pa));
verifica("mesmo valor 6 dias depois de um pagamento à mão pede confirmação e não grava", $t_mao
    && $r_a3['estado'] === 'repetido' && $r_a3['dia_repetido'] === '2026-10-01' && $pgs($ces_ap) === 3
    && $situacao($a3) === 'aguardando', json_encode($r_a3));
$a4 = $aviso_pi($ces_ap, 70.00, '2026-10-09');      // 8 dias depois
verifica("com 8 dias não pede", $aprova($a4, $linha_pi(70.00, '2026-10-09', $cx_pa))['estado'] === 'aprovado');
verifica("confirmado, o repetido grava", $aprova($a3, $linha_pi(70.00, '2026-10-07', $cx_pa), true)['estado'] === 'aprovado');

$a5 = $aviso_pi($ces_ap, 30.00, '2026-11-02');
$como_pi($fin_pa, $nuc_pb, array(PAP_RESP_FINANCAS_NUCLEO));   // o papel, mas de outro núcleo
verifica("sem alcance sobre a pessoa, nega e não grava",
    $aprova($a5, $linha_pi(30.00, '2026-11-02', $cx_pa))['estado'] === 'negado' && $situacao($a5) === 'aguardando');
$como_pi($ces_pa, $nuc_pa);
verifica("quem não lança pagamento nega", $aprova($a5, $linha_pi(30.00, '2026-11-02', $cx_pa))['estado'] === 'negado');
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
$antes_inv = $pgs($ces_ap);
verifica("destino que a lista não oferece não aprova, e o aviso continua aguardando",
    $aprova($a5, $linha_pi(30.00, '2026-11-02', '999999999'))['estado'] === 'invalido'
    && $pgs($ces_ap) === $antes_inv && $situacao($a5) === 'aguardando');
verifica("aviso que não existe, ou id que não é id, é inválido",
    $aprova(999999999, $linha_pi(30.00, '2026-11-02', $cx_pa))['estado'] === 'invalido'
    && $aprova('1 abc', $linha_pi(30.00, '2026-11-02', $cx_pa))['estado'] === 'invalido');

insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($a5, 'image/png', 4, 'abcd')");
verifica("recusar sem motivo não recusa", $recusa($a5, '   ')['estado'] === 'invalido' && $recusa($a5, '🙈')['estado'] === 'invalido');
$como_pi($fin_pa, $nuc_pb, array(PAP_RESP_FINANCAS_NUCLEO));
verifica("recusar sem alcance nega", $recusa($a5, 'não confere')['estado'] === 'negado');
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
verifica("recusar com motivo: recusado, com o motivo e quem decidiu, e a cópia é apagada",
    $recusa($a5, 'o valor não confere com o comprovante')['estado'] === 'recusado'
    && valor_escalar("SELECT CONCAT(pin_situacao,'|',pin_motivo,'|',pin_usr_decisao) FROM pagamentos_informados WHERE pin_id = $a5")
       === "recusado|o valor não confere com o comprovante|$fin_pa"
    && (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_temporarios WHERE cpt_pin = $a5") === 0);
verifica("o que já foi decidido não se recusa", $recusa($a5, 'de novo')['estado'] === 'decidido');
verifica("a pergunta do Registrar quando a pessoa tem aviso aguardando", function_exists('texto_do_aviso_aguardando')
    && texto_do_aviso_aguardando(array('valor' => 80.0, 'dt' => '2026-11-28'))
       === 'Esta pessoa informou um pagamento de R$ 80,00 em 28/11, que espera aprovação no bloco acima. Registrar mesmo assim?');
$_SESSION = $sessao_pi;

echo "\npagamento informado: desfazer e apagar devolvem o aviso\n";
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
$tra_de = function ($r) { return isset($r['tra_id']) ? (int)$r['tra_id'] : 0; };
$a6 = $aviso_pi($ces_ap, 40.00, '2026-11-25');
$t6 = $tra_de($aprova($a6, $linha_pi(45.00, '2026-11-26', $cx_pa)));
verifica("desfazer a aprovação apaga o pagamento e devolve o aviso, com o que foi informado",
    $t6 > 0 && desfaz_pagamento($t6) === true && (int)valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_id = $t6") === 0
    && valor_escalar("SELECT CONCAT(pin_situacao,'|',IFNULL(pin_tra,'-'),'|',IFNULL(pin_usr_decisao,'-'),'|',IFNULL(pin_dt_decisao,'-'),'|',pin_valor,'|',pin_dt)
                      FROM pagamentos_informados WHERE pin_id = $a6") === 'aguardando|-|-|-|40.00|2026-11-25');
$t_mao2 = registra_pagamento($ces_ap, '2026-11-27', 12.00, $cx_pa, null, null);
verifica("desfazer um pagamento lançado à mão continua funcionando", $t_mao2 && desfaz_pagamento($t_mao2) === true);
$t6b = $tra_de($aprova($a6, $linha_pi(40.00, '2026-11-25', $cx_pa)));
verifica("apagar na correção até 31/12 devolve o aviso e deixa o retrato",
    $t6b > 0 && apaga_lancamento($t6b, 'teste do aviso', '2026-12-15') === true && $situacao($a6) === 'aguardando'
    && (int)valor_escalar("SELECT COUNT(*) FROM transacoes_historico WHERE trh_tra = $t6b AND trh_acao = 'apagado'") === 1);
$t6c = $tra_de($aprova($a6, $linha_pi(40.00, '2026-11-25', $cx_pa)));
executa_sql("CREATE TEMPORARY TABLE pagamentos_informados (x int) ENGINE=InnoDB");
$desf_q = desfaz_pagamento($t6c);
executa_sql("DROP TEMPORARY TABLE pagamentos_informados");
verifica("se o aviso não volta, o pagamento também não sai",
    $t6c > 0 && $desf_q === false && (int)valor_escalar("SELECT COUNT(*) FROM transacoes WHERE tra_id = $t6c") === 1);
$_SESSION = $sessao_pi;

echo "\npagamento informado: o contador de quem aprova\n";
$tem_ct = function_exists('conta_avisos_aguardando') && function_exists('avisos_para_quem_aprova') && function_exists('avisos_aguardando_por_nucleo');
$nuc_pc = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucpi_c','Nucleo informado C',0)");
$ces_pc = $pessoa_pi('picesc', $nuc_pc);
$aviso_pi($ces_pc, 10.00, '2026-11-10');
$aviso_pi($ces_pc, 11.00, '2026-11-11');
insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao) VALUES ($ces_pc, 12.00, '2026-11-12', 'recusado')");
$todos_pi = (int)valor_escalar("SELECT COUNT(*) FROM pagamentos_informados WHERE pin_situacao = 'aguardando'");
verifica("conta só os aguardando do núcleo", $tem_ct && conta_avisos_aguardando($nuc_pc) === 2);
verifica("sem núcleo, conta todos; núcleo que não é id é null", $tem_ct && conta_avisos_aguardando(null) === $todos_pi
    && conta_avisos_aguardando('1 abc') === null);
$como_pi($fin_pa, $nuc_pc, array(PAP_RESP_FINANCAS_NUCLEO));
verifica("quem cuida das finanças do núcleo vê o número do núcleo", $tem_ct && avisos_para_quem_aprova(true) === 2);
$como_pi($fin_pa, $nuc_pa, array(PAP_ADM, PAP_BETA_TESTER));
verifica("a Rede vê o número de todos", $tem_ct && avisos_para_quem_aprova(true) === $todos_pi);
// A regra do contador (13/12/2026, a pedido da coordenação): Administrador ou Finanças da Rede, o número de todos os
// núcleos, mesmo com o papel de finanças do núcleo junto; só o papel de finanças do núcleo, o número do próprio núcleo.
$como_pi($fin_pa, $nuc_pc, array(PAP_RESP_FINANCAS));
verifica("Finanças da Rede, sem ser Administrador, vê o número de todos", $tem_ct && avisos_para_quem_aprova(true) === $todos_pi);
$como_pi($fin_pa, $nuc_pc, array(PAP_RESP_FINANCAS_NUCLEO, PAP_ADM));
verifica("finanças do núcleo que também é Administrador vê o número de todos", $tem_ct && avisos_para_quem_aprova(true) === $todos_pi);
$como_pi($fin_pa, $nuc_pc, array(PAP_RESP_FINANCAS_NUCLEO, PAP_RESP_FINANCAS));
verifica("finanças do núcleo que também é Finanças da Rede vê o número de todos", $tem_ct && avisos_para_quem_aprova(true) === $todos_pi);
verifica("e o número de todos é maior que o do núcleo nesta fixture (o teste distingue os dois)", $todos_pi > 2, (string)$todos_pi);
// Os informes aguardando de uma pessoa, para o aviso de "Meus Pedidos" (13/12/2026): quantos e quanto somam.
$tem_iac = function_exists('informes_aguardando_do_cestante');
$ces_ag = $pessoa_pi('piag', $nuc_pa);
$aviso_pi($ces_ag, 30.00, '2026-12-10');
$aviso_pi($ces_ag, 20.50, '2026-12-11');
insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao) VALUES ($ces_ag, 5.00, '2026-12-09', 'recusado')");
$ces_ag0 = $pessoa_pi('piag0', $nuc_pa);                   // ninguém informou nada por ela
verifica("informes aguardando: quantos e quanto, sem os recusados", $tem_iac
    && informes_aguardando_do_cestante($ces_ag) === array('n' => 2, 'total' => 50.5), json_encode($tem_iac ? informes_aguardando_do_cestante($ces_ag) : null));
verifica("informes aguardando: quem não tem nenhum, zero; id que não serve, null", $tem_iac
    && informes_aguardando_do_cestante($ces_ag0) === array('n' => 0, 'total' => 0.0) && informes_aguardando_do_cestante('x') === null,
    json_encode($tem_iac ? informes_aguardando_do_cestante($ces_ag0) : null));
// A PERGUNTA ANTES DE UM INFORME QUE PODE SER REPETIDO (14/12/2026, a pedido da coordenação): com outro aguardando, o envio
// pergunta "é outro pagamento?" e não grava; com o sim, grava. Sem outro aguardando, não pergunta.
$sessao_ag = $_SESSION;
$n_pin_ag = function ($u) { return (int)valor_escalar("SELECT COUNT(*) FROM pagamentos_informados WHERE pin_usr = " . (int)$u); };
$como_pi($ces_ag, $nuc_pa);
$antes_ag = $n_pin_ag($ces_ag);
$pg1 = $tem_inf ? informa_pagamento('12,00', $hoje_br, '', 'todos', null, false, $dest_ok, null, true) : null;
verifica("informe com outro aguardando: pergunta e não grava", is_array($pg1) && $pg1['ok'] === false && !empty($pg1['pergunta'])
    && $pg1['mensagem'] === 'Você já informou 2 pagamentos (R$ 50,50), que aguardam verificação. Este é outro pagamento?'
    && $n_pin_ag($ces_ag) === $antes_ag, json_encode($pg1, JSON_UNESCAPED_UNICODE));
$pg2 = $tem_inf ? informa_pagamento('12,00', $hoje_br, '', 'todos', null, false, $dest_ok, null, false) : null;
verifica("informe com outro aguardando: com o sim (é outro), grava", is_array($pg2) && $pg2['ok'] === true
    && $n_pin_ag($ces_ag) === $antes_ag + 1, json_encode($pg2, JSON_UNESCAPED_UNICODE));
$como_pi($ces_ag0, $nuc_pa);
$pg3 = $tem_inf ? informa_pagamento('12,00', $hoje_br, '', 'todos', null, false, $dest_ok, null, true) : null;
verifica("informe sem outro aguardando: não pergunta, grava", is_array($pg3) && $pg3['ok'] === true && empty($pg3['pergunta']),
    json_encode($pg3, JSON_UNESCAPED_UNICODE));
$_SESSION = $sessao_ag;
$como_pi($ces_pa, $nuc_pa);
verifica("quem não aprova vê zero", $tem_ct && avisos_para_quem_aprova(true) === 0);
executa_sql("CREATE TEMPORARY TABLE pagamentos_informados (x int) ENGINE=InnoDB");
$ct_nao = $tem_ct ? avisos_para_quem_aprova(true) : null;
$como_pi($fin_pa, $nuc_pc, array(PAP_RESP_FINANCAS_NUCLEO));
$ct_sim = $tem_ct ? avisos_para_quem_aprova(true) : 'x';
executa_sql("DROP TEMPORARY TABLE pagamentos_informados");
verifica("para quem não aprova, a consulta não roda", $ct_nao === 0);
verifica("para quem aprova, consulta que não roda é null, e não zero", $ct_sim === null);
$pn = $tem_ct ? avisos_aguardando_por_nucleo() : null;
verifica("a Rede vê quantos aguardam em cada núcleo, com o nome", is_array($pn) && isset($pn[$nuc_pc])
    && $pn[$nuc_pc]['n'] === 2 && $pn[$nuc_pc]['nome'] === 'nucpi_c', json_encode($pn));
verifica("o contador é um badge, e zero ou null não aparecem", function_exists('contador_de_avisos')
    && contador_de_avisos(0) === '' && contador_de_avisos(null) === '' && strpos(contador_de_avisos(3), '>3</span>') !== false);
if ($tem_ct) avisos_para_quem_aprova(true);
ob_start(); abas_financeiras('nucleo', 'hub'); $abas_pi = ob_get_clean();
verifica("a aba Pagamentos Cestantes mostra o número", strpos($abas_pi, 'Pagamentos Cestantes <span class="badge"') !== false
    && strpos($abas_pi, '>2</span>') !== false, $abas_pi);
$_SESSION = $sessao_pi;

// Um aviso aguardando de quem não pode informar (o núcleo B não tem a pessoa do papel), que os testes de baixo usam. O
// botão "Informar pagamento" em Saldo, que ele decidia, virou o quadro (só para quem pode informar) e a faixa dos avisos
// (para quem tem aviso pedindo atenção) em 05/12/2026.
$como_pi($ces_pb, $nuc_pb);
$aviso_pi($ces_pb, 15.00, '2026-11-15');
$_SESSION = $sessao_pi;

echo "\npagamento informado: o bloco de aprovação\n";
$tem_ag = function_exists('avisos_aguardando');
$ag = $tem_ag ? avisos_aguardando($nuc_pc) : null;
verifica("o bloco traz os aguardando do núcleo, na ordem em que chegaram", is_array($ag) && count($ag) === 2
    && $ag[0]['usr_nome_curto'] === 'picesc' && (float)$ag[0]['valor'] === 10.0 && $ag[0]['dt'] === '2026-11-10', json_encode($ag));
$ag_um = $tem_ag ? avisos_aguardando($nuc_pa, $ces_pa) : null;
verifica("com uma pessoa só, só os dela", is_array($ag_um) && count($ag_um) === (int)valor_escalar(
    "SELECT COUNT(*) FROM pagamentos_informados WHERE pin_situacao = 'aguardando' AND pin_usr = " . (int)$ces_pa));
verifica("com uma pessoa só, o núcleo não filtra", $tem_ag && is_array(avisos_aguardando(null, $ces_pa))
    && count(avisos_aguardando(null, $ces_pa)) === count((array)$ag_um) && count((array)avisos_aguardando($nuc_pb, $ces_pa)) === count((array)$ag_um));
verifica("entrada que não é id não vira consulta", $tem_ag && avisos_aguardando('1 abc') === null && avisos_aguardando($nuc_pa, 'x') === null);

echo "\npagamento informado: a pergunta antes de registrar à mão\n";
$tem_pr = function_exists('pergunta_antes_de_registrar');
$pr = function ($usr, $dt, $valor) use ($tem_pr) { return $tem_pr ? pergunta_antes_de_registrar($usr, 'Fulano', $dt, $valor) : 'x'; };
$ces_rg  = $pessoa_pi('pirg', $nuc_pa);
$ces_rg2 = $pessoa_pi('pirg2', $nuc_pa);
verifica("sem aviso e sem pagamento igual, nada a perguntar", $pr($ces_rg, '2026-11-29', 80.00) === null);
$t_rg = registra_pagamento($ces_rg, '2026-11-28', 80.00, $cx_pa, null, null);
verifica("só o pagamento igual: a pergunta do repetido, como antes", $t_rg
    && $pr($ces_rg, '2026-11-29', 80.00) === texto_do_pagamento_repetido('Fulano', 80.00, '2026-11-28', '2026-11-29'));
$aviso_pi($ces_rg2, 40.00, '2026-11-27');
verifica("só o aviso aguardando: a pergunta do aviso", $pr($ces_rg2, '2026-11-29', 40.00)
    === texto_do_aviso_aguardando(array('valor' => 40.0, 'dt' => '2026-11-27')));
$aviso_pi($ces_rg, 80.00, '2026-11-28');
$as_duas = $pr($ces_rg, '2026-11-29', 80.00);
verifica("as duas valem: uma pergunta só, com os dois textos, a do aviso primeiro", is_string($as_duas)
    && strpos($as_duas, texto_do_aviso_aguardando(array('valor' => 80.0, 'dt' => '2026-11-28'))) === 0
    && strpos($as_duas, texto_do_pagamento_repetido('Fulano', 80.00, '2026-11-28', '2026-11-29')) !== false, (string)$as_duas);
$_SESSION = $sessao_pi;

// ---- O destino do pagamento na linha do extrato do cestante (05/12/2026): para onde foi o dinheiro ----
echo "\nO destino do pagamento no extrato\n";
$tem_dpe = function_exists('destino_do_pagamento_no_extrato');
$dpe = function ($l) use ($tem_dpe) { return $tem_dpe ? destino_do_pagamento_no_extrato($l) : 'sem a função'; };
verifica("pagamento a produtor: o rótulo do produtor", $dpe(array('tipo' => 'pagamento', 'contraparte' => 'Produtor Fulano')) === 'Produtor Fulano');
verifica("pagamento ao caixa do núcleo: o rótulo do núcleo", $dpe(array('tipo' => 'pagamento', 'contraparte' => ' Núcleo Santa ')) === 'Núcleo Santa');
verifica("entrega, ajuste e linha sem tipo: nada", $dpe(array('tipo' => '', 'contraparte' => '')) === ''
    && $dpe(array('tipo' => 'ajuste', 'contraparte' => 'Contrapartida')) === '' && $dpe(array('tipo' => 'debito_entrega', 'contraparte' => 'Núcleo Santa')) === '');
verifica("pagamento sem outro lado legível, ou linha que não é array: nada", $dpe(array('tipo' => 'pagamento', 'contraparte' => '')) === ''
    && $dpe(array('tipo' => 'pagamento')) === '' && $dpe(null) === '');

// ---- Saldo aberto por núcleo (04/12/2026): o próprio extrato sem Beta Tester, núcleo a núcleo ----
echo "\nSaldo aberto por nucleo, sem Beta Tester\n";
verifica("a lista dos nucleos: ids separados por virgula, o resto ignorado", function_exists('nucleos_com_saldo_aberto')
    && nucleos_com_saldo_aberto('5') === array(5)
    && nucleos_com_saldo_aberto(' 5, 12 ;7 ') === array(5, 12, 7)
    && nucleos_com_saldo_aberto('5,abc,-3,0,5') === array(5)
    && nucleos_com_saldo_aberto('') === array() && nucleos_com_saldo_aberto(array(5)) === array());
$tem_ps = function_exists('pode_ver_o_proprio_saldo');
$ps = function ($lista) use ($tem_ps) { return $tem_ps ? pode_ver_o_proprio_saldo($lista) : null; };
$como_pi($ces_pa, $nuc_pa);                                   // sem papel nenhum
verifica("sem Beta e com o nucleo na lista, ve o proprio Saldo", $ps((string)$nuc_pa) === true);
verifica("sem Beta e com o nucleo fora da lista, ou lista vazia, nao ve", $ps('999999') === false && $ps('') === false);
verifica("abrir o Saldo nao abre o modulo: nem o Beta, nem a Rede",
    function_exists('beta_tester_na_sessao') && beta_tester_na_sessao() === false && financas_da_rede_na_sessao() === false);
$como_pi($ces_pa, $nuc_pa, array(PAP_BETA_TESTER));
verifica("com Beta, ve como sempre, com ou sem lista", $ps('') === true);
$como_pi(null, $nuc_pa);
verifica("sem sessao nao ve", $ps((string)$nuc_pa) === false);
// Saldo para todos (09/12/2026): a lista aceita "todos", e com ela todo cestante logado com núcleo vê o próprio Saldo.
verifica("saldo para todos: 'todos' (aparado, qualquer caixa) abre", function_exists('saldo_aberto_para_todos')
    && saldo_aberto_para_todos('todos') === true && saldo_aberto_para_todos(' TODOS ') === true
    && saldo_aberto_para_todos('5,todos') === false && saldo_aberto_para_todos('') === false && saldo_aberto_para_todos(array('todos')) === false);
$como_pi($ces_pb, $nuc_pb);                                   // sem papel, núcleo fora de qualquer lista
verifica("com 'todos', o cestante de qualquer núcleo vê o próprio Saldo", $ps('todos') === true && $ps(' Todos ') === true);
$como_pi($ces_pb, '');
verifica("com 'todos', sessão sem núcleo válido não vê", $ps('todos') === false);
$como_pi(null, $nuc_pb);
verifica("com 'todos', sem sessão não vê", $ps('todos') === false);
verifica("'todos' não é lista de ids: nucleos_com_saldo_aberto('todos') é vazia", function_exists('nucleos_com_saldo_aberto') && nucleos_com_saldo_aberto('todos') === array());
$como_pi($ces_pa, $nuc_pa);

// pode_ver_conta_de() pergunta com a lista do settings.php. Sem a constante (outra máquina), a suíte a define com um
// núcleo dela, para o teste não depender de quem roda.
if (!defined('SALDO_NUCLEOS')) define('SALDO_NUCLEOS', (string)$nuc_pa);
$abertos = function_exists('nucleos_com_saldo_aberto') ? nucleos_com_saldo_aberto() : array();
$nuc_ab  = $abertos ? $abertos[0] : null;
verifica("ha nucleo com o Saldo aberto para este teste", $nuc_ab !== null, "defina SALDO_NUCLEOS no settings.php, ou deixe sem a constante");
if ($nuc_ab !== null)
{
    $ces_ab  = $pessoa_pi('pisaldo', $nuc_ab);
    $ces_ab2 = $pessoa_pi('pisaldo2', $nuc_ab);
    $como_pi($ces_ab, $nuc_ab);                               // sem papel nenhum
    verifica("cestante de nucleo aberto, sem Beta, alcanca a propria conta", pode_ver_conta_de($ces_ab) === true);
    verifica("e nao a de outra pessoa do mesmo nucleo, nem de outro nucleo",
        pode_ver_conta_de($ces_ab2) === false && pode_ver_conta_de($ces_pa) === false);
    verifica("e continua sem lancar pagamento nem ver as financas do nucleo",
        pode_lancar_pagamento() === false && pode_ver_financas_do_nucleo() === false);
    $como_pi($ces_ab, $nuc_ab + 1000000);                     // a sessão diz outro núcleo
    verifica("vale o nucleo da sessao: fora da lista, nao alcanca nem a propria", pode_ver_conta_de($ces_ab) === false);
}
$_SESSION = $sessao_pi;

// ---- O saldo do dia em Meus Pedidos (09/12/2026): as mesmas palavras do Saldo, e nada quando a consulta não roda ----
echo "\nO saldo do dia em Meus Pedidos\n";
$tem_sd = function_exists('texto_do_saldo_do_dia');
$sd = function ($r) use ($tem_sd) { return $tem_sd ? texto_do_saldo_do_dia($r) : 'sem a função'; };
verifica("crédito", $sd(array('estado' => 'credor', 'saldo' => 35.94)) === 'Crédito: R$ 35,94', var_export($sd(array('estado' => 'credor', 'saldo' => 35.94)), true));
verifica("débito sem sinal", $sd(array('estado' => 'devedor', 'saldo' => -1234.5)) === 'Débito em aberto: R$ 1.234,50', var_export($sd(array('estado' => 'devedor', 'saldo' => -1234.5)), true));
verifica("em dia", $sd(array('estado' => 'em_dia', 'saldo' => 0.0)) === 'Em dia');
verifica("consulta que não rodou, ou lixo: nada", $sd(array('estado' => 'indisponivel', 'saldo' => null)) === null && $sd(null) === null && $sd('x') === null);

echo "\ncomprovante: o anexo\n";
$tem_cp = function_exists('comprovante_do_envio') && function_exists('comprovantes_ligados');
$jpg = "\xFF\xD8\xFF\xE0" . str_repeat('x', 60);
$png = "\x89PNG\r\n\x1A\n" . str_repeat('x', 60);          // 68 bytes: o base64 termina em '='
$pdf = "%PDF-1.4\n" . str_repeat('x', 60);
$ce = function ($tipo, $b64) use ($tem_cp) {
    return $tem_cp ? comprovante_do_envio($tipo, $b64) : array('ok' => null, 'erro' => null, 'tipo' => null, 'bytes' => null); };
verifica("ligado só com as duas constantes", $tem_cp && comprovantes_ligados('https://x', 'abc') === true
    && comprovantes_ligados('', 'abc') === false && comprovantes_ligados('https://x', ' ') === false
    && comprovantes_ligados(array('x'), 'abc') === false);
verifica("o tipo sai do conteúdo, e o que não é um dos três é null", function_exists('tipo_pelo_conteudo')
    && tipo_pelo_conteudo($jpg) === 'image/jpeg' && tipo_pelo_conteudo($png) === 'image/png'
    && tipo_pelo_conteudo($pdf) === 'application/pdf' && tipo_pelo_conteudo("\xFF\xD8") === null
    && tipo_pelo_conteudo('GIF89a' . str_repeat('x', 20)) === null && tipo_pelo_conteudo(array()) === null);
verifica("JPEG, PNG e PDF passam com o tipo declarado certo",
    $ce('image/jpeg', base64_encode($jpg))['ok'] === true && $ce('image/png', base64_encode($png))['ok'] === true
    && $ce('application/pdf', base64_encode($pdf))['ok'] === true && $ce('application/pdf', base64_encode($pdf))['bytes'] === $pdf
    && $ce('image/png', base64_encode($png))['tipo'] === 'image/png');
verifica("tipo declarado diferente do conteúdo é recusado",
    $ce('application/pdf', base64_encode($png))['ok'] === false && $ce('image/gif', base64_encode($png))['ok'] === false);
verifica("SVG e HTML são recusados, mesmo declarados como imagem",
    $ce('image/png', base64_encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>'))['ok'] === false
    && $ce('image/jpeg', base64_encode('<html><script>x</script></html>'))['erro'] === "Mande uma foto ou o PDF do comprovante.");
verifica("base64 inválido ou vazio é recusado", $ce('image/png', 'não é base64!!')['ok'] === false
    && $ce('image/png', '')['ok'] === false && strpos((string)$ce('image/png', '')['erro'], 'Anexe o comprovante') === 0);
verifica("base64 fora da forma do navegador (quebra de linha, sem o '=') é recusado",
    $ce('image/png', chunk_split(base64_encode($png), 20, "\n"))['ok'] === false
    && $ce('image/png', rtrim(base64_encode($png), '='))['ok'] === false);
verifica("2 MB exatos passam; acima de 2 MB é recusado",
    $ce('application/pdf', base64_encode("%PDF-" . str_repeat('x', 2097152 - 5)))['ok'] === true
    && $ce('application/pdf', base64_encode("%PDF-" . str_repeat('x', 2097152)))['erro'] === "O arquivo passa de 2 MB.");
verifica("o que não é texto não derruba", $ce(array('x'), array('y'))['ok'] === false && $ce(null, null)['ok'] === false);

echo "\ncomprovante: informar e aprovar\n";
$como_pi($ces_pa2, $nuc_pa);                                     // 0 aguardando: cabe aviso novo
$c_ok = $tem_cp ? comprovante_do_envio('image/png', base64_encode($png)) : null;
$i1 = informa_pagamento('12,00', date('d/m/Y'), '', 'todos', $c_ok, true, $dest_ok);
$p_i1 = !empty($i1['ok']) ? (int)$i1['pin_id'] : 0;
verifica("ligado: o aviso nasce com a cópia, na mesma transação", $p_i1 > 0
    && valor_escalar("SELECT CONCAT(cpt_tipo,'|',cpt_bytes) FROM comprovantes_temporarios WHERE cpt_pin = $p_i1") === 'image/png|' . strlen($png)
    && valor_escalar("SELECT cpt_conteudo FROM comprovantes_temporarios WHERE cpt_pin = $p_i1") === $png, json_encode($i1));
$i2 = informa_pagamento('13,00', date('d/m/Y'), '', 'todos', null, true, $dest_ok);
verifica("ligado: sem comprovante não informa", $i2['ok'] === false && strpos($i2['mensagem'], 'Anexe o comprovante') === 0, json_encode($i2));
$i5 = informa_pagamento('16,00', date('d/m/Y'), '', 'todos',
    $ce('application/pdf', base64_encode("%PDF-" . str_repeat('x', 2097152))), true, $dest_ok);
verifica("ligado: comprovante recusado devolve a mensagem dele", $i5['ok'] === false && $i5['mensagem'] === "O arquivo passa de 2 MB.", json_encode($i5));
$i3 = informa_pagamento('14,00', date('d/m/Y'), '', 'todos', $c_ok, false, $dest_ok);
verifica("desligado: informa sem guardar arquivo", !empty($i3['ok'])
    && (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_temporarios WHERE cpt_pin = " . (int)$i3['pin_id']) === 0);
executa_sql("CREATE TEMPORARY TABLE comprovantes_temporarios (x int) ENGINE=InnoDB");
$antes_q = (int)valor_escalar("SELECT COUNT(*) FROM pagamentos_informados WHERE pin_usr = " . (int)$ces_pa2);
$i4 = informa_pagamento('15,00', date('d/m/Y'), '', 'todos', $c_ok, true, $dest_ok);
$depois_q = (int)valor_escalar("SELECT COUNT(*) FROM pagamentos_informados WHERE pin_usr = " . (int)$ces_pa2);
executa_sql("DROP TEMPORARY TABLE comprovantes_temporarios");
verifica("se a cópia não grava, o aviso também não fica", $i4['ok'] === false && $depois_q === $antes_q, json_encode($i4));
$l_c = avisos_do_cestante($ces_pa2);
$item_i1 = $item_i3 = null;                                    // o primeiro da lista é o i3, sem cópia
foreach ((array)$l_c as $x) { if ($x['pin_id'] === $p_i1) $item_i1 = $x; if ($x['pin_id'] === (int)$i3['pin_id']) $item_i3 = $x; }
verifica("a lista de quem pagou sabe da cópia", $item_i1 !== null && $item_i1['tem_copia'] === true && $item_i1['drive'] === null
    && $item_i3 !== null && $item_i3['tem_copia'] === false, json_encode($l_c));
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
executa_sql("UPDATE pagamentos_informados SET pin_drive = 'https://drive.google.com/file/d/teste/view' WHERE pin_id = $p_i1");
$aa_c = avisos_aguardando($nuc_pa);
$bloco_i1 = null;
foreach ((array)$aa_c as $x) if ($x['pin_id'] === $p_i1) $bloco_i1 = $x;
verifica("o bloco de quem aprova sabe da cópia e do link", $bloco_i1 !== null && $bloco_i1['tem_copia'] === true
    && $bloco_i1['drive'] === 'https://drive.google.com/file/d/teste/view', json_encode($bloco_i1));
$r_i1 = $aprova($p_i1, $linha_pi(12.00, date('Y-m-d'), $cx_pa));
verifica("aprovar de novo um aviso que já foi ao Drive leva o link para o pagamento", $r_i1['estado'] === 'aprovado'
    && valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$r_i1['tra_id']) === 'https://drive.google.com/file/d/teste/view',
    json_encode($r_i1));
$_SESSION = $sessao_pi;

echo "\ncomprovante: o registro do núcleo\n";
// QUEM REGISTRA ANEXA (05/12/2026): o pagamento, um aviso de origem 'nucleo' já aprovado e a cópia, de uma vez; a
// passada da noite o leva ao Drive como os outros; Desfazer e apagar levam os três; o cestante não vê o aviso. Pessoa
// própria, e tudo sai no fim da seção: as contagens da passada da noite, mais abaixo, não podem mudar.
$tem_rcc = function_exists('registra_pagamento_com_comprovante');
$ces_rn = $pessoa_pi('pirn', $nuc_pa);
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
$sess_rn = (int)$_SESSION['usr.id'];
$conta_rn = function () use ($ces_rn) {
    return valor_escalar("SELECT CONCAT((SELECT COUNT(*) FROM pagamentos_informados WHERE pin_usr = " . (int)$ces_rn . "), '|',
        (SELECT COUNT(*) FROM comprovantes_temporarios c JOIN pagamentos_informados p ON p.pin_id = c.cpt_pin WHERE p.pin_usr = " . (int)$ces_rn . "), '|',
        (SELECT COUNT(*) FROM transacoes t JOIN lancamentos l ON l.lan_tra = t.tra_id JOIN contas c ON c.con_id = l.lan_con
          AND c.con_tipo = 'cestante' WHERE c.con_usr = " . (int)$ces_rn . "))");
};
$antes_rn = $conta_rn();
$r_rn = $tem_rcc ? registra_pagamento_com_comprovante($ces_rn, date('Y-m-d'), 21.00, $dest_ok, '', 'pagamento com anexo', $c_ok) : null;
$pin_rn = is_array($r_rn) ? (int)$r_rn['pin_id'] : 0;
$tra_rn = is_array($r_rn) ? (int)$r_rn['tra_id'] : 0;
verifica("registrar com anexo grava o pagamento, um aviso já aprovado de origem núcleo (de quem registrou) e a cópia",
    $pin_rn > 0 && $tra_rn > 0
    && valor_escalar("SELECT CONCAT(pin_situacao, '|', pin_origem, '|', pin_tra, '|', pin_usr_decisao, '|', pin_usr, '|', pin_valor)
                      FROM pagamentos_informados WHERE pin_id = " . $pin_rn) === "aprovado|nucleo|$tra_rn|$sess_rn|$ces_rn|21.00"
    && (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_temporarios WHERE cpt_pin = " . $pin_rn) === 1
    && valor_escalar("SELECT tra_tipo FROM transacoes WHERE tra_id = " . $tra_rn) === 'pagamento',
    json_encode($r_rn));
// a passada respeita a janela do Desfazer, como nos avisos do cestante: logo depois de registrar não leva; passada a
// janela (a decisão empurrada para ontem), leva
$pins_a_enviar = function () {
    return array_map(function ($x) { return (int)$x['pin_id']; }, function_exists('comprovantes_a_enviar') ? (array)comprovantes_a_enviar(1000) : array());
};
$na_janela_rn = in_array($pin_rn, $pins_a_enviar(), true);
if ($pin_rn) executa_sql("UPDATE pagamentos_informados SET pin_dt_decisao = NOW() - INTERVAL 1 DAY WHERE pin_id = " . $pin_rn);
verifica("a passada da noite leva o aviso do núcleo ao Drive como os outros, depois da janela do Desfazer",
    $pin_rn > 0 && !$na_janela_rn && in_array($pin_rn, $pins_a_enviar(), true));
$lista_rn = avisos_do_cestante($ces_rn);
verifica("o cestante não vê o aviso de origem núcleo em Seus avisos",
    $pin_rn > 0 && is_array($lista_rn) && !in_array($pin_rn, array_map(function ($x) { return (int)$x['pin_id']; }, $lista_rn), true));
$desf_rn = $tra_rn ? desfaz_pagamento($tra_rn) : false;
verifica("Desfazer o registro leva o pagamento, o aviso e a cópia (o aviso não volta a esperar)",
    $desf_rn && $conta_rn() === $antes_rn, var_export(array($desf_rn, $conta_rn(), $antes_rn), true));
// apagar depois da noite: o aviso já tem o link do Drive e não tem mais cópia
$r_rn2 = $tem_rcc ? registra_pagamento_com_comprovante($ces_rn, date('Y-m-d'), 22.00, $dest_ok, '', 'pagamento com anexo', $c_ok) : null;
$pin_rn2 = is_array($r_rn2) ? (int)$r_rn2['pin_id'] : 0;
$tra_rn2 = is_array($r_rn2) ? (int)$r_rn2['tra_id'] : 0;
if ($pin_rn2)
{
    executa_sql("UPDATE pagamentos_informados SET pin_drive = 'https://drive.google.com/file/d/teste-rn/view' WHERE pin_id = " . $pin_rn2);
    executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin = " . $pin_rn2);
}
$ap_rn2 = $tra_rn2 ? apaga_lancamento($tra_rn2, 'teste do registro do núcleo', '2026-12-15') : false;
verifica("apagar depois da noite (sem cópia, com o link) leva o pagamento e o aviso",
    $ap_rn2 && $conta_rn() === $antes_rn, var_export(array($ap_rn2, $conta_rn(), $antes_rn), true));
$sem_anexo_rn = $tem_rcc ? registra_pagamento_com_comprovante($ces_rn, date('Y-m-d'), 23.00, $dest_ok, '', 'x', null) : 'sem a função';
$dest_ruim_rn = $tem_rcc ? registra_pagamento_com_comprovante($ces_rn, date('Y-m-d'), 23.00, '999999', '', 'x', $c_ok) : 'sem a função';
verifica("sem anexo válido, ou com destino que a lista não oferece, nada é gravado (nem pagamento, nem aviso, nem cópia)",
    $sem_anexo_rn === null && $dest_ruim_rn === null && $conta_rn() === $antes_rn,
    var_export(array($sem_anexo_rn, $dest_ruim_rn, $conta_rn()), true));
$como_pi($ces_pa, $nuc_pa);

echo "\ncomprovante: quem vê a cópia\n";
$cv = function ($pin) { return function_exists('copia_para_ver') ? copia_para_ver($pin) : 'x'; };
$a_v = $aviso_pi($ces_pa, 21.00, '2026-11-20');
insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($a_v, 'image/png', " . strlen($png) . ", " . prep_para_bd($png) . ")");
$a_sem = $aviso_pi($ces_pa, 22.00, '2026-11-21');
$a_torto = $aviso_pi($ces_pa, 23.00, '2026-11-22');              // tipo gravado que não bate com o conteúdo
insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($a_torto, 'image/png', 9, '<svg></svg>')");
$como_pi($ces_pa, $nuc_pa);
verifica("quem informou vê a cópia, com o tipo conferido", is_array($cv($a_v)) && $cv($a_v)['tipo'] === 'image/png' && $cv($a_v)['conteudo'] === $png);
verifica("cópia cujo conteúdo não é do tipo gravado não sai", $cv($a_torto) === false);
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
verifica("quem cuida das finanças do núcleo vê", is_array($cv($a_v)));
$como_pi($fin_pa, $nuc_pa, array(PAP_ADM, PAP_BETA_TESTER));
verifica("a Rede vê", is_array($cv($a_v)));
$como_pi($ces_pa2, $nuc_pa);
verifica("outro cestante do mesmo núcleo não vê", $cv($a_v) === false);
$como_pi($fin_pa, $nuc_pb, array(PAP_RESP_FINANCAS_NUCLEO));
verifica("finanças de outro núcleo não vê", $cv($a_v) === false);
$como_pi(null, $nuc_pa);
verifica("sem pessoa na sessão não vê", $cv($a_v) === false);
$como_pi($ces_pa, $nuc_pa);
verifica("sem cópia, ou id que não é id, é false", $cv($a_sem) === false && $cv('1 abc') === false && $cv(999999999) === false
    && $cv(array($a_v)) === false);
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
executa_sql("CREATE TEMPORARY TABLE usuarios (x int) ENGINE=InnoDB");
$cv_q = $cv($a_v);
executa_sql("DROP TEMPORARY TABLE usuarios");
verifica("para quem não é o dono, consulta de permissão que não roda nega", $cv_q === false || $cv_q === null);
executa_sql("CREATE TEMPORARY TABLE comprovantes_temporarios (x int) ENGINE=InnoDB");
$cv_c = $cv($a_v);
executa_sql("DROP TEMPORARY TABLE comprovantes_temporarios");
verifica("consulta da cópia que não roda é null", $cv_c === null);
$_SESSION = $sessao_pi;

echo "\ncomprovante: o envio que falhou\n";
$ea = function ($nuc, $usr = null) { return function_exists('envios_atrasados') ? envios_atrasados($nuc, $usr) : 'x'; };
$nuc_ea = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucpi_e','Nucleo envio',0)");
$ces_ea = $pessoa_pi('piea', $nuc_ea);
$atrasado = function ($tent, $erro, $sit = 'aprovado', $copia = true, $quando = '2026-11-20 10:00:00') use ($ces_ea) {
    $p = insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao, pin_dt_decisao, pin_drive_tentativas, pin_drive_erro)
                 VALUES ($ces_ea, 10, '2026-11-20', '$sit', '$quando', $tent, " . ($erro === null ? "NULL" : prep_para_bd($erro)) . ")");
    if ($copia) insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($p, 'image/png', 4, 'abcd')");
    return $p;
};
$ha_1_dia  = valor_escalar("SELECT NOW() - INTERVAL 1 DAY");    // pelo relógio do banco, que é o da passada
$ha_3_dias = valor_escalar("SELECT NOW() - INTERVAL 3 DAY");
$atrasado(1, 'uma vez', 'aprovado', true, $ha_1_dia);          // uma falha, aprovado ontem: ainda não conta
$atrasado(2, 'cota antiga', 'aprovado', true, '2026-11-20 10:00:00');
$atrasado(3, 'cota nova', 'aprovado', true, '2026-11-21 10:00:00');
$atrasado(0, null, 'aprovado', true, $ha_3_dias);              // nenhuma tentativa em 3 dias: a passada não está rodando
$atrasado(5, 'sem cópia', 'aprovado', false);                  // já foi, não conta
$atrasado(5, 'aguardando', 'aguardando');                      // não aprovado, não conta
verifica("conta o aprovado com cópia que falhou duas vezes ou espera há mais de 2 dias, com o último erro anotado",
    $ea($nuc_ea) === array('n' => 3, 'erro' => 'cota nova'), json_encode($ea($nuc_ea)));
verifica("com uma pessoa só, o núcleo não filtra", $ea(null, $ces_ea) === array('n' => 3, 'erro' => 'cota nova'));
$nuc_es = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nucpi_s','Nucleo parado',0)");
$ces_es = $pessoa_pi('pies', $nuc_es);
foreach (array($ha_3_dias, $ha_1_dia) as $quando) {
    $p_es = insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao, pin_dt_decisao)
                    VALUES ($ces_es, 10, '2026-11-20', 'aprovado', '$quando')");
    insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($p_es, 'image/png', 4, 'abcd')");
}
verifica("passada que nunca rodou: o aprovado há 3 dias conta, sem erro anotado; o de ontem ainda não",
    $ea($nuc_es) === array('n' => 1, 'erro' => null), json_encode($ea($nuc_es)));
verifica("núcleo sem atraso dá zero", $ea($nuc_pb) === array('n' => 0, 'erro' => null));
$ea_todos = $ea(null);
verifica("sem núcleo e sem pessoa, conta todos os núcleos (a Rede antes de escolher)", is_array($ea_todos) && $ea_todos['n'] >= 2,
    json_encode($ea_todos));
verifica("id que não é id é null", $ea('1 abc') === null && $ea(null, '1 abc') === null);
executa_sql("CREATE TEMPORARY TABLE pagamentos_informados (x int) ENGINE=InnoDB");
$ea_q = $ea($nuc_ea);
executa_sql("DROP TEMPORARY TABLE pagamentos_informados");
verifica("consulta que não roda é null", $ea_q === null);

echo "\ncomprovante: a passada da noite\n";
$tem_noite = function_exists('nome_do_comprovante') && function_exists('processa_comprovantes') && function_exists('comprovantes_a_enviar');
$nm = $tem_noite ? nome_do_comprovante(array('dt' => '2026-11-28', 'nucleo' => 'Santa', 'cestante' => 'Ful/ano', 'valor' => 80.0,
                                             'pin_id' => 7, 'tipo' => 'application/pdf')) : null;
verifica("o nome do arquivo e as pastas: a do núcleo e, dentro dela, a do mês",
    $nm === array('nucleo' => 'Santa', 'mes' => '2026-11', 'nome' => '2026-11-28 - Santa - Ful-ano - R$ 80,00 - id 7.pdf'),
    json_encode($nm));
$nm2 = $tem_noite ? nome_do_comprovante(array('dt' => '2026-11-28', 'nucleo' => 'Santa', 'cestante' => str_repeat('a', 300), 'valor' => 1234.5,
                                              'pin_id' => 7, 'tipo' => 'image/jpeg')) : null;
verifica("nome comprido corta o nome da pessoa, nunca o fim", is_array($nm2) && mb_strlen($nm2['nome'], 'UTF-8') === 150
    && substr($nm2['nome'], -strlen(' - R$ 1.234,50 - id 7.jpg')) === ' - R$ 1.234,50 - id 7.jpg', json_encode($nm2));
$nm3 = $tem_noite ? nome_do_comprovante(array('dt' => '2026-11-28', 'nucleo' => "Nucleo\\de\x01teste", 'cestante' => "Nome\nde teste", 'valor' => 5.0,
                                              'pin_id' => 8, 'tipo' => 'image/png')) : null;
verifica("barra invertida e caractere de controle não passam, no nome nem na pasta", is_array($nm3)
    && $nm3['nome'] === '2026-11-28 - Nucleo-de teste - Nome de teste - R$ 5,00 - id 8.png'
    && isset($nm3['nucleo']) && $nm3['nucleo'] === 'Nucleo-de teste', json_encode($nm3));
$nm4 = $tem_noite ? nome_do_comprovante(array('dt' => '2026-11-28', 'nucleo' => null, 'cestante' => 'Fulano', 'valor' => 5.0,
                                              'pin_id' => 9, 'tipo' => 'image/png')) : null;
verifica("cestante sem núcleo vai para a pasta 'sem núcleo'", is_array($nm4) && isset($nm4['nucleo']) && $nm4['nucleo'] === 'sem núcleo',
    json_encode($nm4));
// A pasta tem teto próprio (o script recusa acima de 100), tirado antes do corte que faz o núcleo caber no
// nome do arquivo: esse corte depende do valor e do número do aviso, e daria pastas diferentes a um núcleo só.
$nm5 = $tem_noite ? nome_do_comprovante(array('dt' => '2026-11-28', 'nucleo' => str_repeat('ú', 300), 'cestante' => 'Fulano',
                                              'valor' => 5.0, 'pin_id' => 9, 'tipo' => 'image/png')) : null;
$nm6 = $tem_noite ? nome_do_comprovante(array('dt' => '2026-11-28', 'nucleo' => str_repeat('ú', 300), 'cestante' => 'Fulano',
                                              'valor' => 1234567.89, 'pin_id' => 123456, 'tipo' => 'application/pdf')) : null;
verifica("núcleo de nome comprido: a pasta para em 100 caracteres, a mesma para qualquer valor e aviso",
    is_array($nm5) && is_array($nm6) && isset($nm5['nucleo'], $nm6['nucleo']) && $nm5['nucleo'] === str_repeat('ú', 100)
    && $nm6['nucleo'] === $nm5['nucleo'] && mb_strlen($nm5['nome'], 'UTF-8') <= 150 && mb_strlen($nm6['nome'], 'UTF-8') <= 150,
    json_encode(array($nm5, $nm6)));

// Avisos aprovados com cópia, de uma pessoa nova do núcleo A, e um transporte falso no lugar do Google:
// ele anota quem foi chamado e responde o que o teste mandar (por padrão, um link do Drive).
$ces_n = $pessoa_pi('pinoite', $nuc_pa);
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
$aprovado_c = function ($informado, $aprovado, $dt, $decidido, $copia = true) use ($aviso_pi, $aprova, $linha_pi, $ces_n, $cx_pa, $png) {
    $p = $aviso_pi($ces_n, $informado, '2026-11-27');
    if ($copia) insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($p, 'image/png', "
                       . strlen($png) . ", " . prep_para_bd($png) . ")");
    $r = $aprova($p, $linha_pi($aprovado, $dt, $cx_pa), true);
    executa_sql("UPDATE pagamentos_informados SET pin_dt_decisao = $decidido WHERE pin_id = $p");
    return array('pin' => $p, 'tra' => (int)$r['tra_id'], 'estado' => $r['estado']);
};
$chamadas = array(); $envios = array();
$falso = function ($respostas = array()) use (&$chamadas, &$envios) {
    return function ($envio) use (&$chamadas, &$envios, $respostas) {
        $pin = preg_match('/ - id (\d+)\.(jpg|png|pdf)$/', (string)$envio['nome'], $m) ? (int)$m[1] : 0;
        $chamadas[] = $pin; $envios[$pin] = $envio;
        return array_key_exists($pin, $respostas) ? $respostas[$pin]
            : array('ok' => true, 'url' => 'https://drive.google.com/file/d/teste' . $pin . '/view');
    };
};
$pin_de = function ($pin, $campo) { return valor_escalar("SELECT $campo FROM pagamentos_informados WHERE pin_id = " . (int)$pin); };
$copias = function ($pin) { return (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_temporarios WHERE cpt_pin = " . (int)$pin); };
$tra_de = function ($tra, $campo) { return valor_escalar("SELECT $campo FROM transacoes WHERE tra_id = " . (int)$tra); };

$A = $aprovado_c(12.00, 12.50, '2026-11-28', "NOW() - INTERVAL 10 MINUTE");   // aprovado com valor e dia corrigidos
$C = $aprovado_c(13.00, 13.00, '2026-11-28', "NOW() - INTERVAL 11 MINUTE");
executa_sql("UPDATE transacoes SET tra_comprovante = 'PIX 123' WHERE tra_id = " . (int)$C['tra']);
$B = $aprovado_c(14.00, 14.00, '2026-11-28', "NOW() - INTERVAL 1 MINUTE");    // dentro do Desfazer
$N3 = $aprovado_c(15.00, 15.00, '2026-11-28', "'2020-01-01 09:00:00'", false); // aprovado sem cópia
$N4 = $aprovado_c(16.00, 16.00, '2026-11-28', "'2020-01-01 09:01:00'");        // já foi ao Drive
executa_sql("UPDATE pagamentos_informados SET pin_drive = 'https://drive.google.com/file/d/antes/view' WHERE pin_id = " . (int)$N4['pin']);
$N1 = $aviso_pi($ces_n, 17.00, '2026-11-27');                                    // aguardando, com cópia
insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($N1, 'image/png', 4, 'abcd')");
$N2 = insere("INSERT INTO pagamentos_informados (pin_usr, pin_valor, pin_dt, pin_situacao, pin_dt_decisao)
              VALUES ($ces_n, 18, '2026-11-27', 'recusado', '2020-01-01 09:02:00')");   // recusado, com cópia
insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ($N2, 'image/png', 4, 'abcd')");
verifica("fixture: os avisos aprovados", $A['estado'] === 'aprovado' && $C['estado'] === 'aprovado' && $B['estado'] === 'aprovado'
    && $N3['estado'] === 'aprovado' && $N4['estado'] === 'aprovado');

$r1 = $tem_noite ? processa_comprovantes(50, $falso()) : null;
verifica("a passada leva o aprovado fora do Desfazer: link no aviso e no pagamento, cópia apagada", is_array($r1)
    && $pin_de($A['pin'], 'pin_drive') === 'https://drive.google.com/file/d/teste' . $A['pin'] . '/view'
    && $pin_de($A['pin'], 'pin_drive_erro') === null && $copias($A['pin']) === 0
    && $tra_de($A['tra'], 'tra_comprovante') === 'https://drive.google.com/file/d/teste' . $A['pin'] . '/view', json_encode($r1));
verifica("com o rastro de quem aprovou", (int)$tra_de($A['tra'], 'tra_usr_alteracao') === (int)$fin_pa && $tra_de($A['tra'], 'tra_dt_alteracao') !== null);
verifica("o envio leva a pasta do núcleo do cestante, o mês, o nome com o dia e o valor do pagamento, o tipo e o arquivo em base64",
    isset($envios[$A['pin']]['nucleo']) && $envios[$A['pin']]['nucleo'] === 'nucpi_a' && $envios[$A['pin']]['mes'] === '2026-11'
    && $envios[$A['pin']]['nome'] === '2026-11-28 - nucpi_a - pinoite de teste - R$ 12,50 - id ' . $A['pin'] . '.png'
    && $envios[$A['pin']]['tipo'] === 'image/png' && $envios[$A['pin']]['conteudo'] === base64_encode($png),
    json_encode(isset($envios[$A['pin']]) ? array_diff_key($envios[$A['pin']], array('conteudo' => 1)) : null));
verifica("comprovante já preenchido no pagamento fica; o aviso guarda o link e a cópia sai",
    $tra_de($C['tra'], 'tra_comprovante') === 'PIX 123' && $tra_de($C['tra'], 'tra_usr_alteracao') === null
    && $pin_de($C['pin'], 'pin_drive') !== null && $copias($C['pin']) === 0);
verifica("dentro do Desfazer, aguardando, recusado, sem cópia ou já no Drive: ninguém chama",
    !array_intersect(array($B['pin'], $N1, $N2, $N3['pin'], $N4['pin']), $chamadas) && $copias($B['pin']) === 1, json_encode($chamadas));

$D = $aprovado_c(21.00, 21.00, '2026-11-28', "'2020-01-02 10:00:00'");
$E = $aprovado_c(22.00, 22.00, '2026-11-28', "'2020-01-02 10:01:00'");
$F = $aprovado_c(23.00, 23.00, '2026-11-28', "'2020-01-02 10:02:00'");
$chamadas = array();
$r2 = $tem_noite ? processa_comprovantes(50, $falso(array(
    $D['pin'] => array('ok' => false, 'erro' => 'cota ' . str_repeat('x', 300)),
    $E['pin'] => null,                                                               // HTML, ou nada
    $F['pin'] => array('ok' => true, 'url' => 'https://evil.example/x')))) : null;
$falhou_bem = function ($a) use ($pin_de, $copias, $tra_de) {
    return (int)$pin_de($a['pin'], 'pin_drive_tentativas') === 1 && $pin_de($a['pin'], 'pin_drive') === null
        && (string)$pin_de($a['pin'], 'pin_drive_erro') !== '' && mb_strlen((string)$pin_de($a['pin'], 'pin_drive_erro'), 'UTF-8') <= 200
        && $copias($a['pin']) === 1 && in_array($tra_de($a['tra'], 'tra_comprovante'), array(null, ''), true); };
verifica("o script recusa, não responde JSON ou manda link fora do Drive: tentativa + 1, erro, cópia mantida",
    $falhou_bem($D) && $falhou_bem($E) && $falhou_bem($F) && strpos((string)$pin_de($D['pin'], 'pin_drive_erro'), 'cota') !== false,
    json_encode(array($pin_de($D['pin'], 'pin_drive_erro'), $pin_de($E['pin'], 'pin_drive_erro'), $pin_de($F['pin'], 'pin_drive_erro'))));
verifica("e as falhas voltam na resposta da passada", is_array($r2) && count(array_intersect(array($D['pin'], $E['pin'], $F['pin']),
    array_map(function ($f) { return $f['pin_id']; }, $r2['falhas']))) === 3, json_encode($r2));
executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin IN (" . $D['pin'] . "," . $E['pin'] . "," . $F['pin'] . ")");

$G1 = $aprovado_c(31.00, 31.00, '2026-11-28', "'2020-01-03 10:00:00'");
$G2 = $aprovado_c(32.00, 32.00, '2026-11-28', "'2020-01-03 10:01:00'");
$G3 = $aprovado_c(33.00, 33.00, '2026-11-28', "'2020-01-03 10:02:00'");
$chamadas = array();
$r3 = $tem_noite ? processa_comprovantes(50, $falso(array($G2['pin'] => array('ok' => false, 'erro' => 'falhou')))) : null;
verifica("o segundo de três falha: o primeiro e o terceiro ficam gravados",
    $pin_de($G1['pin'], 'pin_drive') !== null && $pin_de($G2['pin'], 'pin_drive') === null && $pin_de($G3['pin'], 'pin_drive') !== null
    && $copias($G2['pin']) === 1, json_encode($r3));
executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin = " . $G2['pin']);

$L1 = $aprovado_c(41.00, 41.00, '2026-11-28', "'2020-01-04 10:00:00'");
$L2 = $aprovado_c(42.00, 42.00, '2026-11-28', "'2020-01-04 10:01:00'");
$L3 = $aprovado_c(43.00, 43.00, '2026-11-28', "'2020-01-04 10:02:00'");
$chamadas = array();
if ($tem_noite) processa_comprovantes(2, $falso());
verifica("o limite da passada: dois, do mais antigo", $chamadas === array($L1['pin'], $L2['pin']), json_encode($chamadas));
executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin = " . $L3['pin']);

$K = array();
for ($k = 0; $k < 4; $k++) $K[] = $aprovado_c(51.00 + $k, 51.00 + $k, '2026-11-28', "'2020-01-05 10:0$k:00'");
$chamadas = array();
$r5 = $tem_noite ? processa_comprovantes(50, $falso(array_fill_keys(array_map(function ($x) { return $x['pin']; }, $K),
                                                                   array('ok' => false, 'erro' => 'fora do ar')))) : null;
verifica("três falhas seguidas param a passada: o quarto fica para a noite seguinte",
    $chamadas === array($K[0]['pin'], $K[1]['pin'], $K[2]['pin']) && is_array($r5) && $r5['parou'] === true
    && (int)$pin_de($K[3]['pin'], 'pin_drive_tentativas') === 0, json_encode(array($chamadas, $r5)));
executa_sql("DELETE FROM comprovantes_temporarios WHERE cpt_pin = " . $K[3]['pin']);

// A pasta é a do núcleo do CESTANTE, lido do cadastro dele na hora do envio, e não a de quem aprovou: aqui
// quem aprova é do núcleo A, e o cestante passa para o B antes da passada.
$M = $aprovado_c(61.00, 61.00, '2026-11-28', "'2020-01-06 10:00:00'");
executa_sql("UPDATE usuarios SET usr_nuc = $nuc_pb WHERE usr_id = $ces_n");
$chamadas = array(); $envios = array();
if ($tem_noite) processa_comprovantes(50, $falso());
executa_sql("UPDATE usuarios SET usr_nuc = $nuc_pa WHERE usr_id = $ces_n");
verifica("a pasta é a do núcleo do cestante no cadastro, e não a de quem aprovou",
    isset($envios[$M['pin']]['nucleo']) && $envios[$M['pin']]['nucleo'] === 'nucpi_b'
    && strpos((string)$envios[$M['pin']]['nome'], ' - nucpi_b - ') !== false,
    json_encode(isset($envios[$M['pin']]) ? array_diff_key($envios[$M['pin']], array('conteudo' => 1)) : null));
verifica("sem endereço do script, o envio de verdade não sai", function_exists('envia_ao_drive')
    && envia_ao_drive(array('mes' => '2026-11', 'nome' => 'x.png', 'tipo' => 'image/png', 'conteudo' => 'eA=='), '', 'abc')['ok'] === false
    && envia_ao_drive(array('mes' => '2026-11', 'nome' => 'x.png', 'tipo' => 'image/png', 'conteudo' => 'eA=='), 'http://exemplo.org/x', 'abc')['ok'] === false);
$rec = function_exists('envia_ao_drive')
    ? envia_ao_drive(array('mes' => '2026-11', 'nome' => 'x.png', 'tipo' => 'image/png', 'conteudo' => 'eA=='), 'https://127.0.0.1:9/x', 'abc') : null;
verifica("servidor que não atende vira erro com o motivo, e não exceção", is_array($rec) && $rec['ok'] === false
    && strpos((string)$rec['erro'], 'curl') === 0, json_encode($rec));
// O corpo do POST é o que o script recebe: o transporte falso acima não o vê, então ele tem teste próprio.
$cp = function_exists('corpo_do_envio')
    ? corpo_do_envio(array('nucleo' => 'Grajaú', 'mes' => '2026-11', 'nome' => 'x.png', 'tipo' => 'image/png', 'conteudo' => 'eA=='), " abc \n")
    : null;
verifica("o corpo do POST: o segredo sem espaços nas pontas, a pasta do núcleo, o mês, o nome, o tipo e o conteúdo",
    is_string($cp) && json_decode($cp, true) === array('segredo' => 'abc', 'nucleo' => 'Grajaú', 'mes' => '2026-11', 'nome' => 'x.png',
                                                        'tipo' => 'image/png', 'conteudo' => 'eA=='), (string)$cp);
$cp2 = function_exists('corpo_do_envio')
    ? corpo_do_envio(array('mes' => '2026-11', 'nome' => 'x.png', 'tipo' => 'image/png', 'conteudo' => 'eA=='), 'abc') : null;
verifica("envio sem a pasta do núcleo vai com ela vazia, e o script recusa: nunca cai na raiz da pasta",
    is_string($cp2) && is_array(json_decode($cp2, true)) && json_decode($cp2, true)['nucleo'] === '', (string)$cp2);

echo "\ncomprovante: o Saldo de quem pagou\n";
$cg = function ($usr) { return function_exists('comprovantes_guardados_de') ? comprovantes_guardados_de($usr) : 'x'; };
$g_n = $cg($ces_n);
verifica("os pagamentos de quem pagou cujo comprovante a passada levou ao Drive, com o link",
    is_array($g_n) && isset($g_n[$A['tra']]) && $g_n[$A['tra']] === 'https://drive.google.com/file/d/teste' . $A['pin'] . '/view'
    && !isset($g_n[$D['tra']]), json_encode($g_n));
verifica("quem não tem nenhum dá lista vazia; id que não é id dá null", $cg($ces_pb) === array() && $cg('1 abc') === null);
$_SESSION = $sessao_pi;

// O COMPROVANTE DO LANÇAMENTO (09/12/2026): quem registra um pagamento no Caixa do Núcleo, em Despesas da Rede ou em
// A Pagar Produtores anexa a foto ou o PDF; a cópia espera em comprovantes_de_lancamentos, presa ao lançamento, até a
// passada da noite. Spec: docs/superpowers/specs/2026-12-09-comprovante-nucleo-e-rede-design.md.
echo "\ncomprovante do lancamento: a copia\n";
// Núcleo e caixa próprios da seção; a sessão é a da Rede (Finanças), que lança e exclui em qualquer caixa.
$nuc_cl = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuccl','Nucleo do comprovante',0)");
$cx_cl  = conta_do_nucleo($nuc_cl) ?: cria_conta('nucleo', array('con_nuc' => $nuc_cl, 'con_nome' => 'Caixa do comprovante'));
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_cl);
$tem_cl = function_exists('lanca_com_comprovante') && function_exists('guarda_comprovante_do_lancamento')
       && function_exists('lancamentos_com_comprovante_esperando');
$anexo_cl = comprovante_do_envio('image/png', base64_encode($png));
$despesa_cl = function ($dt, $valor) use ($nuc_cl) {
    return function () use ($nuc_cl, $dt, $valor) {
        return lanca_movimento_nucleo($nuc_cl, 'despesa', $dt, $valor, null, array('categoria' => 'passagens'));
    };
};
verifica("fixture: nucleo, caixa e anexo da secao", $nuc_cl && $cx_cl && !empty($anexo_cl['ok']));
$t_cl = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-20 10:00:00', 40.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
verifica("lancar com comprovante grava o lancamento e a copia, base nucleos e o nucleo do caixa",
    $t_cl > 0 && valor_escalar("SELECT CONCAT(cdl_base,'|',cdl_nuc,'|',cdl_tipo,'|',cdl_bytes,'|',cdl_tentativas) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_cl)
       === 'nucleos|' . $nuc_cl . '|image/png|' . strlen($png) . '|0'
    && valor_escalar("SELECT cdl_conteudo FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_cl) === $png,
    var_export($t_cl, true));
$antes_cl = (int)valor_escalar("SELECT COUNT(*) FROM transacoes");
$t_ruim = $tem_cl ? lanca_com_comprovante(function () { return null; }, 'nucleos', $nuc_cl, $anexo_cl) : 'sem a função';
verifica("lancamento recusado nao deixa copia nem transacao",
    $t_ruim === null && (int)valor_escalar("SELECT COUNT(*) FROM transacoes") === $antes_cl);
$t_base = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-20 11:00:00', 41.00), 'outra', $nuc_cl, $anexo_cl) : 'sem a função';
verifica("base desconhecida desfaz tudo, inclusive o lancamento",
    $t_base === null && (int)valor_escalar("SELECT COUNT(*) FROM transacoes") === $antes_cl, var_export($t_base, true));
$t_sem = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-20 12:00:00', 42.00), 'nucleos', $nuc_cl, array('ok' => false, 'erro' => 'x')) : 'sem a função';
verifica("anexo que nao e anexo desfaz tudo",
    $t_sem === null && (int)valor_escalar("SELECT COUNT(*) FROM transacoes") === $antes_cl, var_export($t_sem, true));
verifica("guardar: nucleos sem nucleo, base desconhecida e anexo que nao e anexo sao recusados",
    $tem_cl && guarda_comprovante_do_lancamento($t_cl, 'nucleos', null, $anexo_cl) === false
    && guarda_comprovante_do_lancamento($t_cl, 'x', null, $anexo_cl) === false
    && guarda_comprovante_do_lancamento($t_cl, 'rede', null, array('ok' => false)) === false);
verifica("esperando: so o que tem copia, ids malformados ignorados",
    $tem_cl && lancamentos_com_comprovante_esperando(array($t_cl, 999999999, 'x', -1)) === array((int)$t_cl => true)
    && lancamentos_com_comprovante_esperando(array()) === array() && lancamentos_com_comprovante_esperando('nada') === array());
verifica("excluir o lancamento leva a copia (FK)", $tem_cl && apaga_lancamento($t_cl, 'teste', '2026-12-01') === true
    && valor_escalar("SELECT COUNT(*) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_cl) === '0');
echo "\ncomprovante do lancamento: a correcao nao troca o comprovante que espera\n";
// Com a cópia esperando a noite, o link só entra em campo vazio: a correção mantém o comprovante gravado (vazio, porque
// com arquivo o texto é ignorado no registro). Sem a cópia, a correção grava o texto como sempre.
$con_rede_cl = cria_conta('rede', array('con_nome' => 'Rede Origem Comprovante', 'con_chave' => 'rede_origem_comprovante'));
if (!$con_rede_cl) $con_rede_cl = valor_escalar("SELECT con_id FROM contas WHERE con_chave = 'rede_origem_comprovante'");
$d_cl = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-21 10:00:00', 30.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
$r_cl = $tem_cl ? lanca_com_comprovante(function () use ($con_rede_cl) {
    return lanca_despesa_da_rede('2026-11-21', 'sistemas', 50.00, $con_rede_cl, 'despesa da Rede de teste', array(), null, false);
}, 'rede', null, $anexo_cl) : null;
verifica("fixture: despesa do nucleo e despesa da Rede, as duas com copia esperando",
    $d_cl > 0 && $r_cl > 0 && $tem_cl && lancamentos_com_comprovante_esperando(array($d_cl, $r_cl)) === array((int)$d_cl => true, (int)$r_cl => true),
    var_export(array($d_cl, $r_cl), true));
$ok1 = $d_cl ? edita_despesa_do_nucleo($d_cl, '2026-11-21', 31.00, 'passagens', '', 'corrigida', 'digitado na correcao', false, '2026-12-01') : false;
verifica("com copia esperando, corrigir a despesa do nucleo nao grava o comprovante digitado, e o resto vale",
    $ok1 && $tra_de($d_cl, 'tra_comprovante') === null && $tra_de($d_cl, 'tra_historico') === 'corrigida'
    && valor_escalar("SELECT ABS(lan_valor) FROM lancamentos WHERE lan_tra = " . (int)$d_cl . " AND lan_con = " . (int)$cx_cl) === '31.00',
    var_export(array($ok1, $tra_de($d_cl, 'tra_comprovante')), true));
$ok2 = $r_cl ? edita_despesa_da_rede($r_cl, '2026-11-21', 'sistemas', 50.00, $con_rede_cl, 'corrigida da Rede', array(), 'digitado na correcao', false, '2026-12-01') : false;
verifica("com copia esperando, corrigir a despesa da Rede nao grava o comprovante digitado, e o resto vale",
    $ok2 && $tra_de($r_cl, 'tra_comprovante') === null && $tra_de($r_cl, 'tra_historico') === 'corrigida da Rede',
    var_export(array($ok2, $tra_de($r_cl, 'tra_comprovante')), true));
executa_sql("DELETE FROM comprovantes_de_lancamentos WHERE cdl_tra IN (" . (int)$d_cl . ", " . (int)$r_cl . ")");
$ok3 = $d_cl ? edita_despesa_do_nucleo($d_cl, '2026-11-21', 31.00, 'passagens', '', 'corrigida', 'digitado depois', false, '2026-12-01') : false;
$ok4 = $r_cl ? edita_despesa_da_rede($r_cl, '2026-11-21', 'sistemas', 50.00, $con_rede_cl, 'corrigida da Rede', array(), 'digitado depois', false, '2026-12-01') : false;
verifica("sem copia, a correcao grava o comprovante como sempre",
    $ok3 && $ok4 && $tra_de($d_cl, 'tra_comprovante') === 'digitado depois' && $tra_de($r_cl, 'tra_comprovante') === 'digitado depois');
echo "\ncomprovante do lancamento: o que a noite leva e o nome do arquivo\n";
$tem_nm = function_exists('nome_do_comprovante_do_lancamento') && function_exists('comprovantes_de_lancamentos_a_enviar');
$n_nuc = $tem_nm ? nome_do_comprovante_do_lancamento(array('tra_id' => 501, 'base' => 'nucleos', 'nucleo' => 'Nucleo Teste',
    'tipo' => 'image/png', 'dt' => '2026-11-20', 'valor' => 40.0, 'tra_tipo' => 'despesa', 'categoria' => 'passagens',
    'favorecido' => 'Fulano', 'historico' => '', 'produtor' => null, 'conta' => null)) : null;
verifica("nome do nucleo: dia, nucleo, o que foi, valor e id, na pasta do nucleo e do mes",
    $n_nuc === array('base' => 'nucleos', 'nucleo' => 'Nucleo Teste', 'mes' => '2026-11',
                     'nome' => '2026-11-20 - Nucleo Teste - ' . categorias_de_despesa()['passagens'] . ' - Fulano - R$ 40,00 - id 501.png'),
    var_export($n_nuc, true));
$n_rede = $tem_nm ? nome_do_comprovante_do_lancamento(array('tra_id' => 502, 'base' => 'rede', 'nucleo' => null,
    'tipo' => 'application/pdf', 'dt' => '2026-11-10', 'valor' => 400.0, 'tra_tipo' => 'pagamento_produtor', 'categoria' => null,
    'favorecido' => null, 'historico' => 'pagamento a produtor', 'produtor' => 'Sitio Beltrano', 'conta' => 'Rede (conta de teste)')) : null;
verifica("nome da Rede: sem pasta de nucleo, com o produtor e a conta",
    is_array($n_rede) && $n_rede['base'] === 'rede' && $n_rede['nucleo'] === null && $n_rede['mes'] === '2026-11'
    && $n_rede['nome'] === '2026-11-10 - pagamento a produtor - Sitio Beltrano - Rede (conta de teste) - R$ 400,00 - id 502.pdf',
    var_export($n_rede, true));
$n_desc = $tem_nm ? nome_do_comprovante_do_lancamento(array('tra_id' => 504, 'base' => 'rede', 'nucleo' => null,
    'tipo' => 'image/jpeg', 'dt' => '2026-11-11', 'valor' => 9.0, 'tra_tipo' => 'despesa_rede', 'categoria' => 'sistemas',
    'favorecido' => null, 'historico' => 'domínio do site', 'produtor' => null, 'conta' => 'Rede (conta de teste)')) : null;
verifica("nome da despesa da Rede: a area e a descricao",
    is_array($n_desc) && $n_desc['nome'] === '2026-11-11 - ' . categorias_de_despesa_da_rede()['sistemas'] . ' - domínio do site - Rede (conta de teste) - R$ 9,00 - id 504.jpg',
    var_export($n_desc, true));
$fim_longo = ' - R$ 12.345,67 - id 503.jpg';
$n_longo = $tem_nm ? nome_do_comprovante_do_lancamento(array('tra_id' => 503, 'base' => 'nucleos', 'nucleo' => str_repeat('N/', 80),
    'tipo' => 'image/jpeg', 'dt' => '2026-11-21', 'valor' => 12345.67, 'tra_tipo' => 'receita', 'categoria' => null,
    'favorecido' => null, 'historico' => str_repeat("doação\tgrande ", 30), 'produtor' => null, 'conta' => null)) : null;
verifica("nome longo: ate 150, sem barra nem controle, fim com valor e id; pasta do nucleo ate 100",
    is_array($n_longo) && mb_strlen($n_longo['nome'], 'UTF-8') <= 150 && strpos($n_longo['nome'], '/') === false
    && strpos($n_longo['nome'], "\t") === false && substr($n_longo['nome'], -strlen($fim_longo)) === $fim_longo
    && mb_strlen($n_longo['nucleo'], 'UTF-8') <= 100 && strpos($n_longo['nucleo'], '/') === false,
    var_export($n_longo, true));
$n_desc_longa = $tem_nm ? nome_do_comprovante_do_lancamento(array('tra_id' => 505, 'base' => 'nucleos', 'nucleo' => 'Nucleo Teste',
    'tipo' => 'image/png', 'dt' => '2026-11-22', 'valor' => 5.0, 'tra_tipo' => 'receita', 'categoria' => null,
    'favorecido' => null, 'historico' => str_repeat('descricao comprida ', 20), 'produtor' => null, 'conta' => null)) : null;
verifica("descricao longa: o corte sai do detalhe, e o nucleo e o rotulo ficam inteiros",
    is_array($n_desc_longa) && mb_strlen($n_desc_longa['nome'], 'UTF-8') <= 150
    && strpos($n_desc_longa['nome'], '2026-11-22 - Nucleo Teste - ' . rotulos_padrao_do_caixa()['receita'] . ' - descricao') === 0
    && substr($n_desc_longa['nome'], -strlen(' - R$ 5,00 - id 505.png')) === ' - R$ 5,00 - id 505.png',
    var_export($n_desc_longa, true));
// a lista: a cópia de 10 minutos atrás vai, a de agora espera o Desfazer; sem o conteúdo
$t_velho = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-20 10:00:00', 40.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
$t_novo  = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-20 10:30:00', 44.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
$r_velho = $tem_cl ? lanca_com_comprovante(function () use ($con_rede_cl) {
    return lanca_despesa_da_rede('2026-11-12', 'sistemas', 60.00, $con_rede_cl, 'servidor de teste', array(), null, false);
}, 'rede', null, $anexo_cl) : null;
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = NOW() - INTERVAL 10 MINUTE WHERE cdl_tra IN (" . (int)$t_velho . ", " . (int)$r_velho . ")");
$lista_cl = $tem_nm ? comprovantes_de_lancamentos_a_enviar(50) : null;
$por_cl = array(); foreach ((array)$lista_cl as $l) $por_cl[$l['tra_id']] = $l;
verifica("lista: so as copias fora dos minutos do desfazer, e sem o conteudo",
    is_array($lista_cl) && isset($por_cl[$t_velho], $por_cl[$r_velho]) && !isset($por_cl[$t_novo])
    && !array_key_exists('conteudo', $por_cl[$t_velho]), var_export(array_keys($por_cl), true));
verifica("lista: o do nucleo traz base, nucleo, dia, valor, tipo e o que foi",
    isset($por_cl[$t_velho]) && $por_cl[$t_velho]['base'] === 'nucleos' && $por_cl[$t_velho]['nucleo'] === 'nuccl'
    && $por_cl[$t_velho]['dt'] === '2026-11-20' && $por_cl[$t_velho]['valor'] === 40.0 && $por_cl[$t_velho]['tipo'] === 'image/png'
    && $por_cl[$t_velho]['bytes'] === strlen($png) && $por_cl[$t_velho]['tra_tipo'] === 'despesa' && $por_cl[$t_velho]['categoria'] === 'passagens',
    var_export(isset($por_cl[$t_velho]) ? $por_cl[$t_velho] : null, true));
verifica("lista: o da Rede traz a conta de onde saiu, sem nucleo",
    isset($por_cl[$r_velho]) && $por_cl[$r_velho]['base'] === 'rede' && $por_cl[$r_velho]['nucleo'] === null
    && $por_cl[$r_velho]['conta'] === 'Rede Origem Comprovante' && $por_cl[$r_velho]['historico'] === 'servidor de teste'
    && $por_cl[$r_velho]['produtor'] === null && $por_cl[$r_velho]['valor'] === 60.0,
    var_export(isset($por_cl[$r_velho]) ? $por_cl[$r_velho] : null, true));
echo "\ncomprovante do lancamento: a passada da noite\n";
// Transporte falso próprio: anota cada envio e responde à sonda com a versão que o teste mandar.
$envios_l = array();
$falso_l = function ($versao, $respostas = array()) use (&$envios_l) {
    return function ($envio) use (&$envios_l, $versao, $respostas) {
        if (!empty($envio['sonda'])) return array('ok' => true, 'versao' => $versao, 'pasta' => 'raiz');
        $envios_l[] = $envio;
        return isset($respostas[$envio['nome']]) ? $respostas[$envio['nome']]
             : array('ok' => true, 'url' => 'https://drive.google.com/file/d/l' . count($envios_l) . '/view');
    };
};
$do_lanc = function ($tra) use (&$envios_l) {   // o envio de um lançamento, pelo número no fim do nome
    foreach ($envios_l as $e) if (isset($e['base']) && preg_match('/ - id ' . (int)$tra . '\.(jpg|png|pdf)$/', (string)$e['nome'])) return $e;
    return null;
};
$t_nuc_l  = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-23 10:00:00', 23.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
$t_rede_l = $tem_cl ? lanca_com_comprovante(function () use ($con_rede_cl) {
    return lanca_despesa_da_rede('2026-11-23', 'sistemas', 24.00, $con_rede_cl, 'hospedagem de teste', array(), null, false);
}, 'rede', null, $anexo_cl) : null;
$t_ocup_l = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-23 11:00:00', 25.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
executa_sql("UPDATE transacoes SET tra_comprovante = 'texto de antes' WHERE tra_id = " . (int)$t_ocup_l);
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = NOW() - INTERVAL 10 MINUTE WHERE cdl_tra IN ("
          . (int)$t_nuc_l . ", " . (int)$t_rede_l . ", " . (int)$t_ocup_l . ")");
verifica("fixture: tres copias de lancamento fora do desfazer", $t_nuc_l > 0 && $t_rede_l > 0 && $t_ocup_l > 0);
$tem_pl = function_exists('grava_envio_do_lancamento');
$r_v2 = $tem_pl ? processa_comprovantes(50, $falso_l(2)) : null;
verifica("script na versao 2: nenhum comprovante de lancamento vai, e a passada diz que adiou",
    is_array($r_v2) && !empty($r_v2['lancamentos_adiados']) && $do_lanc($t_nuc_l) === null && $do_lanc($t_rede_l) === null
    && valor_escalar("SELECT COUNT(*) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_nuc_l) === '1',
    json_encode($r_v2));
$envios_l = array();
$r_v3 = $tem_pl ? processa_comprovantes(50, $falso_l(3)) : null;
$e_nuc = $do_lanc($t_nuc_l); $e_rede = $do_lanc($t_rede_l);
verifica("versao 3: vai com a base certa, o nucleo so na base nucleos, e a passada nao adiou",
    is_array($r_v3) && empty($r_v3['lancamentos_adiados'])
    && $e_nuc !== null && $e_nuc['base'] === 'nucleos' && $e_nuc['nucleo'] === 'nuccl' && $e_nuc['mes'] === '2026-11'
    && $e_nuc['conteudo'] === base64_encode($png)
    && $e_rede !== null && $e_rede['base'] === 'rede' && !array_key_exists('nucleo', $e_rede) && $e_rede['mes'] === '2026-11',
    json_encode(array($r_v3, $e_nuc ? array_diff_key($e_nuc, array('conteudo' => 1)) : null, $e_rede ? array_diff_key($e_rede, array('conteudo' => 1)) : null)));
verifica("o link entra no lancamento vazio, com o carimbo de quem registrou, e a copia sai",
    strpos((string)$tra_de($t_nuc_l, 'tra_comprovante'), 'https://drive.google.com/') === 0
    && $tra_de($t_nuc_l, 'tra_usr_alteracao') === $tra_de($t_nuc_l, 'tra_usr_registro')
    && valor_escalar("SELECT COUNT(*) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_nuc_l) === '0'
    && strpos((string)$tra_de($t_rede_l, 'tra_comprovante'), 'https://drive.google.com/') === 0);
$erro_ocup = (string)valor_escalar("SELECT cdl_erro FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_ocup_l);
verifica("lancamento com comprovante ocupado: falha anotada com o link, a copia fica, e a falha volta na passada",
    $tra_de($t_ocup_l, 'tra_comprovante') === 'texto de antes'
    && strpos($erro_ocup, 'já tem comprovante') !== false && strpos($erro_ocup, 'https://drive.google.com/') !== false
    && valor_escalar("SELECT cdl_tentativas FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_ocup_l) === '1'
    && is_array($r_v3) && in_array((int)$t_ocup_l, array_map(function ($f) { return isset($f['tra_id']) ? $f['tra_id'] : null; }, $r_v3['falhas']), true),
    json_encode(array($erro_ocup, $r_v3)));
$g_sumiu = $tem_pl ? grava_envio_do_lancamento(999999998, 'https://drive.google.com/file/d/x/view') : null;
verifica("lancamento que sumiu no meio da passada: sem erro e sem resto", $g_sumiu === array('ok' => true, 'erro' => null), var_export($g_sumiu, true));
// O limite vale para as duas listas, cestantes primeiro: com 2 cópias de cestante na fila e limite 2, a de lançamento espera.
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
$Q1 = $aprovado_c(31.00, 31.00, '2026-11-28', "NOW() - INTERVAL 30 MINUTE");
$Q2 = $aprovado_c(32.00, 32.00, '2026-11-28', "NOW() - INTERVAL 29 MINUTE");
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_cl);
$t_lim_l = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-23 12:00:00', 26.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = NOW() - INTERVAL 10 MINUTE WHERE cdl_tra = " . (int)$t_lim_l);
$envios_l = array();
$r_lim = $tem_pl ? processa_comprovantes(2, $falso_l(3)) : null;
verifica("limite comum: os de cestante vao primeiro e os de lancamento esperam a noite seguinte",
    $Q1['estado'] === 'aprovado' && $Q2['estado'] === 'aprovado' && is_array($r_lim) && $r_lim['enviados'] === 2
    && count(array_filter($envios_l, function ($e) { return isset($e['base']); })) === 0
    && valor_escalar("SELECT COUNT(*) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_lim_l) === '1',
    json_encode(array($r_lim, count($envios_l))));
$corpo_l = function ($envio) { return function_exists('corpo_do_envio') ? json_decode((string)@corpo_do_envio($envio, 'seg'), true) : null; };
$corpo_ces  = $corpo_l(array('nucleo' => 'N', 'mes' => '2026-11', 'nome' => 'a.png', 'tipo' => 'image/png', 'conteudo' => 'AA'));
$corpo_nuc  = $corpo_l(array('base' => 'nucleos', 'nucleo' => 'N', 'mes' => '2026-11', 'nome' => 'a.png', 'tipo' => 'image/png', 'conteudo' => 'AA'));
$corpo_rede = $corpo_l(array('base' => 'rede', 'mes' => '2026-11', 'nome' => 'a.png', 'tipo' => 'image/png', 'conteudo' => 'AA'));
$corpo_son  = $corpo_l(array('sonda' => true));
verifica("o corpo: o de cestante continua sem base; o do lancamento leva a base, e o nucleo so na base nucleos; a sonda so o segredo",
    is_array($corpo_ces) && !array_key_exists('base', $corpo_ces) && $corpo_ces['nucleo'] === 'N'
    && is_array($corpo_nuc) && $corpo_nuc['base'] === 'nucleos' && $corpo_nuc['nucleo'] === 'N'
    && is_array($corpo_rede) && $corpo_rede['base'] === 'rede' && !array_key_exists('nucleo', $corpo_rede)
    && $corpo_son === array('segredo' => 'seg', 'sonda' => true), json_encode(array($corpo_nuc, $corpo_rede, $corpo_son)));
echo "\ncomprovante do lancamento: o anexo que chega no formulario\n";
// O arquivo vem em base64 em dois campos comuns (anexo_tipo, anexo) — nunca multipart. A etapa do Drive vai injetada
// (true), para o teste não depender do settings.php local.
$tem_ap5 = function_exists('anexo_do_post');
$post_antes = $_POST;
$_POST = array();
verifica("sem os campos, sem anexo", $tem_ap5 && anexo_do_post(true) === null);
$_POST = array('anexo_tipo' => 'image/png', 'anexo' => base64_encode($png)); $a1 = $tem_ap5 ? anexo_do_post(true) : null;
verifica("anexo valido", is_array($a1) && !empty($a1['ok']) && $a1['tipo'] === 'image/png' && $a1['bytes'] === $png);
verifica("com a etapa do Drive desligada, o anexo nao conta", $tem_ap5 && anexo_do_post(false) === null);
$_POST = array('anexo_tipo' => 'image/png', 'anexo' => '###'); $a2 = $tem_ap5 ? anexo_do_post(true) : null;
verifica("base64 invalido e recusado com motivo", is_array($a2) && empty($a2['ok']) && is_string($a2['erro']) && $a2['erro'] !== '');
$_POST = array('anexo' => base64_encode($png)); $a3 = $tem_ap5 ? anexo_do_post(true) : null;
verifica("so o conteudo, sem o tipo, ainda e anexo (e recusado)", is_array($a3) && empty($a3['ok']));
$_POST = array('anexo_tipo' => 'application/pdf', 'anexo' => ''); $a4 = $tem_ap5 ? anexo_do_post(true) : null;
verifica("so o tipo, com o conteudo vazio (PDF de 0 byte), ainda e anexo (e recusado)", is_array($a4) && empty($a4['ok']));
$_POST = array('anexo_tipo' => array('x'), 'anexo' => array('y'));
verifica("campos que nao sao texto contam como vazios", $tem_ap5 && anexo_do_post(true) === null);
$_POST = $post_antes;
$tem_ca5 = function_exists('campo_de_anexo');
ob_start(); if ($tem_ca5) campo_de_anexo('mv_comprovante', true); $html_ca = ob_get_clean();
ob_start(); if ($tem_ca5) campo_de_anexo('mv_comprovante', false); $html_ca_off = ob_get_clean();
verifica("o campo: os dois escondidos, o arquivo sem name, foto ou PDF, ligado ao campo de texto",
    strpos($html_ca, 'name="anexo_tipo"') !== false && strpos($html_ca, 'name="anexo"') !== false
    && preg_match('/<input type="file"[^>]*>/', $html_ca, $m_arq) === 1 && strpos($m_arq[0], 'name=') === false
    && strpos($m_arq[0], 'accept="image/*,application/pdf"') !== false && strpos($html_ca, 'data-texto="mv_comprovante"') !== false
    && strpos($html_ca, 'anexar foto ou PDF') !== false && strpos($html_ca, 'window.leComprovante') !== false);
verifica("com a etapa do Drive desligada, o campo nao aparece", $tem_ca5 && trim($html_ca_off) === '');
// O custo da Rede pago pelo núcleo grava UM lançamento (um repasse para a conta de passagem): a cópia fica nele.
$tra_antes_cr = (int)valor_escalar("SELECT COUNT(*) FROM transacoes");
$t_cr = ($tem_cl && is_array($a1)) ? lanca_com_comprovante(function () use ($nuc_cl) {
    return lanca_movimento_nucleo($nuc_cl, 'custo_rede', '2026-11-22 10:00:00', 30.00, null, array('historico' => 'custo de teste'));
}, 'nucleos', $nuc_cl, $a1) : null;
verifica("custo da Rede pago pelo nucleo: a copia fica no lancamento devolvido, gravado junto",
    $t_cr > 0 && valor_escalar("SELECT COUNT(*) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_cr) === '1'
    && (int)valor_escalar("SELECT COUNT(*) FROM transacoes") === $tra_antes_cr + 1, var_export($t_cr, true));
echo "\ncomprovante do lancamento: Despesas da Rede e A Pagar Produtores\n";
$q6 = array_keys((array)quotas_de_rateio());
$t_dr6 = ($tem_cl && $q6) ? lanca_com_comprovante(function () use ($con_rede_cl, $q6) {
    return lanca_despesa_da_rede('2026-11-24', 'sistemas', 70.00, $con_rede_cl, 'despesa rateada de teste', array($q6[0] => 30.00), null, false);
}, 'rede', null, $anexo_cl) : null;
verifica("despesa da Rede com comprovante: despesa, rateio e copia na base rede, juntos",
    $t_dr6 > 0 && rateio_da_despesa($t_dr6) === array((int)$q6[0] => 30.0)
    && valor_escalar("SELECT CONCAT(cdl_base,'|',IFNULL(cdl_nuc,'-')) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_dr6) === 'rede|-',
    var_export($t_dr6, true));
$antes6 = (int)valor_escalar("SELECT COUNT(*) FROM transacoes");
$t_dr6b = ($tem_cl && $q6) ? lanca_com_comprovante(function () use ($con_rede_cl, $q6) {
    return lanca_despesa_da_rede('2026-11-24', 'sistemas', 10.00, $con_rede_cl, 'rateio demais', array($q6[0] => 99.00), null, false);
}, 'rede', null, $anexo_cl) : 'sem a função';
verifica("rateio maior que o valor: nada gravado, nem copia", $t_dr6b === null && (int)valor_escalar("SELECT COUNT(*) FROM transacoes") === $antes6);
$con_prod6 = cria_conta('produtor', array('con_forn' => $forn_livre[2]));
if (!$con_prod6) $con_prod6 = valor_escalar("SELECT con_id FROM contas WHERE con_forn = " . (int)$forn_livre[2]);
$t_pp6 = ($tem_cl && $con_prod6) ? lanca_com_comprovante(function () use ($con_prod6, $con_rede_cl) {
    return lanca_pagamento_a_produtor_da_rede('2026-11-24', $con_prod6, 80.00, $con_rede_cl, 'pagamento de teste', '');
}, 'rede', null, $anexo_cl) : null;
verifica("pagamento a produtor pela Rede com comprovante: pagamento e copia na base rede, juntos",
    $t_pp6 > 0 && valor_escalar("SELECT CONCAT(cdl_base,'|',IFNULL(cdl_nuc,'-')) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$t_pp6) === 'rede|-'
    && $tra_de($t_pp6, 'tra_tipo') === 'pagamento_produtor', var_export(array($con_prod6, $t_pp6), true));
echo "\ncomprovante do lancamento: a marca na lista e o aviso de atraso\n";
$tem_at7 = function_exists('lancamentos_com_envio_atrasado') && function_exists('aviso_de_envio_atrasado_de_lancamentos')
        && function_exists('marca_de_comprovante_esperando');
// Duas cópias atrasadas do núcleo da seção — uma com duas falhas, uma de três dias — e uma de agora, que não conta.
$t_at1 = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-25 10:00:00', 11.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
$t_at2 = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-25 11:00:00', 12.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
$t_at3 = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-25 12:00:00', 13.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_tentativas = 2, cdl_erro = 'falhou' WHERE cdl_tra = " . (int)$t_at1);
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = NOW() - INTERVAL 3 DAY WHERE cdl_tra = " . (int)$t_at2);
$at_nuc = $tem_at7 ? lancamentos_com_envio_atrasado('nucleos', $nuc_cl) : 'x';
verifica("atraso: duas falhas ou mais de dois dias, no escopo do nucleo, com o ultimo erro",
    $at_nuc === array('n' => 2, 'erro' => 'falhou'), var_export($at_nuc, true));
verifica("atraso: a base da Rede tem o seu escopo; nucleo malformado e base desconhecida dao null",
    $tem_at7 && lancamentos_com_envio_atrasado('rede') === array('n' => 0, 'erro' => null)
    && lancamentos_com_envio_atrasado('nucleos', 'x') === null && lancamentos_com_envio_atrasado('outra') === null);
ob_start(); if ($tem_at7) aviso_de_envio_atrasado_de_lancamentos($at_nuc); $html_at = ob_get_clean();
ob_start(); if ($tem_at7) aviso_de_envio_atrasado_de_lancamentos(array('n' => 0, 'erro' => null)); $html_at0 = ob_get_clean();
ob_start(); if ($tem_at7) aviso_de_envio_atrasado_de_lancamentos(null); $html_atn = ob_get_clean();
verifica("o aviso no topo: quantos e o ultimo erro; nada sem atraso; e o aviso de quando nao deu para conferir",
    strpos($html_at, '2 comprovante(s) anexado(s) ainda não foram para o Drive.') !== false && strpos($html_at, 'Último erro: falhou') !== false
    && trim($html_at0) === '' && strpos($html_atn, 'Não foi possível conferir os envios ao Drive.') !== false);
verifica("a marca do comprovante que espera a noite",
    $tem_at7 && strpos(marca_de_comprovante_esperando(), 'anexado, vai ao Drive à noite') !== false
    && strpos(marca_de_comprovante_esperando(), 'glyphicon-paperclip') !== false);
echo "\ncomprovante do lancamento: a revisao final\n";
// 1. VÁRIOS CAMPOS NA MESMA PÁGINA (A Pagar Produtores tem um formulário escondido por produtor): o arquivo vai dentro
//    do botão, sem id nem for, e o campo de texto é achado dentro do próprio formulário — ids repetidos não desviam
//    o arquivo para o formulário do primeiro produtor.
ob_start(); if ($tem_ca5) campo_de_anexo('pg_comprovante_101', true); $h_rf = ob_get_clean();
verifica("o campo de anexo: o arquivo dentro do proprio botao, sem id e sem for",
    preg_match('/<label[^>]*cda-anexar[^>]*>\s*<input type="file"[^>]*>/', $h_rf) === 1 && strpos($h_rf, ' for="') === false
    && preg_match('/<input type="file"[^>]*\sid=/', $h_rf) === 0, $h_rf);
// 2. A CORREÇÃO QUE CHEGA SEM O CAMPO (o formulário aberto antes da noite mostrava a marca, e foi salvo depois que o link
//    entrou): comprovante null mantém o gravado; vazio ('') continua apagando.
$d_rf = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-26 10:00:00', 14.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
$r_rf = $tem_cl ? lanca_com_comprovante(function () use ($con_rede_cl) {
    return lanca_despesa_da_rede('2026-11-26', 'sistemas', 15.00, $con_rede_cl, 'despesa da revisao', array(), null, false);
}, 'rede', null, $anexo_cl) : null;
$link_rf = 'https://drive.google.com/file/d/revisao/view';
$g1_rf = $tem_pl ? grava_envio_do_lancamento($d_rf, $link_rf) : null;
$g2_rf = $tem_pl ? grava_envio_do_lancamento($r_rf, $link_rf) : null;
$c1_rf = $d_rf ? edita_despesa_do_nucleo($d_rf, '2026-11-26', 14.50, 'passagens', '', 'corrigida depois da noite', null, false, '2026-12-01') : false;
$c2_rf = $r_rf ? edita_despesa_da_rede($r_rf, '2026-11-26', 'sistemas', 15.50, $con_rede_cl, 'corrigida depois da noite', array(), null, false, '2026-12-01') : false;
verifica("correcao sem o campo, depois que o link entrou: o link fica, e o resto da correcao vale",
    is_array($g1_rf) && $g1_rf['ok'] && is_array($g2_rf) && $g2_rf['ok'] && $c1_rf && $c2_rf
    && $tra_de($d_rf, 'tra_comprovante') === $link_rf && $tra_de($r_rf, 'tra_comprovante') === $link_rf
    && $tra_de($d_rf, 'tra_historico') === 'corrigida depois da noite' && $tra_de($r_rf, 'tra_historico') === 'corrigida depois da noite',
    var_export(array($tra_de($d_rf, 'tra_comprovante'), $tra_de($r_rf, 'tra_comprovante')), true));
$c3_rf = $d_rf ? edita_despesa_do_nucleo($d_rf, '2026-11-26', 14.50, 'passagens', '', 'corrigida depois da noite', '', false, '2026-12-01') : false;
verifica("e vazio ainda apaga, gravando NULL", $c3_rf && $tra_de($d_rf, 'tra_comprovante') === null);
// 3. A LISTA DE LANÇAMENTOS QUE NÃO CARREGA não segura os comprovantes de cestante: a passada os leva e avisa da falha.
//    A sombra (TEMPORARY TABLE, sem COMMIT implícito) quebra só a consulta dos lançamentos, e cai antes das asserções.
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
$Q3 = $aprovado_c(33.00, 33.00, '2026-11-28', "NOW() - INTERVAL 30 MINUTE");
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_cl);
executa_sql("CREATE TEMPORARY TABLE comprovantes_de_lancamentos (x int) ENGINE=InnoDB");
$envios_l = array();
$r_sombra = $tem_pl ? processa_comprovantes(50, $falso_l(3)) : null;
executa_sql("DROP TEMPORARY TABLE comprovantes_de_lancamentos");
verifica("lista de lancamentos que nao carrega: os de cestante vao assim mesmo, e a passada diz que a lista falhou",
    is_array($r_sombra) && !empty($r_sombra['lancamentos_falhou']) && $r_sombra['enviados'] >= 1
    && $pin_de($Q3['pin'], 'pin_drive') !== null, json_encode($r_sombra));

// A CONEXÃO AGUENTA A PASSADA (09/12/2026): o MySQL da produção derruba a conexão parada há mais de 15 s (medido), e a
// passada fica parada durante cada envio ao Google. Ela pede mais tempo só para a própria conexão, antes de tudo — e nunca
// baixa um limite que já é maior. O SET de sessão não fecha a transação do teste; o valor de antes volta no fim.
$wt_de  = function () { $r = executa_sql("SELECT @@session.wait_timeout"); $x = $r ? mysqli_fetch_row($r) : null; return $x ? (int)$x[0] : -1; };
$wt_antes = $wt_de();
$tem_cv = function_exists('conexao_aguenta_a_passada');
executa_sql("SET SESSION wait_timeout = 20");
$cv_ok = $tem_cv ? conexao_aguenta_a_passada() : null;
$wt_sobe = $wt_de();
executa_sql("SET SESSION wait_timeout = 3000");
if ($tem_cv) conexao_aguenta_a_passada();
$wt_fica = $wt_de();
executa_sql("SET SESSION wait_timeout = 20");
if ($tem_noite) processa_comprovantes(0, $falso());
$wt_passada = $wt_de();
executa_sql("SET SESSION wait_timeout = " . max(60, $wt_antes));
verifica("conexao da passada: com 20 s, sobe para 600, so nesta sessao", $cv_ok === true && $wt_sobe === 600, "$wt_sobe");
verifica("conexao da passada: nunca baixa um limite que ja e maior", $wt_fica === 3000, "$wt_fica");
verifica("a passada da noite pede o limite maior antes de tudo", $wt_passada === 600, "$wt_passada");

// A FILA DO DRIVE (09/12/2026): a página de Administração lê as duas tabelas de cópias e põe cada uma num grupo — esperando
// o Drive, esperando a aprovação do núcleo, ou fora da regra —, sem perder nenhuma e sem ler o conteúdo dos arquivos.
echo "\nfila do Drive: a leitura\n";
if (file_exists("/var/www/html/fila_do_drive.inc.php")) require_once "/var/www/html/fila_do_drive.inc.php";
$tem_fd = function_exists('fila_do_drive') && function_exists('o_que_foi_do_lancamento');
$copia_fd = function ($pin) use ($png) {
    insere("INSERT INTO comprovantes_temporarios (cpt_pin, cpt_tipo, cpt_bytes, cpt_conteudo) VALUES ("
         . (int)$pin . ", 'image/png', " . strlen($png) . ", " . prep_para_bd($png) . ")");
};
// cestantes, aprovados por quem cuida das finanças do núcleo A
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));
$Fa = $aprovado_c(41.00, 41.00, '2026-11-28', "NOW()");                      // recém-aprovado: já aparece
$Ft = $aprovado_c(42.00, 42.00, '2026-11-28', "NOW() - INTERVAL 30 MINUTE");
executa_sql("UPDATE pagamentos_informados SET pin_drive_tentativas = 2, pin_drive_erro = 'sem resposta do script' WHERE pin_id = " . $Ft['pin']);
$Fv = $aprovado_c(43.00, 43.00, '2026-11-28', "NOW() - INTERVAL 3 DAY");
$Fn = $aprovado_c(44.00, 44.00, '2026-11-28', "NOW() - INTERVAL 30 MINUTE");
executa_sql("UPDATE pagamentos_informados SET pin_origem = 'nucleo' WHERE pin_id = " . $Fn['pin']);
$Fl = $aprovado_c(45.00, 45.00, '2026-11-28', "NOW() - INTERVAL 30 MINUTE");
executa_sql("UPDATE pagamentos_informados SET pin_drive = 'https://drive.google.com/file/d/fd/view' WHERE pin_id = " . $Fl['pin']);
$Fg = $aviso_pi($ces_n, 46.00, '2026-11-28'); $copia_fd($Fg);                    // aguardando
$Fr = $aviso_pi($ces_n, 47.00, '2026-11-28'); $copia_fd($Fr);
executa_sql("UPDATE pagamentos_informados SET pin_situacao = 'recusado' WHERE pin_id = " . (int)$Fr);
// (Cestante sem núcleo não existe: usuarios.usr_nuc tem FK para nucleos. O núcleo vazio é desenhado na seção da página.)
$Fo = 4294967000; $copia_fd($Fo);                                                // cópia sem aviso
// lançamentos, pela Rede (Finanças)
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_cl);
$Ln = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-25 10:00:00', 51.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
$Lr = $tem_cl ? lanca_com_comprovante(function () use ($con_rede_cl) {
    return lanca_despesa_da_rede('2026-11-25', 'sistemas', 52.00, $con_rede_cl, 'hospedagem do site', array(), null, false);
}, 'rede', null, $anexo_cl) : null;
$Lo = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-25 11:00:00', 53.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
executa_sql("UPDATE transacoes SET tra_comprovante = 'recibo na pasta' WHERE tra_id = " . (int)$Lo);
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_tentativas = 3, cdl_erro = 'o lançamento já tem comprovante' WHERE cdl_tra = " . (int)$Lo);
$Lv = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-11-25 12:00:00', 54.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = NOW() - INTERVAL 3 DAY WHERE cdl_tra = " . (int)$Lv);

$fd = $tem_fd ? fila_do_drive() : null;
$item_fd = function ($origem, $id) use ($fd) {
    foreach ((array)(is_array($fd) ? $fd['esperando'] : array()) as $i) if ($i['origem'] === $origem && $i['id'] === (int)$id) return $i;
    return null; };
$fora_fd = function ($origem, $id) use ($fd) {
    foreach ((array)(is_array($fd) ? $fd['fora'] : array()) as $i) if ($i['origem'] === $origem && $i['id'] === (int)$id) return $i['motivo'];
    return null; };
$aprov_fd = function ($nucleo) use ($fd) {
    foreach ((array)(is_array($fd) ? $fd['aprovacao'] : array()) as $a) if ($a['nucleo'] === $nucleo) return $a;
    return null; };
$fa = $item_fd('cestante', $Fa['pin']); $ft = $item_fd('cestante', $Ft['pin']); $fv = $item_fd('cestante', $Fv['pin']);
$fn = $item_fd('cestante', $Fn['pin']); $ln = $item_fd('lancamento', $Ln); $lr = $item_fd('lancamento', $Lr);
$lo = $item_fd('lancamento', $Lo); $lv = $item_fd('lancamento', $Lv);

$n_tabelas = (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_temporarios") + (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_de_lancamentos");
$chaves = array(); $repetido = false;
foreach (array_merge(is_array($fd) ? $fd['esperando'] : array(), is_array($fd) ? $fd['fora'] : array()) as $i) {
    $k = $i['origem'] . ':' . $i['id']; if (isset($chaves[$k])) $repetido = true; $chaves[$k] = true; }
verifica("fila do Drive: cada copia num grupo so, e a soma e o total das duas tabelas",
    is_array($fd) && !$repetido && count($fd['esperando']) + array_sum(array_column($fd['aprovacao'], 'n')) + count($fd['fora']) === $n_tabelas,
    json_encode(array(is_array($fd) ? array(count($fd['esperando']), count($fd['fora'])) : null, $n_tabelas)));
verifica("fila do Drive: aprovado sem link espera, na pasta cestantes, com nucleo, nome, valor, pagamento e espera",
    is_array($fa) && $fa['pasta'] === 'cestantes' && $fa['nucleo'] === 'nucpi_a' && $fa['quem'] === 'pinoite de teste'
    && abs($fa['valor'] - 41.00) < 0.001 && $fa['pago_em'] === '2026-11-28' && $fa['tentativas'] === 0 && $fa['erro'] === null
    && $fa['atrasado'] === false && $fa['anexado_pelo_nucleo'] === false, json_encode($fa));
verifica("fila do Drive: atrasado com 2 falhas ou com mais de DIAS_PARA_O_ENVIO dias, como os avisos",
    is_array($ft) && $ft['atrasado'] === true && $ft['tentativas'] === 2 && $ft['erro'] === 'sem resposta do script'
    && is_array($fv) && $fv['atrasado'] === true && is_array($lv) && $lv['atrasado'] === true
    && is_array($ln) && $ln['atrasado'] === false, json_encode(array($ft, $fv, $lv, $ln)));
verifica("fila do Drive: o pagamento registrado com anexo pelo nucleo vem marcado",
    is_array($fn) && $fn['anexado_pelo_nucleo'] === true, json_encode($fn));
verifica("fila do Drive: aguardando conta para a aprovacao do nucleo, e nao entra na espera do Drive",
    is_array($aprov_fd('nucpi_a')) && $aprov_fd('nucpi_a')['n'] >= 1 && $item_fd('cestante', $Fg) === null,
    json_encode(is_array($fd) ? $fd['aprovacao'] : null));
verifica("fila do Drive: fora da regra mostra a copia sem aviso, a de aviso recusado e a de aprovado com link",
    $fora_fd('cestante', $Fo) === 'sem informe' && $fora_fd('cestante', $Fr) === 'informe recusado'
    && $fora_fd('cestante', $Fl['pin']) === 'informe aprovado que já tem link', json_encode(is_array($fd) ? $fd['fora'] : null));
verifica("fila do Drive: lancamento do nucleo e da Rede, com pasta, nucleo, valor e pagamento",
    is_array($ln) && $ln['pasta'] === 'nucleos' && $ln['nucleo'] === 'nuccl' && abs($ln['valor'] - 51.00) < 0.001
    && $ln['pago_em'] === '2026-11-25' && is_array($lr) && $lr['pasta'] === 'rede' && $lr['nucleo'] === null
    && abs($lr['valor'] - 52.00) < 0.001 && strpos($lr['quem'], 'hospedagem do site') !== false, json_encode(array($ln, $lr)));
verifica("fila do Drive: campo comprovante ocupado continua esperando, com o erro",
    is_array($lo) && $lo['tentativas'] === 3 && $lo['erro'] === 'o lançamento já tem comprovante' && $lo['atrasado'] === true, json_encode($lo));
$at_tela = $tem_cl ? lancamentos_com_envio_atrasado('nucleos', $nuc_cl) : null;
$at_fila = 0;
foreach ((array)(is_array($fd) ? $fd['esperando'] : array()) as $i)
    if ($i['origem'] === 'lancamento' && $i['pasta'] === 'nucleos' && $i['nucleo'] === 'nuccl' && $i['atrasado']) $at_fila++;
verifica("fila do Drive: os atrasados batem com o aviso das telas do nucleo",
    is_array($at_tela) && (int)$at_tela['n'] === $at_fila, json_encode(array($at_tela, $at_fila)));
$oqf_casos = array(
    array('tra_tipo' => 'despesa', 'categoria' => 'passagens', 'favorecido' => 'transportadora', 'historico' => 'ida e volta', 'produtor' => null),
    array('tra_tipo' => 'despesa_rede', 'categoria' => 'sistemas', 'favorecido' => null, 'historico' => 'hospedagem do site', 'produtor' => null),
    array('tra_tipo' => 'pagamento_produtor', 'categoria' => null, 'favorecido' => null, 'historico' => 'pagamento a produtor', 'produtor' => 'Sitio Beltrano'),
    array('tra_tipo' => 'repasse', 'categoria' => null, 'favorecido' => null, 'historico' => 'repasse à Rede', 'produtor' => null),
);
$oqf_ok = $tem_fd;
foreach ($oqf_casos as $k => $c) {
    $l = $c + array('tra_id' => 900 + $k, 'base' => 'nucleos', 'nucleo' => 'nuccl', 'tipo' => 'image/png', 'dt' => '2026-11-25', 'valor' => 10.0, 'conta' => null);
    $o = $tem_fd ? o_que_foi_do_lancamento($l) : null;
    $oqf = is_array($o) ? $o['rotulo'] . ($o['detalhe'] !== '' ? ' - ' . $o['detalhe'] : '') : "\0";
    if (strpos(nome_do_comprovante_do_lancamento($l)['nome'], ' - nuccl - ' . $oqf . ' - R$ ') === false) $oqf_ok = false;
}
verifica("o que foi da pagina e o mesmo do nome do arquivo no Drive", $oqf_ok);
executa_sql("CREATE TEMPORARY TABLE comprovantes_de_lancamentos (x int) ENGINE=InnoDB");
$fd_s1 = $tem_fd ? fila_do_drive() : 'sem a funcao';
executa_sql("DROP TEMPORARY TABLE comprovantes_de_lancamentos");
executa_sql("CREATE TEMPORARY TABLE comprovantes_temporarios (x int) ENGINE=InnoDB");
$fd_s2 = $tem_fd ? fila_do_drive() : 'sem a funcao';
executa_sql("DROP TEMPORARY TABLE comprovantes_temporarios");
verifica("fila do Drive: consulta que falha devolve null, nas duas tabelas", $fd_s1 === null && $fd_s2 === null);
$fonte_fd = @file_get_contents("/var/www/html/fila_do_drive.inc.php");
verifica("fila do Drive: a leitura nao carrega o conteudo dos arquivos",
    is_string($fonte_fd) && strpos($fonte_fd, 'cpt_conteudo') === false && strpos($fonte_fd, 'cdl_conteudo') === false);

// A PÁGINA DA FILA: o que mostra_fila_do_drive() imprime, para a fila que não foi lida, a vazia e uma com de tudo — e o
// texto que vem do banco ou do Google sai escapado.
echo "\nfila do Drive: a pagina\n";
$tem_mf = function_exists('mostra_fila_do_drive');
$html_fd = function ($fila) use ($tem_mf) { if (!$tem_mf) return ''; ob_start(); mostra_fila_do_drive($fila); return ob_get_clean(); };
$h_nulo  = $html_fd(null);
$h_vazio = $html_fd(array('esperando' => array(), 'aprovacao' => array(), 'fora' => array()));
$it_fd = array('origem' => 'cestante', 'id' => 77, 'pasta' => 'cestantes', 'nucleo' => null, 'quem' => '<script>alert(1)</script>',
               'anexado_pelo_nucleo' => true, 'valor' => 80.0, 'pago_em' => '2026-12-05', 'desde' => '2026-12-05 14:10:00',
               'tentativas' => 2, 'erro' => '<b>sem resposta</b>', 'atrasado' => true);
$h_um = $html_fd(array('esperando' => array($it_fd),
                       'aprovacao' => array(array('nucleo' => null, 'n' => 3, 'desde' => '2026-12-08 11:44:00')),
                       'fora' => array(array('origem' => 'lancamento', 'id' => 55, 'motivo' => 'lançamento não existe'))));
verifica("pagina: consulta que falhou diz que nao leu, sem numeros e sem 'nenhum'",
    strpos($h_nulo, 'Não foi possível ler a fila do Drive.') !== false && strpos($h_nulo, 'Nenhum comprovante') === false
    && !preg_match('/\d+ esperando/', $h_nulo));
verifica("pagina: fila vazia diz que nao ha nada esperando", strpos($h_vazio, 'Nenhum comprovante esperando o Drive.') !== false);
verifica("pagina: nome e erro saem escapados",
    strpos($h_um, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false && strpos($h_um, '<script>alert(1)') === false
    && strpos($h_um, '&lt;b&gt;sem resposta&lt;/b&gt;') !== false);
verifica("pagina: resumo com quantos, o mais antigo e as falhas",
    strpos($h_um, '1 esperando o Drive · o mais antigo desde 05/12 14:10 · 1 com falha') !== false);
verifica("pagina: atrasado em destaque, anexado pelo nucleo e o numero do aviso",
    strpos($h_um, '<tr class="warning">') !== false && strpos($h_um, 'anexado pelo núcleo') !== false && strpos($h_um, 'informe 77') !== false);
verifica("pagina: aprovacao por nucleo, sem nucleo nao some",
    strpos($h_um, '3 de cestante esperam a aprovação do núcleo') !== false && strpos($h_um, 'sem núcleo 3 (desde 08/12)') !== false);
verifica("pagina: fora da regra em vermelho, com o numero e o motivo",
    strpos($h_um, '1 cópia(s) fora da regra') !== false && strpos($h_um, 'lançamento 55: lançamento não existe') !== false);

// O PRAZO DA DESPESA DO NÚCLEO É O DA REDE (decisão de 09/12/2026): o mês atual e o anterior, para sempre; até 31/12/2026,
// qualquer despesa desde o corte. Depois de 31/12, a correção mantém a marca de provisório. E o histórico aceita
// 'anexado', que não vira a marca de "corrigido".
echo "\nprazo da despesa do nucleo e historico 'anexado'\n";
$tem_pn = function_exists('despesa_do_nucleo_editavel') && function_exists('pode_corrigir_despesa_do_nucleo');
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_cl);   // a Rede lança e corrige em qualquer caixa
$Dp = lanca_movimento_nucleo($nuc_cl, 'despesa', '2026-12-05 10:00:00', 70.00, null, array('categoria' => 'passagens'));
executa_sql("UPDATE transacoes SET tra_provisorio = 1 WHERE tra_id = " . (int)$Dp);
$valor_pn = function () use ($Dp) { return (float)valor_escalar("SELECT ABS(lan_valor) FROM lancamentos WHERE lan_tra = " . (int)$Dp . " LIMIT 1"); };
verifica("prazo do nucleo: depois de 31/12, a despesa do mes anterior ainda se corrige",
    $tem_pn && despesa_do_nucleo_editavel('2026-12-05 10:00:00', '2027-01-10') === true);
verifica("prazo do nucleo: depois de 31/12, a de dois meses atras nao",
    $tem_pn && despesa_do_nucleo_editavel('2026-12-05 10:00:00', '2027-02-10') === false);
verifica("prazo do nucleo: ate 31/12, qualquer despesa desde o corte",
    $tem_pn && despesa_do_nucleo_editavel('2026-10-01 10:00:00', '2026-12-15') === true);
$ok_pn = $Dp ? edita_despesa_do_nucleo($Dp, '2026-12-05', 71.00, 'passagens', '', 'corrigida em janeiro', null, null, '2027-01-10') : false;
verifica("corrigir em janeiro a despesa do mes anterior: corrige, e a marca de provisorio fica",
    $ok_pn === true && abs($valor_pn() - 71.00) < 0.001 && (int)valor_escalar("SELECT tra_provisorio FROM transacoes WHERE tra_id = " . (int)$Dp) === 1);
$ok_pn2 = $Dp ? edita_despesa_do_nucleo($Dp, '2026-12-05', 72.00, 'passagens', '', 'fora do prazo', null, null, '2027-02-10') : true;
verifica("corrigir fora do prazo: recusa, e o valor continua o de antes",
    $ok_pn2 === false && abs($valor_pn() - 71.00) < 0.001);
// GUARDA (já vale hoje, e a mudança do provisório não pode quebrar): até 31/12, a correção põe e tira a marca.
$ok_pn3 = $Dp ? edita_despesa_do_nucleo($Dp, '2026-12-05', 71.00, 'passagens', '', 'na correcao livre', null, false, '2026-12-20') : false;
verifica("ate 31/12, a correcao ainda poe e tira a marca de provisorio",
    $ok_pn3 === true && (int)valor_escalar("SELECT tra_provisorio FROM transacoes WHERE tra_id = " . (int)$Dp) === 0);
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));          // as finanças de OUTRO núcleo
$outro_pn = $tem_pn ? pode_corrigir_despesa_do_nucleo($nuc_cl, '2026-12-05 10:00:00', '2027-01-10') : null;
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_cl);
verifica("pode corrigir na tela: quem lanca no caixa, dentro do prazo; outro nucleo nao",
    $tem_pn && pode_corrigir_despesa_do_nucleo($nuc_cl, '2026-12-05 10:00:00', '2027-01-10') === true
    && pode_corrigir_despesa_do_nucleo($nuc_cl, '2026-12-05 10:00:00', '2027-02-10') === false && $outro_pn === false);
$Dq = lanca_movimento_nucleo($nuc_cl, 'despesa', '2026-12-05 11:00:00', 73.00, null, array('categoria' => 'passagens'));
$gh_pn = $Dq ? grava_historico($Dq, 'anexado', retrato_da_transacao($Dq), 'comprovante anexado depois') : false;
verifica("historico aceita 'anexado', e anexar nao poe a marca de corrigido",
    $gh_pn === true && (int)valor_escalar("SELECT COUNT(*) FROM transacoes_historico WHERE trh_tra = " . (int)$Dq . " AND trh_acao = 'anexado'") === 1
    && ids_corrigidos(array($Dq)) === array());

// ANEXAR DEPOIS (09/12/2026): o clipe numa despesa já lançada. Sem anexo, sempre; com a cópia esperando, trocar só no
// prazo; com link, com link do Drive no histórico ou com cópia que já tentou, nada. Todo anexo deixa 'anexado' no histórico.
echo "\nanexar depois\n";
if (file_exists("/var/www/html/anexar_depois.inc.php")) require_once "/var/www/html/anexar_depois.inc.php";
$tem_ad = function_exists('acoes_de_anexo') && function_exists('anexa_depois');
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_cl);
$Ar = lanca_despesa_da_rede('2026-12-05', 'sistemas', 81.00, $con_rede_cl, 'anexar depois: sem comprovante', array(), null, false);
$An = lanca_movimento_nucleo($nuc_cl, 'despesa', '2026-12-05 10:00:00', 82.00, null, array('categoria' => 'passagens', 'comprovante' => 'recibo na pasta'));
$Al = lanca_despesa_da_rede('2026-12-05', 'sistemas', 83.00, $con_rede_cl, 'anexar depois: com link', array(), 'https://exemplo.org/recibo', false);
$Ad = lanca_despesa_da_rede('2026-12-05', 'sistemas', 84.00, $con_rede_cl, 'anexar depois: ja teve Drive', array(), null, false);
$ret_ad = retrato_da_transacao($Ad); $ret_ad['transacao']['tra_comprovante'] = 'https://drive.google.com/file/d/antigo/view';
grava_historico($Ad, 'corrigido', $ret_ad);                 // o link do Drive saiu do campo numa correção; o retrato o guarda
$Av = lanca_despesa_da_rede('2026-12-05', 'sistemas', 85.00, $con_rede_cl, 'anexar depois: historico velho', array(), null, false);
insere("INSERT INTO transacoes_historico (trh_tra, trh_acao, trh_usr, trh_dt, trh_antes) VALUES (" . (int)$Av . ", 'apagado', 1, "
     . "'2026-01-01 00:00:00', " . prep_para_bd(json_encode(array('transacao' => array('tra_comprovante' => 'https://drive.google.com/file/d/velho/view')))) . ")");
$Ae = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-12-05 11:00:00', 86.00), 'nucleos', $nuc_cl, $anexo_cl) : null;   // cópia esperando
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = '2026-12-20 09:00:00' WHERE cdl_tra = " . (int)$Ae);   // depois da madrugada
$At = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-12-05 12:00:00', 87.00), 'nucleos', $nuc_cl, $anexo_cl) : null;   // cópia que já tentou
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_tentativas = 1, cdl_erro = 'sem resposta do script' WHERE cdl_tra = " . (int)$At);
$Ax = lanca_movimento_nucleo($nuc_cl, 'receita', '2026-12-05 13:00:00', 10.00, null, array());                            // outro tipo

$ac  = $tem_ad ? acoes_de_anexo(array($Ar, $An, $Al, $Ad, $Av, $Ae, $At, $Ax), '2026-12-20', true, '2026-12-20 10:00:00') : null;
$acao_ad   = function ($t, $a = null) use ($ac) { $a = ($a === null) ? $ac : $a; return (is_array($a) && isset($a[(int)$t])) ? $a[(int)$t]['acao'] : 'sem'; };
$motivo_ad = function ($t, $a = null) use ($ac) { $a = ($a === null) ? $ac : $a; return (is_array($a) && isset($a[(int)$t])) ? $a[(int)$t]['motivo'] : 'sem'; };
verifica("anexar depois: despesa da Rede sem comprovante e despesa do nucleo com texto oferecem anexar",
    $acao_ad($Ar) === 'anexar' && $acao_ad($An) === 'anexar' && is_array($ac) && $ac[(int)$An]['texto'] === 'recibo na pasta');
verifica("anexar depois: com link no campo, nada, e diz que ja tem comprovante",
    $acao_ad($Al) === null && $motivo_ad($Al) === 'Esta despesa já tem comprovante.');
verifica("anexar depois: o que ja teve arquivo no Drive nao ganha clipe; historico de antes do registro nao conta",
    $acao_ad($Ad) === null && $motivo_ad($Ad) === 'Esta despesa já teve um arquivo no Drive, que ainda não se troca por aqui.'
    && $acao_ad($Av) === 'anexar');
$ac_fora = $tem_ad ? acoes_de_anexo(array($Ae), '2027-02-10', true, '2027-02-10 10:00:00') : null;
verifica("anexar depois: copia esperando, no prazo, vira trocar; fora do prazo, nada",
    $acao_ad($Ae) === 'trocar' && $acao_ad($Ae, $ac_fora) === null
    && $motivo_ad($Ae, $ac_fora) === 'Fora do prazo de edição, o arquivo que espera a noite não se troca.');
verifica("anexar depois: a copia que ja tentou ir ao Drive nao se troca",
    $acao_ad($At) === null && $motivo_ad($At) === 'O arquivo anexado já tentou ir ao Drive e não se troca mais por aqui.');
$como_pi($fin_pa, $nuc_pa, array(PAP_RESP_FINANCAS_NUCLEO));          // as finanças de OUTRO núcleo
$ac_outro = $tem_ad ? acoes_de_anexo(array($An, $Ar), '2026-12-20', true) : null;
sessao_de_teste(array(PAP_BETA_TESTER, PAP_RESP_FINANCAS), $nuc_cl);
$ac_desl = $tem_ad ? acoes_de_anexo(array($Ar), '2026-12-20', false) : null;
verifica("anexar depois: outro tipo, outro nucleo e Drive desligado: nada",
    $acao_ad($Ax) === null && $acao_ad($An, $ac_outro) === null && $acao_ad($Ar, $ac_outro) === null
    && $acao_ad($Ar, $ac_desl) === null && $motivo_ad($Ar, $ac_desl) === 'O envio de comprovantes ao Drive está desligado.');
$r_n = $tem_ad ? anexa_depois($An, $anexo_cl, '2026-12-20', true) : null;
verifica("anexa_depois com texto no campo: historico 'anexado' com o texto, campo zerado, copia na base do nucleo",
    is_array($r_n) && $r_n['ok'] === true && $r_n['mensagem'] === 'Comprovante anexado. Vai ao Drive esta noite.'
    && valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$An) === null
    && valor_escalar("SELECT CONCAT(cdl_base,'|',cdl_nuc) FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$An) === 'nucleos|' . $nuc_cl
    && strpos((string)valor_escalar("SELECT trh_antes FROM transacoes_historico WHERE trh_tra = " . (int)$An . " AND trh_acao = 'anexado'"), 'recibo na pasta') !== false,
    json_encode($r_n));
$r_r = $tem_ad ? anexa_depois($Ar, $anexo_cl, '2026-12-20', true) : null;
verifica("anexa_depois com o campo vazio: copia na base rede e historico, sem a marca de corrigido",
    is_array($r_r) && $r_r['ok'] === true
    && valor_escalar("SELECT cdl_base FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$Ar) === 'rede'
    && (int)valor_escalar("SELECT COUNT(*) FROM transacoes_historico WHERE trh_tra = " . (int)$Ar . " AND trh_acao = 'anexado'") === 1
    && ids_corrigidos(array($Ar)) === array(), json_encode($r_r));
$anexo_ad2 = comprovante_do_envio('image/png', base64_encode($png . 'outro arquivo'));
$r_e = $tem_ad ? anexa_depois($Ae, $anexo_ad2, '2026-12-20', true, '2026-12-20 10:00:00') : null;
verifica("anexa_depois trocar: a copia nova substitui a que espera",
    is_array($r_e) && $r_e['ok'] === true && $r_e['mensagem'] === 'Arquivo trocado. O novo vai ao Drive esta noite.'
    && (int)valor_escalar("SELECT cdl_bytes FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$Ae) === strlen($png . 'outro arquivo')
    && (int)valor_escalar("SELECT cdl_tentativas FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$Ae) === 0, json_encode($r_e));
$antes_ad = (int)valor_escalar("SELECT COUNT(*) FROM transacoes_historico") + (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_de_lancamentos");
$r_l = $tem_ad ? anexa_depois($Al, $anexo_cl, '2026-12-20', true) : null;
$r_v = $tem_ad ? anexa_depois($Av, null, '2026-12-20', true) : null;
$r_g = $tem_ad ? anexa_depois($Av, array('ok' => false, 'erro' => 'O arquivo passa de 2 MB.', 'tipo' => null, 'bytes' => null), '2026-12-20', true) : null;
$depois_ad = (int)valor_escalar("SELECT COUNT(*) FROM transacoes_historico") + (int)valor_escalar("SELECT COUNT(*) FROM comprovantes_de_lancamentos");
verifica("anexa_depois recusa sem mudar nada: regra que nao oferece, sem arquivo e arquivo recusado",
    is_array($r_l) && $r_l['ok'] === false && $r_l['mensagem'] === 'Esta despesa já tem comprovante.'
    && is_array($r_v) && $r_v['ok'] === false && $r_v['mensagem'] === 'Escolha a foto ou o PDF do comprovante.'
    && is_array($r_g) && $r_g['ok'] === false && $r_g['mensagem'] === 'O arquivo passa de 2 MB.'
    && $depois_ad === $antes_ad, json_encode(array($r_l, $r_v, $r_g, $antes_ad, $depois_ad)));
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = NOW() - INTERVAL 10 MINUTE WHERE cdl_tra = " . (int)$An);
$envios_l = array();
if ($tem_ad) processa_comprovantes(50, $falso_l(3));
verifica("a passada da noite leva o anexado depois e poe o link no campo",
    strpos((string)valor_escalar("SELECT tra_comprovante FROM transacoes WHERE tra_id = " . (int)$An), 'https://drive.google.com/') === 0);

// REVISÃO FINAL (09/12/2026): a cópia que já passou por uma madrugada — ou durante a passada — não se troca. O arquivo pode
// estar subindo ou já ter subido ao Drive (a passada lê a cópia, sobe, e só então trava a linha para pôr o link e apagar a
// cópia); trocá-la deixaria no Drive, e no link, o arquivo antigo, com a mensagem de que o novo foi.
echo "\nanexar depois: a copia que ja passou pela madrugada\n";
$Am = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-12-05 14:00:00', 88.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = '2026-12-20 01:00:00' WHERE cdl_tra = " . (int)$Am);
$Ah = $tem_cl ? lanca_com_comprovante($despesa_cl('2026-12-05 15:00:00', 89.00), 'nucleos', $nuc_cl, $anexo_cl) : null;
executa_sql("UPDATE comprovantes_de_lancamentos SET cdl_dt_registro = '2026-12-20 09:00:00' WHERE cdl_tra = " . (int)$Ah);
$ac_m = $tem_ad ? acoes_de_anexo(array($Am, $Ah), '2026-12-20', true, '2026-12-20 10:00:00') : null;
$ac_j = $tem_ad ? acoes_de_anexo(array($Ah), '2026-12-21', true, '2026-12-21 02:30:00') : null;
verifica("trocar: a copia que ja passou por uma madrugada nao se troca, mesmo com 0 tentativas",
    $acao_ad($Am, $ac_m) === null
    && $motivo_ad($Am, $ac_m) === 'O arquivo anexado já passou por uma madrugada e pode estar no Drive; não se troca mais por aqui.'
    && $acao_ad($Ah, $ac_m) === 'trocar');
verifica("trocar: durante a passada da madrugada, nao se troca",
    $acao_ad($Ah, $ac_j) === null
    && $motivo_ad($Ah, $ac_j) === 'Durante a passada da madrugada (das 02:00 às 04:00), o arquivo que espera não se troca.');
$bytes_m = (int)valor_escalar("SELECT cdl_bytes FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$Am);
$r_m = $tem_ad ? anexa_depois($Am, $anexo_ad2, '2026-12-20', true, '2026-12-20 10:00:00') : null;
verifica("anexa_depois recusa trocar a copia que ja passou por uma madrugada, sem mudar nada",
    is_array($r_m) && $r_m['ok'] === false
    && $r_m['mensagem'] === 'O arquivo anexado já passou por uma madrugada e pode estar no Drive; não se troca mais por aqui.'
    && (int)valor_escalar("SELECT cdl_bytes FROM comprovantes_de_lancamentos WHERE cdl_tra = " . (int)$Am) === $bytes_m, json_encode($r_m));
// A CONFIRMAÇÃO DO DESTINO (09/12/2026, a pedido da coordenação): um texto interno 'txt_confirma_destino_<conta>_<núcleo>'
// faz a tela perguntar, antes de enviar, quando um pagamento de cestante daquele núcleo vai para aquela conta. O texto
// mora no banco, e não no código: tem o nome de quem é titular das contas.
echo "\nconfirmacao do destino\n";
$tem_cd = function_exists('confirmacoes_de_destino');
$conA = (int)$con_rede_cl;
$conB = (int)cria_conta('rede', array('con_nome' => 'Rede Conta Confirma', 'con_chave' => 'rede_conta_confirma'));
$txt_cd = function ($nome, $conteudo, $html = 0) {
    insere("INSERT INTO textos (txt_modo_html, txt_nome_curto, txt_nome_completo, txt_conteudo_rascunho, txt_conteudo_publicado, txt_usr_atualizacao) VALUES ("
         . (int)$html . ", " . prep_para_bd($nome) . ", 'teste', " . prep_para_bd($conteudo) . ", " . prep_para_bd($conteudo) . ", 1)");
};
// TEXTOS É MyISAM: o rollback da suíte não o desfaz. Os textos deste teste (txt_nome_completo 'teste') se apagam
// antes — os de rodadas antigas casariam quando os ids da suíte se repetem, e o teste falharia numa rodada e passaria
// na outra — e depois do teste, para não deixar cinco linhas por rodada.
$limpa_txt_cd = function () {
    executa_sql("DELETE FROM textos WHERE txt_nome_completo = 'teste' AND txt_nome_curto LIKE 'txt\\_confirma\\_destino\\_%'");
};
$limpa_txt_cd();
$txt_cd('txt_confirma_destino_' . $conA . '_' . (int)$nuc_cl, "Confere a conta A?\nMesmo?");
$txt_cd('txt_confirma_destino_' . $conB . '_' . (int)$nuc_cl, '<p>Confere a <strong>conta B</strong>?</p>', 1);
$txt_cd('txt_confirma_destino_' . $conA . '_' . (int)$nuc_pa, 'Do outro núcleo.');
$txt_cd('txt_confirma_destino_999999_' . (int)$nuc_cl, '');                 // vazio: não pergunta
$txt_cd('txt_confirma_destino_x_' . (int)$nuc_cl, 'nome fora do padrao');   // fora do padrão: não conta
$cd_a = $tem_cd ? confirmacoes_de_destino($nuc_cl) : null;
$cd_esp = array($conA => "Confere a conta A?\nMesmo?", $conB => 'Confere a conta B?');
if (is_array($cd_a)) ksort($cd_a); ksort($cd_esp);
verifica("confirmacao do destino: os textos do nucleo, por conta; HTML vira texto; vazio e nome fora do padrao nao contam",
    $cd_a === $cd_esp, json_encode($cd_a));
verifica("confirmacao do destino: outro nucleo tem o seu; nucleo que nao e id, nenhum",
    $tem_cd && confirmacoes_de_destino($nuc_pa) === array($conA => 'Do outro núcleo.') && confirmacoes_de_destino('x') === array());
$dest_cd = contas_de_destino_por_grupo($nuc_cl);
ob_start();
if (function_exists('formulario_de_informar')) formulario_de_informar(false, $dest_cd, array($conA => 'Confere "A"?'));
$h_cd = ob_get_clean();
verifica("informar: a conta com confirmacao leva o texto na opcao, so ela, e a pagina leva o script da pergunta",
    strpos($h_cd, 'value="' . $conA . '" data-confirma="Confere &quot;A&quot;?"') !== false
    && substr_count($h_cd, '" data-confirma="') === 1 && strpos($h_cd, 'getAttribute("data-confirma")') !== false,
    substr_count($h_cd, '" data-confirma="') . ' / conta A no html: ' . (strpos($h_cd, 'value="' . $conA . '"') !== false ? 'sim' : 'nao'));
$limpa_txt_cd();   // os textos da confirmação do destino não ficam no banco (MyISAM)

// MARGEM RECOMENDADA DO PRODUTOR (10/12/2026, a pedido da coordenação): a margem sobre a compra que a Rede põe no
// preço de venda de um produtor (o frete que ela paga à parte). A conta da sugestão, o número do formulário e a
// gravação no produtor.
echo "\nmargem recomendada: a conta e o produtor\n";
if (is_file("/var/www/html/margem.inc.php")) require_once "/var/www/html/margem.inc.php";
$tem_mg = function_exists('preco_sugerido_centavos');
$sug = function ($c, $m) use ($tem_mg) { return $tem_mg ? preco_sugerido_centavos($c, $m) : 'sem função'; };
verifica("margem: a conta do sugerido, em centavos e com metade para cima",
    $sug(315, 10) === 347 && $sug(205, 10) === 226 && $sug(900, 0) === 900 && $sug(1000, 9.5) === 1095
    && $sug(333, '12.34') === 374,
    json_encode(array($sug(315, 10), $sug(205, 10), $sug(900, 0), $sug(1000, 9.5), $sug(333, '12.34'))));
verifica("margem: sem compra, ou com margem fora de 0 a 100, não há sugestão",
    $tem_mg && $sug(0, 10) === null && $sug(315, -1) === null && $sug(315, 100.01) === null,
    json_encode(array($sug(0, 10), $sug(315, -1), $sug(315, 100.01))));
verifica("margem: o decimal do banco em centavos",
    function_exists('centavos_de') && centavos_de('3.15') === 315 && centavos_de(3.15) === 315
    && centavos_de('1143.50') === 114350 && centavos_de('0.00') === 0);
$mf = function ($t) { return function_exists('margem_do_formulario') ? margem_do_formulario($t) : 'sem função'; };
verifica("margem: o número do formulário (vírgula decimal; vazio vale 0)",
    $mf('10') === 10.0 && $mf('10,5') === 10.5 && $mf('') === 0.0 && $mf(' 9,75 ') === 9.75 && $mf('100') === 100.0,
    json_encode(array($mf('10'), $mf('10,5'), $mf(''), $mf(' 9,75 '), $mf('100'))));
verifica("margem: o formulário recusa ponto decimal, negativo, acima de 100 e texto",
    $mf('10.5') === null && $mf('-1') === null && $mf('100,01') === null && $mf('abc') === null && $mf('1.000') === null,
    json_encode(array($mf('10.5'), $mf('-1'), $mf('100,01'), $mf('abc'), $mf('1.000'))));
verifica("margem: o número na tela",
    function_exists('formata_margem') && formata_margem(10.0) === '10' && formata_margem(9.5) === '9,5'
    && formata_margem(9.75) === '9,75');

$forn_mg = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1,'fornmargem','Fornecedor da margem',0)");
$le_mg = function ($f) { return function_exists('margem_recomendada_do_produtor') ? margem_recomendada_do_produtor($f) : 'sem função'; };
$salva_mg = function ($f, $m, $t) { return function_exists('salva_margem_do_produtor') ? salva_margem_do_produtor($f, $m, $t) : null; };
$r_mg = $salva_mg($forn_mg, '10', '  frete de 50 por entrega  ');
verifica("margem: gravar e ler a margem do produtor",
    is_array($r_mg) && $r_mg['ok'] === true
    && $le_mg($forn_mg) === array('margem' => 10.0, 'motivo' => 'frete de 50 por entrega'),
    json_encode(array($r_mg, $le_mg($forn_mg))));
$r_mg2 = $salva_mg($forn_mg, 'abc', 'x');
verifica("margem: valor inválido não grava nada e diz por quê",
    is_array($r_mg2) && $r_mg2['ok'] === false
    && $r_mg2['mensagem'] === 'A margem recomendada precisa ser um número de 0 a 100, com vírgula nos decimais (ex.: 10 ou 9,5). Ela não foi salva.'
    && $le_mg($forn_mg) === array('margem' => 10.0, 'motivo' => 'frete de 50 por entrega'),
    json_encode(array($r_mg2, $le_mg($forn_mg))));
$r_mg3 = $salva_mg($forn_mg, '9,5', '');
verifica("margem: motivo vazio vira NULL no banco",
    is_array($r_mg3) && $r_mg3['ok'] === true && $le_mg($forn_mg) === array('margem' => 9.5, 'motivo' => '')
    && valor_escalar("SELECT forn_margem_motivo IS NULL FROM fornecedores WHERE forn_id = " . (int)$forn_mg) == 1,
    json_encode(array($r_mg3, $le_mg($forn_mg))));
$r_mg4 = $salva_mg(999999999, '10', 'x');
verifica("margem: produtor que não existe",
    is_array($r_mg4) && $r_mg4['ok'] === false && $le_mg(999999999) === null,
    json_encode(array($r_mg4, $le_mg(999999999))));
// A LISTA DOS ABAIXO DA MARGEM, AS CHAMADAS AFETADAS E A APLICAÇÃO DE UMA VEZ (10/12/2026). Aplicar abre uma versão
// nova do preço, como a tela do produto faz ao salvar, e não mexe no preço de quem não é associado.
echo "\nmargem recomendada: a lista e a aplicação\n";
$forn_mg2 = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1,'fornmargem2','Fornecedor da margem 2',0)");
$forn_mg_outro = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1,'fornmargem3','Outro fornecedor da margem',0)");
$forn_mg_zero = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1,'fornmargem0','Fornecedor sem margem',0)");
$salva_mg($forn_mg2, '10', 'frete');
$prod_mg = function ($id, $forn, $nome, $compra, $venda, $nao, $ini = "'2020-01-01 00:00:00'", $fim = "'9999-12-31 00:00:00'") {
    return insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade, prod_valor_compra,
        prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade, prod_multiplo_venda, prod_retornavel)
        VALUES (" . (int)$id . ",1," . (int)$forn . "," . prep_para_bd($nome) . ",'kg',$compra,$venda,$nao,$ini,$fim,1,0)");
};
$prod_mg(900101, $forn_mg2, 'Alface margem', '3.15', '3.15', '6.30', "'2020-01-01 00:00:00'", "'2030-01-01 00:00:00'");
$prod_mg(900102, $forn_mg2, 'Banana margem', '2.00', '2.20', '4.40');
$prod_mg(900103, $forn_mg2, 'Cota margem', '0.00', '60.00', '60.00');
$prod_mg(900104, $forn_mg2, 'Pepino margem', '5.00', '5.40', '10.80');
$prod_mg(900105, $forn_mg2, 'Quiabo margem', '6.00', '6.00', '12.00', "'2020-01-01 00:00:00'", "'2021-01-01 00:00:00'");
$prod_mg(900106, $forn_mg_outro, 'Outro margem', '3.15', '3.15', '6.30');
$prod_mg(900107, $forn_mg2, 'Rabanete margem', '4.00', '3.00', '6.00');                                // aberta desde 2020
$prod_mg(900107, $forn_mg2, 'Rabanete margem', '4.00', '4.00', '8.00', "'2021-01-01 00:00:00'");       // aberta também
$prod_mg(900108, $forn_mg2, 'Salsa margem', '1.00', '1.00', '2.00');
$prod_mg(900109, $forn_mg_zero, 'Zero margem', '5.00', '4.00', '8.00');
$cha_mg = function ($entrega, $min, $max) {
    return insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
        VALUES (1, $entrega, $min, $max, 0.05, $entrega + INTERVAL 10 DAY)");
};
$cha_mg_fut = $cha_mg("NOW() + INTERVAL 7 DAY", "NOW() - INTERVAL 1 DAY", "NOW() + INTERVAL 3 DAY");
$cha_mg_pas = $cha_mg("NOW() - INTERVAL 7 DAY", "NOW() - INTERVAL 14 DAY", "NOW() - INTERVAL 10 DAY");
$cha_mg_out = $cha_mg("NOW() + INTERVAL 7 DAY", "NOW() - INTERVAL 1 DAY", "NOW() + INTERVAL 3 DAY");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_mg_fut, 900101, 2)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_mg_pas, 900101, 2)");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_mg_out, 900106, 2)");

$abaixo = function ($f) { return function_exists('produtos_abaixo_da_margem') ? produtos_abaixo_da_margem($f) : 'sem função'; };
$lista_mg = $abaixo($forn_mg2);
$ids_mg = is_array($lista_mg) ? array_map(function ($l) { return $l['prod_id']; }, $lista_mg) : $lista_mg;
verifica("margem: a lista dos abaixo da margem traz cada produto uma vez, na versão mais nova",
    $ids_mg === array(900101, 900104, 900107, 900108), json_encode($ids_mg));
$sug_mg = is_array($lista_mg) ? array_map(function ($l) { return array($l['sugerido'], $l['margem_atual']); }, $lista_mg) : $lista_mg;
verifica("margem: o sugerido e a margem atual de cada um",
    $sug_mg === array(array(3.47, 0.0), array(5.5, 8.0), array(4.4, 0.0), array(1.1, 0.0)), json_encode($sug_mg));
verifica("margem: com margem 0 não há lista; produtor que não existe, null",
    $abaixo($forn_mg_zero) === array() && $abaixo(999999999) === null);
$cha_af = function_exists('chamadas_afetadas_pela_margem') ? chamadas_afetadas_pela_margem($forn_mg2) : null;
verifica("margem: chamadas afetadas são as de entrega futura que oferecem produto do produtor",
    is_array($cha_af) && count($cha_af) === 1 && $cha_af[0]['cha_id'] === (int)$cha_mg_fut
    && $cha_af[0]['situacao'] === 'pedidos abertos', json_encode($cha_af));

// MUDOU ENTRE A LISTA E A APLICAÇÃO: alguém subiu a venda da Salsa acima da sugerida.
executa_sql("UPDATE produtos SET prod_fim_validade = NOW() WHERE prod_id = 900108 AND prod_ini_validade <= NOW() AND prod_fim_validade >= NOW()");
$prod_mg(900108, $forn_mg2, 'Salsa margem', '1.00', '1.20', '2.00', "NOW()");

$aplica_mg = function ($f, $ids) { return function_exists('aplica_margem_recomendada') ? aplica_margem_recomendada($f, $ids) : null; };
$ap = $aplica_mg($forn_mg2, array(900101, 900104, 900107, 900102, 900106, 900108));
verifica("margem: aplicar aos selecionados (3 aplicados; já na margem, de outro produtor e já acima pulados)",
    is_array($ap) && $ap['ok'] === true && $ap['aplicados'] === 3 && $ap['pulados'] === 3
    && $ap['mensagem'] === 'Margem aplicada a 3 produto(s). 3 não precisaram de ajuste.', json_encode($ap));
// As versões vigentes um segundo depois de agora: no segundo da troca, a que fechou e a que abriu valem as duas.
$vig_mg = function ($id) {
    $r = executa_sql("SELECT prod_valor_compra c, prod_valor_venda v, prod_valor_venda_margem n, prod_nome, prod_unidade,
        prod_ini_validade ini, prod_fim_validade fim FROM produtos WHERE prod_id = " . (int)$id . "
        AND prod_ini_validade <= NOW() + INTERVAL 1 SECOND AND prod_fim_validade >= NOW() + INTERVAL 1 SECOND");
    $o = array(); while ($r && ($l = mysqli_fetch_array($r, MYSQLI_ASSOC))) $o[] = $l; return $o;
};
$v1_mg = $vig_mg(900101);
verifica("margem: depois de aplicar, uma versão vigente com a venda nova; o não associado e o resto iguais",
    count($v1_mg) === 1 && $v1_mg[0]['v'] === '3.47' && $v1_mg[0]['n'] === '6.30' && $v1_mg[0]['c'] === '3.15'
    && $v1_mg[0]['prod_nome'] === 'Alface margem' && $v1_mg[0]['prod_unidade'] === 'kg', json_encode($v1_mg));
$velha_mg = valor_escalar("SELECT prod_fim_validade FROM produtos WHERE prod_id = 900101 ORDER BY prod_auto_inc LIMIT 1");
verifica("margem: a versão anterior fecha no início da nova, e a nova mantém o fim que estava planejado",
    (int)valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900101") === 2 && count($v1_mg) === 1
    && $velha_mg === $v1_mg[0]['ini'] && $v1_mg[0]['fim'] === '2030-01-01 00:00:00', json_encode(array($velha_mg, $v1_mg)));
$v7_mg = $vig_mg(900107); $v4_mg = $vig_mg(900104);
verifica("margem: o produto com duas versões abertas termina com uma só; o Pepino também subiu",
    count($v7_mg) === 1 && $v7_mg[0]['v'] === '4.40' && $v7_mg[0]['n'] === '8.00' && count($v4_mg) === 1 && $v4_mg[0]['v'] === '5.50',
    json_encode(array($v7_mg, $v4_mg)));
verifica("margem: os pulados ficaram como estavam",
    (int)valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900102") === 1
    && (int)valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900106") === 1
    && (int)valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900108") === 2);
$ap2 = $aplica_mg($forn_mg2, array(900101, 900104));
verifica("margem: aplicar de novo não muda nada",
    is_array($ap2) && $ap2['ok'] === true && $ap2['aplicados'] === 0 && $ap2['pulados'] === 2
    && $ap2['mensagem'] === 'Nenhum produto precisou de ajuste.'
    && (int)valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900101") === 2, json_encode($ap2));
verifica("margem: depois de aplicar, nenhum produto abaixo da margem", $abaixo($forn_mg2) === array(), json_encode($abaixo($forn_mg2)));
$ap3 = $aplica_mg($forn_mg2, array()); $ap3b = $aplica_mg($forn_mg2, array('abc', '-1'));
$ap4 = $aplica_mg($forn_mg_zero, array(900109));
verifica("margem: recusas (nenhum produto escolhido; produtor sem margem recomendada)",
    is_array($ap3) && $ap3['ok'] === false && $ap3['mensagem'] === 'Escolha ao menos um produto.'
    && is_array($ap3b) && $ap3b['ok'] === false && $ap3b['mensagem'] === 'Escolha ao menos um produto.'
    && is_array($ap4) && $ap4['ok'] === false && $ap4['mensagem'] === 'Este produtor não tem margem recomendada.'
    && (int)valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900109") === 1,
    json_encode(array($ap3, $ap3b, $ap4)));
// A TELA DO PRODUTOR (10/12/2026): o quadro dos produtos abaixo da margem, com a confirmação e o aviso das chamadas.
echo "\nmargem recomendada: a tela do produtor\n";
$forn_mg_q = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1,'fornmargemq','Fornecedor do quadro',0)");
$forn_mg_q2 = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1,'fornmargemq2','Fornecedor do quadro sem chamada',0)");
$salva_mg($forn_mg_q, '10', '<b>x</b></td><script>');
$salva_mg($forn_mg_q2, '10', '');
$prod_mg(900201, $forn_mg_q, 'Alface quadro', '3.15', '3.15', '6.30');
$prod_mg(900202, $forn_mg_q2, 'Couve quadro', '2.00', '2.00', '4.00');
$cha_mg_q = $cha_mg("NOW() + INTERVAL 5 DAY", "NOW() - INTERVAL 1 DAY", "NOW() + INTERVAL 2 DAY");
insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($cha_mg_q, 900201, 2)");
$quadro_mg = function ($f) { return function_exists('quadro_da_margem_do_produtor') ? quadro_da_margem_do_produtor($f) : 'sem função'; };
$q_mg = $quadro_mg($forn_mg_q);
$dt_q_mg = valor_escalar("SELECT DATE_FORMAT(cha_dt_entrega, '%d/%m/%Y') FROM chamadas WHERE cha_id = " . (int)$cha_mg_q);
verifica("margem: o quadro do produtor traz os produtos, a sugestão, o formulário e o aviso das chamadas",
    strpos($q_mg, 'Produtos abaixo da margem recomendada') !== false
    && strpos($q_mg, 'name="prod_ids[]" value="900201" checked') !== false
    && strpos($q_mg, '3,47') !== false
    && strpos($q_mg, 'name="o_que" value="aplicar_margem"') !== false
    && strpos($q_mg, 'O preço novo vale a partir de agora. Estas chamadas, com entrega depois de agora, passam a cobrar o preço novo:') !== false
    && strpos($q_mg, (string)$dt_q_mg) !== false
    && strpos($q_mg, 'Aplicar a margem aos selecionados') !== false
    && strpos($q_mg, 'Aplicar a margem recomendada a " + n + " produto(s)? O preço novo vale a partir de agora.') !== false,
    substr(preg_replace('/\s+/', ' ', strip_tags($q_mg)), 0, 400));
verifica("margem: o motivo aparece escapado no quadro, e o único script é o da confirmação",
    strpos($q_mg, '&lt;b&gt;x&lt;/b&gt;&lt;/td&gt;&lt;script&gt;') !== false && strpos($q_mg, '<b>x</b>') === false
    && substr_count($q_mg, '<script') === 1, substr_count($q_mg, '<script') . ' script(s)');
verifica("margem: sem chamada futura, o quadro diz isso",
    strpos($quadro_mg($forn_mg_q2), 'Nenhuma chamada com entrega futura oferece produtos deste produtor.') !== false);
verifica("margem: produtor com margem 0 não tem quadro", $quadro_mg($forn_mg_zero) === '');
$aplica_mg($forn_mg_q, array(900201));
$q2_mg = $quadro_mg($forn_mg_q);
verifica("margem: depois de aplicar, o quadro diz que não há produto abaixo da margem",
    strpos($q2_mg, 'Nenhum produto abaixo da margem recomendada.') !== false && strpos($q2_mg, 'name="prod_ids[]"') === false,
    substr(preg_replace('/\s+/', ' ', strip_tags($q2_mg)), 0, 300));
// A TELA DO PRODUTO (10/12/2026): as margens vão para a tela num JSON, que o motivo não consegue fechar.
echo "\nmargem recomendada: a tela do produto\n";
$mp_mg = function_exists('margens_dos_produtores') ? margens_dos_produtores() : 'sem função';
verifica("margem: as margens dos produtores (só as maiores que 0)",
    is_array($mp_mg) && isset($mp_mg[(int)$forn_mg2]) && $mp_mg[(int)$forn_mg2] === array('margem' => 10.0, 'motivo' => 'frete')
    && !isset($mp_mg[(int)$forn_mg_zero]),
    json_encode(is_array($mp_mg) && isset($mp_mg[(int)$forn_mg2]) ? $mp_mg[(int)$forn_mg2] : $mp_mg));
$salva_mg($forn_mg_q2, '10', '</script><script>alert(1)</script>');
ob_start();
if (function_exists('script_da_margem_no_produto')) script_da_margem_no_produto();
$sp_mg = ob_get_clean();
verifica("margem: o script da tela do produto leva as margens, e o motivo não fecha o script",
    strpos($sp_mg, 'js/margem.js') !== false && strpos($sp_mg, 'var MARGENS') !== false
    && strpos($sp_mg, 'alert(1)') !== false && strpos($sp_mg, '</script><script>alert') === false,
    substr($sp_mg, 0, 200));
// A VERSÃO MAIS NOVA MANDA (revisão final, 10/12/2026). A lista e a aplicação olham a versão mais nova do produto,
// de qualquer produtor, e só seguem se ela é deste produtor e está aberta agora. Sem isso, um produto que passou a
// outro produtor voltava ao antigo com dados velhos, e um produto salvo por alguém durante o lote ganhava uma versão
// velha com o preço sugerido no meio.
echo "\nmargem recomendada: a versão mais nova manda\n";
$prod_mg(900110, $forn_mg2, 'Couve troca', '3.00', '3.00', '6.00');                                   // 2020, deste produtor
$prod_mg(900110, $forn_mg_outro, 'Couve troca B', '3.00', '3.00', '6.00', "'2021-01-01 00:00:00'");   // a mais nova, de outro
$prod_mg(900111, $forn_mg2, 'Agrião salvo', '3.00', '3.00', '6.00', "'2020-01-01 00:00:00'", "NOW() + INTERVAL 1 HOUR");
$prod_mg(900111, $forn_mg2, 'Agrião salvo', '3.00', '9.99', '6.00', "NOW() + INTERVAL 1 HOUR");      // salva por alguém: começa depois
$lista_fix = $abaixo($forn_mg2);
$ids_fix = is_array($lista_fix) ? array_map(function ($l) { return $l['prod_id']; }, $lista_fix) : $lista_fix;
verifica("margem: a lista não traz o produto que passou a outro produtor nem o que já tem versão mais nova",
    is_array($ids_fix) && !in_array(900110, $ids_fix, true) && !in_array(900111, $ids_fix, true), json_encode($ids_fix));
$ap_fix = $aplica_mg($forn_mg2, array(900110, 900111));
verifica("margem: aplicar pula os dois, sem fechar a versão do outro produtor nem criar versão no meio",
    is_array($ap_fix) && $ap_fix['aplicados'] === 0 && $ap_fix['pulados'] === 2
    && (int)valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900110") === 2
    && valor_escalar("SELECT prod_fim_validade FROM produtos WHERE prod_id = 900110 AND prod_forn = " . (int)$forn_mg_outro) === '9999-12-31 00:00:00'
    && (int)valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900111") === 2,
    json_encode(array($ap_fix, valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900110"),
                      valor_escalar("SELECT COUNT(*) FROM produtos WHERE prod_id = 900111"))));
$_SESSION = $sessao_pi;   // a seção do caminho de produção, depois do rollback, lê a sessão de antes

// ---------------------------------------------------------------------------
echo "\nCaixa da Rede: o saldo do cestante e o do Saldo (12/12/2026)\n";
// ---------------------------------------------------------------------------
// O Caixa da Rede somava só o razão, e o débito de uma entrega só entra no razão quando a chamada fecha. Entre o
// pagamento e o fechamento, quem pagou aparecia com crédito no Caixa e devendo no próprio Saldo. A regra, a pedido da
// coordenação: o saldo de cada cestante no Caixa é o da tela Saldo — o razão mais o débito ainda não congelado.
//
// Fixtures próprias: um núcleo só delas, duas chamadas (uma aberta e uma já fechada) e seis cestantes, um por caso:
//   P paga 100 e recebe 105 na aberta (o crédito que era só do razão)   Q não associado, paga 300 e recebe 130
//   R sem conta no razão, recebe 52,50                                  S congelado 105 na fechada, pago, e 21 na aberta
//   U pedido gravado na fechada DEPOIS do fechamento (10,50)            T conta arquivada, recebe 10,50 na aberta
$nuc_cx = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive) VALUES ('nuccx', 'Nucleo do caixa', 0)");
$con_nuc_cx = cria_conta('nucleo', array('con_nuc' => $nuc_cx));
$cx_pessoa = function ($letra, $com_conta) use ($nuc_cx) {
    $u = insere("INSERT INTO usuarios (usr_nome_completo, usr_nome_curto, usr_email, usr_senha, usr_archive, usr_nuc)
        VALUES ('Cestante CX $letra', 'cx $letra', 'cx-" . strtolower($letra) . "@dev.local', 'x', '0', $nuc_cx)");
    if ($com_conta) conta_do_cestante($u, true);
    return $u;
};
$cx_p = $cx_pessoa('P', true); $cx_q = $cx_pessoa('Q', true); $cx_r = $cx_pessoa('R', false);
$cx_s = $cx_pessoa('S', true); $cx_u = $cx_pessoa('U', true); $cx_t = $cx_pessoa('T', true);
executa_sql("UPDATE contas SET con_archive = 1 WHERE con_tipo = 'cestante' AND con_usr = " . (int)$cx_t);
$cx_chamada = function ($entrega_dias, $prazo_dias) {
    $c = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_dt_prazo_contabil)
        VALUES (1, NOW() - INTERVAL $entrega_dias DAY, NOW() - INTERVAL " . ($entrega_dias + 7) . " DAY,
                NOW() - INTERVAL " . ($entrega_dias + 2) . " DAY, 0.05, NOW() + INTERVAL $prazo_dias DAY)");
    insere("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade) VALUES ($c, 900001, 1)");
    return $c;
};
$cha_cx_aberta  = $cx_chamada(3, 5);
$cha_cx_fechada = $cx_chamada(12, -1);
$cx_entrega = function ($cha, $usr, $assoc, $qtde) use ($nuc_cx) {
    $p = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
        VALUES ($cha, $usr, $nuc_cx, 1, '" . ($assoc ? '1' : '0') . "')");
    insere("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue) VALUES ($p, 900001, $qtde, $qtde)");
};
$cx_paga = function ($usr, $valor) use ($con_nuc_cx) {
    return lanca_transacao(date('Y-m-d H:i:s', strtotime('-1 day')), 'pagamento', $con_nuc_cx,
        conta_do_cestante($usr, true), $valor, 'pagamento de teste');
};
$cx_entrega($cha_cx_fechada, $cx_s, true, 10);
$mat_cx = materializa_debitos_da_chamada($cha_cx_fechada);   // congela o de S: 10 x 10 + 5% = 105,00
$cx_entrega($cha_cx_fechada, $cx_u, true, 1);                // U chega depois do fechamento
$cx_entrega($cha_cx_aberta, $cx_p, true, 10);
$cx_entrega($cha_cx_aberta, $cx_q, false, 10);
$cx_entrega($cha_cx_aberta, $cx_r, true, 5);
$cx_entrega($cha_cx_aberta, $cx_s, true, 2);
$cx_entrega($cha_cx_aberta, $cx_t, true, 1);
$pg_cx = array($cx_paga($cx_p, 100.00), $cx_paga($cx_q, 300.00), $cx_paga($cx_s, 105.00));
verifica("o fixture do caixa esta de pe: S congelado na chamada fechada, tres pagamentos, R sem conta",
    is_array($mat_cx) && (int)$mat_cx['lancados'] === 1 && count(array_filter($pg_cx)) === 3
    && valor_escalar("SELECT COUNT(*) FROM contas WHERE con_usr = " . (int)$cx_r) == 0,
    json_encode(array($mat_cx, $pg_cx)));

// O débito ainda não congelado de cada cestante, numa leitura só.
$n_antes_dc  = valor_escalar("SELECT (SELECT COUNT(*) FROM transacoes) + (SELECT COUNT(*) FROM lancamentos)");
$dc = function_exists('debitos_por_congelar') ? debitos_por_congelar() : 'sem a função';
$n_depois_dc = valor_escalar("SELECT (SELECT COUNT(*) FROM transacoes) + (SELECT COUNT(*) FROM lancamentos)");
$v_dc = function ($u) use ($dc) { return is_array($dc) && isset($dc[$u]) ? round($dc[$u], 2) : 0.0; };
$cx_detalhe = function () use ($dc, $v_dc, $cx_p, $cx_q, $cx_r, $cx_s, $cx_u, $cx_t) {
    if (!is_array($dc)) return var_export($dc, true);
    return json_encode(array('P' => $v_dc($cx_p), 'Q' => $v_dc($cx_q), 'R' => $v_dc($cx_r), 'S' => $v_dc($cx_s),
                             'U' => $v_dc($cx_u), 'T' => $v_dc($cx_t)));
};
verifica("por congelar: entrega de chamada aberta conta, com a taxa do associado",
    is_array($dc) && $v_dc($cx_p) == 105.00 && $v_dc($cx_r) == 52.50, $cx_detalhe());
verifica("por congelar: nao associado paga o preco com margem, sem taxa", $v_dc($cx_q) == 130.00, $cx_detalhe());
verifica("por congelar: o que ja foi congelado nao conta de novo; a chamada aberta da mesma pessoa conta",
    $v_dc($cx_s) == 21.00, $cx_detalhe());
verifica("por congelar: o congelado e por par; o pedido gravado depois do fechamento conta",
    $v_dc($cx_u) == 10.50, $cx_detalhe());
verifica("por congelar: quem nao tem conta no razao aparece",
    valor_escalar("SELECT COUNT(*) FROM contas WHERE con_usr = " . (int)$cx_r) == 0 && $v_dc($cx_r) == 52.50, $cx_detalhe());
verifica("por congelar: so quem deve algo, e sempre positivo",
    is_array($dc) && count($dc) > 0 && min($dc) > 0.005,
    is_array($dc) ? 'min=' . (count($dc) ? min($dc) : 'vazio') : var_export($dc, true));
verifica("por congelar nao grava nada", is_array($dc) && $n_antes_dc == $n_depois_dc, "$n_antes_dc -> $n_depois_dc");

// A DEFINIÇÃO: o que falta congelar de cada um é exatamente o derivado do extrato dele, o mesmo do Saldo. Além das
// fixtures daqui, os cestantes das seções de cima (taxa do núcleo, materialização, corte) e os 3 da cópia com mais
// pedidos desde o corte — centenas de chamadas reais, com janela de preço e disponibilidade de verdade.
$reais_dc = array_map(function ($x) { return (int)$x['ped_usr']; }, todas_as_linhas(
    "SELECT p.ped_usr FROM pedidos p JOIN chamadas c ON c.cha_id = p.ped_cha
     WHERE p.ped_fechado = 1 AND c.cha_dt_entrega >= " . prep_para_bd(DATA_CORTE_FINANCEIRO) . "
     GROUP BY p.ped_usr ORDER BY COUNT(*) DESC, p.ped_usr LIMIT 3"));
$divergem = array();
foreach (array_merge(array($cx_p, $cx_q, $cx_r, $cx_s, $cx_u, $cx_t, $usr_t, $usr_t2, $usr_assoc, $usr_nao, $usr_corte),
                     $reais_dc) as $u_dc)
{
    $ext_dc = extrato_do_cestante($u_dc);
    $deriv_dc = 0.0;
    foreach ((array)$ext_dc as $l) if ($l['situacao'] === 'derivado') $deriv_dc = round($deriv_dc - $l['valor'], 2);
    if ($ext_dc === null || abs($v_dc($u_dc) - $deriv_dc) > 0.005)
        $divergem[$u_dc] = array($v_dc($u_dc), $ext_dc === null ? null : $deriv_dc);
}
verifica("por congelar e o derivado do extrato, cestante a cestante (fixtures, taxa do nucleo, corte e 3 reais)",
    is_array($dc) && count($reais_dc) === 3 && $divergem === array(), json_encode($divergem));

// CONTRATO: consulta que não roda é null, nunca "ninguém deve nada".
executa_sql("CREATE TEMPORARY TABLE pedidoprodutos (
    pedprod_ped int(10) unsigned NOT NULL, pedprod_prod mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$dc_sem_bd = function_exists('debitos_por_congelar') ? debitos_por_congelar() : 'sem a função';
executa_sql("DROP TEMPORARY TABLE pedidoprodutos");
verifica("por congelar: consulta recusada e null", $dc_sem_bd === null, var_export($dc_sem_bd, true));
executa_sql("CREATE TEMPORARY TABLE nucleotaxas (
    nuctx_id int(10) unsigned NOT NULL, nuctx_nuc mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$dc_sem_hist = function_exists('debitos_por_congelar') ? debitos_por_congelar() : 'sem a função';
executa_sql("DROP TEMPORARY TABLE nucleotaxas");
verifica("por congelar: historico ilegivel e null", $dc_sem_hist === null, var_export($dc_sem_hist, true));

// Parte 2: o Caixa da Rede usa esse saldo. No núcleo do teste, cada um conta pelo que o Saldo dele diz: devem P (5,00),
// R (52,50), S (21,00) e U (10,50); tem crédito só Q (170,00). Só pelo razão seriam P e Q com crédito (400,00) e
// ninguém devendo — a mesma conta que fazia um núcleo inteiro aparecer com crédito alto.
$pos_cx = posicao_da_rede();
$do_cx = function ($lista) use ($nuc_cx) {
    foreach ((array)$lista as $x) if ((int)$x['nuc_id'] === (int)$nuc_cx) return array((int)$x['quantos'], round($x['valor'], 2));
    return array(0, 0.0);
};
$pend_cx = is_array($pos_cx) ? $pos_cx['pendurado'] : array('devem_por_nucleo' => null, 'credito_por_nucleo' => null);
verifica("Caixa: no nucleo do teste devem os quatro que o Saldo diz que devem (5 + 52,50 + 21 + 10,50)",
    $do_cx($pend_cx['devem_por_nucleo']) === array(4, 89.00), json_encode($do_cx($pend_cx['devem_por_nucleo'])));
verifica("Caixa: e tem credito so quem o Saldo diz que tem",
    $do_cx($pend_cx['credito_por_nucleo']) === array(1, 170.00), json_encode($do_cx($pend_cx['credito_por_nucleo'])));
$saldos_cx = array('devem' => array(0, 0.0), 'credito' => array(0, 0.0));
foreach (array($cx_p, $cx_q, $cx_r, $cx_s, $cx_u) as $u_cx)
{
    $r_cx = resumo_do_extrato(extrato_do_cestante($u_cx));
    if ($r_cx['estado'] === 'devedor') $saldos_cx['devem']   = array($saldos_cx['devem'][0] + 1,   round($saldos_cx['devem'][1] - $r_cx['saldo'], 2));
    if ($r_cx['estado'] === 'credor')  $saldos_cx['credito'] = array($saldos_cx['credito'][0] + 1, round($saldos_cx['credito'][1] + $r_cx['saldo'], 2));
}
verifica("Caixa: cada numero do nucleo e a soma dos Saldos de cada um",
    $saldos_cx === array('devem' => $do_cx($pend_cx['devem_por_nucleo']), 'credito' => $do_cx($pend_cx['credito_por_nucleo'])),
    json_encode(array($saldos_cx, $do_cx($pend_cx['devem_por_nucleo']), $do_cx($pend_cx['credito_por_nucleo']))));
verifica("Caixa: conta arquivada fica fora, mesmo com entrega por congelar",
    $v_dc($cx_t) == 10.50 && $do_cx($pend_cx['devem_por_nucleo']) === array(4, 89.00),
    json_encode(array($v_dc($cx_t), $do_cx($pend_cx['devem_por_nucleo']))));
executa_sql("CREATE TEMPORARY TABLE pedidoprodutos (
    pedprod_ped int(10) unsigned NOT NULL, pedprod_prod mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$pos_cx_sem = posicao_da_rede();
executa_sql("DROP TEMPORARY TABLE pedidoprodutos");
verifica("Caixa: debito por congelar que nao responde deixa a posicao em null", $pos_cx_sem === null, gettype($pos_cx_sem));


mysqli_rollback($conn_link);

// FIM DA REDE DE PROTEÇÃO. Daqui para baixo não há transação aberta, e a flag
// tem de voltar a false: se ficasse ligada, lanca_transacao acreditaria que
// alguém cuida do commit, não abriria a sua, e gravaria em autocommit — sem
// atomicidade e sem rollback, sujando a cópia de produção.
//
// Quem acrescentar teste DEPOIS desta linha grava DE VERDADE e é responsável por
// limpar o que criar. Teste novo que dependa de rollback vai ACIMA do
// mysqli_rollback, não aqui.
$financeiro_em_transacao = false;


echo "\ncaminho de producao\n";

// Nenhum teste acima exercita o ramo que roda em produção: com o fixture dentro
// de uma transação nossa, lanca_transacao sempre vê $nossa === false e nunca
// executa o próprio begin/commit. Aqui, sim — e por isso estes registros são
// gravados de verdade.
// A limpeza vai para o shutdown, e é registrada ANTES de existir o que limpar:
// tem de rodar mesmo se uma asserção falhar, se o próprio insere() abaixo abortar
// no meio ou se der erro fatal. É o mesmo motivo do `trap EXIT` nos scripts de
// shell. Por isso apaga por nome, e não por id — no pior caso o id nem chegou a
// existir.
register_shutdown_function(function () {
    executa_sql("DELETE l FROM lancamentos l JOIN transacoes t ON t.tra_id = l.lan_tra
                 WHERE t.tra_historico = 'teste caminho de producao'");
    executa_sql("DELETE FROM transacoes WHERE tra_historico = 'teste caminho de producao'");
    executa_sql("DELETE FROM contas WHERE con_nome IN ('Teste Producao A','Teste Producao B')");
});

$prod_a = insere("INSERT INTO contas (con_tipo, con_nome) VALUES ('rede','Teste Producao A')");
$prod_b = insere("INSERT INTO contas (con_tipo, con_nome) VALUES ('rede','Teste Producao B')");

$tra_prod = lanca_transacao('2026-08-01 10:00:00', 'ajuste', $prod_a, $prod_b, 42.50,
                            'teste caminho de producao');

// Se a função tivesse deixado a transação aberta em vez de comitar, este rollback
// apagaria as duas pernas. É o que separa "gravou" de "comitou".
mysqli_rollback($conn_link);

$pernas_prod = (int)valor_escalar("SELECT COUNT(*) FROM lancamentos WHERE lan_tra = " . (int)$tra_prod);
$soma_prod   = (float)valor_escalar("SELECT COALESCE(SUM(lan_valor),0) FROM lancamentos WHERE lan_tra = " . (int)$tra_prod);

verifica("o caminho de producao comita mesmo: as duas pernas sobrevivem a um rollback",
    is_numeric($tra_prod) && $tra_prod > 0 && $pernas_prod === 2 && $soma_prod == 0.0,
    "tra_id = " . var_export($tra_prod, true) . " · pernas = $pernas_prod · soma = $soma_prod");

verifica("o caminho de producao devolve a flag para false",
    $financeiro_em_transacao === false,
    "flag = " . var_export($financeiro_em_transacao, true));

// Esta linha GRAVOU de verdade na cópia de produção, e o autor do registro saiu de
// $_SESSION['usr.id'] (financeiro.inc.php:23). Numa corrida em CLI não há sessão,
// então tem de sair 0. Se o bloco de permissão lá em cima deixar a sessão suja, sai
// aqui o id de um usuário de fixture que o rollback já apagou — e tra_usr_registro
// não tem chave estrangeira para reclamar, conferido no SHOW CREATE TABLE.
$autor_prod = valor_escalar("SELECT tra_usr_registro FROM transacoes WHERE tra_id = " . (int)$tra_prod);

verifica("o registro gravado de verdade nao carrega usuario de fixture",
    (int)$autor_prod === 0,
    "tra_usr_registro = " . var_export($autor_prod, true)
        . " · sessao = " . json_encode($_SESSION));


// ---------------------------------------------------------------------------
echo "\nextrato do caixa: um mês só\n";
// ---------------------------------------------------------------------------
// O saldo de cada linha já vem acumulado do mais antigo para o mais novo. O recorte de um mês
// não refaz conta: só separa as linhas do mês e diz de que saldo ele partiu.
$ext_fx = array(
    array('dt' => '2026-09-05 00:00:00', 'valor' => -100.00, 'saldo' => -100.00),
    array('dt' => '2026-09-20 00:00:00', 'valor' =>   30.00, 'saldo' =>  -70.00),
    array('dt' => '2026-10-02 00:00:00', 'valor' =>  -50.00, 'saldo' => -120.00),
    array('dt' => '2026-11-10 00:00:00', 'valor' =>   20.00, 'saldo' => -100.00),
);
verifica("os meses do extrato vem do mais novo para o mais antigo",
    meses_do_extrato($ext_fx) === array('2026-11', '2026-10', '2026-09'), json_encode(meses_do_extrato($ext_fx)));
$rec_out = recorte_do_mes($ext_fx, '2026-10');
verifica("o recorte de outubro traz so a linha de outubro e o saldo de antes do mes",
    is_array($rec_out) && count($rec_out['linhas']) === 1 && $rec_out['linhas'][0]['dt'] === '2026-10-02 00:00:00'
        && abs($rec_out['saldo_anterior'] - (-70.00)) < 0.005, json_encode($rec_out));
$rec_set = recorte_do_mes($ext_fx, '2026-09');
verifica("o primeiro mes parte do zero e traz as duas linhas, na ordem",
    is_array($rec_set) && count($rec_set['linhas']) === 2 && $rec_set['linhas'][1]['dt'] === '2026-09-20 00:00:00'
        && abs($rec_set['saldo_anterior']) < 0.005, json_encode($rec_set));
$rec_dez = recorte_do_mes($ext_fx, '2026-12');
verifica("mes sem lancamento: nenhuma linha, e o saldo de antes e o ultimo saldo",
    is_array($rec_dez) && count($rec_dez['linhas']) === 0 && abs($rec_dez['saldo_anterior'] - (-100.00)) < 0.005, json_encode($rec_dez));
verifica("mes invalido e recusado (null): 13, sem zero, texto e array",
    recorte_do_mes($ext_fx, '2026-13') === null && recorte_do_mes($ext_fx, '2026-9') === null
        && recorte_do_mes($ext_fx, 'setembro') === null && recorte_do_mes($ext_fx, array('2026-09')) === null);
verifica("extrato vazio: nenhum mes, e o recorte parte do zero e termina no zero",
    meses_do_extrato(array()) === array()
    && recorte_do_mes(array(), '2026-09') === array('linhas' => array(), 'saldo_anterior' => 0.0, 'saldo_final' => 0.0));
// O SALDO NO FIM DO MÊS, para o topo do caixa mostrar ao lado do de hoje: é o da última linha do mês,
// e o mês sem lançamento termina com o saldo com que começou.
verifica("o recorte diz o saldo no fim do mes: o da ultima linha dele",
    isset($rec_out['saldo_final'], $rec_set['saldo_final'])
    && abs($rec_out['saldo_final'] - (-120.00)) < 0.005 && abs($rec_set['saldo_final'] - (-70.00)) < 0.005,
    json_encode(array($rec_out, $rec_set)));
verifica("mes sem lancamento termina com o saldo com que comecou",
    isset($rec_dez['saldo_final']) && abs($rec_dez['saldo_final'] - (-100.00)) < 0.005, json_encode($rec_dez));
verifica("o mes por extenso, e vazio quando nao e mes",
    rotulo_do_mes('2026-09') === 'setembro de 2026' && rotulo_do_mes('2026-03') === 'março de 2026' && rotulo_do_mes('x') === '');


// ---------------------------------------------------------------------------
echo "\nbalao de explicacao (i): para que lado abre\n";
// ---------------------------------------------------------------------------
// O balão abre para a direita por padrão. Num rótulo encostado na margem esquerda, no celular,
// ele sairia da tela; para baixo, o Bootstrap o mantém dentro da largura.
$balao = function () { ob_start(); call_user_func_array('adiciona_popover_descricao', func_get_args()); return ob_get_clean(); };
$bal_baixo   = $balao("Saldos do dia", "texto", "bottom");
$bal_padrao  = $balao("Fundo de reserva", "texto");
$bal_estrano = $balao("x", "texto", "bottom' onmouseover='alert(1)");
verifica("o balao pode abrir para baixo",
    strpos($bal_baixo, "data-placement='bottom'") !== false && strpos($bal_baixo, "class='btn-popover'") !== false, $bal_baixo);
verifica("sem o lado, o balao sai como sempre saiu (sem data-placement)",
    strpos($bal_padrao, "data-placement") === false && strpos($bal_padrao, "data-title='Fundo de reserva'") !== false, $bal_padrao);
verifica("lado fora da lista e ignorado, e nada dele chega ao HTML",
    strpos($bal_estrano, "data-placement") === false && strpos($bal_estrano, "onmouseover") === false, $bal_estrano);
verifica("texto vazio continua sem balao", $balao("x", "", "bottom") === "");
// Dentro de um título de coluna fixo (position: sticky, como o do extrato do caixa), o balão ficava
// preso na célula: largura de uns cem pixels e fora do lugar. Desenhado no corpo da página, não.
$bal_corpo = $balao("Valor", "texto", "left", true);
verifica("o balao pode ser desenhado no corpo da pagina",
    strpos($bal_corpo, "data-container='body'") !== false && strpos($bal_corpo, "data-placement='left'") !== false, $bal_corpo);
verifica("sem pedir, o balao continua onde sempre esteve (sem data-container)",
    strpos($bal_padrao, "data-container") === false && strpos($bal_baixo, "data-container") === false);


// ---------------------------------------------------------------------------
echo "\nquadro recolhivel: o formulario de lancamento que se recolhe pelo titulo\n";
// ---------------------------------------------------------------------------
// Caixa do núcleo e Despesas da Rede: o título abre e fecha o corpo, e o navegador guarda aberto ou
// fechado com uma chave por tela. O HTML sai ABERTO (quem fecha é o script): sem JavaScript, o
// formulário continua inteiro.
$quadro = function () { ob_start(); call_user_func_array('abre_quadro_recolhivel', func_get_args()); return ob_get_clean(); };
$q_normal  = $quadro('qx-corpo', 'tela_x', 'Nova <coisa>', '(a, b)');
$q_forcado = $quadro('qx-corpo', 'tela_x', 'Nova coisa', '', true);
ob_start(); fecha_quadro_recolhivel('qx-corpo'); $q_fim = ob_get_clean();
verifica("o titulo abre e fecha o corpo",
    strpos($q_normal, 'href="#qx-corpo"') !== false && strpos($q_normal, 'data-toggle="collapse"') !== false, $q_normal);
verifica("o corpo sai aberto no HTML (sem script, nada se esconde)",
    strpos($q_normal, 'id="qx-corpo" class="panel-collapse collapse in"') !== false, $q_normal);
verifica("a chave da tela vai no corpo, para o script guardar aberto ou fechado",
    strpos($q_normal, 'data-chave="tela_x"') !== false, $q_normal);
verifica("o titulo e a explicacao saem escapados",
    strpos($q_normal, 'Nova &lt;coisa&gt;') !== false && strpos($q_normal, '(a, b)') !== false, $q_normal);
verifica("sem rascunho, o quadro nao e forcado a abrir", strpos($q_normal, 'data-forca-aberto') === false, $q_normal);
verifica("com rascunho, o quadro abre de qualquer jeito", strpos($q_forcado, 'data-forca-aberto="1"') !== false, $q_forcado);
verifica("sem explicacao, o titulo sai sem o <small> vazio", strpos($q_forcado, '<small') === false, $q_forcado);
// O SELO no título (05/12/2026, o "novo" do Informar pagamento no Saldo): logo depois do título, escapado; sem selo, a
// saída de antes, byte a byte.
$q_selo  = $quadro('q-sel', 'k', 'Informar pagamento', '', false, 'novo');
$q_selo2 = $quadro('q-sel2', 'k', 'T', '', false, '<b>');
verifica("com selo, o titulo leva o label azul com o texto escapado",
    strpos($q_selo, 'Informar pagamento <span class="label label-primary">novo</span>') !== false
 && strpos($q_selo2, '&lt;b&gt;') !== false && strpos($q_selo2, '<b>') === false, $q_selo . ' | ' . $q_selo2);
verifica("sem selo, a saida de sempre",
    $quadro('q-x', 'k', 'T') === $quadro('q-x', 'k', 'T', '', false, '') && strpos($quadro('q-x', 'k', 'T'), 'label-primary') === false);
verifica("o comeco deixa tres <div> abertos, e o fim fecha os tres e traz o script que lembra a escolha",
    substr_count($q_normal, '<div') - substr_count($q_normal, '</div>') === 3
    && substr_count($q_fim, '</div>') === 3 && strpos($q_fim, '<script') !== false && strpos($q_fim, '"qx-corpo"') !== false, $q_fim);


// ---------------------------------------------------------------------------
echo "\ndespesas da Rede: a lista do mes, mais recente primeiro\n";
// ---------------------------------------------------------------------------
// Como o extrato do Caixa do núcleo (pedido da equipe em 02/12/2026). despesas_da_rede() entrega por
// área e descrição, a ordem da planilha da Rede; a tela mostra por data, a mais recente primeiro, e as
// do MESMO DIA (o lote do "repetir") continuam na ordem por área. Conta o dia: uma hora gravada junto
// não passa uma despesa na frente das outras do mesmo dia.
$por_area = array(
    array('tra_id' => 1, 'dt' => '2026-09-01 00:00:00'),
    array('tra_id' => 2, 'dt' => '2026-09-15 00:00:00'),
    array('tra_id' => 3, 'dt' => '2026-09-01 14:30:00'),
    array('tra_id' => 4, 'dt' => '2026-09-20 00:00:00'),
    array('tra_id' => 5, 'dt' => '2026-09-01 00:00:00'),
);
$ids_ord = array_map(function ($d) { return $d['tra_id']; }, (array)despesas_mais_recentes_primeiro($por_area));
verifica("a lista sai da data mais recente para a mais antiga", array_slice($ids_ord, 0, 2) === array(4, 2), json_encode($ids_ord));
verifica("no mesmo dia, fica a ordem por area que despesas_da_rede() entregou, mesmo com hora gravada",
    array_slice($ids_ord, 2) === array(1, 3, 5), json_encode($ids_ord));
verifica("lista vazia continua vazia, e null (consulta que nao rodou) continua null",
    despesas_mais_recentes_primeiro(array()) === array() && despesas_mais_recentes_primeiro(null) === null);


// ---------------------------------------------------------------------------
echo "\naviso da correcao livre: desligado a pedido da coordenacao (11/12/2026)\n";
// ---------------------------------------------------------------------------
// O aviso do topo saiu das cinco telas: poluía demais, e o prazo vai ser comunicado de outro jeito. A correção em si
// continua aberta até o prazo (correcao_livre()). O dia entra por parâmetro, para o teste não depender de hoje.
require_once "/var/www/html/correcao.inc.php";
$aviso = function ($hoje) { ob_start(); aviso_da_correcao_livre($hoje); return ob_get_clean(); };
verifica("dentro do prazo, o aviso do topo nao sai mais", $aviso('2026-12-01') === '', $aviso('2026-12-01'));
verifica("depois do prazo, nenhum aviso", $aviso('2027-01-01') === '', $aviso('2027-01-01'));
verifica("so o aviso saiu: a correcao continua aberta ate o prazo e fecha depois",
    correcao_livre('2026-12-01') === true && correcao_livre('2027-01-01') === false);


// ---------------------------------------------------------------------------
echo "\nbotao de excluir lancamento: o texto da tela diz excluir, e nao apagar\n";
// ---------------------------------------------------------------------------
// "apagar" ao lado de um pagamento se lia como "a pagar" (pedido da coordenação, 09/12/2026). Muda só o que a
// pessoa lê; o endpoint (apagar_lancamento.php) e os nomes internos ficam.
ob_start(); botao_apagar_lancamento(987654, 'conta_cestante.php?usr_id=1', true); $bot = ob_get_clean();
verifica("o link da linha diz excluir", strpos($bot, '>excluir</button>') !== false, $bot);
verifica("a confirmacao diz Excluir e Nao excluir",
    strpos($bot, '>Excluir</button>') !== false && strpos($bot, '>Não excluir</button>') !== false, $bot);
verifica("o title e o rotulo do motivo dizem excluir",
    strpos($bot, 'title="excluir este lançamento') !== false && strpos($bot, 'aria-label="motivo para excluir"') !== false, $bot);
verifica("o aviso do par na passagem diz Exclua o outro tambem", strpos($bot, 'Exclua o outro também.') !== false, $bot);
verifica("nenhum texto visivel diz apagar (o endereco do formulario continua apagar_lancamento.php)",
    preg_match('/apagar/i', str_replace('apagar_lancamento.php', '', $bot)) === 0, $bot);
verifica("o formulario continua indo para apagar_lancamento.php", strpos($bot, 'action="apagar_lancamento.php"') !== false, $bot);


// ---------------------------------------------------------------------------
echo "\nfiltros lembrados entre as abas de financas do nucleo: o periodo\n";
// ---------------------------------------------------------------------------
// Como a chamada em Entregas (cha_id_pref): o mês escolhido numa aba vale para as outras, cada uma
// na medida dela, e Pagamentos Cestantes lembra o próprio dia. O dia de hoje entra por parâmetro.
$sessao_fl = $_SESSION;
$limpa_fl = function () { unset($_SESSION['fin_mes_pref'], $_SESSION['fin_dia_pref'], $_SESSION['fin_nuc_pref']); };
$limpa_fl();
verifica("sem nada lembrado, Pagamentos abre hoje", dia_padrao_dos_pagamentos('2026-12-02') === '2026-12-02');
lembra_mes('2026-13'); lembra_mes('x');
verifica("mes invalido nao se grava", mes_lembrado() === '');
lembra_dia('2026-09-12');
verifica("escolher um dia lembra o dia e o mes dele", dia_lembrado() === '2026-09-12' && mes_lembrado() === '2026-09');
verifica("dia lembrado dentro do mes lembrado: Pagamentos abre nele", dia_padrao_dos_pagamentos('2026-12-02') === '2026-09-12');
lembra_mes('2026-10');
verifica("mes trocado em outra aba: Pagamentos abre no ultimo dia dele", dia_padrao_dos_pagamentos('2026-12-02') === '2026-10-31');
lembra_mes('2026-12');
verifica("mes corrente: Pagamentos abre hoje", dia_padrao_dos_pagamentos('2026-12-02') === '2026-12-02');
// o mês anterior ao corte, calculado da constante: a suíte roda com corte em 2014 (topo do arquivo)
$limpa_fl(); $_SESSION['fin_mes_pref'] = date('Y-m', strtotime(DATA_CORTE_FINANCEIRO . ' -1 month'));
verifica("mes antes do corte: Pagamentos abre hoje", dia_padrao_dos_pagamentos('2026-12-02') === '2026-12-02',
    $_SESSION['fin_mes_pref'] . ' → ' . dia_padrao_dos_pagamentos('2026-12-02'));
$_SESSION['fin_mes_pref'] = '2027-01';
verifica("mes no futuro: Pagamentos abre hoje", dia_padrao_dos_pagamentos('2026-12-02') === '2026-12-02');
$limpa_fl();
verifica("Fluxo e Equilibrio sem nada lembrado: hoje",
    ano_padrao_do_fluxo('2026-12-02') === 2026 && mes_padrao_do_equilibrio('2026-12-02') === array(12, 2026));
lembra_mes('2026-09');
verifica("Fluxo e Equilibrio no mes lembrado",
    ano_padrao_do_fluxo('2026-12-02') === 2026 && mes_padrao_do_equilibrio('2026-12-02') === array(9, 2026));
lembra_ano_do_fluxo(2025, '2026-12-02');
verifica("trocar o ano no Fluxo mantem o mes", mes_lembrado() === '2025-09');
$limpa_fl(); lembra_ano_do_fluxo(2025, '2026-12-02');
verifica("ano no Fluxo sem mes lembrado usa o mes corrente", mes_lembrado() === '2025-12');

// A LEITURA DO PERÍODO DA TELA, com a regra do eco, para o Equilíbrio, o Fluxo e as abas da Rede: o
// que vem no endereço manda, mas só vira lembrado o que difere do que a aba já abriria.
$get_fl = $_GET; $post_fl = $_POST; $_POST = array();
$limpa_fl(); $_GET = array();
verifica("sem pedido e sem lembrado: o mes corrente", mes_e_ano_da_tela('2026-12-02') === array(12, 2026));
$_GET = array('mes' => '9', 'ano' => '2026');
verifica("mes e ano escolhidos valem e viram o lembrado",
    mes_e_ano_da_tela('2026-12-02') === array(9, 2026) && mes_lembrado() === '2026-09');
$limpa_fl(); $_GET = array('mes' => '12', 'ano' => '2026');
verifica("o eco do padrao (mes e ano correntes reenviados) nao vira lembrado",
    mes_e_ano_da_tela('2026-12-02') === array(12, 2026) && mes_lembrado() === '');
$_GET = array('mes' => '13', 'ano' => '2025');
verifica("mes invalido abre o corrente e nao grava nada",
    mes_e_ano_da_tela('2026-12-02') === array(12, 2025) && mes_lembrado() === '');
$limpa_fl(); $_GET = array();
verifica("ano da tela sem pedido: o corrente", ano_da_tela('2026-12-02') === 2026);
lembra_mes('2026-09'); $_GET = array('ano' => '2025');
verifica("ano escolhido vale e muda o ano do lembrado, mantendo o mes",
    ano_da_tela('2026-12-02') === 2025 && mes_lembrado() === '2025-09');
$limpa_fl(); $_GET = array('ano' => '2026');
verifica("o eco do ano corrente nao vira lembrado", ano_da_tela('2026-12-02') === 2026 && mes_lembrado() === '');
$_GET = array('ano' => '1999');
verifica("ano invalido abre o corrente e nao grava", ano_da_tela('2026-12-02') === 2026 && mes_lembrado() === '');
unset($_SESSION['fin_con_pref']);
lembra_conta_da_rede('5');
verifica("a conta da Rede aberta vira a lembrada", conta_da_rede_lembrada() === '5');
lembra_conta_da_rede('x'); lembra_conta_da_rede(0); lembra_conta_da_rede('-1');
verifica("conta invalida nao se grava", conta_da_rede_lembrada() === '5');
// O AVISO DO MÊS LEMBRADO, nas telas da Rede que puxam a data do formulário do mês da tela: só quando
// a tela abriu no lembrado (sem mês nem ano no endereço) e ele não é o corrente.
$_GET = array();
verifica("tela aberta num mes lembrado que nao e o corrente avisa", periodo_veio_do_lembrado(9, 2026, '2026-12-02') === true);
verifica("tela no mes corrente nao avisa", periodo_veio_do_lembrado(12, 2026, '2026-12-02') === false);
$_GET = array('mes' => '9', 'ano' => '2026');
verifica("mes escolhido no endereco nao avisa", periodo_veio_do_lembrado(9, 2026, '2026-12-02') === false);
$_GET = $get_fl; $_POST = $post_fl;
$_SESSION = $sessao_fl;


// ---------------------------------------------------------------------------
echo "\nextrato do caixa: a descricao que so repete o rotulo nao ocupa linha\n";
// ---------------------------------------------------------------------------
// Sem descrição digitada, o lançamento grava o texto padrão do tipo (a categoria, na despesa), e o
// extrato o repetia numa segunda linha, embaixo da etiqueta que já dizia o mesmo. Só a descrição
// que diz algo novo aparece.
verifica("despesa com a descricao igual a categoria so repete",
    historico_so_repete_o_rotulo('despesa', 'motorista', 'motorista')
    && historico_so_repete_o_rotulo('despesa', ' Motorista ', 'motorista')
    && historico_so_repete_o_rotulo('despesa', '', 'motorista'));
verifica("despesa com descricao propria aparece",
    historico_so_repete_o_rotulo('despesa', 'ida ao CAC', 'motorista') === false);
verifica("os textos padrao dos outros tipos so repetem",
    historico_so_repete_o_rotulo('pagamento', 'pagamento')
    && historico_so_repete_o_rotulo('repasse', 'Repasse à rede')
    && historico_so_repete_o_rotulo('custo_rede', 'custo da Rede pago pelo núcleo')
    && historico_so_repete_o_rotulo('pagamento_produtor', 'pagamento a produtor')
    && historico_so_repete_o_rotulo('receita', 'outra receita'));
verifica("descricao propria dos outros tipos aparece, e o que nao e texto nao derruba",
    !historico_so_repete_o_rotulo('repasse', 'repasse de setembro')
    && !historico_so_repete_o_rotulo('receita', 'doação')
    && !historico_so_repete_o_rotulo('ajuste', 'acerto do saldo')
    && historico_so_repete_o_rotulo('despesa', array('x'), 'motorista'));


// ---------------------------------------------------------------------------
echo "\nFinancas da Rede: so a versao nova (05/12/2026)\n";
// ---------------------------------------------------------------------------
// A versão antiga — a barra de antes do módulo, com "Configuração Prazos" — saiu. Quem tem o papel
// de finanças da Rede vê a barra nova inteira, com ou sem Beta Tester. Quem chega a uma tela do
// grupo sem o papel (a Confirmação de recebimento aceita Mutirão e Entrega pelo endereço) vê só as
// duas abas de sempre, com o nome novo, e nenhuma aba de tela que a recusaria.
$sessao_abas = $_SESSION;
sessao_de_teste(array(PAP_RESP_FINANCAS), 1);
$abas_fin = abas_financeiras_do_grupo('rede');
// Desde 10/12/2026 a Confirmação Recebido (final) e A Pagar Produtores moram em Finanças Produtores.
verifica("financas ve a barra da Rede sem as duas abas de produtor e sem Configuracao Prazos",
    array_keys($abas_fin) === array('hub', 'fechamento', 'despesas', 'quotas', 'contas', 'caixa'),
    implode(',', array_keys($abas_fin)));
sessao_de_teste(array(PAP_RESP_ENTREGA), 1);
$abas_ent = abas_financeiras_do_grupo('rede');
verifica("sem o papel de financas, a barra da Rede so tem o painel",
    array_keys($abas_ent) === array('hub'), implode(',', array_keys($abas_ent)));
$_SESSION = $sessao_abas;


// ---------------------------------------------------------------------------
echo "\nFinancas Produtores: quem ve e quem edita (10/12/2026)\n";
// ---------------------------------------------------------------------------
// A Confirmação Recebido (modo final) e A Pagar Produtores saíram de Finanças da Rede para um menu próprio. Finanças
// da Rede edita; Acompanhamento de Produtor e Responsável Finanças do Núcleo só leem. A prévia do recebimento não muda.
$sessao_fp = $_SESSION;
$tem_fp = function_exists('pode_ver_financas_produtores') && function_exists('pode_editar_financas_produtores')
       && function_exists('pode_abrir_recebimento') && function_exists('pode_editar_recebimento')
       && function_exists('aviso_so_leitura_financas_produtores');
$quadro_fp = function () use ($tem_fp) {
    if (!$tem_fp) return 'sem função';
    return array('ver' => pode_ver_financas_produtores(), 'editar' => pode_editar_financas_produtores(),
                 'final_abrir' => pode_abrir_recebimento('final'), 'final_editar' => pode_editar_recebimento('final'),
                 'previa_abrir' => pode_abrir_recebimento('previa'), 'previa_editar' => pode_editar_recebimento('previa'));
};
$todos_fp  = array('ver' => true, 'editar' => true, 'final_abrir' => true, 'final_editar' => true, 'previa_abrir' => true, 'previa_editar' => true);
$leitor_fp = array('ver' => true, 'editar' => false, 'final_abrir' => true, 'final_editar' => false, 'previa_abrir' => false, 'previa_editar' => false);
$previa_fp = array('ver' => false, 'editar' => false, 'final_abrir' => false, 'final_editar' => false, 'previa_abrir' => true, 'previa_editar' => true);
$texto_fp  = 'Somente leitura: os pagamentos a produtores e a confirmação final do recebido são registrados por Finanças da Rede.';
sessao_de_teste(array(PAP_RESP_FINANCAS), 1);
verifica("financas da Rede ve e edita tudo, sem o aviso de so leitura",
    $quadro_fp() === $todos_fp && aviso_so_leitura_financas_produtores() === '', json_encode($quadro_fp()));
sessao_de_teste(array(PAP_ADM), 1);
verifica("administrador ve e edita tudo", $quadro_fp() === $todos_fp, json_encode($quadro_fp()));
sessao_de_teste(array(PAP_ACOMPANHA_PRODUTOR), 1);
$av_fp = $tem_fp ? aviso_so_leitura_financas_produtores() : '';
verifica("acompanhamento de produtor ve so para leitura e nao abre a previa",
    $quadro_fp() === $leitor_fp && strpos($av_fp, $texto_fp) !== false && strpos($av_fp, 'glyphicon-eye-open') !== false,
    json_encode($quadro_fp()) . ' / ' . $av_fp);
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), 1);
verifica("responsavel financas do nucleo ve so para leitura e nao abre a previa",
    $quadro_fp() === $leitor_fp && strpos(aviso_so_leitura_financas_produtores(), $texto_fp) !== false,
    json_encode($quadro_fp()));
sessao_de_teste(array(PAP_RESP_ENTREGA), 1);
verifica("entrega fica com a previa e nao abre o modo final", $quadro_fp() === $previa_fp, json_encode($quadro_fp()));
sessao_de_teste(array(PAP_RESP_MUTIRAO), 1);
verifica("mutirao fica com a previa e nao abre o modo final", $quadro_fp() === $previa_fp, json_encode($quadro_fp()));
sessao_de_teste(array(PAP_ACOMPANHA_PRODUTOR, PAP_RESP_FINANCAS), 1);
verifica("quem tem os dois papeis edita, sem o aviso",
    $tem_fp && pode_editar_financas_produtores() === true && aviso_so_leitura_financas_produtores() === '');
sessao_de_teste(array(PAP_ACOMPANHA_PRODUTOR), 1);
unset($_SESSION['usr.id']);
verifica("sem usuario na sessao, nao ve nada",
    $tem_fp && pode_ver_financas_produtores() === false && pode_abrir_recebimento('final') === false
    && pode_abrir_recebimento('previa') === false);
$grupo_fp = abas_financeiras_do_grupo('produtores');
verifica("a barra de Financas Produtores: a confirmacao final e a pagar, com enderecos, rotulos e icones",
    $grupo_fp === array(
        'recebimento' => array('recebimento.php?action=0&recebimento=final', 'Confirmação Recebido dos Produtores', 'glyphicon-road'),
        'produtores'  => array('contas_produtores.php', 'A Pagar Produtores', 'glyphicon-briefcase')),
    json_encode($grupo_fp, JSON_UNESCAPED_UNICODE));
// O DETALHAMENTO DA PREVISÃO DE PAGAMENTO (revisão final, 10/12/2026): o extrato do produtor só oferece o link a quem
// o relatório deixa entrar; e o relatório pergunta a mesma regra.
$pd_fp = function () { return function_exists('pode_abrir_previsao_pagamento_detalhado') ? pode_abrir_previsao_pagamento_detalhado() : 'sem função'; };
$quem_pd = array();
foreach (array('fin' => array(PAP_RESP_FINANCAS), 'adm' => array(PAP_ADM), 'acomp' => array(PAP_ACOMPANHA_PRODUTOR),
               'entrega' => array(PAP_RESP_ENTREGA), 'fin_nucleo' => array(PAP_RESP_FINANCAS_NUCLEO),
               'mutirao' => array(PAP_RESP_MUTIRAO)) as $k => $papeis) { sessao_de_teste($papeis, 1); $quem_pd[$k] = $pd_fp(); }
sessao_de_teste(array(PAP_ACOMPANHA_PRODUTOR), 1); unset($_SESSION['usr.id']); $quem_pd['sem_usuario'] = $pd_fp();
verifica("o detalhamento da previsao abre para a lista da tela e nao para financas do nucleo nem mutirao",
    $quem_pd === array('fin' => true, 'adm' => true, 'acomp' => true, 'entrega' => true, 'fin_nucleo' => false,
                       'mutirao' => false, 'sem_usuario' => false), json_encode($quem_pd));
$lk_fp = function ($cha) { return function_exists('links_da_entrega_no_extrato') ? links_da_entrega_no_extrato($cha) : 'sem função'; };
sessao_de_teste(array(PAP_RESP_FINANCAS_NUCLEO), 1);
$lk_nuc = $lk_fp(1179);
sessao_de_teste(array(PAP_ACOMPANHA_PRODUTOR), 1);
$lk_acomp = $lk_fp(1179); $lk_esc = $lk_fp('<x>');
verifica("extrato: a linha de entrega so oferece ver detalhamento a quem o relatorio deixa entrar",
    strpos($lk_nuc, 'recebimento.php?action=0&amp;recebimento=final&amp;cha_id=1179') !== false
    && strpos($lk_nuc, 'revisar quantidade') !== false && strpos($lk_nuc, 'rel_previsao_pagamento_detalhado.php') === false
    && strpos($lk_acomp, 'rel_previsao_pagamento_detalhado.php?cha_id=1179') !== false && strpos($lk_acomp, 'ver detalhamento') !== false
    && strpos($lk_esc, '&lt;x&gt;') !== false && strpos($lk_esc, '<x>') === false,
    $lk_nuc . ' || ' . $lk_acomp);
$_SESSION = $sessao_fp;


// ---------------------------------------------------------------------------
echo "\nA Pagar Produtores: a fila do servidor (11/12/2026)\n";
// ---------------------------------------------------------------------------
// A tela ordena no lugar, no navegador (js/ordem-produtores.js). O servidor manda sempre a fila de quem espera, a falta
// acumulada da maior para a menor, e não mais a ordem do mês quando ninguém aparece só pelo acumulado.
$tem_fq = function_exists('ordena_pela_fila_de_quem_espera');
$l_fq   = function ($id, $nome, $saldo_mes) { return array('forn_id' => $id, 'nome' => $nome, 'saldo' => $saldo_mes); };
$ac_fq  = function ($saldos) { $r = array(); foreach ($saldos as $id => $s) $r[$id] = array('saldo' => $s); return $r; };
$ids_fq = function ($linhas, $acum) use ($tem_fq) {
    if (!$tem_fq) return 'sem função';
    return array_map(function ($x) { return $x['forn_id']; }, ordena_pela_fila_de_quem_espera($linhas, $acum));
};
$r_fq = $ids_fq(array($l_fq(1, 'Produtor A', 30.0), $l_fq(2, 'Produtor B', 10.0), $l_fq(3, 'Produtor C', -5.0)),
                $ac_fq(array(1 => 0.0, 2 => 50.0, 3 => 20.0)));
verifica("sem pendencias, a tela ainda vem pela falta acumulada", $r_fq === array(2, 3, 1), json_encode($r_fq));
$r_fq = $ids_fq(array($l_fq(9, 'Produtor B', 0.0), $l_fq(4, 'Produtor A', 0.0), $l_fq(8, 'Produtor A', 0.0),
                      $l_fq(5, 'Produtor C', 0.0)),
                $ac_fq(array(5 => 10.001, 9 => 10.004)));
verifica("quem nao esta no acumulado conta zero; empate pelo nome, depois pelo numero, e ruido de centavo e empate",
    $r_fq === array(9, 5, 4, 8), json_encode($r_fq));
$vazia_fq = $tem_fq ? ordena_pela_fila_de_quem_espera(array(), array()) : 'sem função';
$tres_fq  = $tem_fq ? ordena_pela_fila_de_quem_espera(array(5 => $l_fq(5, 'Produtor C', 0.0), 7 => $l_fq(7, 'Produtor A', 0.0),
                                                            2 => $l_fq(2, 'Produtor B', 0.0)), array()) : array();
verifica("lista vazia fica vazia e a lista sai reindexada",
    $vazia_fq === array() && array_keys($tres_fq) === array(0, 1, 2), json_encode(array($vazia_fq, array_keys($tres_fq))));


// ---------------------------------------------------------------------------
echo "\npagamento informado: o botao da recusa diz informe (12/12/2026)\n";
// ---------------------------------------------------------------------------
// A pedido da coordenação: em Pagamentos Cestantes, o botão que confirma a recusa de um informe de pagamento diz
// "Recusar informe", e não "Recusar aviso". A mensagem que manda clicar nele usa o mesmo nome. O botão mora no HTML da
// própria tela, e não numa função: o teste lê o arquivo que vai para o servidor.
$pg_fonte = (string)file_get_contents('/var/www/html/conta_pagamentos.php');
verifica("o botao que confirma a recusa diz Recusar informe",
    strpos($pg_fonte, '<button type="button" class="btn btn-danger btn-xs pa-recusar-sim">Recusar informe</button>') !== false,
    'botão não encontrado');
verifica("a mensagem da recusa aberta manda clicar em Recusar informe",
    strpos($pg_fonte, 'clique em \\"Recusar informe\\" para recusar') !== false, 'mensagem não encontrada');
verifica("nenhum Recusar aviso sobrou no arquivo", strpos($pg_fonte, 'Recusar aviso') === false,
    substr_count($pg_fonte, 'Recusar aviso') . ' ocorrência(s)');


// ---------------------------------------------------------------------------
echo "\ninforme de pagamento: todo texto do informe diz informe, e nao aviso (12/12/2026)\n";
// ---------------------------------------------------------------------------
// A pedido da coordenação, junto com o botão "Recusar informe": as mensagens de Pagamentos Cestantes, a lista e a faixa do
// Saldo, a página de informar, o texto ao excluir, a fila do Drive e a saída da passada da noite dizem "informe". Só muda o
// que se lê; os nomes internos (pagamentos_informados, aviso_*, avisos_*) ficam. Os "aviso" que não são o informe ficam: o
// lembrete por e-mail, o do Balanço, "avise a coordenação".
$tem_lista_inf = function_exists('lista_de_avisos');
$lista_inf = function ($a) use ($tem_lista_inf) { if (!$tem_lista_inf) return 'sem a função'; ob_start(); lista_de_avisos($a); return ob_get_clean(); };
$li_vazia = $lista_inf(array());
$li_null  = $lista_inf(null);
verifica("lista do cestante: o titulo e a lista vazia dizem informe",
    strpos($li_vazia, 'Seus informes de pagamento') !== false && strpos($li_vazia, 'Nenhum informe ainda.') !== false, $li_vazia);
verifica("lista do cestante: a que nao carregou diz informes",
    strpos($li_null, 'Não foi possível carregar a lista dos seus informes de pagamento') !== false, $li_null);
$novos_inf = array(
    'conta_pagamentos.php'   => array('Este informe já foi decidido.', '"Informe recusado."', 'o informe voltou a esperar', ': informe recusado. Motivo: '),
    'informar.inc.php'       => array('confira os seus informes no Saldo.'),
    'informar_pagamento.php' => array('"Informe cancelado."', 'O informe pode já ter sido conferido.', 'Os informes de pagamento que você mandou.',
                                      'para cancelar informes.'),
    'financeiro.inc.php'     => array('"Não foi possível guardar o informe.'),
    'cron_comprovantes.php'  => array('"enviaria o informe "', '"do informe "'),
);
$velhos_inf = array(
    'conta_pagamentos.php'   => array('Este aviso já foi decidido', '"Aviso recusado."', 'o aviso voltou a esperar', ': aviso recusado.'),
    'informar.inc.php'       => array('Seus avisos de pagamento', 'Nenhum aviso ainda.', 'carregar a lista dos seus avisos',
                                      'carregar os seus avisos', 'os seus avisos no Saldo'),
    'informar_pagamento.php' => array('"Aviso cancelado."', 'O aviso pode já', 'Os avisos de pagamento que você mandou', 'cancelar avisos.'),
    'financeiro.inc.php'     => array('"Não foi possível guardar o aviso.', '" avisos esperando confirmação. "',
                                      '"Este pagamento veio de um aviso do cestante. Ao excluir, o aviso volta'),
    'fila_do_drive.inc.php'  => array("'sem aviso'", "'aviso aprovado que já tem link'", "'aviso recusado'", "'aviso cancelado'", "'aviso '"),
    'cron_comprovantes.php'  => array('"enviaria o aviso "', '"do aviso "'),
);
$faltam_inf = array(); $sobram_inf = array();
foreach (array_unique(array_merge(array_keys($novos_inf), array_keys($velhos_inf))) as $arq_inf)
{
    $fonte_inf = (string)file_get_contents('/var/www/html/' . $arq_inf);
    foreach (isset($novos_inf[$arq_inf]) ? $novos_inf[$arq_inf] : array() as $t_inf)
        if (strpos($fonte_inf, $t_inf) === false) $faltam_inf[] = "$arq_inf: $t_inf";
    foreach (isset($velhos_inf[$arq_inf]) ? $velhos_inf[$arq_inf] : array() as $t_inf)
        if (strpos($fonte_inf, $t_inf) !== false) $sobram_inf[] = "$arq_inf: $t_inf";
}
verifica("as mensagens das telas e da passada da noite dizem informe", $faltam_inf === array(),
    json_encode($faltam_inf, JSON_UNESCAPED_UNICODE));
verifica("nenhum texto velho de aviso sobrou nessas telas", $sobram_inf === array(),
    json_encode($sobram_inf, JSON_UNESCAPED_UNICODE));



// ---------------------------------------------------------------------------
echo "\nabas do Saldo: a chave, o nucleo e o periodo (12/12/2026)\n";
// ---------------------------------------------------------------------------
// A pedido da coordenação: o Saldo ganha as abas Equilíbrio do núcleo e Caixa da Rede, só leitura, para quem vê o Saldo,
// ligadas pela chave ABAS_DO_SALDO do settings.php ('beta', 'todos'; o resto desliga). A aba Equilíbrio abre no núcleo da
// pessoa e deixa escolher qualquer um da lista; o período vai do corte do razão ao mês corrente. Nada aqui grava no banco;
// a sessão volta como estava no fim da seção.
$tem_pvas = function_exists('pode_ver_abas_do_saldo');
$pvas = function ($c, $l) use ($tem_pvas) { return $tem_pvas ? pode_ver_abas_do_saldo($c, $l) : null; };
sessao_de_teste(array(), 5);
verifica("chave ausente, vazia ou estranha: ninguém vê as abas", $pvas('', '5') === false && $pvas('sim', '5') === false && $pvas(array('todos'), '5') === false);
verifica("'todos' (aparado, qualquer caixa): quem vê o Saldo vê as abas", $pvas('todos', '5') === true && $pvas(' Todos ', '5') === true && $pvas('todos', 'todos') === true);
verifica("'todos' não abre a quem não vê o Saldo", $pvas('todos', '7') === false && $pvas('todos', '') === false);
verifica("'beta' sem Beta Tester: não", $pvas('beta', '5') === false);
sessao_de_teste(array(PAP_BETA_TESTER), 5);
verifica("'beta' com Beta Tester: sim", $pvas('beta', '') === true && $pvas(' BETA ', '') === true);
sessao_de_teste(array(), '');
verifica("sessão sem núcleo não vê", $pvas('todos', 'todos') === false);
sessao_de_teste(array(), 'abc');
verifica("núcleo da sessão que não é número não vê", $pvas('todos', 'todos') === false);
unset($_SESSION['usr.id']);
verifica("sem login não vê", $pvas('todos', 'todos') === false);

$tem_nas = function_exists('nucleo_das_abas_do_saldo');
$nas = function ($p, $l, $s) use ($tem_nas) { return $tem_nas ? nucleo_das_abas_do_saldo($p, $l, $s) : 'sem a função'; };
$l_nas = array(7 => 'A', 5 => 'B', 9 => 'C');   // a primeira chave (7) não é a da sessão (5)
verifica("núcleo: sem pedido, o da sessão", $nas('', $l_nas, 5) === 5 && $nas(null, $l_nas, '9') === 9);
verifica("núcleo: outro da lista, em texto ou inteiro", $nas('9', $l_nas, 5) === 9 && $nas(7, $l_nas, 5) === 7);
verifica("núcleo: fora da lista, texto, zero, negativo, espaço e array caem no da sessão",
    $nas('999999', $l_nas, 5) === 5 && $nas('abc', $l_nas, 5) === 5 && $nas('0', $l_nas, 5) === 5
    && $nas('-9', $l_nas, 5) === 5 && $nas(' 9', $l_nas, 5) === 5 && $nas(array('9'), $l_nas, 5) === 5);
verifica("núcleo: o da sessão fora da lista ou inválido cai no primeiro", $nas('', $l_nas, 99) === 7 && $nas('', $l_nas, '') === 7 && $nas('x', $l_nas, array(5)) === 7);
verifica("núcleo: lista vazia dá 0; lista que não carregou, null", $nas('', array(), 5) === 0 && $nas('', null, 5) === null);
sessao_de_teste(array(), 9);
verifica("núcleo: sem o terceiro argumento, o da sessão", $tem_nas && nucleo_das_abas_do_saldo('', $l_nas) === 9);

$tem_mas = function_exists('meses_das_abas_do_saldo') && function_exists('mes_das_abas_do_saldo');
$corte_t = '2026-09-01 00:00:00';
verifica("meses: do corrente ao do corte, o mais recente primeiro", $tem_mas
    && meses_das_abas_do_saldo('2026-12-12', $corte_t) === array('2026-12', '2026-11', '2026-10', '2026-09')
    && meses_das_abas_do_saldo('2027-02-01', $corte_t) === array('2027-02', '2027-01', '2026-12', '2026-11', '2026-10', '2026-09')
    && meses_das_abas_do_saldo('2026-09-30', $corte_t) === array('2026-09')
    && meses_das_abas_do_saldo('2026-08-31', $corte_t) === array('2026-09'));
$mas = function ($p) use ($tem_mas, $corte_t) { return $tem_mas ? mes_das_abas_do_saldo($p, '2026-12-12', $corte_t) : 'sem a função'; };
sessao_de_teste(array(), 5);
verifica("mês: sem pedido nem lembrado, o corrente, sem gravar", $mas(null) === '2026-12' && mes_lembrado() === '');
verifica("mês: o padrão pedido de novo não grava", $mas('2026-12') === '2026-12' && mes_lembrado() === '');
verifica("mês: outro mês da faixa abre e vira o lembrado", $mas('2026-10') === '2026-10' && mes_lembrado() === '2026-10');
verifica("mês: sem pedido, abre o lembrado", $mas(null) === '2026-10');
verifica("mês: antes do corte ou depois do corrente vai à ponta, sem gravar",
    $mas('2025-03') === '2026-09' && $mas('2027-01') === '2026-12' && mes_lembrado() === '2026-10');
verifica("mês: formato errado, texto e array dão o padrão, sem gravar",
    $mas('2026-13') === '2026-10' && $mas('2026-1') === '2026-10' && $mas('abc') === '2026-10'
    && $mas(array('2026-11')) === '2026-10' && mes_lembrado() === '2026-10');
lembra_mes('2025-06');
verifica("mês: lembrado antes do corte abre setembro de 2026 e segue lembrado", $mas(null) === '2026-09' && mes_lembrado() === '2025-06');
lembra_mes('2027-03');
verifica("mês: lembrado no futuro abre o corrente e segue lembrado", $mas(null) === '2026-12' && mes_lembrado() === '2027-03');

$tem_aas = function_exists('anos_das_abas_do_saldo') && function_exists('ano_das_abas_do_saldo');
verifica("anos: do corrente ao do corte", $tem_aas && anos_das_abas_do_saldo('2026-12-12', $corte_t) === array(2026)
    && anos_das_abas_do_saldo('2028-01-05', $corte_t) === array(2028, 2027, 2026) && anos_das_abas_do_saldo('2025-05-01', $corte_t) === array(2026));
$aas = function ($p) use ($tem_aas, $corte_t) { return $tem_aas ? ano_das_abas_do_saldo($p, '2027-03-10', $corte_t) : 'sem a função'; };
sessao_de_teste(array(), 5);
verifica("ano: sem pedido nem lembrado, o corrente, sem gravar", $aas(null) === 2027 && mes_lembrado() === '');
verifica("ano: outro ano da faixa abre e grava no mês lembrado", $aas('2026') === 2026 && substr(mes_lembrado(), 0, 4) === '2026');
verifica("ano: antes do corte ou no futuro vai à ponta, sem gravar", $aas('2024') === 2026 && $aas(2031) === 2027 && substr(mes_lembrado(), 0, 4) === '2026');
verifica("ano: texto e array dão o padrão", $aas('abc') === 2026 && $aas(array('2027')) === 2026);

ob_start(); if (function_exists('abas_financeiras')) abas_financeiras('saldo', 'equilibrio'); $barra_s = ob_get_clean();
verifica("barra do Saldo: as três abas, com Equilíbrio ativa",
    strpos($barra_s, '<a href="conta_cestante.php">Meu saldo</a>') !== false
    && strpos($barra_s, '<li class="active"><a href="#"><i class="glyphicon glyphicon-dashboard"></i> Equilíbrio do núcleo</a></li>') !== false
    && strpos($barra_s, '<a href="saldo_caixa_rede.php"><i class="glyphicon glyphicon-briefcase"></i> Caixa da Rede</a>') !== false, $barra_s);
ob_start(); if (function_exists('aviso_das_abas_do_saldo')) aviso_das_abas_do_saldo(); $aviso_s = ob_get_clean();
verifica("o aviso de novidade das abas", strpos($aviso_s, '<strong>Novidade em teste:</strong> o Equilíbrio do núcleo e o Caixa da Rede abriram para todos os cestantes, em teste e validação. Se algum valor parecer errado, avise quem cuida das finanças do seu núcleo.') !== false, $aviso_s);

// a sessão volta como estava: os papéis e usr.*, e o mês lembrado limpo
foreach ($papeis_guardados as $pg_p => $pg_v) { if ($pg_v === null) unset($_SESSION[$pg_p]); else $_SESSION[$pg_p] = $pg_v; }
foreach ($sessao_guardada as $pg_p => $pg_v)  { if ($pg_v === null) unset($_SESSION[$pg_p]); else $_SESSION[$pg_p] = $pg_v; }
unset($_SESSION['fin_mes_pref']);


// ---------------------------------------------------------------------------
echo "\nabas do Saldo: o desenho do Equilibrio (12/12/2026)\n";
// ---------------------------------------------------------------------------
// O desenho de equilibrio.php numa função, desenha_equilibrio(), que a aba do Saldo também chama: números de teste, sem
// banco. A descrição de cada despesa da Rede sai como foi lançada (decisão de transparência da coordenação) e escapada.
$tem_deq = function_exists('desenha_equilibrio');
$deq = function ($d, $mes, $ano) use ($tem_deq) {
    if (!$tem_deq) return array('sem a função', array('sem a função'));
    $erros = array(); set_error_handler(function ($n, $s) use (&$erros) { $erros[] = $s; return true; });
    ob_start(); desenha_equilibrio($d, $mes, $ano); $html = ob_get_clean(); restore_error_handler();
    return array($html, $erros);
};
$r_f = array('situacao' => 'deficitario', 'resultado' => -12.5, 'fundo_reserva' => 4.0,
    'receita' => array('associacao' => 60.0, 'taxa' => 10.0, 'taxa_nucleo' => 0.0, 'margem_nao_associado' => 0.0, 'total' => 70.0),
    'custo' => array('proprias' => array('motorista' => 30.0), 'provisorias' => array(), 'total_rateio' => 48.5, 'total' => 78.5,
        'rateio' => array(array('dt' => '2026-12-01 00:00:00', 'categoria_rotulo' => 'Finanças',
            'historico' => 'Resp. financeiro (teste) <b>x</b>', 'provisorio' => false, 'total' => 970.0, 'valor' => 48.5))));
$pf_f = array(array('dt' => '2026-12-04 00:00:00', 'categoria_rotulo' => 'Mutirão', 'historico' => 'Despesa sem rateio de teste', 'provisorio' => false, 'valor' => 25.0));
$d_f = array('r' => $r_f, 'categorias' => categorias_de_despesa(), 'quota' => 1.5, 'pagas_fundo' => $pf_f);
list($h_eq, $e_eq) = $deq($d_f, 12, 2026);
verifica("Equilíbrio: o mês e o número do déficit", strpos($h_eq, 'Equilíbrio de dezembro de 2026:') !== false && strpos($h_eq, '&minus;R$ 12,50') !== false, substr($h_eq, 0, 300));
verifica("Equilíbrio: a descrição do rateio como foi lançada, escapada", strpos($h_eq, 'Resp. financeiro (teste) &lt;b&gt;x&lt;/b&gt;') !== false && strpos($h_eq, '<b>x</b>') === false);
verifica("Equilíbrio: o total da despesa, o que coube e o percentual", strpos($h_eq, '970,00') !== false && strpos($h_eq, '48,50') !== false && strpos($h_eq, '5,0%') !== false);
verifica("Equilíbrio: as pagas pelo fundo de reserva", strpos($h_eq, 'Pagas pelo fundo de reserva (sem rateio)') !== false && strpos($h_eq, 'Despesa sem rateio de teste') !== false);
verifica("Equilíbrio: a quota do núcleo na nota", strpos($h_eq, '1,5 quota(s)') !== false);
verifica("Equilíbrio: nenhum aviso do PHP ao desenhar", $e_eq === array(), json_encode($e_eq, JSON_UNESCAPED_UNICODE));
list($h_eqn, $e_eqn) = $deq(array_merge($d_f, array('r' => null)), 12, 2026);
verifica("Equilíbrio sem número: o aviso, e nada da conta", strpos($h_eqn, 'Não foi possível calcular o equilíbrio.') !== false && strpos($h_eqn, 'A conta do equilíbrio') === false && $e_eqn === array());
list($h_eqp, $e_eqp) = $deq(array_merge($d_f, array('pagas_fundo' => null)), 12, 2026);
verifica("Equilíbrio: pagas pelo fundo que não carregaram dizem isso", strpos($h_eqp, 'Não foi possível carregar as despesas pagas pelo fundo de reserva.') !== false && $e_eqp === array());
$l_dq = nucleos_com_caixa(); $nuc_dq = $l_dq ? array_keys($l_dq)[0] : 0;
$d_dq = function_exists('dados_do_equilibrio') ? dados_do_equilibrio($nuc_dq, 2026, 6) : null;
verifica("os dados do equilíbrio: resultado, categorias, quota e pagas pelo fundo", is_array($d_dq) && is_array($d_dq['r'])
    && $d_dq['categorias'] === categorias_de_despesa() && array_key_exists('quota', $d_dq) && array_key_exists('pagas_fundo', $d_dq));


// ---------------------------------------------------------------------------
echo "\nabas do Saldo: o desenho do Caixa da Rede (12/12/2026)\n";
// ---------------------------------------------------------------------------
// O desenho de caixa_rede.php numa função, desenha_caixa_da_rede(), que a aba do Saldo também chama. Números de teste, no
// formato de posicao_da_rede() e de resultado_da_rede(), sem banco.
$tem_dcx = function_exists('desenha_caixa_da_rede');
$dcx = function ($pos, $des, $ano, $modo) use ($tem_dcx) {
    if (!$tem_dcx) return array('sem a função', array('sem a função'));
    $erros = array(); set_error_handler(function ($n, $s) use (&$erros) { $erros[] = $s; return true; });
    ob_start(); desenha_caixa_da_rede($pos, $des, $ano, $modo); $html = ob_get_clean(); restore_error_handler();
    return array($html, $erros);
};
$pos_f = array('caixa' => array('contas' => array(array('con_id' => 901, 'nome' => 'Conta <b>A</b> (Banco)', 'em_caixa' => 10.0)),
        'em_contas' => 10.0, 'nucleos' => 5.0, 'total' => 15.0,
        'por_nucleo' => array(array('nuc_id' => 1, 'nome' => 'Núcleo F', 'valor' => 5.0), array('nuc_id' => 2, 'nome' => 'Núcleo Z', 'valor' => 0.0))),
    'pendurado' => array('cestantes_devem' => 30.0, 'cestantes_quantos' => 2,
        'devem_por_nucleo' => array(array('nuc_id' => 1, 'nome' => 'Núcleo F', 'quantos' => 2, 'valor' => 30.0)),
        'credito_por_nucleo' => array(array('nuc_id' => 1, 'nome' => 'Núcleo F', 'quantos' => 1, 'valor' => 4.0)),
        'a_pagar_por_produtor' => array(array('forn_id' => 77, 'nome' => 'Produtor <i>P</i>', 'valor' => 50.0)),
        'adiantado_por_produtor' => array(array('forn_id' => 78, 'nome' => 'Produtor Q', 'valor' => 6.0)),
        'cestantes_credito' => 4.0, 'credito_quantos' => 1, 'produtores_a_pagar' => 50.0, 'produtores_quantos' => 1,
        'produtores_adiantado' => 6.0, 'adiantado_quantos' => 1, 'estoque' => 7.0, 'passagem_a_casar' => 3.0, 'passagem_con_id' => 902),
    'resultado' => 0.0);
$mz = array('associacao' => 0.0, 'taxa' => 0.0, 'taxa_nucleos' => 0.0, 'margem_nao_associado' => 0.0, 'margem_produto' => 0.0,
    'outras' => 0.0, 'receitas_rede' => 0.0, 'receita' => 0.0, 'despesas_nucleos' => 0.0, 'despesas_rede' => 0.0, 'custo' => 0.0,
    'rateado' => 0.0, 'sobra' => 0.0, 'pago_pelo_fundo' => 0.0, 'resultado' => 0.0, 'antes_do_corte' => false,
    'provisorio_nucleos' => false, 'provisorio_rede' => false);
$des_f = array('ano' => 2026, 'meses' => array(), 'corte' => '2026-09-01 00:00:00', 'provisorio_ano' => array('nucleos' => false, 'rede' => false),
    'ano_total' => array_merge($mz, array('associacao' => 60.0, 'receita' => 60.0, 'resultado' => 60.0)));
for ($m = 1; $m <= 12; $m++) $des_f['meses'][$m] = array_merge($mz, array('antes_do_corte' => $m < 9));
$des_f['meses'][11] = array_merge($mz, array('associacao' => 60.0, 'receita' => 60.0, 'resultado' => 60.0));
list($h_cf, $e_cf) = $dcx($pos_f, $des_f, 2026, 'financas');
verifica("Caixa (Finanças): os links de sempre",
    strpos($h_cf, '<a href="contas_produtores.php">a pagar a produtores</a>') !== false && strpos($h_cf, 'href="conta_produtor.php?forn_id=77"') !== false
    && strpos($h_cf, 'href="conta_produtor.php?forn_id=78"') !== false && strpos($h_cf, '<a href="fechamento_chamada.php">estoque guardado</a>') !== false
    && strpos($h_cf, 'href="contas_rede.php?con=902"') !== false && strpos($h_cf, 'em <a href="contas_rede.php">Contas da Rede</a>') !== false);
verifica("Caixa (Finanças): nomes escapados", strpos($h_cf, 'Conta &lt;b&gt;A&lt;/b&gt; (Banco)') !== false
    && strpos($h_cf, 'Produtor &lt;i&gt;P&lt;/i&gt;') !== false && strpos($h_cf, '<b>A</b>') === false);
verifica("Caixa (Finanças): o formulário volta a caixa_rede.php, anos do próximo a 2024", strpos($h_cf, 'action="caixa_rede.php"') !== false
    && strpos($h_cf, '<option value="' . ((int)date('Y') + 1) . '"') !== false && strpos($h_cf, '<option value="2024"') !== false);
verifica("Caixa (Finanças): o desempenho do ano", strpos($h_cf, 'Desempenho de 2026') !== false && strpos($h_cf, 'novembro') !== false
    && strpos($h_cf, '8 mês(es) deste ano ficaram de fora') !== false);
verifica("Caixa (Finanças): nenhum aviso do PHP", $e_cf === array(), json_encode($e_cf, JSON_UNESCAPED_UNICODE));
list($h_cn, $e_cn) = $dcx(null, null, 2026, 'financas');
verifica("Caixa sem posição: o aviso, e nada de desempenho", strpos($h_cn, 'Não foi possível montar a posição da Rede.') !== false && strpos($h_cn, 'Desempenho de') === false && $e_cn === array());
list($h_cd, $e_cd) = $dcx($pos_f, null, 2026, 'financas');
verifica("Caixa sem desempenho: o aviso do ano", strpos($h_cd, 'Não foi possível montar o desempenho do ano.') !== false && $e_cd === array());
// O modo do cestante (a aba do Saldo): as mesmas linhas e os mesmos números, sem os links para telas de Finanças e sem a
// instrução que é de Finanças; o ano vai do corrente ao do corte, e o formulário volta à aba.
list($h_cc, $e_cc) = $dcx($pos_f, $des_f, 2026, 'cestante');
$lk_fin = array(); foreach (array('contas_produtores.php', 'conta_produtor.php', 'fechamento_chamada.php', 'contas_rede.php') as $lk)
    if (strpos($h_cc, 'href="' . $lk) !== false) $lk_fin[] = $lk;
verifica("Caixa (cestante): nenhum link para tela de Finanças", $lk_fin === array(), implode(', ', $lk_fin));
verifica("Caixa (cestante): as linhas e os nomes continuam, como texto", strpos($h_cc, 'a pagar a produtores') !== false
    && strpos($h_cc, 'Produtor &lt;i&gt;P&lt;/i&gt;') !== false && strpos($h_cc, 'Produtor Q') !== false && strpos($h_cc, 'estoque guardado') !== false
    && strpos($h_cc, 'a casar na conta de passagem') !== false && strpos($h_cc, 'Conta &lt;b&gt;A&lt;/b&gt; (Banco)') !== false);
verifica("Caixa (Finanças): a instrução do ajuste de contabilidade está lá", strpos($h_cf, 'Diferença com o banco que o sistema não explica se corrige com o <strong>ajuste de') !== false);
verifica("Caixa (cestante): sem a instrução do ajuste de contabilidade", strpos($h_cc, 'Diferença com o banco que o sistema não explica') === false
    && strpos($h_cc, 'ajuste de') === false);
verifica("Caixa (cestante): a nota diz só que por núcleo e por produtor abrem o total",
    strpos($h_cc, '<br>"Por núcleo" e "por produtor" abrem o total ali mesmo.') !== false && strpos($h_cc, 'As linhas com link') === false);
// Os anos são os de anos_das_abas_do_saldo(), do corrente ao do corte (a faixa é testada acima, com o corte de produção);
// aqui o corte é o da suíte, 2014.
preg_match_all('/<option value="(\d{4})"/', $h_cc, $anos_cc);
verifica("Caixa (cestante): o formulário volta à aba, com os anos do corrente ao do corte", strpos($h_cc, 'action="saldo_caixa_rede.php"') !== false
    && function_exists('anos_das_abas_do_saldo') && array_map('intval', $anos_cc[1]) === anos_das_abas_do_saldo()
    && strpos($h_cc, '<option value="' . ((int)date('Y') + 1) . '"') === false, json_encode($anos_cc[1]));
preg_match_all('/\d{1,3}(?:\.\d{3})*,\d{2}/', $h_cf, $num_f); preg_match_all('/\d{1,3}(?:\.\d{3})*,\d{2}/', $h_cc, $num_c);
verifica("Caixa (cestante): os mesmos valores, na mesma ordem, que Finanças vê", $num_f[0] === $num_c[0] && count($num_f[0]) > 10,
    count($num_f[0]) . ' × ' . count($num_c[0]));
verifica("Caixa (cestante): nenhum aviso do PHP", $e_cc === array(), json_encode($e_cc, JSON_UNESCAPED_UNICODE));


// ---------------------------------------------------------------------------
echo "\nabas do Saldo: as paginas novas e a barra do Saldo (12/12/2026)\n";
// ---------------------------------------------------------------------------
// As duas páginas das abas têm a porta própria antes de qualquer saída, só leem, e não recebem conta de pessoa; o Saldo
// mostra a barra só no próprio extrato. O comportamento de verdade (quem vê, o que aparece) é conferido pela caminhada.
foreach (array('saldo_equilibrio.php', 'saldo_caixa_rede.php') as $pg_as) {
    $f_as = (string)@file_get_contents('/var/www/html/' . $pg_as);
    $p_porta = strpos($f_as, 'if (!pode_ver_abas_do_saldo())'); $p_top = strpos($f_as, 'top();');
    verifica("$pg_as: recusa quem não vê as abas antes de top()", $p_porta !== false && $p_top !== false && $p_porta < $p_top);
    verifica("$pg_as: não trata POST nem conta de pessoa", $f_as !== '' && strpos($f_as, '$_POST') === false && strpos($f_as, 'usr_id') === false);
}
verifica("a aba Equilíbrio diz que o saldo e o equilíbrio são contas diferentes", strpos((string)@file_get_contents('/var/www/html/saldo_equilibrio.php'),
    'Seu saldo e o equilíbrio do núcleo são contas diferentes: o saldo é seu; o equilíbrio compara o que o núcleo contribuiu (associações e taxas) com os custos dele e a parte que lhe cabe dos custos da Rede. Crédito no Saldo e núcleo no negativo podem acontecer juntos.') !== false);
verifica("o Saldo mostra a barra só no próprio extrato e com a chave", strpos((string)file_get_contents('/var/www/html/conta_cestante.php'),
    "if (!\$eh_outra_pessoa && pode_ver_abas_do_saldo()) abas_financeiras('saldo', 'meu');") !== false);
verifica("as telas de Finanças seguem com a porta de Finanças",
    strpos((string)file_get_contents('/var/www/html/equilibrio.php'), '$nuc_id = nucleo_do_caixa_em_foco(request_get("nuc_id", ""));') !== false
    && strpos((string)file_get_contents('/var/www/html/caixa_rede.php'), 'if (!pode_ver_financas_da_rede())') !== false);


// ---------------------------------------------------------------------------
echo "\nabas do Saldo: a copia de 10 minutos do Caixa da Rede (13/12/2026)\n";
// ---------------------------------------------------------------------------
// A aba do cestante lê uma cópia de no máximo 10 minutos (tabela telas_em_cache), calculada por uma conexão de cada vez
// (GET_LOCK sem espera): uma rajada custa uma conta só. A conta e o relógio vêm injetados; os anos de teste (1901 a 1903)
// não existem de verdade e são apagados no fim, e no shutdown se algo abortar no meio. Estes testes gravam DE VERDADE:
// estão depois da rede de proteção, e a tabela está na lista de contagem do runner.
$chaves_cc = "('caixa_rede_1901','caixa_rede_1902','caixa_rede_1903')";
register_shutdown_function(function () use ($chaves_cc) { executa_sql("DELETE FROM telas_em_cache WHERE tec_chave IN $chaves_cc"); });
executa_sql("DELETE FROM telas_em_cache WHERE tec_chave IN $chaves_cc");
$tem_cc = function_exists('caixa_da_rede_em_cache') && function_exists('trava_do_caixa_em_cache');
$contas_cc = 0;
$calc_ok   = function ($a) use (&$contas_cc, $pos_f, $des_f) { $contas_cc++; return array('pos' => $pos_f, 'des' => $des_f); };
$calc_null = function ($a) use (&$contas_cc) { $contas_cc++; return array('pos' => null, 'des' => null); };
$erros_cc = array();
$cc = function ($ano, $o) use ($tem_cc, &$erros_cc) {
    if (!$tem_cc) return array('origem' => 'sem a função', 'pos' => null, 'des' => null, 'em' => null);
    set_error_handler(function ($n, $s) use (&$erros_cc) { $erros_cc[] = $s; return true; });
    $r = caixa_da_rede_em_cache($ano, $o);
    restore_error_handler();
    return $r;
};
$em_cc = function ($ano) { return valor_escalar("SELECT tec_em FROM telas_em_cache WHERE tec_chave = 'caixa_rede_" . (int)$ano . "'"); };
$t0_cc = 1700000000;

$r1 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc));
verifica("cópia: a primeira abertura calcula e guarda", $contas_cc === 1 && $r1['origem'] === 'calculo' && $r1['em'] === $t0_cc
    && $r1['pos'] === $pos_f && (int)$em_cc(1901) === $t0_cc, json_encode(array($contas_cc, $r1['origem'], $r1['em'], $em_cc(1901))));
$r2 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc + 599));
verifica("cópia: dentro de 10 minutos, a cópia, sem calcular", $contas_cc === 1 && $r2['origem'] === 'copia' && $r2['em'] === $t0_cc);
verifica("cópia: o que volta da cópia é igual ao calculado, tipos inclusive", $r2['pos'] === $pos_f && $r2['des'] === $des_f);
$r3 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc + 600));
verifica("cópia: passados 10 minutos, recalcula e guarda", $contas_cc === 2 && $r3['origem'] === 'calculo' && $r3['em'] === $t0_cc + 600
    && (int)$em_cc(1901) === $t0_cc + 600);

// uma segunda conexão faz o papel de outra pessoa abrindo a aba ao mesmo tempo
$c2 = @mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);
$tem_c2 = $c2 && $tem_cc;
$em_c2 = function ($sql) use ($c2) { $r = mysqli_query($c2, $sql); $x = $r ? mysqli_fetch_array($r, MYSQLI_NUM) : null; return $x ? $x[0] : null; };
$nome_c2 = function ($ano) use ($c2) { return "'" . mysqli_real_escape_string($c2, trava_do_caixa_em_cache($ano)) . "'"; };
verifica("cópia: a trava fica solta depois de calcular", $tem_c2 && (string)$em_c2("SELECT IS_FREE_LOCK(" . $nome_c2(1901) . ")") === '1');
if ($tem_c2) $em_c2("SELECT GET_LOCK(" . $nome_c2(1901) . ", 0)");
$t_ini = microtime(true);
$r4 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc + 1300));
$t_r4 = microtime(true) - $t_ini;
verifica("cópia: com outra conexão recalculando, a cópia vencida, sem calcular nem esperar", $tem_c2 && $contas_cc === 2
    && $r4['origem'] === 'copia' && $r4['em'] === $t0_cc + 600 && $t_r4 < 0.5, json_encode(array($contas_cc, $r4['origem'], round($t_r4, 3))));
if ($tem_c2) { $em_c2("SELECT RELEASE_LOCK(" . $nome_c2(1901) . ")"); $em_c2("SELECT GET_LOCK(" . $nome_c2(1902) . ", 0)"); }
$r5 = $cc(1902, array('calcula' => $calc_ok, 'agora' => $t0_cc));
verifica("cópia: sem cópia e com a trava presa, 'calculando', sem calcular", $tem_c2 && $contas_cc === 2 && $r5['origem'] === 'calculando'
    && $r5['pos'] === null && $r5['des'] === null);
if ($tem_c2) $em_c2("SELECT RELEASE_LOCK(" . $nome_c2(1902) . ")");

$r6 = $cc(1901, array('calcula' => $calc_null, 'agora' => $t0_cc + 1300));
verifica("cópia: conta que falha não vira cópia, e a velha continua servindo", $contas_cc === 3 && $r6['origem'] === 'copia'
    && $r6['em'] === $t0_cc + 600 && (int)$em_cc(1901) === $t0_cc + 600);
$r6b = $cc(1903, array('calcula' => $calc_null, 'agora' => $t0_cc));
verifica("cópia: sem cópia, a falha volta como falha e não é guardada", $contas_cc === 4 && $r6b['pos'] === null && $r6b['des'] === null
    && $em_cc(1903) === null);
executa_sql("UPDATE telas_em_cache SET tec_valor = 'isto não é json' WHERE tec_chave = 'caixa_rede_1901'");
$r7 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc + 1301));
$json_cc = (string)valor_escalar("SELECT tec_valor FROM telas_em_cache WHERE tec_chave = 'caixa_rede_1901'");
verifica("cópia: cópia ilegível é recalculada", $contas_cc === 5 && $r7['origem'] === 'calculo' && is_array(json_decode($json_cc, true)));
verifica("cópia: o JSON guardado é ASCII (o banco é utf8mb3), com o nome acentuado escapado", $json_cc !== ''
    && preg_match('/[^\x00-\x7F]/', $json_cc) === 0 && strpos($json_cc, 'N\u00facleo F') !== false);

// o que não sai como devia deixa registro no log de erros do PHP (capturado num arquivo de teste daqui até o fim da seção)
$log_cc = tempnam(sys_get_temp_dir(), 'log-cc-');
$log_cc_antes = ini_get('error_log');
ini_set('error_log', $log_cc);
// a tabela que não responde (a migração não rodou, banco com problema): quem ganha a trava calcula ao vivo, sem guardar
executa_sql("CREATE TEMPORARY TABLE telas_em_cache (x INT)");
$r8 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc + 5000));
executa_sql("DROP TEMPORARY TABLE telas_em_cache");
verifica("cópia: tabela que não responde, calcula ao vivo e não guarda", $contas_cc === 6 && $r8['origem'] === 'ao_vivo' && $r8['pos'] === $pos_f
    && (int)$em_cc(1901) === $t0_cc + 1301);

// o que a pessoa vê: o HTML desenhado da cópia é o mesmo desenhado ao vivo
$r9 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc + 1302));
list($h_vivo_cc) = $dcx($pos_f, $des_f, 2026, 'cestante');
list($h_copia_cc) = $dcx($r9['pos'], $r9['des'], 2026, 'cestante');
verifica("cópia: o HTML do cestante desenhado da cópia é igual ao desenhado ao vivo", $r9['origem'] === 'copia' && $contas_cc === 6
    && $h_copia_cc === $h_vivo_cc && strlen($h_vivo_cc) > 1000);
// a tabela que não responde E outra conexão calculando: a trava ainda manda, e ninguém calcula junto
executa_sql("CREATE TEMPORARY TABLE telas_em_cache (x INT)");
if ($tem_c2) $em_c2("SELECT GET_LOCK(" . $nome_c2(1901) . ", 0)");
$r10 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc + 5001));
if ($tem_c2) $em_c2("SELECT RELEASE_LOCK(" . $nome_c2(1901) . ")");
executa_sql("DROP TEMPORARY TABLE telas_em_cache");
verifica("cópia: tabela que não responde e outra conexão calculando, 'calculando', sem calcular", $tem_c2 && $contas_cc === 6
    && $r10['origem'] === 'calculando' && $r10['pos'] === null, json_encode(array($contas_cc, $r10['origem'])));
// a trava que não responde: com cópia, a cópia (mesmo vencida); sem cópia, a falha — e nada calculado
$trava_muda = function ($nome) { return null; };
$r11 = $cc(1901, array('calcula' => $calc_ok, 'agora' => $t0_cc + 5002, 'trava' => $trava_muda));
verifica("cópia: a trava que não responde, com cópia, serve a cópia sem calcular", $contas_cc === 6 && $r11['origem'] === 'copia'
    && $r11['em'] === $t0_cc + 1301, json_encode(array($contas_cc, $r11['origem'])));
$r12 = $cc(1902, array('calcula' => $calc_ok, 'agora' => $t0_cc + 5002, 'trava' => $trava_muda));
verifica("cópia: a trava que não responde, sem cópia, devolve a falha sem calcular", $contas_cc === 6 && $r12['origem'] === 'erro'
    && $r12['pos'] === null && $r12['des'] === null);
// a conta que não vira JSON (texto inválido em UTF-8): não guarda, mas a tela recebe a conta
$pos_ruim = $pos_f; $pos_ruim['caixa']['contas'][0]['nome'] = "Conta \xB1";
$calc_ruim = function ($a) use (&$contas_cc, $pos_ruim, $des_f) { $contas_cc++; return array('pos' => $pos_ruim, 'des' => $des_f); };
$r13 = $cc(1903, array('calcula' => $calc_ruim, 'agora' => $t0_cc));
verifica("cópia: a conta que não vira JSON não é guardada, e a tela recebe a conta", $contas_cc === 7 && $r13['origem'] === 'calculo'
    && $r13['pos'] === $pos_ruim && $em_cc(1903) === null);
$log_txt_cc = (string)@file_get_contents($log_cc);
ini_set('error_log', $log_cc_antes === false ? '' : $log_cc_antes);
@unlink($log_cc);
verifica("cópia: a tabela que não respondeu deixa registro", strpos($log_txt_cc, 'telas_em_cache') !== false, $log_txt_cc);
verifica("cópia: a trava que não respondeu deixa registro", strpos($log_txt_cc, 'a trava') !== false, $log_txt_cc);
verifica("cópia: a cópia que não foi guardada deixa registro, com o motivo", strpos($log_txt_cc, 'JSON') !== false, $log_txt_cc);
verifica("a aba só diz 'Valores calculados' para a cópia e a conta guardada", strpos((string)@file_get_contents('/var/www/html/saldo_caixa_rede.php'),
    "in_array(\$cx['origem'], array('copia', 'calculo'), true)") !== false);
verifica("cópia: nenhum aviso do PHP", $erros_cc === array(), json_encode($erros_cc, JSON_UNESCAPED_UNICODE));
if ($c2) mysqli_close($c2);
executa_sql("DELETE FROM telas_em_cache WHERE tec_chave IN $chaves_cc");

// a aba do cestante lê a cópia e mostra o horário; a tela de Finanças segue ao vivo
$f_scr = (string)@file_get_contents('/var/www/html/saldo_caixa_rede.php');
verifica("a aba do cestante lê a cópia (não a conta ao vivo) e mostra o horário", strpos($f_scr, 'caixa_da_rede_em_cache(') !== false
    && strpos($f_scr, 'posicao_da_rede(') === false && strpos($f_scr, 'Valores calculados') !== false);
verifica("a tela de Finanças segue ao vivo", strpos((string)file_get_contents('/var/www/html/caixa_rede.php'), '$pos = posicao_da_rede();') !== false);


// ---------------------------------------------------------------------------
echo "\ninforme de pagamento: sem a nota de teste com os nucleos (13/12/2026)\n";
// ---------------------------------------------------------------------------
// A pedido da coordenação, com o informe aberto a todos os núcleos: sai do quadro "Informar pagamento" do Saldo a nota
// "Em teste nos núcleos A, B e C: use e conte o que achou…" (e a consulta que montava a lista de nomes a cada abertura).
$f_cc_inf = (string)file_get_contents('/var/www/html/conta_cestante.php');
verifica("o quadro de informar não tem mais a nota de teste com os núcleos", strpos($f_cc_inf, 'frase_do_teste_do_informar(') === false
    && strpos($f_cc_inf, 'nomes_dos_nucleos_que_informam(') === false);
verifica("e continua com o convite a informar", strpos($f_cc_inf, 'Fez uma transferência para pagar a sua cesta, ou pagou uma despesa da Rede? Informe aqui.') !== false);


// ---------------------------------------------------------------------------
echo "\ninforme de pagamento: depois de enviar, e o aviso de Meus Pedidos (13/12/2026)\n";
// ---------------------------------------------------------------------------
// O feedback de uma cestante, a pedido da coordenação: depois de "Informar", a página voltava com o formulário aberto e em
// branco, na mesma altura, e a mensagem ficava fora da vista; o informe pendente aparecia em letra pequena. Agora a página
// volta ao topo com o quadro recolhido, e "Meus Pedidos" diz quando há pagamento aguardando confirmação.
$tem_tia = function_exists('texto_dos_informes_aguardando');
$tia = function ($r) use ($tem_tia) { return $tem_tia ? texto_dos_informes_aguardando($r) : 'sem a função'; };
verifica("Meus Pedidos: um informe aguardando", $tia(array('n' => 1, 'total' => 72.5)) === 'Pagamento de R$ 72,50 informado, aguardando verificação');
verifica("Meus Pedidos: dois ou mais, com o total", $tia(array('n' => 3, 'total' => 1234.5)) === '3 pagamentos (R$ 1.234,50) informados, aguardando verificação');
verifica("Meus Pedidos: nenhum, ou a consulta que não rodou, não diz nada", $tia(array('n' => 0, 'total' => 0.0)) === '' && $tia(null) === '' && $tia('x') === '');
$f_mp = (string)file_get_contents('/var/www/html/meuspedidos.php');
verifica("Meus Pedidos mostra os informes aguardando no aviso do saldo", strpos($f_mp, 'texto_dos_informes_aguardando(informes_aguardando_do_cestante(') !== false);
$f_inf_js = (string)file_get_contents('/var/www/html/informar.inc.php');
verifica("depois de informar: recolhe o quadro e volta ao topo da página, em vez de recarregar no meio",
    strpos($f_inf_js, 'if (dados.o_que === "informar") volta_ao_topo();') !== false
    && strpos($f_inf_js, 'try { window.localStorage.setItem(chave, "fechado"); } catch (e) {}') !== false
    && strpos($f_inf_js, 'window.scrollTo(0, 0);') !== false && strpos($f_inf_js, 'location.href = location.pathname;') !== false);
verifica("depois de cancelar, a página recarrega como antes", strpos($f_inf_js, 'else location.reload();') !== false);


// ---------------------------------------------------------------------------
echo "\ninforme de pagamento: a aprovação mostra tudo aberto, e a descrição diz opcional (13/12/2026)\n";
// ---------------------------------------------------------------------------
// A pedido da coordenação: em Pagamentos Cestantes, cada informe esperando aprovação já vem com o comprovante e a
// descrição à vista, e a setinha que abria e fechava esse detalhe saiu. A "Descrição no extrato" do informe diz
// "(opcional)", como no Registrar; na despesa da Rede, que o servidor não aprova sem descrição, diz o que é obrigatório.
// O bloco mora no HTML da própria tela: o teste lê o arquivo que vai para o servidor.
$pg_ap = (string)file_get_contents('/var/www/html/conta_pagamentos.php');
verifica("aprovação do informe: a setinha saiu, botão e script", strpos($pg_ap, 'pa-mais') === false,
    substr_count($pg_ap, 'pa-mais') . ' ocorrência(s)');
verifica("aprovação do informe: o detalhe vem sempre aberto",
    strpos($pg_ap, '<div class="row pa-detalhes" id="pa-det-<?php echo($p_av); ?>">') !== false);
verifica("aprovação do informe: a descrição no extrato tem a nota, opcional ou obrigatória na despesa da Rede",
    strpos($pg_ap, '<label for="pa-desc-<?php echo($p_av); ?>" class="small">Descrição no extrato <small class="text-muted pg-desc-nota">') !== false
    && strpos($pg_ap, "(\$av['despesa'] !== null ? '(obrigatória: o que foi pago)' : '(opcional)')") !== false);
verifica("aprovação do informe: o Desfazer devolve o informe com o detalhe aberto",
    strpos($pg_ap, 'f.children(".pa-principal, .pa-info, .pa-detalhes").prop("hidden", false);') !== false);
// Com o detalhe aberto, cada informe ficou mais alto, e eles pareciam colados (a pedido da coordenação): mais espaço entre
// eles e uma divisa mais marcada, para não se confundir o que é de qual.
verifica("aprovação do informe: mais espaço e uma divisa marcada entre os informes, de borda a borda do quadro",
    strpos($pg_ap, '.pa-linha { border-bottom: 2px solid #ddd; margin: 0 -15px; padding: 16px 15px; }') !== false);
// Zebra (a pedido da coordenação), na cor das tabelas listradas do sistema; vem antes das cores de estado (quem está
// editando, o aprovado, o recusado), que precisam ganhar dela na cascata.
$pos_zebra = strpos($pg_ap, '.pa-linha:nth-child(even) { background-color: #f9f9f9; }');
$pos_foco  = strpos($pg_ap, '.pa-linha:focus-within {');
$pos_feito = strpos($pg_ap, '.pa-linha.pa-feito {');
$pos_recus = strpos($pg_ap, '.pa-linha.pa-recusado {');
verifica("aprovação do informe: zebra, e as cores de estado ganham dela",
    $pos_zebra !== false && $pos_foco !== false && $pos_feito !== false && $pos_recus !== false
    && $pos_zebra < $pos_foco && $pos_zebra < $pos_feito && $pos_zebra < $pos_recus,
    json_encode(array($pos_zebra, $pos_foco, $pos_feito, $pos_recus)));


// ---------------------------------------------------------------------------
echo "\nabas do Saldo: abrir para todos numa data e hora, sem deploy (13/12/2026)\n";
// ---------------------------------------------------------------------------
// A pedido da coordenação: ABAS_DO_SALDO_TODOS_DESDE no settings.php ('AAAA-MM-DD HH:MM', horário de Brasília) abre as abas
// do Saldo para todos a partir desse momento; antes dele, vale ABAS_DO_SALDO (por exemplo 'beta'). Data que não se lê não
// abre nada a mais.
$tem_cas = function_exists('chave_das_abas_do_saldo');
$cas = function ($agora, $chave, $desde) use ($tem_cas) { return $tem_cas ? chave_das_abas_do_saldo($agora, $chave, $desde) : 'sem a função'; };
$t_cas = (new DateTime('2026-12-14 14:00:00', new DateTimeZone('America/Sao_Paulo')))->getTimestamp();
verifica("abas por data: antes do momento, vale a chave (beta)", $cas($t_cas - 1, 'beta', '2026-12-14 14:00') === 'beta');
verifica("abas por data: no momento e depois, todos", $cas($t_cas, 'beta', '2026-12-14 14:00') === 'todos'
    && $cas($t_cas + 86400, 'beta', '2026-12-14 14:00') === 'todos');
verifica("abas por data: passado o momento, todos mesmo com a chave desligada", $cas($t_cas + 60, '', '2026-12-14 14:00') === 'todos');
verifica("abas por data: sem data, vale a chave como está", $cas($t_cas + 60, 'beta', '') === 'beta' && $cas($t_cas + 60, '', '') === '');
$ruins_cas = array();
foreach (array('amanhã', '2026-12-14', '14/12/2026 14:00', '2026-13-40 25:00', '2026-12-14 14:00:00', '2026-12-14T14:00') as $d)
    if ($cas($t_cas + 86400, 'beta', $d) !== 'beta') $ruins_cas[] = $d;
verifica("abas por data: data que não se lê não abre nada a mais", $tem_cas && !$ruins_cas, json_encode($ruins_cas));
verifica("abas por data: espaços em volta da data não atrapalham", $cas($t_cas, 'beta', ' 2026-12-14 14:00 ') === 'todos');
$fuso_cas = date_default_timezone_get();
date_default_timezone_set('UTC');
$utc_cas = array($cas($t_cas - 1, 'beta', '2026-12-14 14:00'), $cas($t_cas, 'beta', '2026-12-14 14:00'));
date_default_timezone_set($fuso_cas);
verifica("abas por data: o momento é o horário de Brasília, qualquer que seja o fuso do PHP", $utc_cas === array('beta', 'todos'),
    json_encode($utc_cas));
$f_fin_cas = (string)file_get_contents('/var/www/html/financeiro.inc.php');
verifica("abas por data: a porta das abas lê a chave da hora", strpos($f_fin_cas, 'if ($chave === null) $chave = chave_das_abas_do_saldo();') !== false);


// ---------------------------------------------------------------------------
echo "\ninforme de pagamento: verificação, a pergunta do repetido, e Meus Pedidos mais curto (14/12/2026)\n";
// ---------------------------------------------------------------------------
// A pedido da coordenação, a partir do retorno de uma cestante: "confirmação" deixava dúvida se quem pagou precisava
// confirmar; o cestante lê "verificação" em tudo o que espera. "Meus Pedidos": "Pagamento de R$ X informado", sem o "(em
// teste)" no número e com o link "Ver extrato". E, com outro informe aguardando, o envio pergunta se é outro pagamento.
$restos_vf = array();
foreach (array('financeiro.inc.php', 'informar.inc.php', 'meuspedidos.php') as $arq_vf) {
    $c_vf = (string)file_get_contents('/var/www/html/' . $arq_vf);
    foreach (array('aguardando confirmação', 'Aguardando confirmação', 'aguarda a confirmação', 'esperando confirmação', 'aguardam confirmação') as $t_vf)
        if (strpos($c_vf, $t_vf) !== false) $restos_vf[] = $arq_vf . ': ' . $t_vf;
}
verifica("o cestante lê verificação, e não confirmação, no que espera", !$restos_vf, json_encode($restos_vf, JSON_UNESCAPED_UNICODE));
$f_mp_vf = (string)file_get_contents('/var/www/html/meuspedidos.php');
verifica("Meus Pedidos: sem o (em teste) e com o link Ver extrato", strpos($f_mp_vf, '(em teste)') === false
    && strpos($f_mp_vf, '<a href="conta_cestante.php">Ver extrato</a>') !== false && strpos($f_mp_vf, 'informar pagamento no Saldo') === false);
$tem_poi = function_exists('pergunta_do_outro_informe');
$poi = function ($l) use ($tem_poi) { return $tem_poi ? pergunta_do_outro_informe($l) : 'sem a função'; };
verifica("pergunta: um informe aguardando, com o valor e o dia",
    $poi(array(array('valor' => 45.5, 'dt' => '2026-11-03'))) === 'Você já informou R$ 45,50 em 03/11, que aguarda verificação. Este é outro pagamento?');
verifica("pergunta: dois ou mais, com o total",
    $poi(array(array('valor' => 45.5, 'dt' => '2026-11-03'), array('valor' => 30.0, 'dt' => '2026-11-04')))
    === 'Você já informou 2 pagamentos (R$ 75,50), que aguardam verificação. Este é outro pagamento?');
verifica("pergunta: nenhum, ou o que não é lista, não pergunta", $poi(array()) === '' && $poi(null) === '' && $poi('x') === '');
$f_ipg_vf = (string)file_get_contents('/var/www/html/informar_pagamento.php');
verifica("o envio passa o sim e devolve a pergunta", strpos($f_ipg_vf, "\$campo('outro') !== true") !== false
    && strpos($f_ipg_vf, "'pergunta' => !empty(\$r['pergunta'])") !== false);
$f_inf_vf = (string)file_get_contents('/var/www/html/informar.inc.php');
verifica("o formulário tem a pergunta, com Sim, é outro e Não", strpos($f_inf_vf, 'id="ip-pergunta"') !== false
    && strpos($f_inf_vf, '>Sim, é outro</button>') !== false && strpos($f_inf_vf, '>Não</button>') !== false);
verifica("o script mostra a pergunta e, com o sim, reenvia dizendo que é outro",
    strpos($f_inf_vf, 'if (r && r.pergunta && dados.o_que === "informar") { pergunta(r.mensagem, dados, botao, retorno); return; }') !== false
    && strpos($f_inf_vf, 'dados.outro = true;') !== false);


// ---------------------------------------------------------------------------
echo "\nPagamentos Cestantes: fora de hoje, o aviso com Voltar para hoje, e o saldo de hoje ao lado (14/12/2026)\n";
// ---------------------------------------------------------------------------
// A pedido da coordenação: quem escolhe outro dia em "Saldos do dia" esquece de voltar e acha que o saldo da pessoa está
// errado. Fora de hoje, um aviso com o botão "Voltar para hoje"; com o dia antes de hoje, a coluna "Saldo hoje", com o
// mesmo número que a pessoa vê no Saldo dela (resumo_do_extrato()). O resto segue o dia escolhido.
$pg_hj = (string)file_get_contents('/var/www/html/conta_pagamentos.php');
verifica("Pagamentos: o aviso fora de hoje, com o botão Voltar para hoje", strpos($pg_hj, '$fora_de_hoje = ($dt_ref !== date(\'Y-m-d\'));') !== false
    && strpos($pg_hj, 'Saldos de <?php echo(h($dt_ref_curta)); ?>, não de hoje') !== false && strpos($pg_hj, '>Voltar para hoje</a>') !== false
    && strpos($pg_hj, 'pg-dia-lembrado') === false);
verifica("Pagamentos: a coluna Saldo hoje, só com o dia antes de hoje, no número do Saldo da pessoa",
    strpos($pg_hj, '$mostra_hoje  = ($dt_ref < date(\'Y-m-d\'));') !== false && strpos($pg_hj, '>Saldo hoje</div>') !== false
    && strpos($pg_hj, '$saldo_hoje = $mostra_hoje ? resumo_do_extrato($ext_linha)[\'saldo\'] : null;') !== false
    && strpos($pg_hj, 'pg-saldo-hoje') !== false && strpos($pg_hj, 'id="pg-total-hoje"') !== false);
verifica("Pagamentos: registrar e desfazer devolvem o saldo de hoje, e o script atualiza a coluna e o total",
    substr_count($pg_hj, "'saldo_hoje_txt'") === 2 && strpos($pg_hj, 'f.find(".pg-saldo-hoje")') !== false
    && strpos($pg_hj, '$("#pg-total-hoje")') !== false);


echo "\n";
if ($falhas === 0) { echo "TODOS OS $total TESTES PASSARAM\n"; exit(0); }
echo "$falhas de $total TESTES FALHARAM\n";
exit(1);
