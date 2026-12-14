// A CONTA DA MARGEM RECOMENDADA NO NAVEGADOR (10/12/2026, a pedido da coordenação).
//
// Funções puras, sem tela: a ligação com o formulário do produto mora em script_da_margem_no_produto()
// (margem.inc.php). A conta é a mesma do servidor (preco_sugerido_centavos), em centavos e com metade para cima;
// scripts/test-margem.mjs confere os mesmos casos da suíte.
//
// O QUE SE DIGITA É LIDO COMO O SERVIDOR GRAVA: formata_numero_para_mysql troca a vírgula pelo ponto decimal e o ponto
// por vírgula, e o banco lê só o começo numérico. Então "3,15" é 3,15, mas "3.15" vai ao banco como 3 e "1.143,50"
// como 1. A pergunta ao salvar compara o que vai de fato para o banco — e, de quebra, mostra esse erro de digitação.
(function (raiz) {
	"use strict";

	// Centavos do que foi digitado, como o banco vai gravar; null quando não há número no começo do texto.
	// A parte decimal é lida como texto, e não com parseFloat × 100: "3,155" tem de dar 316, como o DECIMAL(…,2).
	function centavosComoGravado(texto) {
		if (texto === null || texto === undefined) return null;
		var s = String(texto).replace(/\./g, "_").replace(/,/g, ".").replace(/_/g, ",");
		var m = /^\s*([+-]?)(\d*)(?:\.(\d*))?/.exec(s);
		if (!m || (m[2] === "" && !m[3])) return null;
		var frac = (m[3] || "") + "000";
		var c = (m[2] === "" ? 0 : parseInt(m[2], 10)) * 100 + parseInt(frac.substr(0, 2), 10);
		if (parseInt(frac.charAt(2), 10) >= 5) c += 1;
		return m[1] === "-" ? -c : c;
	}

	// O sugerido, em centavos: compra × (1 + margem/100), metade para cima. null sem compra ou com margem fora de 0 a 100.
	function sugeridoCentavos(compraCentavos, margem) {
		if (typeof compraCentavos !== "number" || !isFinite(compraCentavos) || compraCentavos <= 0) return null;
		var m = (typeof margem === "number") ? margem : parseFloat(margem);
		if (!isFinite(m) || m < 0 || m > 100) return null;
		var pontosBase = Math.round(m * 100);
		return Math.floor((Math.round(compraCentavos) * (10000 + pontosBase) + 5000) / 10000);
	}

	// "3,47", sem separador de milhar: é o que o campo aceita e o servidor grava certo.
	function formataCentavos(c) {
		var negativo = c < 0, v = Math.abs(Math.round(c));
		var r = Math.floor(v / 100) + "," + ("0" + (v % 100)).slice(-2);
		return negativo ? "-" + r : r;
	}

	// A margem da venda sobre a compra, em porcento com uma casa: "7,9". "" sem compra.
	function margemPercentual(vendaCentavos, compraCentavos) {
		if (!(compraCentavos > 0)) return "";
		return String(Math.round((vendaCentavos - compraCentavos) * 1000 / compraCentavos) / 10).replace(".", ",");
	}

	raiz.MargemProduto = {
		centavosComoGravado: centavosComoGravado,
		sugeridoCentavos: sugeridoCentavos,
		formataCentavos: formataCentavos,
		margemPercentual: margemPercentual
	};
})(window);
