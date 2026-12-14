<?php
// Testes do Balanço da chamada.
// Não roda direto: use scripts/test-balanco.sh.
//
// Os dados de teste são criados dentro de uma transação e desfeitos no final: o banco
// local carrega uma cópia real de produção e não pode ser sujado. O runner confere as
// contagens antes e depois e falha se sobrou qualquer linha — porque um rollback é um
// combinado, não uma garantia, e uma suíte que passa verde deixando lixo no banco é
// pior do que uma que falha.
//
// O Balanço NÃO GRAVA NADA. Estes testes só criam fixture para poder perguntar, e a
// única escrita que existe aqui é a do próprio fixture.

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

require "/var/www/html/common.inc.php";
require "/var/www/html/balanco.inc.php";

mysqli_begin_transaction($conn_link);

// ---------------------------------------------------------------------------
// FIXTURE COMUM. Núcleo, produtor e produto descartáveis, criados dentro da transação.
// Ids de produto na faixa 9000xx para não colidirem com os da cópia de produção.
// ---------------------------------------------------------------------------
$tipo_id = array();
foreach (array('Mensal') as $nome_tipo)
    $tipo_id[$nome_tipo] = valor_escalar("SELECT nuct_id FROM nucleotipos WHERE nuct_nome = '$nome_tipo'");

verifica("os tipos de nucleo estao cadastrados", (bool)$tipo_id['Mensal'],
    json_encode($tipo_id));

$forn_res = insere("INSERT INTO fornecedores (forn_prodt, forn_nome_curto, forn_nome_completo, forn_archive)
    VALUES (1,'fornbal','Fornecedor do balanco',0)");

// compra 8 e venda 10: o Balanço é a PREÇO DE VENDA, que é por onde o cestante é
// cobrado, e os dois preços diferentes é o que faz esse teste significar alguma coisa.
insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900003,1," . (int)$forn_res . ",'Secos do estoque','kg',8.00,10.00,13.00,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
$prod_est_id = 900003;


echo "\nbalanco da chamada: onde o produto entrou e saiu\n";
// ---------------------------------------------------------------------------

// Chamada propria: dois nucleos, um deles com entrega faltando de proposito.
$nuc_cf1 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive, nuc_nuct)
    VALUES ('nucconf1','Conferencia 1',0," . (int)$tipo_id['Mensal'] . ")");
$nuc_cf2 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive, nuc_nuct)
    VALUES ('nucconf2','Conferencia 2',0," . (int)$tipo_id['Mensal'] . ")");

$usr_cf1 = insere("INSERT INTO usuarios (usr_nome_completo,usr_nome_curto,usr_email,usr_senha,usr_archive,usr_nuc)
    VALUES ('Cf um','cf1','cf1@teste.local','x','0'," . (int)$nuc_cf1 . ")");
$usr_cf2 = insere("INSERT INTO usuarios (usr_nome_completo,usr_nome_curto,usr_email,usr_senha,usr_archive,usr_nuc)
    VALUES ('Cf dois','cf2','cf2@teste.local','x','0'," . (int)$nuc_cf2 . ")");

// produto: compra 8, venda 10 — o balanco e a preco de VENDA
//
// cha_prodt = 2 (Secos) e nao 1 (Frescos): so tipo com prodt_mutirao = 1 guarda estoque,
// e metade dos testes daqui para baixo mede justamente o estoque. Com Frescos a
// conferencia devolve estoque zerado de proposito — o produtor entrega direto no nucleo —
// e o teste do 'nao cobrado' passaria a medir outra coisa.
$cha_cf = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (2,'2026-07-18 23:59:59','2026-07-01 00:00:00','2026-07-14 23:59:59',0.00)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade, chaprod_recebido_confirmado)
    VALUES (" . (int)$cha_cf . "," . (int)$prod_est_id . ",1,90)");

// nucleo 1 confirmou 50, os cestantes dele receberam 50 — fecha
executa_sql("INSERT INTO distribuicao (dist_cha, dist_nuc, dist_prod, dist_quantidade, dist_quantidade_recebido)
    VALUES (" . (int)$cha_cf . "," . (int)$nuc_cf1 . "," . (int)$prod_est_id . ",50,50)");
$ped_cf1 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_cf . "," . (int)$usr_cf1 . "," . (int)$nuc_cf1 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_cf1 . "," . (int)$prod_est_id . ",50,50)");

// nucleo 2 confirmou 40, entregou 30 e deixou 1 linha SEM entrega registrada.
//
// A linha faltante e de OUTRO produto, no MESMO pedido: `pedidos` tem UNIQUE
// (ped_usr, ped_cha) — um pedido por cestante por chamada —, entao dois pedidos para a
// mesma pessoa na mesma chamada nao existem. A primeira versao deste fixture tentou, e
// o banco recusou.
$prod_cf2 = insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900004,1," . (int)$forn_res . ",'Segundo produto','kg',8.00,10.00,13.00,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
$prod_cf2_id = 900004;
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_cf . "," . (int)$prod_cf2_id . ",1)");

executa_sql("INSERT INTO distribuicao (dist_cha, dist_nuc, dist_prod, dist_quantidade, dist_quantidade_recebido)
    VALUES (" . (int)$cha_cf . "," . (int)$nuc_cf2 . "," . (int)$prod_est_id . ",40,40)");
$ped_cf2 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_cf . "," . (int)$usr_cf2 . "," . (int)$nuc_cf2 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_cf2 . "," . (int)$prod_est_id . ",30,30)");
// Esta linha e de um produto que o nucleo NUNCA confirmou receber. Ela NAO deve entrar
// no aviso: contribui zero dos dois lados da conta, e contar essas dava a um nucleo com
// diferenca 0,00 um "29 sem entrega registrada" ao lado.
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_cf2 . "," . (int)$prod_cf2_id . ",10,NULL)");

// Ja ESTA outra e o caso que o aviso existe para pegar: outro cestante do mesmo nucleo
// pediu o produto que o nucleo recebeu, e a entrega dele nao foi anotada. E ela que pode
// explicar os 100 de diferenca. Precisa de outro cestante porque `pedidos` tem UNIQUE
// (ped_usr, ped_cha): um pedido por pessoa por chamada.
$usr_cf2b = insere("INSERT INTO usuarios (usr_nome_completo,usr_nome_curto,usr_email,usr_senha,usr_archive,usr_nuc)
    VALUES ('Cf dois b','cf2b','cf2b@teste.local','x','0'," . (int)$nuc_cf2 . ")");
$ped_cf2b = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_cf . "," . (int)$usr_cf2b . "," . (int)$nuc_cf2 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_cf2b . "," . (int)$prod_est_id . ",10,NULL)");

