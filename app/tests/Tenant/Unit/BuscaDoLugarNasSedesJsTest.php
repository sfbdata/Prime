<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Mapa das Sedes: achar o lugar pelo nome (pedido M3 do Farlei, 01/12), com o Nominatim do OpenStreetMap e dentro da
 * política de uso dele. PHPUnit não executa JavaScript (e o container não tem node): o teste lê o módulo e o script da
 * tela e trava o arranjo. O comportamento (URL, resumo, fila de 1 pedido por segundo, resposta guardada) foi rodado no
 * node do host fora da suíte.
 */
#[CoversNothing]
final class BuscaDoLugarNasSedesJsTest extends TestCase
{
    private static function modulo(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/sedes-busca-lugar.js');
    }

    private static function tela(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../templates/tenant/sedes.html.twig');
    }

    #[TestDox('A busca livre pede até 8 lugares no Brasil, em português, preferindo a área do mapa aberto sem excluir o resto')]
    public function testUrlDaBusca(): void
    {
        $modulo = self::modulo();

        self::assertStringContainsString("const URL_NOMINATIM = 'https://nominatim.openstreetmap.org/search';", $modulo);
        self::assertStringContainsString('const MAXIMO_DE_RESULTADOS = 8;', $modulo);
        foreach (["'countrycodes=br'", "'accept-language=pt-BR'", "'format=jsonv2'", "'bounded=0'"] as $parametro) {
            self::assertStringContainsString($parametro, $modulo);
        }
        self::assertStringContainsString('montarUrl(texto, MAXIMO_DE_RESULTADOS, vista)', $modulo);
    }

    #[TestDox('Política do Nominatim: todo pedido passa pela fila de no mínimo 1,1 s e a resposta repetida vem da memória')]
    public function testUmPedidoPorSegundo(): void
    {
        $modulo = self::modulo();

        self::assertStringContainsString('const INTERVALO_MINIMO_MS = 1100;', $modulo);
        self::assertSame(1, substr_count($modulo, 'fetch('), 'um único fetch, dentro da fila');
        self::assertStringContainsString('const espera = ultimoPedido + INTERVALO_MINIMO_MS - Date.now();', $modulo);
        self::assertStringContainsString('if (guardadas.has(url)) return Promise.resolve(guardadas.get(url));', $modulo);
        self::assertStringNotContainsString('nominatim', strtolower(self::tela()), 'a tela não chama o Nominatim por fora da fila');
    }

    #[TestDox('Sem autocompletar: digitar não busca, só o Buscar ou o Enter')]
    public function testDigitarNaoBusca(): void
    {
        $tela = self::tela();
        $inicio = (int) strpos($tela, "cepInput.addEventListener('input'");
        $aoDigitar = substr($tela, $inicio, (int) strpos($tela, "\n            });", $inicio) - $inicio);

        self::assertStringContainsString('escolha.fechar();', $aoDigitar, 'controle: o trecho é o do input');

        self::assertStringNotContainsString('searchAddress', $aoDigitar);
        self::assertStringNotContainsString('buscarLugares', $aoDigitar);
        self::assertStringContainsString("btnCepSearch.addEventListener('click', searchAddress);", $tela);
    }

    #[TestDox('Com letra no campo, a máscara do CEP não apaga o texto; o campo aceita nome de lugar')]
    public function testMascaraSoParaCep(): void
    {
        $tela = self::tela();

        self::assertStringContainsString('if (!Busca.pareceCep(this.value)) return;', $tela);
        self::assertStringNotContainsString('maxlength="9"', $tela);
        self::assertStringContainsString("'escritorio.sedes.lugar_cep_ou_endereco'|trans", $tela);
    }

    #[TestDox('Vários lugares viram uma lista para escolher; um só leva o marcador direto')]
    public function testListaParaEscolher(): void
    {
        $tela = self::tela();

        self::assertStringContainsString('<ul id="sede-busca-resultados" class="sbl-lista" role="listbox" hidden></ul>', $tela);
        self::assertStringContainsString('if (lugares.length === 1) {', $tela);
        self::assertStringContainsString('escolha.mostrar(lugares);', $tela);
        self::assertStringContainsString('if (escolha.teclar(e)) return;', $tela, 'setas, Enter e Esc na lista');
    }

    #[TestDox('Sair do campo fecha a lista depois de um instante, e a lista nova (clique no Buscar) cancela esse fechamento')]
    public function testSaidaDoCampoNaoFechaListaNova(): void
    {
        $modulo = self::modulo();

        self::assertStringContainsString('escolha.fecharDepois();', self::tela());
        self::assertStringContainsString("function mostrar(novos) {\n      clearTimeout(adiado);", $modulo);
        self::assertStringContainsString('adiado = setTimeout(fechar, 150);', $modulo);
        self::assertStringContainsString('if (btnCepSearch.disabled) return;', self::tela(), 'uma busca por vez, também pelo Enter');
    }

    #[TestDox('O nome do lugar vem de terceiros: entra na lista só por textContent')]
    public function testNomeSoComoTexto(): void
    {
        $modulo = self::modulo();

        self::assertStringNotContainsString('innerHTML', $modulo);
        self::assertStringContainsString('nome.textContent = lugar.nome;', $modulo);
        self::assertStringContainsString('endereco.textContent = lugar.endereco;', $modulo);
    }
}
