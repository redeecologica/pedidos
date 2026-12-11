// A ORDEM DE A PAGAR PRODUTORES (11/12/2026, a pedido da coordenação).
//
// Três ordens fixas, sem crescente nem decrescente, para não poluir de opções: o nome de A a Z, e o pendente do mês e o
// pendente acumulado do maior para o menor (na tela, as colunas "Pendente"). A tela reordena no lugar, sem recarregar:
// a rolagem fica onde está, e um formulário de pagamento aberto continua aberto. A escolha fica lembrada neste
// navegador.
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

	// A LIGAÇÃO COM A TABELA (contas_produtores.php). Cada linha de produtor traz o que a ordem precisa em data-*: o
	// nome, a falta do mês e a acumulada, com ponto decimal. A linha do pagamento, quando há, vem logo depois e anda
	// junto. Ordenar é mover os nós que já estão na página: o que está aberto continua aberto, e a rolagem fica onde
	// está. O total, a última linha, continua no fim.
	function liga(el, classe, sim) {
		if (sim) el.classList.add(classe); else el.classList.remove(classe);
	}

	function marca(doc, c) {
		var botoes = doc.querySelectorAll("button.cp-ordem");
		for (var i = 0; i < botoes.length; i++) {
			var ativo = botoes[i].getAttribute("data-ordem") === c;
			liga(botoes[i], "btn-primary", ativo);
			liga(botoes[i], "active", ativo);
			liga(botoes[i], "btn-default", !ativo);
			botoes[i].setAttribute("aria-pressed", ativo ? "true" : "false");
		}
		// por style.display, e não pelo atributo hidden: no Bootstrap 3 a classe .glyphicon vence o [hidden]
		var icones = doc.querySelectorAll(".cp-ordem-icone");
		for (var j = 0; j < icones.length; j++)
			icones[j].style.display = (icones[j].getAttribute("data-ordem") === c) ? "" : "none";
	}

	function aplica(doc, criterio) {
		var c = criterioValido(criterio);
		var produtores = doc.querySelectorAll("tr.linha-produtor");
		if (produtores.length) {
			var corpo = produtores[0].parentNode;
			var itens = [];
			for (var i = 0; i < produtores.length; i++) {
				var tr = produtores[i];
				var forn = tr.getAttribute("data-forn");
				var par = tr.nextElementSibling;
				if (!(par && par.classList.contains("linha-pagamento") && par.getAttribute("data-forn") === forn)) par = null;
				itens.push({ forn: Number(forn), nome: tr.getAttribute("data-nome") || "",
				             mes: tr.getAttribute("data-mes"), acumulado: tr.getAttribute("data-acumulado"), tr: tr, par: par });
			}
			var ultima = corpo.lastElementChild;
			var total = (ultima && ultima.classList.contains("active")) ? ultima : null;   // null: entra no fim
			var ordenados = ordena(itens, c);
			for (var k = 0; k < ordenados.length; k++) {
				corpo.insertBefore(ordenados[k].tr, total);
				if (ordenados[k].par) corpo.insertBefore(ordenados[k].par, total);
			}
		}
		marca(doc, c);
		return c;
	}

	// Chamado logo depois da tabela: aplica a ordem lembrada (mesmo a inicial, para o empate entre nomes acentuados
	// ser o mesmo do clique), mostra os botões e liga o clique. O próprio acesso ao localStorage pode lançar erro.
	function inicia(doc) {
		var armazem = null;
		try { armazem = raiz.localStorage; } catch (e) { armazem = null; }
		aplica(doc, lembrada(armazem));
		var grupo = doc.querySelector(".cp-ordem-grupo");
		if (grupo) grupo.style.display = "";
		var botoes = doc.querySelectorAll("button.cp-ordem");
		for (var i = 0; i < botoes.length; i++) {
			botoes[i].addEventListener("click", function () {
				lembra(armazem, aplica(doc, this.getAttribute("data-ordem")));
			});
		}
	}

	raiz.OrdemProdutores = {
		CRITERIOS: CRITERIOS,
		INICIAL: INICIAL,
		CHAVE: CHAVE,
		criterioValido: criterioValido,
		ordena: ordena,
		lembrada: lembrada,
		lembra: lembra,
		aplica: aplica,
		inicia: inicia
	};
})(window);