$cf = balanco_da_chamada($cha_cf);

function nuc_da_conf($cf, $nuc) {
    foreach ((array)$cf['nucleos'] as $n) if ($n['nuc_id'] === (int)$nuc) return $n;
    return null;
}

verifica("o balanco e a preco de VENDA, nao de compra",
    is_array($cf) && ($n = nuc_da_conf($cf, $nuc_cf1)) && round($n['recebeu'],2) == 500.00,
    is_array($cf) ? json_encode($cf['nucleos']) : var_export($cf, true));

verifica("nucleo que entregou tudo fecha em zero",
    ($n = nuc_da_conf($cf, $nuc_cf1)) && round($n['diferenca'],2) == 0.00,
    var_export($n, true));

verifica("nucleo que recebeu mais do que distribuiu mostra a diferenca",
    ($n = nuc_da_conf($cf, $nuc_cf2)) && round($n['recebeu'],2) == 400.00
                                      && round($n['distribuiu'],2) == 300.00
                                      && round($n['diferenca'],2) == 100.00,
    var_export($n, true));

// O AVISO que impede de cobrar do nucleo um erro de digitacao: sem ele, os 100 acima
// seriam lidos como perda, quando ha uma linha pedida sem entrega registrada.
//
// UMA, e nao duas: a linha do outro produto tambem esta em branco, mas o nucleo nunca
// confirmou ter recebido aquele produto — ela nao pode explicar diferenca nenhuma. Contar
// as duas era o defeito que fazia um nucleo com diferenca 0,00 aparecer com dezenas de
// avisos ao lado.
verifica("avisa so as linhas que PODEM explicar a diferenca",
    ($n = nuc_da_conf($cf, $nuc_cf2)) && $n['sem_registro'] === 1
 && ($n1 = nuc_da_conf($cf, $nuc_cf1)) && $n1['sem_registro'] === 0,
    var_export($n['sem_registro'], true));

// A DEMANDA CRUA, e o unico numero da tabela que nao depende de alguem conferir
// produto. Fixture: nucleo 1 pediu 50 e levou 50; nucleo 2 pediu 30 + 10 do outro
// produto no mesmo pedido, mais 10 do cf2b. Tudo a preco de venda 10.
verifica("o balanco traz o que os cestantes PEDIRAM, e nao so o que levaram",
    is_array($cf) && ($n = nuc_da_conf($cf, $nuc_cf1)) && round($n['pediu'],2) == 500.00,
    var_export(isset($n) ? $n : null, true));

// "sem nada abatido": o pedido nao encolhe por causa de estoque, nem de produto que
// ficou indisponivel. E o que as pessoas pediram, antes de qualquer conferencia.
verifica("o pedido NAO desconta o produto que ficou indisponivel",
    is_array($cf) && ($n = nuc_da_conf($cf, $nuc_cf2)) && round($n['pediu'],2) == 500.00,
    var_export(isset($n) ? $n : null, true));

verifica("e o total soma o pedido de todos os nucleos",
    is_array($cf) && round($cf['total']['pediu'],2) == 1000.00,
    var_export(is_array($cf) ? $cf['total']['pediu'] : $cf, true));

verifica("o total soma os nucleos",
    round($cf['total']['recebeu'],2) == 900.00 && round($cf['total']['distribuiu'],2) == 800.00
 && round($cf['total']['diferenca'],2) == 100.00 && $cf['total']['sem_registro'] === 1,
    json_encode($cf['total']));

verifica("o abatido de Financas e a distancia entre os nucleos e a confirmacao dela",
    round($cf['confirmado'],2) == 900.00 && round($cf['abatido'],2) == 0.00,
    "confirmado=" . $cf['confirmado'] . " abatido=" . $cf['abatido']);

// B − C, ja descontado o estoque: o que Financas confirmou e ninguem foi cobrado.
verifica("o nao cobrado e o que Financas confirmou sem ninguem ser cobrado",
    round($cf['nao_cobrado'],2) == 100.00,
    var_export($cf['nao_cobrado'], true));

