-- A cópia do comprovante anexado a um lançamento do núcleo ou da Rede. Passada ÚNICA, à mão. Nenhum script lê este
-- arquivo.
--
-- POR QUE
-- Quem registra um pagamento no Caixa do Núcleo, em Despesas da Rede ou em A Pagar Produtores passa a poder anexar a
-- foto ou o PDF do comprovante (09/12/2026). O arquivo espera aqui, preso ao LANÇAMENTO, até a passada da noite, que o
-- leva ao Drive (pasta base "Comprovantes núcleos" ou "Comprovantes Rede") e põe o link em transacoes.tra_comprovante.
-- O comprovante do cestante continua em comprovantes_temporarios, preso ao aviso; esta tabela não mexe naquela.
--
-- A FK apaga a cópia junto com o lançamento (ON DELETE CASCADE): excluir um lançamento com a cópia esperando não deixa
-- arquivo órfão. O que já foi ao Drive fica lá — o script nunca apaga.
--
-- ORDEM E COMO RETOMAR
-- ANTES do deploy do código: o código novo lê esta tabela no Caixa do Núcleo, em Despesas da Rede, em Contas da Rede,
-- no extrato do produtor e na passada da noite. É idempotente (CREATE TABLE IF NOT EXISTS).
-- Desfazer (só com o código antigo de volta, e depois da passada das 02:30, para não perder cópia que ainda não foi):
-- DROP TABLE comprovantes_de_lancamentos;

-- confira ANTES: tem de devolver 0
SELECT COUNT(*) AS tabela_ja_existe FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name = 'comprovantes_de_lancamentos';

CREATE TABLE IF NOT EXISTS `comprovantes_de_lancamentos` (
  `cdl_tra`         int(10) unsigned NOT NULL COMMENT 'o lancamento; a copia sai com ele',
  `cdl_base`        varchar(8) NOT NULL COMMENT 'nucleos | rede',
  `cdl_nuc`         mediumint(6) unsigned DEFAULT NULL COMMENT 'o nucleo do caixa, na base nucleos',
  `cdl_tipo`        varchar(20) NOT NULL COMMENT 'image/jpeg | image/png | application/pdf',
  `cdl_bytes`       int(10) unsigned NOT NULL,
  `cdl_conteudo`    mediumblob NOT NULL,
  `cdl_tentativas`  tinyint(3) unsigned NOT NULL DEFAULT 0,
  `cdl_erro`        varchar(200) DEFAULT NULL COMMENT 'ultima falha do envio',
  `cdl_dt_registro` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`cdl_tra`),
  CONSTRAINT `fk_comprovante_lancamento` FOREIGN KEY (`cdl_tra`) REFERENCES `transacoes` (`tra_id`) ON DELETE CASCADE ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- confira DEPOIS: 9 colunas, a FK com DELETE CASCADE, e nenhuma cópia
SELECT
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'comprovantes_de_lancamentos') AS colunas,
  (SELECT DELETE_RULE FROM information_schema.referential_constraints
    WHERE constraint_schema = DATABASE() AND table_name = 'comprovantes_de_lancamentos') AS ao_excluir,
  (SELECT COUNT(*) FROM comprovantes_de_lancamentos) AS copias;
