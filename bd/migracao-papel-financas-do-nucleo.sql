-- Papel "Responsável Finanças do Núcleo": quem o tem vê e lança nas finanças do próprio núcleo
-- (Pagamentos Cestantes, Despesas e Caixa do Núcleo, Fluxo de caixa, extrato e ajustes dos
-- cestantes do núcleo, Taxa do núcleo), sem precisar de Beta Tester. Dado e tirado só pelo
-- Administrador, na tela de Permissões, que lista os papéis desta tabela.
--
-- O código lê o papel pelo NOME (a sessão guarda $_SESSION[pap_nome] no login): o nome abaixo
-- tem de ser byte a byte o de PAP_RESP_FINANCAS_NUCLEO, em common.inc.php.
--
-- Rodar de novo não duplica: só cria se o nome ainda não existe. As duas ordens com o deploy são
-- seguras, porque ninguém tem o papel até o Administrador dar.
SET NAMES utf8;

INSERT INTO papeis (pap_nome)
SELECT 'Responsável Finanças do Núcleo' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM papeis WHERE pap_nome = 'Responsável Finanças do Núcleo');

-- Conferência: uma linha só, com á (C3A1), ç (C3A7) e ú (C3BA) gravados certo (acento_ok = 1) e
-- sem a codificação dupla (acento_duplo = 0).
SELECT pap_id, pap_nome,
       (HEX(pap_nome) LIKE '%C3A1%' AND HEX(pap_nome) LIKE '%C3A7%' AND HEX(pap_nome) LIKE '%C3BA%') AS acento_ok,
       HEX(pap_nome) LIKE '%C383C2%' AS acento_duplo
  FROM papeis WHERE pap_nome LIKE 'Respons%Finan%N%cleo';