// ESTOQUE entra na conta: sem ele, produto guardado seria lida como perda.
executa_sql("INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes, est_prod_qtde_depois)
    VALUES (" . (int)$cha_cf . "," . (int)$prod_est_id . ",0,10)");
$cf2 = balanco_da_chamada($cha_cf);
verifica("produto que ficou guardado sai do 'nao cobrado'",
    round($cf2['estoque']['depois'],2) == 100.00 && round($cf2['nao_cobrado'],2) == 0.00,
    "estoque=" . json_encode($cf2['estoque']) . " nao_cobrado=" . $cf2['nao_cobrado']);

// O NUMERO VIRA NEGATIVO, e isso nao e defeito: quer dizer que saiu mais produto —
// entregue mais guardado — do que Financas confirmou. Acontece em chamada real de secos.
// A TELA depende deste sinal para trocar o rotulo: com o negativo ela mostra "saiu alem
// do confirmado", porque "confirmado e nao cobrado" com um menos na frente afirma o contrario do que
// aconteceu. Se a funcao parasse de devolver negativo, o rotulo nunca mais apareceria e
// nada reclamaria.
executa_sql("UPDATE estoque SET est_prod_qtde_depois = 30
    WHERE est_cha = " . (int)$cha_cf . " AND est_prod = " . (int)$prod_est_id);
$cf_neg = balanco_da_chamada($cha_cf);
verifica("guardar mais do que Financas confirmou deixa o 'nao cobrado' NEGATIVO",
    is_array($cf_neg) && round($cf_neg['nao_cobrado'],2) == -200.00,
    "estoque=" . json_encode(is_array($cf_neg) ? $cf_neg['estoque'] : null)
    . " nao_cobrado=" . (is_array($cf_neg) ? $cf_neg['nao_cobrado'] : '?'));

// volta ao estado que os testes seguintes pressupoem
executa_sql("UPDATE estoque SET est_prod_qtde_depois = 10
    WHERE est_cha = " . (int)$cha_cf . " AND est_prod = " . (int)$prod_est_id);

// Nucleo que entregou SEM ter confirmado recebimento tambem tem de aparecer: e
// justamente o caso em que a conta nao fecha, e some-lo esconderia o problema.
$nuc_cf3 = insere("INSERT INTO nucleos (nuc_nome_curto, nuc_nome_completo, nuc_archive, nuc_nuct)
    VALUES ('nucconf3','Conferencia 3',0," . (int)$tipo_id['Mensal'] . ")");
$usr_cf3 = insere("INSERT INTO usuarios (usr_nome_completo,usr_nome_curto,usr_email,usr_senha,usr_archive,usr_nuc)
    VALUES ('Cf tres','cf3','cf3@teste.local','x','0'," . (int)$nuc_cf3 . ")");
$ped_cf4 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_cf . "," . (int)$usr_cf3 . "," . (int)$nuc_cf3 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_cf4 . "," . (int)$prod_est_id . ",5,5)");

$cf3 = balanco_da_chamada($cha_cf);
verifica("nucleo que entregou sem confirmar recebimento aparece, com diferenca negativa",
    ($n = nuc_da_conf($cf3, $nuc_cf3)) && round($n['recebeu'],2) == 0.00
                                       && round($n['distribuiu'],2) == 50.00
                                       && round($n['diferenca'],2) == -50.00,
    var_export($n, true));

// A ORDEM E A MESMA DA CAIXA DE SELECAO de nucleo — ORDER BY nuc_nome_curto, que e o que
// vinte telas deste sistema usam. Ordenava por diferenca, e quem confere volta a esta
// tabela chamada apos chamada procurando o SEU nucleo: ele mudava de lugar a cada vez.
$nomes_ordem = array_map(function ($n) { return $n['nome']; }, $cf3['nucleos']);
$esperado_ordem = $nomes_ordem;
usort($esperado_ordem, 'compara_nome_de_nucleo');

verifica("a lista vem em ordem alfabetica, como a caixa de selecao",
    $nomes_ordem === $esperado_ordem,
    json_encode($nomes_ordem) . " esperado " . json_encode($esperado_ordem));

// O comparador tem de casar com latin1_swedish_ci, a collation da base: la o u com acento
// vale u, e nao um caractere depois do z. Em ordem de BYTE "Grajau" acentuado cairia
// depois de "Santa", porque o acento chega em utf8 (common.inc.php:76) como 0xC3.
verifica("acento ordena como a letra sem acento, e nao depois do z",
    compara_nome_de_nucleo('Grajaú', 'Santa') < 0
 && compara_nome_de_nucleo('Niterói', 'Nova Iguaçu') < 0
 && compara_nome_de_nucleo('Ubá', 'Ubz') < 0,
    "Grajau/Santa=" . compara_nome_de_nucleo('Grajaú', 'Santa')
    . " Niteroi/Nova=" . compara_nome_de_nucleo('Niterói', 'Nova Iguaçu')
    . " Uba/Ubz=" . compara_nome_de_nucleo('Ubá', 'Ubz'));

// O que importa nao e devolver 0 para 'urca' e 'Urca' — e o nome cair no MESMO LUGAR da
// lista, seja como for digitado. A assercao e sobre o lugar, e nao sobre o zero: exigir
// zero brigaria com o desempate de que a estabilidade depende.
verifica("maiuscula e minuscula nao mudam onde o nome cai na lista",
    compara_nome_de_nucleo('urca', 'Santa')  > 0
 && compara_nome_de_nucleo('URCA', 'Santa')  > 0
 && compara_nome_de_nucleo('urca', 'Vargem') < 0
 && compara_nome_de_nucleo('URCA', 'Vargem') < 0,
    "urca/Santa=" . compara_nome_de_nucleo('urca', 'Santa')
    . " URCA/Vargem=" . compara_nome_de_nucleo('URCA', 'Vargem'));

// Empate depois de tirar o acento nao pode virar 0: uasort com 0 deixa a ordem por conta
// do algoritmo, e ela mudaria de uma chamada para outra na mesma tela.
verifica("nomes que so diferem no acento tem ordem estavel, e nao empate",
    compara_nome_de_nucleo('Sao', 'São') !== 0
 && (compara_nome_de_nucleo('Sao', 'São') < 0) !== (compara_nome_de_nucleo('São', 'Sao') < 0),
    "Sao/Sao_til=" . compara_nome_de_nucleo('Sao', 'São')
    . " invertido=" . compara_nome_de_nucleo('São', 'Sao'));

// O caso que a Rede explicou: repasse entre cestantes. O nucleo recebeu 50, um cestante
// levou 60 e outro nao levou nada — a conta do nucleo FECHA, e ainda assim ha linha em
// branco. Nao e erro, e o aviso nao pode acusar como se fosse.
executa_sql("UPDATE pedidoprodutos SET pedprod_entregue = 60
    WHERE pedprod_ped = " . (int)$ped_cf1 . " AND pedprod_prod = " . (int)$prod_est_id);
$usr_cf1b = insere("INSERT INTO usuarios (usr_nome_completo,usr_nome_curto,usr_email,usr_senha,usr_archive,usr_nuc)
    VALUES ('Cf um b','cf1b','cf1b@teste.local','x','0'," . (int)$nuc_cf1 . ")");
$ped_cf1b = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_cf . "," . (int)$usr_cf1b . "," . (int)$nuc_cf1 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_cf1b . "," . (int)$prod_est_id . ",10,NULL)");
executa_sql("UPDATE distribuicao SET dist_quantidade_recebido = 60
    WHERE dist_cha = " . (int)$cha_cf . " AND dist_nuc = " . (int)$nuc_cf1
        . " AND dist_prod = " . (int)$prod_est_id);

$cf_rep = balanco_da_chamada($cha_cf);
verifica("conta que FECHA e mesmo assim tem linha em branco: repasse entre cestantes",
    ($n = nuc_da_conf($cf_rep, $nuc_cf1)) && abs($n['diferenca']) < 0.005
                                          && $n['sem_registro'] === 1,
    var_export($n, true));

// A − B: o julgamento de Financas. Nucleos confirmaram 900, Financas confirmou 900 tambem
// (90 unidades x 10) — nada abatido.

// ---- o DETALHE, produto a produto ----
//
// Existe porque o numero sozinho manda procurar no lugar errado. Visto numa chamada de
// secos: meia duzia de linhas sem entrega registrada ao lado de uma diferenca pequena. So
// UMA delas era a diferenca — um produto que chegou quebrado — e as outras eram produto
// inteiramente distribuido com a linha de alguem em branco.
executa_sql("UPDATE distribuicao SET dist_just_dif_entrega = 'chegou quebrado'
    WHERE dist_cha = " . (int)$cha_cf . " AND dist_nuc = " . (int)$nuc_cf2
        . " AND dist_prod = " . (int)$prod_est_id);

// O contrapeso do aviso de linhas em branco: uma coisa e o nucleo dever explicacao,
// outra e ele ja ter explicado. Sem este numero as duas apareciam iguais na tela.
$cf_just = balanco_da_chamada($cha_cf);
verifica("o balanco conta as divergencias que o nucleo ja explicou por escrito",
    is_array($cf_just) && ($n = nuc_da_conf($cf_just, $nuc_cf2)) && $n['justificativas'] === 1,
    json_encode(is_array($cf_just) ? $cf_just['nucleos'] : $cf_just));

verifica("nucleo que nao escreveu nenhuma justificativa conta zero",
    is_array($cf_just) && ($n = nuc_da_conf($cf_just, $nuc_cf1)) && $n['justificativas'] === 0,
    json_encode(is_array($cf_just) ? $cf_just['nucleos'] : $cf_just));

verifica("e o total soma as justificativas dos nucleos",
    is_array($cf_just) && $cf_just['total']['justificativas'] === 1,
    json_encode(is_array($cf_just) ? $cf_just['total'] : $cf_just));

// Justificativa em BRANCO nao conta: a coluna existe na linha desde que alguem salvou
// qualquer coisa nela, e string vazia diria que houve explicacao onde nao houve.
executa_sql("UPDATE distribuicao SET dist_just_dif_entrega = '   '
    WHERE dist_cha = " . (int)$cha_cf . " AND dist_nuc = " . (int)$nuc_cf1);
$cf_vazia = balanco_da_chamada($cha_cf);
verifica("justificativa so com espacos nao conta como explicada",
    is_array($cf_vazia) && ($n = nuc_da_conf($cf_vazia, $nuc_cf1)) && $n['justificativas'] === 0,
    json_encode(is_array($cf_vazia) ? $cf_vazia['nucleos'] : $cf_vazia));

$det = detalhe_do_nucleo_na_chamada($cha_cf, $nuc_cf2);

verifica("o detalhe traz o produto que diverge, com a justificativa ja escrita",
    is_array($det) && count($det) >= 1
    && $det[0]['nome'] === 'Secos do estoque'
    && round($det[0]['diferenca'], 2) == 100.00
    && $det[0]['justificativa'] === 'chegou quebrado',
    is_array($det) ? json_encode($det) : var_export($det, true));

// O QUE O NUCLEO PEDIU de cada produto, em unidades, ao lado do que confirmou receber e
// do que entregou. Soma TODA linha de cestante, inclusive a que ficou em branco: cf2b
// pediu 10 e ninguem anotou a entrega, mas o pedido existiu. Sem essa linha a coluna
// diria que o nucleo pediu 30, e os 40 confirmados pareceriam sobra.
verifica("o detalhe soma o que os cestantes pediram do produto, inclusive quem ficou em branco",
    is_array($det) && isset($det[0]['pediu']) && round($det[0]['pediu'], 2) == 40.00,
    json_encode(is_array($det) ? $det[0] : $det));

// A DIFERENCA EM UNIDADES, e a em R$ continua a mesma. 40 confirmados menos 30 entregues
// sao 10 unidades; a R$ 10 cada, os mesmos R$ 100 de antes. As duas tem de fechar entre
// si pelo preco: se nao fecharem, uma das contas esta errada.
verifica("e a diferenca em unidades, que fecha com a diferenca em R$ pelo preco",
    is_array($det) && isset($det[0]['diferenca_qtd'])
    && round($det[0]['diferenca_qtd'], 2) == 10.00
    && round($det[0]['diferenca'], 2) == 100.00
    && abs($det[0]['diferenca_qtd'] * $det[0]['preco'] - $det[0]['diferenca']) < 0.005,
    json_encode(is_array($det) ? $det[0] : $det));

// Os nomes sao o que torna a linha investigavel: "4 em branco" manda abrir outra tela.
verifica("e NOMEIA quem ficou em branco, com o que cada um pediu",
    is_array($det) && count($det[0]['em_branco']) === 1
    && $det[0]['em_branco'][0]['nome'] === 'cf2b'
    && round($det[0]['em_branco'][0]['pediu'], 2) == 10.00,
    json_encode($det[0]['em_branco']));

// Os REGISTROS que deram origem a nota. A justificativa sozinha e palavra sem lastro:
// "chegou quebrado, R$ 100,00" nao diz de quem era, quem pediu, quem levou. Sem isso,
// conferir obriga a abrir outra tela.
verifica("o detalhe traz TODA linha de cestante do produto, e nao so as em branco",
    is_array($det) && count($det[0]['cestantes']) === 2,
    json_encode($det[0]['cestantes']));

// null e 0 sao coisas diferentes na base — 6,6 milhoes de linhas NULL contra 41 mil
// zeros —, e a distincao e justamente o que o aviso "em branco" conta. Achatar as duas
// em 0,00 apagaria a diferenca entre "ninguem anotou" e "anotaram que nao levou".
verifica("e distingue quem nao teve entrega ANOTADA de quem levou zero",
    is_array($det)
    && $det[0]['cestantes'][0]['nome'] === 'cf2'
    && round($det[0]['cestantes'][0]['entregue'], 2) == 30.00
    && $det[0]['cestantes'][1]['nome'] === 'cf2b'
    && $det[0]['cestantes'][1]['entregue'] === null
    && round($det[0]['cestantes'][1]['pediu'], 2) == 10.00,
    json_encode($det[0]['cestantes']));

// A linha que existe SO pela justificativa. entrega_divergencia_justificativa.php:65
// cria assim quando ainda nao havia linha: grava o texto e deixa dist_quantidade_recebido
// NULL. Ha dezenas dessas na base, com texto explicando que o produto foi para outro
// nucleo — a justificativa existe JUSTAMENTE porque nao houve recebimento.
//
// Sem esta linha no detalhe, o aviso "1 justificada" da tabela de cima contava uma
// explicacao que o clique nao mostrava: o mesmo defeito do aviso de linhas em branco,
// um nivel abaixo.
executa_sql("INSERT INTO distribuicao (dist_cha, dist_nuc, dist_prod, dist_just_dif_entrega)
    VALUES (" . (int)$cha_cf . "," . (int)$nuc_cf2 . "," . (int)$prod_cf2_id
        . ",'fracao da saca que foi para outro nucleo')");

$det_just = detalhe_do_nucleo_na_chamada($cha_cf, $nuc_cf2);
$so_just = null;
foreach ((array)$det_just as $x) if ($x['nome'] === 'Segundo produto') $so_just = $x;

verifica("linha que existe so pela justificativa aparece no detalhe",
    $so_just !== null && $so_just['justificativa'] === 'fracao da saca que foi para outro nucleo',
    json_encode(array_map(function ($x) { return $x['nome']; }, (array)$det_just)));

// null e 0 de novo: o nucleo nao confirmou recebimento NENHUM, e 0,00 diria que
// confirmou zero. O que a tela nao pode e quebrar com o NULL.
verifica("e o recebido dela vem zerado, sem quebrar no NULL",
    $so_just !== null && round($so_just['recebeu'], 2) == 0.00,
    var_export($so_just, true));

// E o aviso de cima passa a bater com o que o clique mostra.
$cf_bate = balanco_da_chamada($cha_cf);
verifica("o numero de justificativas do aviso bate com o que o detalhe mostra",
    is_array($cf_bate) && ($n = nuc_da_conf($cf_bate, $nuc_cf2))
    && $n['justificativas'] === count(array_filter((array)$det_just,
           function ($x) { return $x['justificativa'] !== ''; })),
    "aviso=" . (isset($n) ? $n['justificativas'] : '?')
    . " detalhe=" . count(array_filter((array)$det_just, function ($x) { return $x['justificativa'] !== ''; })));

executa_sql("DELETE FROM distribuicao WHERE dist_cha = " . (int)$cha_cf
    . " AND dist_nuc = " . (int)$nuc_cf2 . " AND dist_prod = " . (int)$prod_cf2_id);

// ---- as linhas em branco explicam a diferenca deste nucleo? ----
//
// A pergunta e POR PRODUTO. O nucleo 2 do fixture tem diferenca E uma linha em branco no
// MESMO produto, entao ali o branco pode mesmo ser a explicacao: a tela manda abrir.
verifica("branco no produto que diverge PODE explicar, e a tela manda abrir",
    brancos_explicam_diferenca($det) === true,
    json_encode(array_map(function ($x) {
        return array($x['nome'], $x['diferenca'], count($x['em_branco'])); }, (array)$det)));

// O caso que motivou a mudanca: ha diferenca, mas TODA linha em branco esta em produto
// que fechou certo. A diferenca vem de outro produto — em geral um que ja tem
// justificativa —, e mandar procurar nas linhas em branco manda procurar onde nao ha
// nada. Visto na base: acontece em nucleo real, e a tela dizia "abra os detalhes para
// ver quais" mesmo assim.
$so_fechados = array(
    array('nome' => 'diverge sem branco', 'diferenca' => 12.00, 'em_branco' => array()),
    array('nome' => 'branco que fecha',   'diferenca' =>  0.00, 'em_branco' => array(array('nome' => 'alguem', 'pediu' => 1))),
);
verifica("branco so em produto que fechou NAO explica diferenca nenhuma",
    brancos_explicam_diferenca($so_fechados) === false);

// Centavos nao contam como diferenca, pela mesma tolerancia do resto do modulo.
verifica("diferenca menor que meio centavo nao faz o branco explicar nada",
    brancos_explicam_diferenca(array(
        array('nome' => 'x', 'diferenca' => 0.004, 'em_branco' => array(array('nome' => 'a', 'pediu' => 1)))
    )) === false);

// Lista vazia e "nao ha branco que explique" — mesma resposta, sem quebrar.
verifica("lista vazia devolve false, e nao erro",
    brancos_explicam_diferenca(array()) === false
 && brancos_explicam_diferenca(null) === false);

// Produto que o nucleo NAO recebeu nao entra: nao ha o que explicar nele.
verifica("produto que o nucleo nao recebeu fica de fora do detalhe",
    is_array($det) && count(array_filter($det, function ($x) { return $x['nome'] === 'Segundo produto'; })) === 0,
    json_encode(array_map(function ($x) { return $x['nome']; }, (array)$det)));

// Nucleo sem nada a explicar devolve lista vazia, e nao null.
verifica("nucleo sem divergencia e sem linha em branco devolve lista vazia",
    is_array($d0 = detalhe_do_nucleo_na_chamada($cha_cf, $nuc_cf3)) && count($d0) === 0,
    var_export($d0, true));

executa_sql("CREATE TEMPORARY TABLE distribuicao (
    dist_cha mediumint(6) unsigned NOT NULL, dist_nuc mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_d = (executa_sql("SELECT dist_just_dif_entrega FROM distribuicao") === false);
$d_sem_bd = detalhe_do_nucleo_na_chamada($cha_cf, $nuc_cf2);
executa_sql("DROP TEMPORARY TABLE distribuicao");

verifica("a sombra faz o servidor recusar o detalhe", $sombra_d);
verifica("detalhe de consulta recusada e null, e nao 'nada a explicar'",
    $d_sem_bd === null, var_export($d_sem_bd, true));

// ---- chamada que NAO passa pelo mutirao ----
//
// Frescos e afins: o produtor entrega direto no nucleo. Nao ha contagem central, remessa
// a caminho nem estoque guardado entre chamadas — medido na base, chamada com
// prodt_mutirao = 0 nao tem UMA linha de estoque. A tela le esta flag para nao mostrar
// linha, coluna nem explicacao de etapa que nunca aconteceu.
verifica("chamada de tipo com mutirao se declara como tal",
    is_array($cf) && $cf['tem_mutirao'] === true,
    var_export(is_array($cf) ? $cf['tem_mutirao'] : $cf, true));

$cha_sm = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-07-25 23:59:59','2026-07-01 00:00:00','2026-07-21 23:59:59',0.00)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade, chaprod_recebido_confirmado)
    VALUES (" . (int)$cha_sm . "," . (int)$prod_est_id . ",1,20)");
executa_sql("INSERT INTO distribuicao (dist_cha, dist_nuc, dist_prod, dist_quantidade, dist_quantidade_recebido)
    VALUES (" . (int)$cha_sm . "," . (int)$nuc_cf1 . "," . (int)$prod_est_id . ",20,20)");
// linha de estoque PLANTADA de proposito: em producao ela nunca existe para este tipo, e
// o teste prova que a conferencia nem pergunta — nao que o banco esteja vazio por sorte.
executa_sql("INSERT INTO estoque (est_cha, est_prod, est_prod_qtde_antes, est_prod_qtde_depois)
    VALUES (" . (int)$cha_sm . "," . (int)$prod_est_id . ",7,9)");

$cf_sm = balanco_da_chamada($cha_sm);

verifica("chamada de tipo SEM mutirao se declara como tal",
    is_array($cf_sm) && $cf_sm['tem_mutirao'] === false,
    var_export(is_array($cf_sm) ? $cf_sm['tem_mutirao'] : $cf_sm, true));

verifica("e o estoque dela vem zerado, mesmo havendo linha de estoque gravada",
    is_array($cf_sm) && round($cf_sm['estoque']['antes'],2) == 0.00
                     && round($cf_sm['estoque']['depois'],2) == 0.00,
    json_encode(is_array($cf_sm) ? $cf_sm['estoque'] : $cf_sm));

// O 'nao cobrado' dela e so B − C: sem estoque nos dois extremos, nao ha o que descontar.
verifica("o nao cobrado dela e a distancia entre Financas e o cestante, sem estoque",
    is_array($cf_sm) && round($cf_sm['nao_cobrado'],2) == 200.00,
    var_export(is_array($cf_sm) ? $cf_sm['nao_cobrado'] : $cf_sm, true));

// ---- para onde vai o que Financas confirmou ----
//
// O confirmado por Financas e a preco de VENDA, como o resto do Balanco: e o que devia
// virar cobranca. Mas nem tudo dele vai para o produtor. O produtor recebe a preco de
// COMPRA — a mesma conta de A Pagar Produtores —, e a diferenca fica com a Rede. Numa
// chamada comum a Rede repassa a custo e quase nada fica; na Associacao o produto tem
// compra 0, nada vai para produtor nenhum, e o valor inteiro e da Rede.
//
// Aqui: 90 confirmados, venda 10 e compra 8 — 900 a preco de venda, 720 ao produtor, 180
// com a Rede.
verifica("o confirmado se divide entre o produtor, a preco de compra, e a Rede",
    is_array($cf) && isset($cf['ao_produtor'], $cf['com_a_rede'])
    && round($cf['ao_produtor'], 2) == 720.00 && round($cf['com_a_rede'], 2) == 180.00
    && abs($cf['ao_produtor'] + $cf['com_a_rede'] - $cf['confirmado']) < 0.005,
    json_encode(is_array($cf) ? array_intersect_key($cf, array_flip(array('confirmado', 'ao_produtor', 'com_a_rede'))) : $cf));

// ---- a chamada de Associacao ----
//
// A anuidade entra no sistema como produto de uma chamada de tipo Associacao, com
// compra 0 e venda igual ao valor da associacao: a Rede nao deve nada a produtor nenhum,
// e fica com o valor inteiro. O tipo vem pelo NOME, como o modulo financeiro o
// reconhece — o id muda de base para base.
$prodt_assoc = valor_escalar("SELECT prodt_id FROM produtotipos WHERE prodt_nome LIKE 'Associa%' ORDER BY prodt_id LIMIT 1");
verifica("o tipo de chamada Associacao esta cadastrado", (bool)$prodt_assoc, var_export($prodt_assoc, true));

$cha_as = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (" . (int)$prodt_assoc . ",'2026-08-01 23:59:59','2026-07-20 00:00:00','2026-07-28 23:59:59',0.00)");
insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900010," . (int)$prodt_assoc . "," . (int)$forn_res . ",'Anuidade','un',0.00,50.00,50.00,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
// outra anuidade, que ficou INDISPONIVEL depois de pedida: o Pedido da tela de Entregas
// nao a conta, e o do Balanco conta — sao perguntas diferentes (abaixo)
insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900011," . (int)$prodt_assoc . "," . (int)$forn_res . ",'Anuidade indisponivel','un',0.00,30.00,30.00,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade, chaprod_recebido_confirmado)
    VALUES (" . (int)$cha_as . ",900010,1,3)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_as . ",900011,'0')");

// nucleo 1 pediu 2 anuidades (e 1 da indisponivel) e confirmou receber 3 — o terceiro
// cestante entrou na entrega sem ter pedido, que e o comum na Associacao
$ped_as1 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_as . "," . (int)$usr_cf1 . "," . (int)$nuc_cf1 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_as1 . ",900010,2,3)");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_as1 . ",900011,1,NULL)");
executa_sql("INSERT INTO distribuicao (dist_cha, dist_nuc, dist_prod, dist_quantidade, dist_quantidade_recebido)
    VALUES (" . (int)$cha_as . "," . (int)$nuc_cf1 . ",900010,NULL,3)");
// nucleo 2 pediu e ainda NAO registrou o que recebeu
$ped_as2 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_as . "," . (int)$usr_cf2 . "," . (int)$nuc_cf2 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_as2 . ",900010,1,NULL)");

$cf_as = balanco_da_chamada($cha_as);

verifica("na Associacao nada vai para o produtor, e o confirmado inteiro fica com a Rede",
    is_array($cf_as) && isset($cf_as['ao_produtor'], $cf_as['com_a_rede'])
    && round($cf_as['confirmado'], 2) == 150.00
    && round($cf_as['ao_produtor'], 2) == 0.00 && round($cf_as['com_a_rede'], 2) == 150.00,
    json_encode(is_array($cf_as) ? array_intersect_key($cf_as, array_flip(array('confirmado', 'ao_produtor', 'com_a_rede'))) : $cf_as));

// ---- o Recebido pelo Nucleo, a tela de Entregas ----
//
// A PRECO DE VENDA, como o Balanco e o Entregue aos Cestantes. Ela usava o preco de
// compra, e na Associacao — compra 0 — mostrava tudo zerado.
//
// E o aviso de "nucleo ainda nao registrou" olha a QUANTIDADE recebida, nao o valor.
// Ele era "valor recebido > 0" a preco de compra, e na Associacao todo nucleo parecia
// pendente para sempre, mesmo depois de registrar.
function nuc_da_lista($lista, $nuc) {
    foreach ((array)$lista as $n) if ($n['nuc_id'] === (int)$nuc) return $n;
    return null;
}

$rn_as = function_exists('recebido_pelos_nucleos') ? recebido_pelos_nucleos($cha_as) : null;
$rn_as1 = nuc_da_lista($rn_as, $nuc_cf1);
$rn_as2 = nuc_da_lista($rn_as, $nuc_cf2);

verifica("o recebido pelo nucleo e a preco de venda: a Associacao deixa de sair zerada",
    is_array($rn_as1) && round($rn_as1['recebido'], 2) == 150.00,
    json_encode($rn_as1));

verifica("nucleo que registrou o recebimento nao aparece como pendente, mesmo com compra 0",
    is_array($rn_as1) && $rn_as1['registrou'] === true,
    json_encode($rn_as1));

verifica("nucleo que ainda nao registrou nada aparece como pendente",
    is_array($rn_as2) && $rn_as2['registrou'] === false,
    json_encode($rn_as2));

// O Pedido desta tela e o que o nucleo DEVIA RECEBER: sem o que ficou indisponivel. O do
// Balanco e a DEMANDA: tudo que se pediu. Os dois sao de proposito, e o cabecalho da tela
// diz qual e qual.
verifica("o pedido da tela de Entregas nao conta o que ficou indisponivel",
    is_array($rn_as1) && round($rn_as1['pedido'], 2) == 100.00,
    json_encode($rn_as1));
$bal_as1 = is_array($cf_as) ? nuc_da_conf($cf_as, $nuc_cf1) : null;
verifica("e o do Balanco conta, porque la a pergunta e a demanda",
    is_array($bal_as1) && round($bal_as1['pediu'], 2) == 130.00,
    json_encode($bal_as1));

// Distribuido e recebido sao os MESMOS numeros do Balanco, nucleo a nucleo — quem compara
// as duas abas tem de encontrar a mesma coisa.
//
// O Balanco e recalculado AQUI, e nao reaproveitado do $cf do comeco: o fixture mexeu na
// distribuicao desta chamada depois dele, e comparar com a foto velha acusava diferenca
// que o banco nao tem.
$rn_cf    = function_exists('recebido_pelos_nucleos') ? recebido_pelos_nucleos($cha_cf) : null;
$cf_agora = balanco_da_chamada($cha_cf);
$batem = is_array($rn_cf) && count($rn_cf) > 0 && is_array($cf_agora);
$pares = array();
foreach ((array)$rn_cf as $n) {
    $b = nuc_da_conf($cf_agora, $n['nuc_id']);
    $pares[] = $n['nome'] . ': entregas ' . $n['distribuido'] . '/' . $n['recebido']
             . ' balanco ' . ($b ? $b['enviou'] . '/' . $b['recebeu'] : 'ausente');
    if (!$b || abs($n['distribuido'] - $b['enviou']) > 0.005 || abs($n['recebido'] - $b['recebeu']) > 0.005)
        $batem = false;
}
verifica("distribuido e recebido batem com o Balanco, nucleo a nucleo",
    $batem, implode(' | ', $pares));

// ---- a receita que a Rede cobra ALEM do preco de venda ----
//
// Referencia, fora da conta do nao cobrado. O associado paga a taxa da chamada sobre o
// que recebeu; quem nao e associado paga o preco com margem, e nao a taxa. As duas coisas
// sao o que se cobra por fora do preco de venda — e a conta do Balanco inteira e a preco
// de venda, entao nenhum real aparece nos dois lugares.
//
// Chamada com taxa de 5%: o associado recebe 20 a 10 — 200, taxa 10,00. Quem nao e
// associado recebe 5 com margem 13 — paga 3 acima da venda em cada, 15,00. E um produto
// que ficou INDISPONIVEL e mesmo assim foi entregue ao associado nao entra: o debito do
// cestante tambem nao o cobra.
$cha_tx = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-08-08 23:59:59','2026-07-28 00:00:00','2026-08-04 23:59:59',0.05)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_tx . "," . (int)$prod_est_id . ",1)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_tx . "," . (int)$prod_cf2_id . ",'0')");
$ped_tx1 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_tx . "," . (int)$usr_cf1 . "," . (int)$nuc_cf1 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_tx1 . "," . (int)$prod_est_id . ",20,20)");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_tx1 . "," . (int)$prod_cf2_id . ",10,10)");
$ped_tx2 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_tx . "," . (int)$usr_cf2 . "," . (int)$nuc_cf2 . ",1,'0')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_tx2 . "," . (int)$prod_est_id . ",5,5)");

$cf_tx  = balanco_da_chamada($cha_tx);
$rec_tx = (is_array($cf_tx) && isset($cf_tx['receita'])) ? $cf_tx['receita'] : null;

verifica("a taxa da chamada incide sobre o entregue a associados, sem o indisponivel",
    is_array($rec_tx) && round($rec_tx['taxa_percentual'], 4) == 0.05 && round($rec_tx['taxa'], 2) == 10.00,
    json_encode($rec_tx));
verifica("quem nao e associado paga a margem acima do preco de venda, e nao a taxa",
    is_array($rec_tx) && round($rec_tx['nao_associados'], 2) == 15.00,
    json_encode($rec_tx));
verifica("e o cobrado alem do preco de venda soma as duas",
    is_array($rec_tx) && round($rec_tx['alem_da_venda'], 2) == 25.00,
    json_encode($rec_tx));

// TAXA DO NÚCLEO: o acréscimo de cada núcleo, separado da taxa da Rede. Dois associados em
// núcleos com +2% e +3%: 20 a 10 (200) e 7 a 10 (70). A Rede fica com a conta de hoje
// (10,00 + 3,50); os núcleos, com o que a taxa inteira passa dela (14,00 − 10,00 e
// 5,60 − 3,50).
$cha_txn = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual, cha_aplica_taxa_nucleo)
    VALUES (1,'2026-08-08 23:59:59','2026-07-28 00:00:00','2026-08-04 23:59:59',0.05,1)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_txn . "," . (int)$prod_est_id . ",1)");
executa_sql("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES (" . (int)$nuc_cf1 . ", 0.02, '2026-07-01 00:00:00', 1, NOW())");
executa_sql("INSERT INTO nucleotaxas (nuctx_nuc, nuctx_percentual, nuctx_vigencia, nuctx_usr, nuctx_dt_registro)
    VALUES (" . (int)$nuc_cf2 . ", 0.03, '2026-07-01 00:00:00', 1, NOW())");
$ped_txn1 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_txn . "," . (int)$usr_cf1 . "," . (int)$nuc_cf1 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_txn1 . "," . (int)$prod_est_id . ",20,20)");
$ped_txn2 = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_txn . "," . (int)$usr_cf2 . "," . (int)$nuc_cf2 . ",1,'1')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$ped_txn2 . "," . (int)$prod_est_id . ",7,7)");

