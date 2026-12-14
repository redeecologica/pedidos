-- Margem recomendada do produtor: a margem sobre a compra que a Rede costuma pôr no preço de venda daquele produtor.
-- Passada ÚNICA, à mão. Nenhum script lê este arquivo.
--
-- O QUE ENTRA
--   fornecedores.forn_margem_recomendada — a margem em PORCENTO sobre a compra (10.00 = 10%): venda = compra × (1 + m/100)
--   fornecedores.forn_margem_motivo      — por que essa margem (texto livre; ex.: o frete que a Rede paga à parte)
--
-- POR QUE NO PRODUTOR
-- Quando a Rede paga frete à parte, o costume é pôr uma margem no preço de venda sobre o de compra; quem edita o
-- produto esquece. O custo é do produtor (é ele quem gera o frete), então a recomendação mora nele, com o motivo ao
-- lado. A tela do produto SUGERE a venda (nunca força) e pergunta quando se salva outra; a tela do produtor lista os
-- produtos abaixo da margem e aplica de uma vez. É margem sobre a COMPRA — não tem nada com prod_valor_venda_margem,
-- que é o preço de quem não é associado e não muda. A pedido da coordenação, 10/12/2026.
--
-- PADRÕES
-- 0.00 para a margem (o produtor sem recomendação: a sugestão é a própria compra) e NULL para o motivo. Com os padrões,
-- o código em produção roda igual antes e depois desta migração, e a migração pode vir antes do deploy.
-- DECIMAL(5,2) basta: de 0 a 100, com duas casas.

ALTER TABLE fornecedores
  ADD COLUMN forn_margem_recomendada DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER forn_info_chamada,
  ADD COLUMN forn_margem_motivo TEXT NULL AFTER forn_margem_recomendada;

-- Conferir: as duas colunas, e todos os produtores com margem 0.
SHOW COLUMNS FROM fornecedores LIKE 'forn_margem%';
SELECT COUNT(*) AS produtores, SUM(forn_margem_recomendada = 0) AS com_margem_zero FROM fornecedores;
