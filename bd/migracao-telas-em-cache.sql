-- A cópia das telas que custam caro, para a mesma conta não ser refeita a cada abertura. Passada ÚNICA, à mão. Nenhum script
-- lê este arquivo.
--
-- POR QUE
-- A aba Caixa da Rede do Saldo (13/12/2026) mostra a todo cestante a mesma posição da Rede e o mesmo desempenho do ano. A
-- conta é pesada e fica mais lenta quanto mais gente a pede ao mesmo tempo, e cada página segura uma conexão com o banco
-- enquanto roda. Guardada aqui por 10 minutos, uma rajada custa uma conta só. A tela de Finanças não usa esta tabela.
--
-- ORDEM E COMO RETOMAR
-- ANTES do deploy do código. Sem a tabela, o código novo não quebra: quem ganha a trava calcula ao vivo, sem guardar, e os
-- outros veem "calculando". É idempotente (CREATE TABLE IF NOT EXISTS). Desfazer: DROP TABLE telas_em_cache; (o código passa
-- a calcular ao vivo, uma conexão de cada vez).

-- confira ANTES: tem de devolver 0
SELECT COUNT(*) AS tabela_ja_existe FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name = 'telas_em_cache';

CREATE TABLE IF NOT EXISTS `telas_em_cache` (
  `tec_chave` varchar(64) NOT NULL COMMENT 'o que esta guardado, ex.: caixa_rede_2026',
  `tec_valor` mediumtext NOT NULL COMMENT 'o resultado da conta, em JSON (ASCII)',
  `tec_em`    int(10) unsigned NOT NULL COMMENT 'quando foi calculado (segundos desde 1970)',
  PRIMARY KEY (`tec_chave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- confira DEPOIS: 3 colunas e nenhuma linha
SELECT
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'telas_em_cache') AS colunas,
  (SELECT COUNT(*) FROM telas_em_cache) AS linhas;
