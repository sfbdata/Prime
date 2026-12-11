<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Teclado e colar na janela Nova Pasta do Expediente, desenho "03 - EXPEDIENTE - VS 09.12.26" (`nTecla`, `nAcaoTecla`,
 * `focarCampo`, `_esc`, `_dn`, `onNCli`). O script é lido como folha: sem navegador no PHPUnit, o que se prova é o
 * caminho de cada comportamento.
 */
#[CoversNothing]
#[Group('expediente')]
final class NovaPastaTecladoJsTest extends TestCase
{
    private const JS  = __DIR__ . '/../../../public/js/expediente-lista.js';
    private const CSS = __DIR__ . '/../../../public/css/expediente-lista-12.css';

    #[TestDox('setas andam só nas sugestões, em ciclo com a posição "nenhuma", e Enter escolhe a realçada')]
    public function testSetasEEnterNasSugestoes(): void
    {
        self::assertStringContainsString("lista.querySelectorAll('.exp-nova-item')", $this->funcao('itensDaLista'));
        $tecla = $this->funcao('teclaNoNome');
        self::assertStringContainsString("foco = (foco + (e.key === 'ArrowDown' ? 1 : -1) + n + 1) % (n + 1);", $tecla);
        self::assertStringContainsString('if (n && foco) { itens[foco - 1].click(); return; }', $tecla);
        self::assertStringContainsString('salvarSePronto();', $tecla);
        self::assertStringContainsString("cliente.addEventListener('keydown', teclaNoNome);", $this->js());

        $realcar = $this->funcao('realcar');
        self::assertStringContainsString("classList.toggle('is-foco', ativo)", $realcar);
        self::assertStringContainsString("setAttribute('aria-selected'", $realcar);
        self::assertStringContainsString('.exp-nova-item:hover, .exp-nova-item.is-foco { background: #eef6fb; }', (string) file_get_contents(self::CSS));
    }

    #[TestDox('a lista nova, a lista fechada e digitar zeram o realce')]
    public function testListaZeraOFoco(): void
    {
        self::assertStringContainsString('foco = 0;', $this->funcao('fecharLista'));
        self::assertStringContainsString('foco = 0;', $this->funcao('desenharLista'));
        $digitar = $this->trecho("cliente.addEventListener('input', function () {", 'limparEscolha();');
        self::assertStringContainsString("foco = 0;\n        realcar(itensDaLista());", $digitar, 'digitar tira o realce antes da lista nova');
    }

    #[TestDox('Enter salva nos campos só com as conferências do Salvar passadas; os dígitos não bloqueiam mais')]
    public function testEnterSalvaSePronto(): void
    {
        $salvar = $this->funcao('salvarSePronto');
        self::assertStringContainsString('if (!salvar.disabled) { form.requestSubmit(salvar); }', $salvar);
        $js = $this->js();
        self::assertStringContainsString("acao.addEventListener('keydown', enterSalvaSePronto);", $js);
        self::assertStringContainsString("dig.addEventListener('keydown', enterSalvaSePronto);", $js);
        self::assertStringContainsString("novoEl.input.addEventListener('keydown', enterSalvaSePronto);", $js);
        self::assertStringNotContainsString("if (e.key === 'Enter') { e.preventDefault(); } });", $js);
        /* O Salvar continua com a regra das conferências. */
        self::assertStringContainsString("salvar.disabled = !tem || carregando || (!!sel && conf !== 'ok') || (novo && !novoLiberado());", $js);
    }

    #[TestDox('o cursor vai aos 3 dígitos depois de escolher e ao documento em "cadastrar novo"')]
    public function testFocoDepoisDeEscolher(): void
    {
        self::assertStringContainsString("focarCampo(painel.querySelector('.exp-nova-conf-dig'));", $this->funcao('escolher'));
        self::assertStringContainsString("cad.addEventListener('click', function () { abrirNovo(); focarCampo(novoEl.input); });", $this->js());
        self::assertStringContainsString('el.select()', $this->funcao('focarCampo'));
    }

    #[TestDox('Esc fecha primeiro a lista, na captura, antes de o Bootstrap fechar a janela; clicar fora fecha a lista')]
    public function testEscEmCamadasECliqueFora(): void
    {
        $js  = $this->js();
        $esc = $this->trecho("modal.addEventListener('keydown', function (e) {", '}, true);');
        self::assertStringContainsString("if (e.key !== 'Escape' || lista.hidden) { return; }", $esc);
        self::assertStringContainsString('e.stopImmediatePropagation();', $esc);
        self::assertStringContainsString('fecharLista();', $esc);
        self::assertStringContainsString("if (!lista.hidden && !lista.contains(e.target)) { fecharLista(); }", $js);
    }

    #[TestDox('colar CPF/CNPJ no nome: cadastro visível vai direto nele; senão abre o cadastro novo com o documento formatado')]
    public function testColarDocumento(): void
    {
        $colado = $this->funcao('documentoColado');
        self::assertStringContainsString('documentoValido(d) ? d : \'\'', $colado);

        $colar = $this->funcao('aoColarNoNome');
        self::assertStringContainsString('v.slice(0, cliente.selectionStart) + colado + v.slice(cliente.selectionEnd)', $colar, 'vale o campo inteiro: nome digitado impede o atalho');
        self::assertStringContainsString('e.preventDefault();', $colar);
        self::assertStringContainsString('consultarDocumento(d)', $colar);
        self::assertStringContainsString('if (ex && !ex.oculto && ex.id) { escolher({ id: ex.id, nome: ex.nome }); return; }', $colar);
        self::assertStringContainsString('novoPorDoc = true;', $colar);
        self::assertStringContainsString('novoEl.input.value = mascaraDoc(d);', $colar);
        self::assertStringContainsString("cliente.addEventListener('paste', aoColarNoNome);", $this->js());
        self::assertStringContainsString("data-url-documento", $this->funcao('consultarDocumento'));
    }

    #[TestDox('depois de colar um documento novo, digitar o nome não fecha o cadastro novo; Cancelar e reabrir zeram')]
    public function testNomeDepoisDoDocumentoColado(): void
    {
        self::assertStringContainsString('if (novo && novoPorDoc) { atualizarNovo(); pintar(); return; }', $this->js());
        self::assertStringContainsString('novoPorDoc = false;', $this->funcao('limparNovo'));
    }

    private function js(): string
    {
        $js     = (string) file_get_contents(self::JS);
        $inicio = strpos($js, "var modal = document.querySelector('#modalNovaPasta.exp-nova');");
        self::assertNotFalse($inicio, 'o bloco da Nova Pasta existe');

        return substr($js, $inicio);
    }

    private function funcao(string $nome): string
    {
        $js     = $this->js();
        $inicio = strpos($js, 'function ' . $nome . '(');
        self::assertNotFalse($inicio, "a função {$nome} existe");
        $fim = strpos($js, "\n    }\n", $inicio);
        self::assertNotFalse($fim);

        return substr($js, $inicio, $fim - $inicio);
    }

    private function trecho(string $de, string $ate): string
    {
        $js     = $this->js();
        $inicio = strpos($js, $de);
        self::assertNotFalse($inicio, "o trecho {$de} existe");
        $fim = strpos($js, $ate, $inicio);
        self::assertNotFalse($fim);

        return substr($js, $inicio, $fim - $inicio);
    }
}
