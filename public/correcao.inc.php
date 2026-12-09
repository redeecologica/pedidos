<?php
// PEÇAS DE TELA DA CORREÇÃO NA AVALIAÇÃO (até 31/12/2026): o aviso do prazo, o botão "excluir" com a
// confirmação na própria linha, a correção da abertura e o selo de valor que ainda poderá ser
// alterado. As cinco telas que listam lançamentos usam estas funções, para não divergirem.
//
// Só define funções: incluir não escreve nada na tela. Quem decide o que pode é financeiro.inc.php
// (apagaveis, edita_*); aqui só se desenha. A tela pergunta a apagaveis() se mostra o botão, e o
// endpoint pergunta de novo — esconder o botão é conveniência, não trava.
//
// Spec: docs/superpowers/specs/2026-11-30-correcao-na-avaliacao-design.md


// O aviso no topo das telas, só enquanto a correção está aberta. A data vem da constante, para o
// texto acompanhar se o prazo for prorrogado. Depois do prazo vem o congelamento dos valores
// passados dos cestantes, e o aviso já diz isso. O texto é longo para o celular, então sai em letra
// um pouco menor que a da tela (13px em vez de 14px) e com menos margem interna.
//
// $hoje ('Y-m-d') existe para os testes, como em correcao_livre().
function aviso_da_correcao_livre($hoje = null)
{
	if (!correcao_livre($hoje)) return;

	$ate = date('d/m', strtotime(CORRECAO_LIVRE_ATE));
	echo('<div class="alert alert-info cna-aviso" style="font-size: 13px; padding: 10px 15px;">Até ' . h($ate)
	   . ', lançamentos podem ser corrigidos ou excluídos. Depois dessa data, adotaremos um padrão de '
	   . 'congelamento para evitar mudanças em valores passados de débitos e créditos de cestantes.</div>');
}


// O botão "excluir" e, escondida na mesma linha, a confirmação: motivo opcional, "Excluir" e "Não
// excluir". Na tela é "excluir", e não "apagar": ao lado de um pagamento, "apagar" se lia como "a
// pagar" (09/12/2026). O endpoint e os nomes internos continuam com "apagar".
//
// NENHUM ENTER CONFIRMA: o campo do motivo engole o Enter (cna-sem-enter), porque um Enter ali
// excluiria um lançamento com uma tecla só. É o mesmo cuidado da pergunta de repetido em
// Pagamentos Cestantes, e pelo mesmo motivo não há caixa de confirmação do navegador, que já viria
// com "OK" escolhido.
//
// $volta é a URL relativa da página (nome.php?query); redireciona() recusa qualquer outra.
//
// $aviso é o de apagaveis() para a linha (09/12/2026): o pagamento que veio de um aviso diz, na confirmação, o que vai
// acontecer com ele (aviso_ao_excluir()).
function botao_apagar_lancamento($tra_id, $volta, $par_de_passagem = false, $aviso = null)
{
	$id = (int)$tra_id;
	echo('<span class="cna-acao">');
	echo('<button type="button" class="btn btn-link btn-xs cna-abre" data-alvo="cna-ap-' . $id . '"'
	   . ' title="excluir este lançamento (até ' . h(date('d/m', strtotime(CORRECAO_LIVRE_ATE))) . ')">excluir</button>');
	echo('<form method="post" action="apagar_lancamento.php" class="form-inline cna-confirma" id="cna-ap-' . $id . '" hidden>');
	echo('<input type="hidden" name="tra_id" value="' . $id . '" />');
	echo('<input type="hidden" name="volta" value="' . h($volta) . '" />');
	if ($par_de_passagem)
		echo('<small class="text-warning">Este lançamento tem um par na conta de passagem. Exclua o outro também.</small> ');
	$texto_aviso = aviso_ao_excluir($aviso);
	if ($texto_aviso !== null)
		echo('<small class="text-warning">' . h($texto_aviso) . '</small> ');
	echo('<input type="text" name="motivo" maxlength="200" class="form-control input-sm cna-sem-enter"'
	   . ' placeholder="motivo (opcional)" aria-label="motivo para excluir" /> ');
	echo('<button type="submit" class="btn btn-danger btn-xs">Excluir</button> ');
	echo('<button type="button" class="btn btn-default btn-xs cna-fecha">Não excluir</button>');
	echo('</form></span>');
	script_da_correcao();
}


