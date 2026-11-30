-- Correção na avaliação (até 31/12/2026): histórico do que se corrige ou se apaga, e a marca de
-- valor que ainda poderá ser alterado. Passada ÚNICA, à mão. Nenhum script lê este arquivo.
--
-- O QUE ENTRA
--   1. transacoes_historico — o retrato de cada lançamento ANTES de ser corrigido ou apagado
--   2. transacoes.tra_provisorio — 1 = o valor ainda poderá ser alterado (marca de despesa)
--
-- POR QUE UM RETRATO EM JSON
-- Apagado, o lançamento some de transacoes, de lancamentos e de rateios. O retrato guarda as três
-- partes como eram, numa coluna só, e é gravado na mesma transação do banco que corrige ou apaga:
-- ou o lançamento muda e o retrato fica, ou nada acontece. Com ele, um apagamento errado se
-- recoloca exatamente como era. O JSON sai de json_encode SEM JSON_UNESCAPED_UNICODE: acento vira
-- á, e o texto cabe em utf8 (utf8mb3) sem perda.
--
-- ORDEM E COMO RETOMAR
-- São dois DDL, e DDL faz commit implícito. A tabela nova é idempotente (IF NOT EXISTS). O ALTER
-- NÃO É: o MySQL 5.6 não tem ADD COLUMN IF NOT EXISTS, e rodar duas vezes dá o erro 1060
-- (Duplicate column name), que é inofensivo — mas confira antes. A coluna nova tem padrão 0, então
-- o código em produção continua rodando igual entre esta migração e o deploy.
SET NAMES utf8;

-- confira ANTES: tem de devolver 0 e 0
SELECT
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'transacoes' AND column_name = 'tra_provisorio') AS coluna_ja_existe,
  (SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'transacoes_historico') AS tabela_ja_existe;

CREATE TABLE IF NOT EXISTS `transacoes_historico` (
  `trh_id`     int(10) unsigned NOT NULL AUTO_INCREMENT,
  `trh_tra`    int(10) unsigned NOT NULL COMMENT 'o lancamento; depois de apagado, nao existe mais',
  `trh_acao`   varchar(10) NOT NULL COMMENT 'corrigido | apagado',
  `trh_usr`    mediumint(6) unsigned NOT NULL,
  `trh_dt`     timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `trh_motivo` varchar(200) DEFAULT NULL,
  `trh_antes`  mediumtext NOT NULL COMMENT 'JSON: a transacao, as pernas e o rateio, como eram',
  PRIMARY KEY (`trh_id`),
  KEY `trh_tra` (`trh_tra`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

ALTER TABLE `transacoes`
  ADD COLUMN `tra_provisorio` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = valor ainda podera ser alterado'
  AFTER `tra_favorecido`;

-- confira DEPOIS: coluna = 1, default 0, tabela com 7 colunas, nenhuma transação provisória
SELECT
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'transacoes' AND column_name = 'tra_provisorio') AS coluna,
  (SELECT COLUMN_DEFAULT FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'transacoes' AND column_name = 'tra_provisorio') AS padrao,
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'transacoes_historico') AS colunas_do_historico,
  (SELECT COUNT(*) FROM transacoes WHERE tra_provisorio <> 0) AS provisorias;
