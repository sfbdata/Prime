<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Mapa das Sedes: achar o lugar pelo nome (pedido M3 do Farlei, 01/12), com o Nominatim do OpenStreetMap e dentro da
 * política de uso dele; sugestões enquanto se digita pelo Photon da komoot (pedido M10, 02/12). PHPUnit não executa
 * JavaScript (e o container não tem node): o teste lê o módulo e o script da tela e trava o arranjo. O comportamento
 * (URL, resumo, fila de 1 pedido por segundo, resposta guardada; espera de 300 ms, cancelamento, resposta velha jogada
 * fora, filtro do Brasil) foi rodado no node do host fora da suíte.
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
        self::assertSame(2, substr_count($modulo, 'fetch('), 'um fetch na fila do Nominatim e um no Photon');
        self::assertStringContainsString('const espera = ultimoPedido + INTERVALO_MINIMO_MS - Date.now();', $modulo);
        self::assertStringContainsString('if (guardadas.has(url)) return Promise.resolve(guardadas.get(url));', $modulo);
        self::assertStringNotContainsString('nominatim', strtolower(self::tela()), 'a tela não chama o Nominatim por fora da fila');
    }

    #[TestDox('Digitar pede sugestões ao Photon e nunca ao Nominatim; o Nominatim só no Buscar ou no Enter')]
    public function testDigitarNaoBuscaNoNominatim(): void
    {
        $tela = self::tela();
        $inicio = (int) strpos($tela, "cepInput.addEventListener('input'");
        $aoDigitar = substr($tela, $inicio, (int) strpos($tela, "\n            });", $inicio) - $inicio);

        self::assertStringContainsString('sugestoes.digitar(this.value, centroDoMapa());', $aoDigitar, 'controle: o trecho é o do input');
        self::assertStringContainsString('escolha.desmarcar();', $aoDigitar, 'o Enter não escolhe linha do texto anterior');

        self::assertStringNotContainsString('searchAddress', $aoDigitar);
        self::assertStringNotContainsString('buscarLugares', $aoDigitar);
        self::assertStringContainsString("btnCepSearch.addEventListener('click', searchAddress);", $tela);
    }

    #[TestDox('Sugestões: Photon com até 8 lugares, caixa do Brasil, preferência pelo meio do mapa e só o que é do Brasil')]
    public function testUrlDasSugestoes(): void
    {
        $modulo = self::modulo();

        self::assertStringContainsString("const URL_PHOTON = 'https://photon.komoot.io/api/';", $modulo);
        self::assertStringContainsString("const CAIXA_BRASIL = '-74.1,-33.9,-28.6,5.4';", $modulo);
        foreach (["'limit=' + MAXIMO_DE_RESULTADOS", "'bbox=' + CAIXA_BRASIL", "'lat=' + centro.lat.toFixed(2)", "'lon=' + centro.lon.toFixed(2)"] as $parametro) {
            self::assertStringContainsString($parametro, $modulo);
        }
        self::assertStringContainsString(".toUpperCase() === 'BR')", $modulo);
        self::assertStringNotContainsString('photon.komoot', strtolower(self::tela()), 'a tela não chama o Photon por fora do módulo');
    }

    #[TestDox('Sugestões: 300 ms depois da última tecla, a partir de 3 letras, pedido anterior cancelado, resposta guardada e resposta velha jogada fora')]
    public function testUsoJustoDoPhoton(): void
    {
        $modulo = self::modulo();

        self::assertStringContainsString('const ESPERA_AO_DIGITAR_MS = 300;', $modulo);
        self::assertStringContainsString('const MINIMO_PARA_SUGERIR = 3;', $modulo);
        self::assertStringContainsString('if (limpo.length < MINIMO_PARA_SUGERIR || pareceCep(limpo)) {', $modulo, 'CEP segue no Buscar');
        self::assertStringContainsString("function cancelar() {\n      clearTimeout(espera);\n      espera = null;\n      vez++;", $modulo, 'cancelar invalida a resposta em voo');
        self::assertStringContainsString('if (controle) controle.abort();', $modulo);
        self::assertStringContainsString('signal: sinal', $modulo);
        self::assertStringContainsString('if (sugestoesGuardadas.has(url)) {', $modulo);
        self::assertStringContainsString('if (minha === vez) entregar(lugares);', $modulo);
        self::assertStringContainsString('if (minha === vez) avisos.aoErro();', $modulo);
    }

    #[TestDox('Sugestões na tela: lista sem linha marcada, carregando discreto, aviso de vazio e de erro, e o Buscar cancela a sugestão pendente')]
    public function testSugestoesNaTela(): void
    {
        $tela = self::tela();

        self::assertStringContainsString('escolha.mostrar(lugares, false);', $tela);
        self::assertStringContainsString('if (ativo < 0) return false;', self::modulo(), 'Enter sem seta vai para o Buscar');
        self::assertStringContainsString('<span id="sede-busca-carregando" class="spinner-border sbl-carregando" role="status"', $tela);
        self::assertStringContainsString("carregando.hidden = !sim;", $tela);
        self::assertStringContainsString("Busca.t('sugestoes_vazio')", $tela);
        self::assertStringContainsString("Busca.t('sugestoes_erro')", $tela);
        self::assertStringContainsString('if (document.activeElement !== cepInput || btnCepSearch.disabled) return;', $tela, 'resposta depois de sair do campo ou durante o Buscar não reabre a lista');
        self::assertSame(3, substr_count($tela, 'btnCepSearch.disabled) return;') - 1, 'mostrar, vazio e erro respeitam o Buscar em andamento');
        self::assertStringContainsString("const escolha = Busca.criarLista(listaLugares, cepInput, function (lugar) {\n                sugestoes.cancelar();", $tela, 'escolher cancela a sugestão pendente');
        self::assertStringContainsString('<div id="cep-search-feedback" class="cep-feedback" aria-live="polite"></div>', $tela);
        self::assertStringContainsString("li.addEventListener('mousemove'", self::modulo(), 'lista nova sob o mouse parado não vem marcada');
        self::assertStringNotContainsString("'mouseenter'", self::modulo());

        $inicio = (int) strpos($tela, 'async function searchAddress()');
        $buscar = substr($tela, $inicio, (int) strpos($tela, 'btnCepSearch.disabled = true;', $inicio) - $inicio);
        self::assertStringContainsString('sugestoes.cancelar();', $buscar);
        self::assertStringContainsString('sugestoes.cancelar();', substr($tela, (int) strpos($tela, "cepInput.addEventListener('blur'"), 120));
    }

    #[TestDox('Com letra no campo, a máscara do CEP não apaga o texto; o campo aceita nome de lugar')]
    public function testMascaraSoParaCep(): void
    {
        $tela = self::tela();

        self::assertStringContainsString('if (Busca.pareceCep(this.value)) {', $tela);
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
        self::assertStringContainsString("function mostrar(novos, marcarPrimeiro = true) {\n      clearTimeout(adiado);", $modulo);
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
