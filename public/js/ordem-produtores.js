// A ORDEM DE A PAGAR PRODUTORES (11/12/2026, a pedido da coordenação).
//
// Três ordens fixas, sem crescente nem decrescente, para não poluir de opções: o nome de A a Z, e a falta do mês e a
// falta acumulada da maior para a menor. A tela reordena no lugar, sem recarregar: a rolagem fica onde está, e um
// formulário de pagamento aberto continua aberto. A escolha fica lembrada neste navegador.
//
// Primeiro as funções puras, que scripts/test-ordem-produtores.mjs confere no Node.
(function (raiz) {
	"use strict";

	var CRITERIOS = ["nome", "mes", "acumulado"];
	var INICIAL = "acumulado";   // a fila de quem espera receber, que é também a ordem em que o servidor manda a tabela
	var CHAVE = "pedidos.aPagarProdutores.ordem";
	// Diferença abaixo de meio centavo é empate, como no resto da tela (o PHP compara com 0,005): o que sobra de uma
	// conta em ponto flutuante não pode separar dois produtores que devem o mesmo.
	var EMPATE = 0.005;

	function criterioValido(x) {
		return (typeof x === "string" && CRITERIOS.indexOf(x) !== -1) ? x : INICIAL;
	}

	// O NOME COMPARADO EM PORTUGUÊS, sem maiúsculas nem acentos: "Água" fica entre os A. O navegador sabe comparar
	// assim; o PHP do servidor não tem a extensão intl, e por isso a ordem por nome mora aqui.
	function comparaNomes(a, b) {
		return String(a === null || a === undefined ? "" : a)
			.localeCompare(String(b === null || b === undefined ? "" : b), "pt-BR", { sensitivity: "base" });
	}

	function numero(v) {
		var n = Number(v);
		return isFinite(n) ? n : 0;
	}

	// Devolve um array novo e não mexe no de entrada. Cada linha é {forn, nome, mes, acumulado}. Nas faltas, o empate
	// vai pelo nome; o último desempate é o número do produtor, para a ordem nunca variar de uma vez para a outra.
	function ordena(linhas, criterio) {
		var c = criterioValido(criterio);
		var copia = Array.prototype.slice.call(linhas || []);
		copia.sort(function (a, b) {
			if (c !== "nome") {
				var va = numero(a[c]), vb = numero(b[c]);
				if (Math.abs(va - vb) >= EMPATE) return vb - va;   // da maior para a menor
			}
			var pelo_nome = comparaNomes(a.nome, b.nome);
			if (pelo_nome !== 0) return pelo_nome;
			return numero(a.forn) - numero(b.forn);
		});
		return copia;
	}

	// A ESCOLHA LEMBRADA, no armazém do navegador (localStorage). Navegador que não deixa guardar (janela anônima,
	// armazenamento bloqueado) lança erro até ao ler: aí vale a ordem inicial, e a escolha dura só a visita.
	function lembrada(armazem) {
		if (!armazem) return INICIAL;
		try { return criterioValido(armazem.getItem(CHAVE)); } catch (e) { return INICIAL; }
	}

	function lembra(armazem, criterio) {
		if (!armazem || criterioValido(criterio) !== criterio) return;   // só se guarda um dos três
		try { armazem.setItem(CHAVE, criterio); } catch (e) { /* não deixa guardar: vale só a visita */ }
	}

	raiz.OrdemProdutores = {
		CRITERIOS: CRITERIOS,
		INICIAL: INICIAL,
		CHAVE: CHAVE,
		criterioValido: criterioValido,
		ordena: ordena,
		lembrada: lembrada,
		lembra: lembra
	};
})(window);
