-- A origem do aviso de pagamento. Passada ÚNICA, à mão. Nenhum script lê este arquivo.
--
-- POR QUE
-- Quem cuida das finanças do núcleo passa a poder anexar o comprovante ao REGISTRAR um pagamento de cestante
-- (05/12/2026). O arquivo segue o caminho do comprovante que o cestante anexa ao informar: uma cópia no banco, presa
-- a um aviso aprovado, que a passada da noite manda ao Drive e transforma em link no pagamento. No registro do
-- núcleo, esse aviso já nasce aprovado — e precisa ser reconhecível: não aparece em "Seus avisos" do cestante (ele
-- não informou nada), e Desfazer ou apagar o pagamento o apaga, em vez de devolvê-lo a "aguardando".
--
-- O QUE ENTRA
--   pin_origem  'cestante' (quem pagou informou; todos os avisos de antes) ou 'nucleo' (anexado ao registrar)
-- O comentário da coluna é sem acento, como em bd_estrutura.sql (que já traz a coluna, para quem instala do zero).
--
-- ORDEM E COMO RETOMAR
-- ANTES do deploy do código: a coluna nova tem valor padrão, e o código de hoje não a usa. NÃO é idempotente (o
-- MySQL 5.6 não tem ADD COLUMN IF NOT EXISTS): rodar de novo dá o erro 1060 (Duplicate column name), inofensivo — mas
-- confira antes. A tabela é pequena, e o ALTER é instantâneo. Para desfazer (só depois de voltar o código):
-- ALTER TABLE pagamentos_informados DROP COLUMN pin_origem;

-- confira ANTES: tem de devolver 0
SELECT COUNT(*) AS coluna_ja_existe FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados' AND column_name = 'pin_origem';

ALTER TABLE `pagamentos_informados`
  ADD COLUMN `pin_origem` varchar(8) NOT NULL DEFAULT 'cestante' COMMENT 'cestante (informou) ou nucleo (anexado ao registrar)' AFTER `pin_despesa`;

-- confira DEPOIS: uma linha, varchar(8), NO, cestante; e todos os avisos de antes com 'cestante'
SELECT column_name, column_type, is_nullable, column_default FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'pagamentos_informados' AND column_name = 'pin_origem';
SELECT pin_origem, COUNT(*) FROM pagamentos_informados GROUP BY pin_origem;
