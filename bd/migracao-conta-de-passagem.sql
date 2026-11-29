-- Conta de passagem: custo da Rede pago por um núcleo ou por um cestante a quem não é produtor.
-- Quem pagou registra para ela (repasse no caixa do núcleo, pagamento em Pagamentos Cestantes), e
-- as finanças da Rede lançam a despesa com rateio saindo dela. Casada, fica em zero.
--
-- Rodar de novo não duplica: só cria se a chave ainda não existe (e con_chave é UNIQUE).
INSERT INTO contas (con_tipo, con_nome, con_chave, con_archive)
SELECT 'rede', 'Custos da Rede pagos por núcleo ou cestante', 'rede_passagem', 0
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM contas WHERE con_chave = 'rede_passagem');

SELECT con_id, con_tipo, con_nome, con_chave, con_archive FROM contas WHERE con_chave = 'rede_passagem';
