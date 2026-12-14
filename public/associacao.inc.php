<?php
// O PEDIDO DE ASSOCIAÇÃO de cada mês: um pedido por associado ativo, com o item que
// corresponde ao tipo de associação dele e ao tipo do núcleo dele, e com a ENTREGA JÁ IGUAL AO
// PEDIDO (entregue 1). Quem cuida da entrega só muda as exceções: o núcleo que cobra mais
// (1,25 na integral e 1,40 na meia), zero para quem não paga, troca de produto. Entrega vazia
// não cobra, e digitar item por item deixava gente sem cobrança por esquecimento.
//
// Mora aqui, e não na página, para ter teste (scripts/test-pedido.php); a página "Gerar
// Pedidos" só escolhe a chamada e mostra o resultado de cada passo.
//
// RODAR DE NOVO na mesma chamada:
//   - não duplica: um pedido por associado e um item por produto, pelas chaves da tabela;
//   - repõe o pedido fechado e a quantidade 1 em quem já tinha;
//   - NÃO mexe na entrega de item que já existia, digitada ou vazia; só LINHA nova sai com 1;
//   - não tira item de tipo antigo: quem trocou de tipo ou de núcleo fica com os dois. E a
//     tela de entrega, ao gravar, cria a linha de todos os produtos da chamada, vazias: para
//     quem já teve a entrega gravada, o item do tipo novo já existe vazio e continua vazio.
//     Nesse caso, conferir os dois itens da pessoa (o antigo a 0, o novo com a quantidade).
//
// PRAZO VENCIDO NÃO GERA: com a entrega já preenchida, gerar numa chamada antiga ou já
// fechada criaria cobrança num mês fechado, que a tela de entrega não deixa mais corrigir.
//
// CONTRATO: lista dos passos, na ordem em que rodaram, cada um com 'rotulo', 'ok' e
// 'afetados'; null quando a chamada não é um número, não existe ou já passou do prazo de
// registro da entrega (chamada sem prazo gera). Um passo que falha não interrompe os outros,
// como sempre foi na página.
function gera_pedidos_associacao($cha_id)
{
	if (!is_string($cha_id) && !is_int($cha_id)) return null;
	if (!ctype_digit((string)$cha_id) || (int)$cha_id <= 0) return null;
	$cha = prep_para_bd($cha_id);

	$res = executa_sql("SELECT (cha_dt_prazo_contabil IS NOT NULL AND cha_dt_prazo_contabil <= NOW()) vencido
	                      FROM chamadas WHERE cha_id = " . $cha);
	if (!$res) return null;
	$ch = mysqli_fetch_assoc($res);
	if (!$ch || (int)$ch['vencido'] === 1) return null;

	$sqls = array();
	$labels = array();
	
	$labels[]="Incluindo pedido de associação para todos os cestantes ativos que sejam associados e que não sejam conta ADM Sistema";
	$sqls[]="insert into pedidos (ped_usr, ped_usr_associado, ped_nuc, ped_cha, ped_fechado)
			select usr_id, usr_associado, usr_nuc, " . $cha . ", '1' 
			from usuarios
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where
			usr_archive=0
			AND usr_associado=1
			and asso_nome!='ADM Sistema'
			ON DUPLICATE KEY UPDATE
			ped_fechado = 1";

	$labels[]="Incluindo produto associação integral para cestantes núcleo semanal";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1544', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Integral'
			and nuct_nome='Semanal'
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";
			
	$labels[]="Incluindo produto associação integral para cestantes núcleo mensal";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1549', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Integral'
			and nuct_nome='Mensal'
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";
		
		
	$labels[]="Incluindo produto associação integral para cestantes núcleo quizenal";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1547', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Integral'
			and nuct_nome='Quinzenal'
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";				
			
			
	$labels[]="Incluindo produto meia-associação para cestantes núcleo semanal";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1546', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Meia'
			and nuct_nome='Semanal'
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";
			
	// Meia em núcleo quinzenal e meia em núcleo mensal ficavam sem item, e o responsável por
	// entrega punha na mão todo mês. Não existe meia associação mensal: a meia mensal leva a
	// integral mensal, que é o que já se cobrava (decisão da coordenação em 28/11/2026).
	$labels[]="Incluindo produto meia-associação para cestantes núcleo quinzenal";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '3974', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Meia'
			and nuct_nome='Quinzenal'
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";

	$labels[]="Incluindo produto associação integral mensal para cestantes meia-associação de núcleo mensal";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1549', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Meia'
			and nuct_nome='Mensal'
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";

	$labels[]="Incluindo produto associação integral para cestantes núcleo popular";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1548', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Popular'
			-- and nuct_nome='Mensal'
			and nuc_nome_completo in ('São João de Meriti','Caxias')
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";				
			
	$labels[]="Incluindo produto associação produtor popular para produtores cestantes de núcleo popular";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1553', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Produtor'
			-- and nuct_nome='Mensal'
			and nuc_nome_completo in ('São João de Meriti','Caxias')
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";
		
		
	$labels[]="Incluindo produto associação produtor para produtores padrão (não popular)";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1550', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Produtor'
			-- and nuct_nome='Mensal'
			and nuc_nome_completo not in ('São João de Meriti','Caxias')
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";				
			
	$labels[]="Incluindo produto associação isenta para cestantes isentos";
	$sqls[]="INSERT INTO pedidoprodutos (pedprod_ped, pedprod_prod, pedprod_quantidade, pedprod_entregue)
			SELECT ped_id, '1551', '1', '1'
			FROM pedidos
			left join usuarios on usr_id = ped_usr
			left join nucleos on usr_nuc=nuc_id
			left join nucleotipos on nuc_nuct=nuct_id
			left join associacaotipos on usr_asso=asso_id
			where ped_cha=" . $cha . "
			and asso_nome='Isento'
			ON DUPLICATE KEY UPDATE
			pedprod_quantidade = 1";

	$passos = array();
	foreach ($sqls as $i => $sql)
	{
		$res = executa_sql($sql);
		$passos[] = array('rotulo' => $labels[$i], 'ok' => (bool)$res, 'afetados' => $res ? registros_afetados() : 0);
	}
	return $passos;
}