$rec_txn = balanco_da_chamada($cha_txn);
$rec_txn = (is_array($rec_txn) && isset($rec_txn['receita'])) ? $rec_txn['receita'] : null;
verifica("a taxa da Rede segue a conta de hoje, com acrescimo ou sem",
    is_array($rec_txn) && round($rec_txn['taxa'], 2) == 13.50, json_encode($rec_txn));
verifica("a taxa dos nucleos e o que a taxa inteira passa da da Rede, pedido a pedido",
    is_array($rec_txn) && isset($rec_txn['taxa_nucleos']) && round($rec_txn['taxa_nucleos'], 2) == 6.10,
    json_encode($rec_txn));
verifica("o cobrado alem da venda soma a taxa dos nucleos",
    is_array($rec_txn) && round($rec_txn['alem_da_venda'], 2) == 19.60, json_encode($rec_txn));

executa_sql("UPDATE chamadas SET cha_aplica_taxa_nucleo = 0 WHERE cha_id = " . (int)$cha_txn);
$rec_txn0 = balanco_da_chamada($cha_txn);
$rec_txn0 = (is_array($rec_txn0) && isset($rec_txn0['receita'])) ? $rec_txn0['receita'] : null;
verifica("chamada que nao aplica: sem taxa dos nucleos, e a da Rede igual",
    is_array($rec_txn0) && isset($rec_txn0['taxa_nucleos']) && $rec_txn0['taxa_nucleos'] === 0.0
    && round($rec_txn0['taxa'], 2) == 13.50,
    json_encode($rec_txn0));

