<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Spec `ponto-sem-gps-rede-do-escritorio.md` §4.3: o toque sem posição na tela do Ponto. Com internet, o toque comum vai
 * ao servidor sem coordenada (T1), e a recusa por falta de posição abre a tela vermelha de hoje; sem internet, ou no
 * toque do trabalho externo, a tela vermelha direto, e nada vai para a fila sem posição (T2).
 *
 * Lido no texto do script (o container não tem node; o smoke no navegador é do dono), como os outros testes de JS da
 * tela do Ponto.
 */
#[CoversNothing]
#[Group('ponto')]
final class BatidaSemPosicaoPelaRedeJsTest extends TestCase
{
    private static function tela(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../templates/ponto/index.html.twig');
    }

    private static function clique(): string
    {
        return self::corpo(self::tela(), "btnPonto.addEventListener('click', async function() {");
    }

    /** Corpo de uma função, delimitado por contagem de chaves a partir da assinatura. */
    private static function corpo(string $fonte, string $assinatura): string
    {
        $inicio = strpos($fonte, $assinatura);
        self::assertIsInt($inicio, 'faltou: ' . $assinatura);
        $abre = strpos($fonte, '{', $inicio);
        self::assertIsInt($abre);

        $profundidade = 0;
        for ($i = $abre, $n = strlen($fonte); $i < $n; $i++) {
            if ($fonte[$i] === '{') {
                $profundidade++;
            } elseif ($fonte[$i] === '}' && --$profundidade === 0) {
                return substr($fonte, $inicio, $i - $inicio + 1);
            }
        }

        self::fail('o corpo não fecha: ' . $assinatura);
    }

    #[TestDox('T2: sem posição, a tela vermelha direto só sem internet ou no toque do trabalho externo; com internet, o toque comum segue')]
    public function testTelaVermelhaDiretoSoSemInternetOuExterno(): void
    {
        $clique = self::clique();

        self::assertStringContainsString('const semPosicao = !currentLocation && !dispensaLocalizacao;', $clique);
        self::assertMatchesRegularExpression(
            '/if \(\(externo !== null \|\| navigator\.onLine === false\) && !dispensaLocalizacao && !currentLocation\) \{\s+'
            . 'mostrarFalhaDoToque\(externo !== null \? externo\.tipo : tipoRegistro\.value, TITULO_SEM_LOCALIZACAO, DETALHE_SEM_LOCALIZACAO, \[\], externo\);\s+return;/',
            $clique,
        );
        self::assertLessThan(strpos($clique, 'iniciarValidacaoDoToque(payload.tipo);'), strpos($clique, 'const semPosicao ='), 'decidido no toque, antes de a validação abrir');
    }

    #[TestDox('T1: sem posição, o corpo vai sem latitude, longitude e precisão; a leitura do GPS do toque fica de fora')]
    public function testSemPosicaoVaiSemCoordenada(): void
    {
        $clique = self::clique();

        self::assertMatchesRegularExpression('/if \(!dispensaLocalizacao && !semPosicao\) \{\s+let latitude = currentLocation\.latitude;/', $clique);
        self::assertSame(1, substr_count($clique, 'payload.latitude ='), 'a latitude só entra no corpo dentro do bloco do GPS');
        self::assertSame(1, substr_count($clique, 'payload.precisaoGps ='));
        // A cerca da tela não para o toque sem posição: `avaliarPosicao(null)` é 'indeterminado' e quem decide é o servidor.
        self::assertStringContainsString("if (!posicao || sedes.length === 0) {\n            return { situacao: 'indeterminado'", (string) file_get_contents(__DIR__ . '/../../../public/js/ponto-batida.js'));
    }

