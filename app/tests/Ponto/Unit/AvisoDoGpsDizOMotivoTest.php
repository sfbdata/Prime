<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O aviso de GPS da tela do ponto diz o motivo do erro (spec `docs/specs/ponto-gps-erro-que-explica.md`).
 * Antes todo erro virava "Permita o acesso à localização", e quem já tinha permitido procurava uma permissão
 * concedida. PHPUnit não executa JavaScript: isto confere o arranjo do fonte; o comportamento é smoke do dono.
 */
#[CoversNothing]
final class AvisoDoGpsDizOMotivoTest extends TestCase
{
    private const CAMINHO_TELA = __DIR__ . '/../../../templates/ponto/index.html.twig';

    private static function tela(): string
    {
        $conteudo = file_get_contents(self::CAMINHO_TELA);
        self::assertNotFalse($conteudo);

        return $conteudo;
    }

    /** Corpo de `function <nome>(...) { ... }`, contando chaves. */
    private static function funcao(string $nome): string
    {
        $tela = self::tela();
        $inicio = strpos($tela, 'function ' . $nome . '(');
        self::assertNotFalse($inicio, $nome . ' não existe');
        $abre = strpos($tela, '{', $inicio);
        self::assertNotFalse($abre);
        $nivel = 0;
        $tamanho = strlen($tela);
        for ($i = $abre; $i < $tamanho; ++$i) {
            if ('{' === $tela[$i]) {
                ++$nivel;
            } elseif ('}' === $tela[$i]) {
                --$nivel;
                if (0 === $nivel) {
                    return substr($tela, $inicio, $i - $inicio + 1);
                }
            }
        }
        self::fail('corpo de ' . $nome . ' não fecha');
    }

    #[TestDox('o texto antigo, igual para todo erro, saiu')]
    public function testTextoUnicoSaiu(): void
    {
        self::assertStringNotContainsString('Permita o acesso à localização', self::tela());
    }

    #[TestDox('erros 2 e 3 têm texto próprio e botão "Tentar de novo"')]
    public function testPosicaoIndisponivelEDemora(): void
    {
        $tela = self::tela();
        self::assertStringContainsString('const GPS_PERMISSAO_NEGADA = 1;', $tela);
        self::assertStringContainsString('const GPS_POSICAO_INDISPONIVEL = 2;', $tela);
        self::assertStringContainsString('const GPS_DEMOROU = 3;', $tela);
        self::assertStringContainsString("BJ_T.t('ponto_cartao.js.gps.indisponivel')", $tela);
        self::assertStringContainsString("BJ_T.t('ponto_cartao.js.gps.demorou')", $tela);

        $erro = self::funcao('erroGps');
        self::assertStringContainsString('codigo === GPS_PERMISSAO_NEGADA', $erro);
        self::assertStringContainsString('codigo === GPS_DEMOROU ? TEXTO_GPS_DEMOROU : TEXTO_GPS_INDISPONIVEL', $erro);
        self::assertStringContainsString("botaoDoGps('btn-gps-tentar', BJ_T.t('ponto_cartao.js.paineis.tentar'), tentarGpsDeNovo)", self::funcao('mostrarErroDeBusca'));
    }

    #[TestDox('erro 1 consulta a permissão e reage à troca')]
    public function testPermissaoNegadaConsultaOEstado(): void
    {
        $explicar = self::funcao('explicarPermissaoNegada');
        self::assertStringContainsString("navigator.permissions.query({ name: 'geolocation' })", $explicar);
        self::assertStringContainsString('status.onchange = () => reagirAPermissao(status.state, false);', $explicar);

        $reagir = self::funcao('reagirAPermissao');
        self::assertStringContainsString("estado === 'prompt'", $reagir);
        self::assertStringContainsString('mostrarPedidoDePermissao();', $reagir);
        self::assertStringContainsString('mostrarPermissaoBloqueada();', $reagir);
        // granted: pela troca busca sozinho; vindo do erro, explica (o aparelho bloqueia) sem laço.
        self::assertMatchesRegularExpression("/estado === 'granted'.*?if \\(vindoDoErro\\) \\{\\s*mostrarErroDeBusca\\(TEXTO_GPS_SISTEMA\\);.*?tentarGpsDeNovo\\(\\);/s", $reagir);
    }

    #[TestDox('"prompt": botão "Permitir localização" que pede a posição (abre a janela do navegador)')]
    public function testPrompt(): void
    {
        $pedido = self::funcao('mostrarPedidoDePermissao');
        self::assertStringContainsString("botaoDoGps('btn-gps-permitir', BJ_T.t('ponto_cartao.js.gps.permitir'), () => {", $pedido);
        self::assertStringContainsString('jaPediuPeloBotao = true;', $pedido);
        self::assertStringContainsString('tentarGpsDeNovo();', $pedido);
        // O erro 1 que volta em "prompt" depois do clique vai ao passo a passo, não ao mesmo botão.
        self::assertStringContainsString("if (estado === 'prompt' && !(vindoDoErro && jaPediuPeloBotao)) {", self::funcao('reagirAPermissao'));
        self::assertStringContainsString('iniciarGps();', self::funcao('tentarGpsDeNovo'));
        self::assertStringContainsString('navigator.geolocation.getCurrentPosition(', self::funcao('iniciarGps'));
    }