// A RECEITA NAO ENTRA NA CONTA. A mesma chamada sem taxa tem de devolver o mesmo
// confirmado e o mesmo nao cobrado: se a taxa um dia vazar para a conta, e aqui que
// aparece.
executa_sql("UPDATE chamadas SET cha_taxa_percentual = 0.00 WHERE cha_id = " . (int)$cha_tx);
$cf_tx0 = balanco_da_chamada($cha_tx);
verifica("mudar a taxa da chamada nao mexe no confirmado nem no nao cobrado",
    is_array($cf_tx) && is_array($cf_tx0) && isset($cf_tx0['receita'])
    && abs($cf_tx['confirmado'] - $cf_tx0['confirmado']) < 0.005
    && abs($cf_tx['nao_cobrado'] - $cf_tx0['nao_cobrado']) < 0.005
    && round($cf_tx0['receita']['taxa'], 2) == 0.00,
    json_encode(array(is_array($cf_tx) ? $cf_tx['nao_cobrado'] : null, is_array($cf_tx0) ? $cf_tx0['nao_cobrado'] : null)));

// ARREDONDADA POR PEDIDO, como o debito do cestante: dois associados que recebem 0,10
// cada um pagam 0,01 de taxa cada (0,005 arredondado), e a Rede recebe 0,02 — e nao
// 0,01, que seria arredondar a soma. O Balanco tem de dizer o que os cestantes de fato
// pagam.
//
// E quem nao e associado pode pagar ABAIXO da venda — acontece na Associacao. A funcao
// devolve o numero com sinal, e a tela troca a palavra.
$cha_rd = insere("INSERT INTO chamadas (cha_prodt, cha_dt_entrega, cha_dt_min, cha_dt_max, cha_taxa_percentual)
    VALUES (1,'2026-08-15 23:59:59','2026-08-04 00:00:00','2026-08-11 23:59:59',0.05)");
insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900012,1," . (int)$forn_res . ",'Dez centavos','un',0.10,0.10,0.10,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
insere("INSERT INTO produtos (prod_id, prod_prodt, prod_forn, prod_nome, prod_unidade,
    prod_valor_compra, prod_valor_venda, prod_valor_venda_margem, prod_ini_validade, prod_fim_validade,
    prod_multiplo_venda, prod_retornavel)
    VALUES (900013,1," . (int)$forn_res . ",'Mais barato sem associacao','un',0.00,50.00,40.00,
    '2020-01-01 00:00:00','2030-01-01 00:00:00',1,0)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_rd . ",900012,1)");