    #[TestDox('T2: sem internet, a sem posição tem a tela vermelha antes da fila e do envio; a fila recusa o corpo sem posição quando a cerca vale')]
    public function testSemPosicaoNuncaVaiParaAFila(): void
    {
        $clique = self::clique();
        $semInternet = strpos($clique, "if (semPosicao && navigator.onLine === false && falhaSemLocalizacao(payload.tipo)) {\n                return;\n            }");
        self::assertIsInt($semInternet);
        self::assertLessThan(strpos($clique, 'if (navigator.onLine === false && await guardarNaFila(payload)) {'), $semInternet, 'antes da fila');
        self::assertLessThan(strpos($clique, 'PontoBatida.enviarBatida('), $semInternet, 'antes do envio: nada sai');

        self::assertMatchesRegularExpression(
            '/^async function guardarNaFila\(payload\) \{\s+if \(semPosicaoNoCorpo\(payload\)\) \{\s+return false;/',
            self::corpo(self::tela(), 'async function guardarNaFila(payload) {'),
            'a primeira coisa da fila: o envio sem resposta da sem posição segue o aviso de hoje, sem afirmar que não entrou',
        );
        self::assertStringContainsString(
            'return !dispensaLocalizacao && (payload.latitude === undefined || payload.longitude === undefined);',
            self::corpo(self::tela(), 'function semPosicaoNoCorpo(payload) {'),
            'home office e geolocalização desligada continuam indo para a fila sem posição, como hoje',
        );
    }

    #[TestDox('T1: a recusa do servidor por falta de posição abre a tela vermelha de hoje; as outras recusas seguem os caminhos de hoje')]
    public function testRecusaSemPosicaoAbreATelaVermelhaDeHoje(): void
    {
        $clique = self::clique();
        $ramo = strpos($clique, "if (semPosicao && resultado.tipo === 'recusa' && resultado.status === 422 && resultado.mensagem === RECUSA_SEM_POSICAO && falhaSemLocalizacao(payload.tipo)) {\n                return;\n            }");
        self::assertIsInt($ramo);
        self::assertLessThan($ramo, (int) strpos($clique, "if (resultado.tipo === 'recusa' && recusaDaFacial(resultado)) {"), 'depois do alerta e da facial, que seguem os caminhos de hoje');
        self::assertLessThan(strpos($clique, "mostrarFalhaDoToque(payload.tipo, resultado.mensagem, '', [], externo);"), $ramo, 'antes da recusa genérica');

        self::assertStringContainsString(
            'mostrarFalhaDoToque(tipo, TITULO_SEM_LOCALIZACAO, DETALHE_SEM_LOCALIZACAO, [], null);',
            self::corpo(self::tela(), 'function falhaSemLocalizacao(tipo) {'),
            'o mesmo título, o mesmo detalhe e os mesmos botões da tela vermelha de hoje',
        );
    }

    #[TestDox('T1: a tela reconhece a recusa pelo mesmo texto do sistema que o servidor responde')]
    public function testTextoDaRecusaEOMesmoDoServidor(): void
    {
        self::assertStringContainsString("const RECUSA_SEM_POSICAO = '{{ 'ponto_servidor.ponto.geo_obrigatoria'|trans|e('js') }}';", self::tela());
        self::assertStringContainsString("'ponto_servidor.ponto.geo_obrigatoria'", (string) file_get_contents(__DIR__ . '/../../../src/Ponto/Controller/PontoController.php'));

        $catalogo = Yaml::parseFile(__DIR__ . '/../../../translations/ponto_servidor/messages+intl-icu.pt_BR.yaml');
        self::assertSame('Geolocalização é obrigatória para registrar o ponto.', $catalogo['ponto_servidor']['ponto']['geo_obrigatoria'] ?? null);
    }

    #[TestDox('T5: o atalho do cabeçalho não muda nesta entrega')]
    public function testAtalhoDoCabecalhoNaoMuda(): void
    {
        $atalho = (string) file_get_contents(__DIR__ . '/../../../public/js/presenca-ponto.js');

        self::assertStringNotContainsString('RECUSA_SEM_POSICAO', $atalho);
        self::assertStringNotContainsString('semPosicao', $atalho);
    }
}
