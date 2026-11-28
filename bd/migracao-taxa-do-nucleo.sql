-- Taxa do núcleo: o acréscimo de cada núcleo sobre a taxa da chamada. Passada ÚNICA, à mão.
-- Nenhum script lê este arquivo.
--
-- O QUE ENTRA
--   1. produtotipos.prodt_aplica_taxa_nucleo — o TIPO diz se o acréscimo do núcleo vale
--   2. chamadas.cha_aplica_taxa_nucleo — a CHAMADA guarda a própria cópia
--   3. nucleotaxas — o histórico das mudanças de cada núcleo
--
-- POR QUE O ATRIBUTO MORA NO TIPO E NA CHAMADA
-- Associação e Campanha não levam acréscimo; os outros tipos levam. É decisão de dado, e não
-- lista de nomes no PHP: o tipo novo nasce com 0, como a taxa padrão de tipo novo nasce com 0.
-- A chamada copia o valor do tipo quando é criada, do mesmo jeito que já copia a taxa padrão.
-- Assim, mudar o tipo depois não reescreve a chamada que já existe.
--
-- POR QUE UM HISTÓRICO, E NÃO UM VALOR NO NÚCLEO
-- O acréscimo muda com o tempo, e a mudança só vale para as chamadas que ABREM depois dela
-- (cha_dt_min). Com um valor só no núcleo, mudar hoje reescreveria toda chamada ainda não
-- congelada. As linhas nunca se editam nem se apagam: para desfazer uma mudança agendada,
-- registra-se outra com a mesma vigência, e vale a registrada por último (maior nuctx_id).
--
-- nuctx_percentual é FRAÇÃO, como cha_taxa_percentual: 0.02 = 2%. Só inteiros de 0 a 10%,
-- então DECIMAL(4,2) basta.
--
-- ORDEM E COMO RETOMAR
-- DDL faz commit implícito no MySQL, por isso as três mudanças de esquema vêm primeiro e as
-- duas atualizações de dado vêm depois, numa transação com travas. As colunas novas têm
-- padrão, então o código em produção continua rodando igual entre esta migração e o deploy.
-- Se uma trava abortar, os DDL já passaram (as colunas e a tabela existem) e a transação foi
-- desfeita: entender a contagem e rodar de novo só o bloco a partir de START TRANSACTION.
--
-- A TRAVA: um SELECT cuja subconsulta devolve DUAS linhas quando a contagem não confere. O
-- servidor recusa com o erro 1242, o cliente para antes do COMMIT, e a conexão fecha com a
-- transação desfeita.

ALTER TABLE produtotipos
  ADD COLUMN prodt_aplica_taxa_nucleo TINYINT(1) UNSIGNED NOT NULL DEFAULT 0;

ALTER TABLE chamadas
  ADD COLUMN cha_aplica_taxa_nucleo TINYINT(1) UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS nucleotaxas (
  nuctx_id          INT UNSIGNED          NOT NULL AUTO_INCREMENT,
  nuctx_nuc         MEDIUMINT(6) UNSIGNED NOT NULL,
  nuctx_percentual  DECIMAL(4,2)          NOT NULL,
  nuctx_vigencia    DATETIME              NOT NULL,
  nuctx_usr         MEDIUMINT(6) UNSIGNED NOT NULL,
  nuctx_dt_registro DATETIME              NOT NULL,
  PRIMARY KEY (nuctx_id),
  KEY nuctx_nuc_vigencia (nuctx_nuc, nuctx_vigencia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

START TRANSACTION;

-- Todos os tipos levam o acréscimo, menos Associação e Campanha. Associação por prefixo, como
-- o equilíbrio a reconhece, e sem acento no texto do comando.
UPDATE produtotipos SET prodt_aplica_taxa_nucleo = 1
 WHERE prodt_nome NOT LIKE 'Associa%' AND prodt_nome <> 'Campanha';

SELECT COUNT(*) INTO @tipos_sem FROM produtotipos WHERE prodt_aplica_taxa_nucleo = 0;
SELECT (SELECT 1 FROM DUAL WHERE @tipos_sem <> 2
        UNION ALL SELECT 2 FROM DUAL WHERE @tipos_sem <> 2) AS trava_tipos_sem_acrescimo;

SELECT COUNT(*) INTO @sem_fora FROM produtotipos
 WHERE prodt_aplica_taxa_nucleo = 0 AND prodt_nome NOT LIKE 'Associa%' AND prodt_nome <> 'Campanha';
SELECT (SELECT 1 FROM DUAL WHERE @sem_fora <> 0
        UNION ALL SELECT 2 FROM DUAL WHERE @sem_fora <> 0) AS trava_so_associacao_e_campanha;

-- Cada chamada recebe o valor do seu tipo.
UPDATE chamadas c JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt
   SET c.cha_aplica_taxa_nucleo = pt.prodt_aplica_taxa_nucleo;

SELECT COUNT(*) INTO @diferentes FROM chamadas c JOIN produtotipos pt ON pt.prodt_id = c.cha_prodt
 WHERE c.cha_aplica_taxa_nucleo <> pt.prodt_aplica_taxa_nucleo;
SELECT (SELECT 1 FROM DUAL WHERE @diferentes <> 0
        UNION ALL SELECT 2 FROM DUAL WHERE @diferentes <> 0) AS trava_chamada_igual_ao_tipo;

COMMIT;