executa_sql("INSERT INTO chamadaprodutos (chaprod_cha, chaprod_prod, chaprod_disponibilidade)
    VALUES (" . (int)$cha_rd . ",900013,1)");
foreach (array($usr_cf1, $usr_cf2b) as $u) {
    $p = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
        VALUES (" . (int)$cha_rd . "," . (int)$u . "," . (int)$nuc_cf1 . ",1,'1')");
    executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
        VALUES (" . (int)$p . ",900012,1,1)");
}
$p = insere("INSERT INTO pedidos (ped_cha, ped_usr, ped_nuc, ped_fechado, ped_usr_associado)
    VALUES (" . (int)$cha_rd . "," . (int)$usr_cf2 . "," . (int)$nuc_cf2 . ",1,'0')");
executa_sql("INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
    VALUES (" . (int)$p . ",900013,1,1)");

$cf_rd  = balanco_da_chamada($cha_rd);
$rec_rd = (is_array($cf_rd) && isset($cf_rd['receita'])) ? $cf_rd['receita'] : null;
verifica("a taxa e arredondada por pedido, como o debito do cestante",
    is_array($rec_rd) && round($rec_rd['taxa'], 2) == 0.02,
    json_encode($rec_rd));
verifica("quem nao e associado e paga abaixo da venda sai negativo, para a tela trocar a palavra",
    is_array($rec_rd) && round($rec_rd['nao_associados'], 2) == -10.00,
    json_encode($rec_rd));

// chamada sem taxa: zero, e nao ausente — a tela diz "sem taxa nesta chamada"
$cf_sem_taxa = balanco_da_chamada($cha_cf);
verifica("chamada sem taxa devolve a receita zerada, e nao ausente",
    is_array($cf_sem_taxa) && isset($cf_sem_taxa['receita'])
    && round($cf_sem_taxa['receita']['taxa_percentual'], 4) == 0.0
    && round($cf_sem_taxa['receita']['taxa'], 2) == 0.00,
    json_encode(is_array($cf_sem_taxa) && isset($cf_sem_taxa['receita']) ? $cf_sem_taxa['receita'] : null));

// (a fila de fechamento e do modulo financeiro, e nao entra nesta suite)

verifica("chamada que nao existe devolve null",
    balanco_da_chamada(99999999) === null);

// CONTRATO da familia.
executa_sql("CREATE TEMPORARY TABLE distribuicao (
    dist_cha mediumint(6) unsigned NOT NULL, dist_nuc mediumint(6) unsigned NOT NULL) ENGINE=InnoDB");
$sombra_cf = (executa_sql("SELECT dist_quantidade_recebido FROM distribuicao") === false);
$cf_sem_bd = balanco_da_chamada($cha_cf);
$rn_sem_bd = function_exists('recebido_pelos_nucleos') ? recebido_pelos_nucleos($cha_cf) : 'funcao ausente';
executa_sql("DROP TEMPORARY TABLE distribuicao");

verifica("a sombra faz o servidor recusar o balanco", $sombra_cf);
verifica("balanco de consulta recusada e null, e nao chamada sem divergencia",
    $cf_sem_bd === null, var_export($cf_sem_bd, true));
// null, e nao lista vazia: a tela diria "nenhum nucleo" onde a verdade e "nao deu para
// perguntar"
verifica("recebido pelos nucleos de consulta recusada e null, e nao lista vazia",
    $rn_sem_bd === null, var_export($rn_sem_bd, true));

mysqli_rollback($conn_link);

echo "\n";
if ($falhas === 0) { echo "TODOS OS $total TESTES PASSARAM\n"; exit(0); }
echo "$falhas de $total TESTES FALHARAM\n";
exit(1);
