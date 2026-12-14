-- Conta de passagem: custo da Rede pago por um núcleo ou por um cestante a quem não é produtor.
-- Quem pagou registra para ela (repasse no caixa do núcleo, pagamento em Pagamentos Cestantes), e
-- as finanças da Rede lançam a despesa com rateio saindo dela. Casada, fica em zero.
--
-- ORDEM: rodar DEPOIS do deploy de financeiro.inc.php (conferir no servidor que o arquivo novo está
-- lá: grep CONTA_CHAVE_PASSAGEM financeiro.inc.php). No código antigo a conta cairia no bloco
-- "Contas da Rede", seria a primeira pelo nome e viraria o destino padrão de todo pagamento de
-- cestante.
--
-- Rodar de novo não duplica: só cria se a chave ainda não existe (e con_chave é UNIQUE). Se já
-- existir uma linha com essa chave, é ela que fica: conferir no SELECT do fim.
SET NAMES utf8;

INSERT INTO contas (con_tipo, con_nome, con_chave, con_archive)
SELECT 'rede', 'Conta de passagem (custos da Rede pagos por núcleo ou cestante)', 'rede_passagem', 0
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM contas WHERE con_chave = 'rede_passagem');

-- Conferência: uma linha só, tipo rede, não arquivada, e o "ú" gravado como C3BA (acento_ok = 1);
-- C383C2BA (acento_duplo = 1) seria o nome gravado com a codificação errada.
SELECT con_id, con_tipo, con_nome, con_chave, con_archive,
       HEX(con_nome) LIKE '%C3BA%' AS acento_ok, HEX(con_nome) LIKE '%C383C2BA%' AS acento_duplo
  FROM contas WHERE con_chave = 'rede_passagem';
