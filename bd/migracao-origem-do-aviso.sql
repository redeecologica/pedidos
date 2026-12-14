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
-- ANTES do deploy do código: a coluna nova tem valor padrão, e o código de hoje não a usa. Ao contrário, o código novo
-- sem a coluna quebra o Saldo de todo cestante ("não foi possível carregar") e todo Desfazer ou apagar de pagamento.
-- NÃO é idempotente (o MySQL 5.6 não tem ADD COLUMN IF NOT EXISTS): rodar de novo dá o erro 1060 (Duplicate column
-- name), inofensivo — mas confira antes. A tabela é pequena, e o ALTER é instantâneo.
--
-- VOLTAR O CÓDIGO depois que houver avisos de origem 'nucleo': o código antigo não conhece a coluna — mostraria esses
-- avisos ao cestante em "Seus avisos" e, num Desfazer, os devolveria a "aguardando", como se ele tivesse informado.
-- Antes de voltar, apague-os. O link do Drive que a noite já pôs no pagamento fica; a cópia que ainda não foi ao Drive
-- se perde (de preferência, depois da passada das 02:30):
--   DELETE c FROM comprovantes_temporarios c JOIN pagamentos_informados p ON p.pin_id = c.cpt_pin WHERE p.pin_origem = 'nucleo';
--   DELETE FROM pagamentos_informados WHERE pin_origem = 'nucleo';
-- Para desfazer a coluna (só depois de voltar o código e apagar esses avisos):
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
