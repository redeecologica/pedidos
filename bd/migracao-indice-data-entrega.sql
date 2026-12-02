-- Índice na data da entrega das chamadas. Passada ÚNICA, à mão. Nenhum script lê este arquivo.
--
-- POR QUE
-- Muitas consultas filtram as chamadas por cha_dt_entrega (A Pagar Produtores, Caixa da Rede,
-- extrato do produtor, fechamento, pedidos), e a tabela só tinha índice no tipo. Sem índice na
-- data, o MySQL 5.6 não sabe quantas chamadas cabem no período e, com as estatísticas velhas da
-- produção, chegou a começar o "a receber" dos produtores pelos fornecedores: ~1,5 milhão de
-- leituras, ~1,6 s por consulta, e um 504 em 02/12/2026. A consulta já fixa a ordem
-- (sql_a_receber_dos_produtores, STRAIGHT_JOIN); com o índice, o primeiro passo dela lê só as
-- chamadas do período, e as outras consultas por data ganham o mesmo atalho.
--
-- ORDEM E COMO RETOMAR
-- Qualquer ordem com o deploy: o código não depende do índice para dar o resultado certo, só para
-- ser rápido. A tabela tem ~1.200 linhas, e o ALTER é instantâneo. NÃO é idempotente (o MySQL 5.6
-- não tem ADD INDEX IF NOT EXISTS): rodar duas vezes dá o erro 1061 (Duplicate key name), que é
-- inofensivo — mas confira antes. Para desfazer: ALTER TABLE chamadas DROP INDEX chamada_dt_entrega_idx;
SET NAMES utf8;

-- confira ANTES: tem de devolver 0
SELECT COUNT(*) AS indice_ja_existe FROM information_schema.statistics
 WHERE table_schema = DATABASE() AND table_name = 'chamadas' AND index_name = 'chamada_dt_entrega_idx';

ALTER TABLE `chamadas` ADD INDEX `chamada_dt_entrega_idx` (`cha_dt_entrega`);

-- confira DEPOIS: uma linha, com cha_dt_entrega na posição 1
SELECT index_name, seq_in_index, column_name FROM information_schema.statistics
 WHERE table_schema = DATABASE() AND table_name = 'chamadas' AND index_name = 'chamada_dt_entrega_idx';