// "corrigir" na linha da abertura (só a Rede) e o campo com o valor como a tela o mostra. Quem
// converte o valor visto no delta do razão é corrigir_abertura.php, pelo tipo da conta.
function formulario_corrigir_abertura($tra_id, $valor_visto, $volta)
{
	$id = (int)$tra_id;
	echo('<span class="cna-acao">');
	echo('<button type="button" class="btn btn-link btn-xs cna-abre" data-alvo="cna-ab-' . $id . '"'
	   . ' title="corrigir o valor da abertura">corrigir</button>');
	echo('<form method="post" action="corrigir_abertura.php" class="form-inline cna-confirma" id="cna-ab-' . $id . '" hidden>');
	echo('<input type="hidden" name="tra_id" value="' . $id . '" />');
	echo('<input type="hidden" name="volta" value="' . h($volta) . '" />');
	echo('<input type="text" name="valor" inputmode="decimal" class="form-control input-sm cna-sem-enter" size="10"'
	   . ' value="' . h(formata_moeda($valor_visto)) . '" aria-label="novo valor da abertura" /> ');
	echo('<button type="submit" class="btn btn-primary btn-xs">Corrigir</button> ');
	echo('<button type="button" class="btn btn-default btn-xs cna-fecha">Não corrigir</button>');
	echo('</form></span>');
	script_da_correcao();
}


// O selo da despesa com valor que ainda poderá ser alterado. O texto muda com o prazo
// (marca_provisoria): depois de 31/12, a marca que sobrou diz "não confirmado".
function selo_provisorio()
{
	$m = marca_provisoria();
	echo(' <span class="label label-warning" title="' . h($m['legenda']) . '">' . h($m['selo']) . '</span>');
}


// O valor digitado como a tela mostra — "1.234,56", "-300,00", "400" —, ou null quando não se lê.
// null, e não zero: um valor ilegível não pode virar uma abertura zerada.
function valor_visto_digitado($txt)
{
	if (!is_string($txt) && !is_int($txt) && !is_float($txt)) return null;
	$txt = str_replace(' ', '', trim((string)$txt));
	if (!preg_match('/^(-?)(\d{1,3}(?:\.\d{3})*|\d+)(?:,(\d{1,2}))?$/', $txt, $m)) return null;

	$valor = (float)(str_replace('.', '', $m[2]) . '.' . (isset($m[3]) && $m[3] !== '' ? $m[3] : '0'));
	return ($m[1] === '-') ? -$valor : $valor;
}


// O script das confirmações na linha, uma vez por página.
function script_da_correcao()
{
	static $saiu = false;
	if ($saiu) return;
	$saiu = true;
?>
<style>
  /* O .btn do Bootstrap põe display:inline-block e vence o atributo hidden (mesma especificidade,
     declarado depois): sem isto o botão que abriu a confirmação continuaria na linha. */
  .cna-acao [hidden] { display: none !important; }
</style>
<script>
  // Correção na avaliação: abre e fecha a confirmação na própria linha. O Enter não confirma.
  $(function () {
    $(document).on("click", ".cna-abre", function () {
      var f = $("#" + $(this).data("alvo"));
      f.prop("hidden", false);
      $(this).prop("hidden", true);
      f.find("input[type=text]").first().trigger("focus");
    });
    $(document).on("click", ".cna-fecha", function () {
      var f = $(this).closest(".cna-confirma");
      f.prop("hidden", true);
      $("[data-alvo='" + f.attr("id") + "']").prop("hidden", false);
    });
    $(document).on("keydown", ".cna-sem-enter", function (e) {
      if (e.key === "Enter" || e.keyCode === 13) e.preventDefault();
    });
  });
</script>
<?php
}
