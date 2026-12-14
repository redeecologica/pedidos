-- Novo nome da conta de passagem. "Custos da Rede pagos por núcleo ou cestante", visto no caixa do
-- núcleo, levou alguém a registrar ali o que um cestante pagou. O nome completo agora só aparece
-- nas telas da Rede (Despesas, Contas e Caixa da Rede); o caixa do núcleo tem o tipo "custo da
-- Rede pago pelo núcleo", e Pagamentos Cestantes, a opção "Custo da Rede pago pelo cestante".
--
-- ORDEM: depois do deploy do código que traz o tipo novo.
SET NAMES utf8;

UPDATE contas SET con_nome = 'Conta de passagem (custos da Rede pagos por núcleo ou cestante)'
 WHERE con_chave = 'rede_passagem';

-- Conferência: uma linha, o nome novo, e o "ú" gravado como C3BA (acento_ok = 1).
SELECT con_id, con_nome, con_chave, HEX(con_nome) LIKE '%C3BA%' AS acento_ok, HEX(con_nome) LIKE '%C383C2BA%' AS acento_duplo
  FROM contas WHERE con_chave = 'rede_passagem';
