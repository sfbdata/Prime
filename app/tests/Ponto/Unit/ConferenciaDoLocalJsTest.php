<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Spec `ponto-sem-gps-rede-do-escritorio.md` §5.3: a conferência do local na tela do Ponto. Depois da batida aceita pela
 * rede, a tela lê o GPS por 10 minutos com uma busca própria (K1), manda a leitura sem ação da pessoa (K2), no máximo 3
 * envios, só repetindo na resposta `incerta` ou na falha de rede (K3, K4), e não mostra nada (K5).
 *
 * Lido no texto do script (o container não tem node; o smoke no navegador é do dono), como os outros testes de JS da
 * tela do Ponto.
 */
#[CoversNothing]
#[Group('ponto')]
final class ConferenciaDoLocalJsTest extends TestCase
{
    private static function modulo(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/ponto-batida.js');
    }

    private static function tela(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../templates/ponto/index.html.twig');
    }

    /** Corpo de uma função, delimitado por contagem de chaves a partir da assinatura. */
    private static function corpo(string $assinatura, ?string $fonte = null): string
    {
        $fonte ??= self::tela();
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

    #[TestDox('K1: a conferência começa no sucesso do toque, só com data.pelaRede e o id da batida, com busca própria por 10 minutos')]
    public function testComecaSoNaBatidaPelaRede(): void
    {
        $tela = self::tela();
        $inicio = self::corpo('function iniciarConferenciaDoLocal(dados) {');

        $confirmada = self::corpo('function registrarBatidaConfirmada(tipoDoToque, dados) {');
        self::assertMatchesRegularExpression('/try \{\s+iniciarConferenciaDoLocal\(gravada\);\s+\} catch \(e\) \{/', $confirmada, 'o erro da conferência não chega ao aviso da batida');
        self::assertSame(1, substr_count($tela, 'iniciarConferenciaDoLocal(gravada)'), 'só a batida confirmada começa a conferência');
        self::assertSame(1, substr_count($tela, 'registrarBatidaConfirmada(payload.tipo, resultado.data && resultado.data.data);'), 'e ela só é confirmada no sucesso do toque');
        self::assertStringContainsString("dados.pelaRede !== true || !Number.isInteger(dados.id)", $inicio);
        self::assertStringContainsString('const CONFERENCIA_DO_LOCAL_PRAZO_MS = 10 * 60 * 1000;', $tela);
        self::assertStringContainsString('setTimeout(() => pararConferenciaDoLocal(conferencia), CONFERENCIA_DO_LOCAL_PRAZO_MS);', $inicio);
        self::assertStringContainsString('conferencia.idDoWatch = navigator.geolocation.watchPosition(', $inicio);
        self::assertStringNotContainsString('idDoWatch = navigator', str_replace('conferencia.idDoWatch = navigator', '', $inicio), 'a busca da tela (`idDoWatch`) não é tocada');
        self::assertStringContainsString("const URL_DA_CONFERENCIA_DO_LOCAL = '{{ path('ponto_batida_conferencia', {id: 0}) }}';", $tela);
    }

    #[TestDox('K2: a leitura vai por POST JSON à rota da batida, com latitude, longitude e precisão, sem mudar a tela')]
    public function testEnviaALeituraSemMudarATela(): void
    {
        $envio = self::corpo('async function enviarConferenciaDoLocal(conferencia, posicao) {');

        $noModulo = self::corpo('async function enviarConferenciaDoLocal(url, leitura) {', self::modulo());

        self::assertStringContainsString('await PontoBatida.enviarConferenciaDoLocal(', $envio);
        self::assertStringContainsString("URL_DA_CONFERENCIA_DO_LOCAL.replace('/0/', '/' + conferencia.id + '/'),", $envio);
        self::assertStringContainsString('latitude: posicao.coords.latitude, longitude: posicao.coords.longitude, precisaoGps: posicao.coords.accuracy', $envio);
        self::assertStringNotContainsString('fetch(', $envio, 'o envio mora no módulo, que tem o prazo');
        self::assertStringContainsString("method: 'POST'", $noModulo);
        self::assertStringContainsString("'X-Requested-With': 'XMLHttpRequest'", $noModulo);
        self::assertStringContainsString('body: JSON.stringify({ latitude: leitura.latitude, longitude: leitura.longitude, precisaoGps: leitura.precisaoGps }),', $noModulo);
        self::assertStringContainsString('setTimeout(() => abortoDoEnvio.abort(), ENVIO_PRAZO_MS);', $noModulo, 'conexão pendurada não prende a conferência');
        self::assertStringContainsString('signal: abortoDoEnvio.signal', $noModulo);
        self::assertStringContainsString('enviarConferenciaDoLocal,', self::modulo(), 'a função sai no `PontoBatida`');
        // K5: nenhum aviso, nenhum elemento da tela.
        foreach (['document.', 'mostrar', 'BJ_T', 'innerHTML', 'textContent', 'classList'] as $daTela) {
            self::assertStringNotContainsString($daTela, $envio, 'a conferência é silenciosa: ' . $daTela);
        }
    }

    #[TestDox('K3 e K4: no máximo 3 envios; só a resposta incerta e a falha de rede tentam de novo; nada vai para a fila')]
    public function testTresEnviosSoComIncertaOuFalhaDeRede(): void
    {
        $tela = self::tela();
        $envio = self::corpo('async function enviarConferenciaDoLocal(conferencia, posicao) {');

        self::assertStringContainsString('const CONFERENCIA_DO_LOCAL_MAXIMO_DE_ENVIOS = 3;', $tela);
        self::assertStringContainsString('if (conferencia.parada || conferencia.enviando ||', $envio, 'um envio por vez');
        $noModulo = self::corpo('async function enviarConferenciaDoLocal(url, leitura) {', self::modulo());
        self::assertLessThan(strpos($envio, 'await PontoBatida.enviarConferenciaDoLocal('), strpos($envio, 'conferencia.envios++;'), 'o envio conta antes de sair: a falha de rede também conta');
        self::assertStringContainsString("return !!(corpo && corpo.data && corpo.data.resultado === 'incerta');", $noModulo);
        self::assertMatchesRegularExpression('/\} catch \(erro\) \{\s+return true;/', $noModulo);
        self::assertMatchesRegularExpression(
            '/if \(!tentarDeNovo \|\| conferencia\.envios >= CONFERENCIA_DO_LOCAL_MAXIMO_DE_ENVIOS\) \{\s+pararConferenciaDoLocal\(conferencia\);/',
            $envio,
        );
        self::assertStringNotContainsString('PontoFila', $envio, 'K4: nada vai para a fila sem internet');
        self::assertStringNotContainsString('guardar', $envio);
    }

    #[TestDox('K1: com a pessoa parada, a tela pede uma posição nova a cada 30 segundos; e cada batida tem a conferência dela')]
    public function testReleituraComAPessoaParada(): void
    {
        $tela = self::tela();
        $inicio = self::corpo('function iniciarConferenciaDoLocal(dados) {');

        self::assertStringContainsString('const CONFERENCIA_DO_LOCAL_INTERVALO_MS = 30000;', $tela);
        $releitura = self::corpo('function relerPosicaoDaConferencia(conferencia) {');
        self::assertStringContainsString('agendarReleituraDaConferencia(conferencia);', $inicio);
        self::assertStringContainsString(
            'conferencia.releitura = setTimeout(() => relerPosicaoDaConferencia(conferencia), CONFERENCIA_DO_LOCAL_INTERVALO_MS);',
            self::corpo('function agendarReleituraDaConferencia(conferencia) {'),
        );
        self::assertMatchesRegularExpression('/if \(conferencia\.parada\) \{\s+return;\s+\}\s+agendarReleituraDaConferencia\(conferencia\);/', $releitura, 'parada, não remarca');
        self::assertStringContainsString('if (conferencia.enviando || Date.now() < conferencia.proximoEnvio) {', $releitura, 'o GPS não liga à toa');
        self::assertStringContainsString('navigator.geolocation.getCurrentPosition(', $releitura);
        self::assertStringContainsString('timeout: CONFERENCIA_DO_LOCAL_INTERVALO_MS }', $releitura);
        self::assertMatchesRegularExpression('/\} catch \(e\) \{\s+pararConferenciaDoLocal\(conferencia\);/', $releitura, 'o erro síncrono da API encerra a conferência');
        self::assertStringNotContainsString('pararConferenciaDoLocal(conferenciaDoLocal)', $tela, 'a batida nova não desliga a conferência da anterior');
    }

    #[TestDox('Parar a conferência desliga só a busca dela e o prazo')]
    public function testPararDesligaSoABuscaDaConferencia(): void
    {
        $parar = self::corpo('function pararConferenciaDoLocal(conferencia) {');

        self::assertStringContainsString('navigator.geolocation.clearWatch(conferencia.idDoWatch);', $parar);
        self::assertStringContainsString('clearTimeout(conferencia.prazo);', $parar);
        self::assertStringContainsString('clearTimeout(conferencia.releitura);', $parar);
        self::assertStringNotContainsString('clearWatch(idDoWatch)', $parar);
    }
}
