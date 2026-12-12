-- Destino no informe do cestante. Passada ÚNICA, à mão. Nenhum script lê este arquivo.
--
-- POR QUE
-- Quem pagou passa a dizer para onde foi o dinheiro (pedido da coordenação, 05/12/2026): o caixa do núcleo, uma
-- conta da Rede, um produtor, ou uma despesa da Rede que a pessoa pagou — esta vai para a conta de passagem, e aí
-- ela diz também o que pagou. Quem cuida das finanças do núcleo continua validando: o destino informado vem
-- marcado na aprovação, e pode ser trocado.
--
-- O QUE ENTRA
--   pin_destino  o con_id que a pessoa escolheu (o tipo é o de contas.con_id); NULL nos avisos de antes
--   pin_despesa  o que ela pagou, quando o destino é a conta de passagem; NULL nos outros casos
--
-- Os comentários das colunas são sem acento, como em bd_estrutura.sql (que já traz as duas colunas, para quem
-- instala do zero): assim não dependem da codificação da conexão.
--
-- ORDEM E COMO RETOMAR
-- ANTES do deploy do código: colunas novas que aceitam NULL não mudam nada do que já roda (o INSERT de hoje
-- nomeia as colunas). NÃO é idempotente (o MySQL 5.6 não tem ADD COLUMN IF NOT EXISTS): rodar de novo dá o erro
-- 1060 (Duplicate column name), inofensivo — mas confira antes. A tabela é pequena, e o ALTER é instantâneo.
-- Para desfazer (só depois de voltar o código): ALTER TABLE pagamentos_informados DROP COLUMN pin_despesa,
-- DROP COLUMN pin_destino;

-- confira ANTES: tem de devolver 0
SELECT COUNT(*) AS colunas_ja_existem FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados'
   AND column_name IN ('pin_destino', 'pin_despesa');

ALTER TABLE `pagamentos_informados`
  ADD COLUMN `pin_destino` mediumint(6) unsigned NULL COMMENT 'para onde foi o dinheiro, como a pessoa informou (con_id)' AFTER `pin_obs`,
  ADD COLUMN `pin_despesa` varchar(200) NULL COMMENT 'o que a pessoa pagou, quando o destino e a conta de passagem' AFTER `pin_destino`;

-- confira DEPOIS: duas linhas, pin_destino mediumint(6) unsigned e pin_despesa varchar(200), as duas aceitando NULL
SELECT column_name, column_type, is_nullable FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados'
   AND column_name IN ('pin_destino', 'pin_despesa') ORDER BY ordinal_position;
