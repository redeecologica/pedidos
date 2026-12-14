-- Pagamento informado: quem pagou informa o pagamento (valor, dia, observação), e quem cuida das
-- finanças do núcleo aprova ou recusa em Pagamentos Cestantes. Passada ÚNICA, à mão. Nenhum script
-- lê este arquivo.
--
-- O QUE ENTRA
--   1. pagamentos_informados — o aviso de quem pagou, com o que a pessoa informou e a decisão
--   2. comprovantes_temporarios — a cópia do comprovante enquanto o aviso precisa dela
--
-- POR QUE FORA DO RAZÃO
-- O aviso mora numa tabela própria, e não como transação com situação dentro de transacoes: toda
-- consulta de saldo teria de filtrar a situação, e bastaria esquecer uma vez para mostrar saldo
-- errado. Aprovado, o aviso vira pagamento pelo caminho de sempre (registra_pagamento), e pin_tra
-- aponta para ele. pin_valor e pin_dt guardam o que a pessoa informou; o pagamento guarda o que foi
-- aprovado, e a diferença entre os dois fica visível.
--
-- POR QUE AS DUAS TABELAS JÁ AGORA
-- A etapa 1 não tem arquivo, mas a cópia do comprovante entra junto, para a etapa 2 não precisar de
-- uma segunda migração. Ela mora numa tabela à parte: se existe a linha, existe a cópia, e nenhuma
-- consulta de lista carrega o arquivo sem querer.
--
-- ORDEM E COMO RETOMAR
-- São dois DDL, e DDL faz commit implícito. Os dois são CREATE TABLE IF NOT EXISTS, então a
-- migração inteira pode rodar de novo sem erro. Tabela nova não muda nada do que já roda: o código
-- em produção continua igual entre esta migração e o deploy.
SET NAMES utf8;

-- confira ANTES: tem de devolver 0 e 0
SELECT
  (SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados') AS avisos_ja_existe,
  (SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'comprovantes_temporarios') AS copias_ja_existe;

CREATE TABLE IF NOT EXISTS `pagamentos_informados` (
  `pin_id`               int(10) unsigned NOT NULL AUTO_INCREMENT,
  `pin_usr`              mediumint(6) unsigned NOT NULL COMMENT 'quem pagou e informou',
  `pin_valor`            decimal(10,2) NOT NULL COMMENT 'como a pessoa informou',
  `pin_dt`               date NOT NULL COMMENT 'dia do pagamento, como a pessoa informou',
  `pin_obs`              varchar(400) DEFAULT NULL,
  `pin_situacao`         varchar(12) NOT NULL DEFAULT 'aguardando' COMMENT 'aguardando | aprovado | recusado | cancelado',
  `pin_motivo`           varchar(200) DEFAULT NULL COMMENT 'motivo da recusa',
  `pin_tra`              int(10) unsigned DEFAULT NULL COMMENT 'pagamento criado na aprovacao',
  `pin_dt_registro`      timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `pin_usr_decisao`      mediumint(6) unsigned DEFAULT NULL,
  `pin_dt_decisao`       datetime DEFAULT NULL,
  `pin_drive`            varchar(300) DEFAULT NULL COMMENT 'link no Drive, depois do envio',
  `pin_drive_tentativas` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `pin_drive_erro`       varchar(200) DEFAULT NULL COMMENT 'ultima falha do envio',
  PRIMARY KEY (`pin_id`),
  KEY `pin_situacao` (`pin_situacao`),
  KEY `pin_usr` (`pin_usr`),
  KEY `pin_tra` (`pin_tra`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `comprovantes_temporarios` (
  `cpt_pin`      int(10) unsigned NOT NULL,
  `cpt_tipo`     varchar(20) NOT NULL COMMENT 'image/jpeg | image/png | application/pdf',
  `cpt_bytes`    int(10) unsigned NOT NULL,
  `cpt_conteudo` mediumblob NOT NULL,
  PRIMARY KEY (`cpt_pin`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- confira DEPOIS: 14 colunas, padrão 'aguardando', 4 colunas, nenhum aviso e nenhuma cópia
SELECT
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados') AS colunas_do_aviso,
  (SELECT COLUMN_DEFAULT FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados' AND column_name = 'pin_situacao') AS padrao,
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'comprovantes_temporarios') AS colunas_da_copia,
  (SELECT COUNT(*) FROM pagamentos_informados) AS avisos,
  (SELECT COUNT(*) FROM comprovantes_temporarios) AS copias;