    #[TestDox('"denied": passo a passo, com variação para celular')]
    public function testDenied(): void
    {
        $tela = self::tela();
        self::assertStringContainsString("BJ_T.t('ponto_cartao.js.gps.passo_computador_1')", $tela);
        self::assertStringContainsString("BJ_T.t('ponto_cartao.js.gps.passo_computador_2')", $tela);
        self::assertStringContainsString("BJ_T.t('ponto_cartao.js.gps.passo_computador_3')", $tela);
        self::assertStringContainsString("const OUTRO_CAMINHO_GPS_COMPUTADOR = BJ_T.t('ponto_cartao.js.gps.outro_computador');", $tela);
        self::assertStringContainsString('ehCelular ? OUTRO_CAMINHO_GPS_CELULAR : OUTRO_CAMINHO_GPS_COMPUTADOR', self::funcao('mostrarPermissaoBloqueada'));
        // iPad se identifica como Macintosh: a tela de toque decide.
        self::assertStringContainsString("navigator.maxTouchPoints > 1", $tela);
        self::assertStringContainsString("const VERBO_TOQUE = BJ_T.t(ehCelular ? 'ponto_cartao.js.gps.verbo_toque' : 'ponto_cartao.js.gps.verbo_clique');", $tela);
        self::assertStringContainsString("BJ_T.t('ponto_cartao.js.gps.passo_celular_2')", $tela);
        self::assertStringContainsString('(ehCelular ? PASSOS_GPS_CELULAR : PASSOS_GPS_COMPUTADOR)', self::funcao('mostrarPermissaoBloqueada'));
    }

    #[TestDox('a busca refeita troca o watch, e o erro de GPS não mexe no botão nem usa innerHTML')]
    public function testRetomadaENaoMexeNoBotao(): void
    {
        $iniciar = self::funcao('iniciarGps');
        self::assertStringContainsString('navigator.geolocation.clearWatch(idDoWatch);', $iniciar);
        self::assertStringContainsString('idDoWatch = navigator.geolocation.watchPosition(', $iniciar);
        // Só a busca mais nova fala no aviso.
        self::assertStringContainsString('const estaTentativa = ++tentativaDoGps;', $iniciar);
        self::assertStringContainsString('if (estaTentativa === tentativaDoGps) {', $iniciar);
        self::assertStringContainsString('getCurrentPosition(aplicarPosicao, erroDestaTentativa, { timeout: 10000 });', $iniciar);
        self::assertStringNotContainsString(', erroGps,', $iniciar);

        foreach (['erroGps', 'reagirAPermissao', 'explicarPermissaoNegada', 'mostrarGps', 'mostrarPermissaoBloqueada', 'tentarGpsDeNovo'] as $nome) {
            $corpo = self::funcao($nome);
            self::assertStringNotContainsString('btnPonto', $corpo, $nome);
            self::assertStringNotContainsString('innerHTML', $corpo, $nome);
        }
    }

    #[TestDox('demora e posição indisponível buscam de novo sozinhas; permissão negada e posição na mão, não')]
    public function testBuscaDeNovoSozinha(): void
    {
        $erro = self::funcao('erroGps');
        self::assertSame(1, substr_count($erro, 'agendarNovaBusca();'));
        // Depois dos dois `return`: o da permissão negada e o de quem já tem a posição.
        self::assertGreaterThan(strpos($erro, 'redesenharUltimaPosicao();'), strpos($erro, 'agendarNovaBusca();'));
        self::assertGreaterThan(strpos($erro, 'explicarPermissaoNegada();'), strpos($erro, 'redesenharUltimaPosicao();'));
        self::assertStringContainsString("if (!document.getElementById('btn-gps-tentar')) {", $erro);

        $agendar = self::funcao('agendarNovaBusca');
        self::assertStringContainsString('if (!ehCelular && idDoWatch !== null) {', $agendar);
        self::assertStringContainsString('novaBuscaDoGps = setTimeout(buscarSozinho, GPS_PAUSA_NOVA_BUSCA_MS);', $agendar);

        $buscar = self::funcao('buscarSozinho');
        self::assertStringContainsString("document.addEventListener('visibilitychange', buscarSozinho, { once: true });", $buscar);
        self::assertStringContainsString('if (currentLocation && idDoWatch !== null) {', $buscar);
        self::assertStringContainsString('iniciarGps(true);', $buscar);
        self::assertStringContainsString('if (manterWatch === true && idDoWatch !== null) {', self::funcao('iniciarGps'));
        self::assertStringContainsString('clearTimeout(novaBuscaDoGps);', self::funcao('iniciarGps'));
        foreach ([$agendar, $buscar] as $corpo) {
            self::assertStringNotContainsString('btnPonto', $corpo);
        }
    }

    #[TestDox('textos novos sem travessão')]
    public function testSemTravessao(): void
    {
        $tela = self::tela();
        $inicio = strpos($tela, 'const GPS_PERMISSAO_NEGADA');
        $fim = strpos($tela, 'function erroGps(');
        self::assertNotFalse($inicio);
        self::assertNotFalse($fim);
        $trecho = substr($tela, $inicio, $fim - $inicio);
        self::assertStringNotContainsString('—', $trecho);
        self::assertStringNotContainsString('–', $trecho);
    }
}
