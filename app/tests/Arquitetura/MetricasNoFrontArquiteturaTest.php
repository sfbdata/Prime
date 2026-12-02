<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use App\Metricas\UseCase\RegistrarMetricaUseCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Métricas e consentimento no navegador (spec metricas-e-consentimento-login-v137): o que só o JS garante e a suíte PHP
 * não vê. Regra de consentimento (erros sempre; acessos, telas e conversões só com "desempenho"; origem só com
 * "publicidade"), as três conversões contra a lista do servidor, o consentimento mandado ao gravar a escolha e as
 * chaves de catálogo que a seção do Master pede.
 */
final class MetricasNoFrontArquiteturaTest extends TestCase
{
    private const APP = __DIR__ . '/../..';

    #[TestDox('erros de tela contam sem consentimento; acessos, telas e conversões só com desempenho; origem só com publicidade')]
    public function testRegraDeConsentimentoNoMetricasJs(): void
    {
        $js = $this->ler('public/js/metricas.js');

        self::assertSame(1, preg_match('/function aoErrar\(e\) \{(.*?)\n  \}/s', $js, $erro));
        self::assertStringNotContainsString('permite(', $erro[1], 'o erro de tela não depende de consentimento');
        self::assertStringContainsString("enviar('erro')", $erro[1]);
        self::assertSame(1, preg_match('/function contarVisita\(\) \{(.*?)\n  \}/s', $js, $visita));
        self::assertStringContainsString("permite('desempenho')", $visita[1]);
        self::assertSame(1, preg_match('/function conv\(nome\) \{(.*?)\n  \}/s', $js, $conv));
        self::assertStringContainsString("permite('desempenho')", $conv[1]);
        self::assertSame(1, preg_match('/function visita\(\) \{(.*?)\n  \}/s', $js, $v));
        self::assertMatchesRegularExpression("/if \\(permite\\('publicidade'\\)\\) \\{\\s*const o = origem\\(\\);\\s*if \\(o\\) enviar\\('origem', o\\);/", $v[1]);
        self::assertStringContainsString("addEventListener('bj-cookies', contarVisita)", $js, 'quem escolhe depois da página aberta também é contado');
    }

    #[TestDox('nada que identifique pessoa vai nas contagens: só tipo e chave')]
    public function testSoTipoEChave(): void
    {
        $js = $this->ler('public/js/metricas.js');

        self::assertStringNotContainsString('document.cookie', $js);
        self::assertStringNotContainsString('localStorage', $js);
        self::assertStringNotContainsString('userAgent', $js);
        self::assertStringNotContainsString('document.referrer', $js);
        self::assertStringNotContainsString('location.search,', $js);
    }

    #[TestDox('toda conversão chamada no JS está na lista que o servidor aceita')]
    public function testConversoesDoJsNaListaDoServidor(): void
    {
        $achadas = [];
        foreach (['aviso-espaco.js', 'contribua-checkout.js', 'auth/entrada.js'] as $arquivo) {
            preg_match_all("/BJMetricas\\.conv\\('([^']+)'\\)/", $this->ler('public/js/' . $arquivo), $m);
            $achadas = [...$achadas, ...$m[1]];
        }

        self::assertEqualsCanonicalizing(RegistrarMetricaUseCase::CONVERSOES, array_values(array_unique($achadas)), 'as três conversões do desenho, cada uma no seu lugar');
    }

    #[TestDox('o pedido de espaço conta nos dois desfechos: enviado para análise e liberado na hora (versão 136)')]
    public function testPedidoDeEspacoContaNosDoisDesfechos(): void
    {
        $js = $this->ler('public/js/aviso-espaco.js');

        foreach (['aoEnviarComSucesso', 'aoLiberarNaHora'] as $funcao) {
            self::assertMatchesRegularExpression("/function {$funcao}\\(\\) \\{[^}]*BJMetricas\\.conv\\('Pedido de espaço'\\)/s", $js, $funcao);
        }
    }

    #[TestDox('o cookies.js manda a escolha ao servidor: Aceitar, Recusar, Só os essenciais e Salvar escolha')]
    public function testCookiesJsManda(): void
    {
        $js = $this->ler('public/js/cookies.js');

        self::assertStringContainsString("data-url-consentimento", $js);
        self::assertStringContainsString("gravar(TODOS, 'aceitou')", $js);
        self::assertSame(2, substr_count($js, "gravar(NENHUM, 'recusou')"), 'Recusar e "Só os essenciais"');
        self::assertStringContainsString("}, 'personalizou')", $js);
        self::assertStringContainsString('categorias: CATEGORIAS', $js, 'o Master monta o catálogo pelo mesmo vetor do aviso');
    }

    #[TestDox('o painel de cookies entrega o cookies.js e o metricas.js com as rotas certas (vale em login, vagas e sistema)')]
    public function testPainelEntregaOsDois(): void
    {
        $twig = $this->ler('templates/cookies/_painel.html.twig');

        self::assertStringContainsString("data-url-consentimento=\"{{ path('legal_cookies_consentimento') }}\"", $twig);
        self::assertStringContainsString("js/metricas.js') }}\" data-url=\"{{ path('metricas_registrar') }}\"", $twig);
    }

    /** @return iterable<string, array{string}> */
    public static function idiomas(): iterable
    {
        yield 'pt_BR' => ['pt_BR'];
        yield 'en' => ['en'];
    }

    #[DataProvider('idiomas')]
    #[TestDox('toda chave de texto da seção Métricas e cookies tem texto no catálogo $idioma')]
    public function testChavesNoCatalogo(string $idioma): void
    {
        $catalogo = $this->achatar(Yaml::parseFile(self::APP . '/translations/master/messages+intl-icu.' . $idioma . '.yaml'));
        $chaves = [];
        preg_match_all("/'(master\\.metricas\\.[a-z_.]+)'/", $this->ler('templates/master/_metricas.html.twig'), $m);
        // As que terminam em ponto são só o começo de uma chave montada com ~ (a lista vem logo abaixo).
        $chaves = [...$chaves, ...array_filter($m[1], static fn (string $c): bool => !str_ends_with($c, '.'))];
        // Chaves montadas com ~ no Twig: a lista que o laço percorre.
        foreach (['acessos', 'telas', 'erros', 'conversoes', 'aceite'] as $k) {
            $chaves[] = 'master.metricas.kpi.' . $k;
        }
        foreach (['aceitou', 'recusou', 'personalizou', 'funcionalidade', 'desempenho', 'publicidade'] as $c) {
            $chaves[] = 'master.metricas.cons.' . $c;
        }
        foreach (['nome', 'categoria', 'finalidade', 'duracao', 'tipo', 'situacao'] as $c) {
            $chaves[] = 'master.metricas.catalogo.col.' . $c;
        }
        preg_match_all("/T\\('(master\\.js\\.metricas\\.[a-z_.]+)'/", $this->ler('public/js/master/metricas.js'), $j);
        $chaves = [...$chaves, ...$j[1], 'master.js.secao.metr'];
        // Nome de módulo e de conversão: um por item da lista fixa do servidor.
        foreach (array_values(array_unique(array_merge(['outra'], array_map($this->slug(...), array_values($this->modulos()))))) as $modulo) {
            $chaves[] = 'master.js.metricas.modulo.' . $modulo;
        }
        foreach (RegistrarMetricaUseCase::CONVERSOES as $conversao) {
            $chaves[] = 'master.js.metricas.conversao.' . $this->slug($conversao);
        }

        $faltando = array_values(array_diff(array_unique($chaves), array_keys($catalogo)));

        self::assertSame([], $faltando, 'chaves sem texto em ' . $idioma);
    }

    /** @return list<string> os nomes de módulo da lista fixa do servidor */
    private function modulos(): array
    {
        preg_match_all("/=> '([^']+)',/", $this->ler('src/Metricas/Service/ModuloDaTela.php'), $m);

        return $m[1];
    }

    private function slug(string $texto): string
    {
        $sem = preg_replace('/\p{Mn}/u', '', (string) \Normalizer::normalize($texto, \Normalizer::FORM_D));

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $sem)), '_');
    }

    private function ler(string $relativo): string
    {
        $caminho = self::APP . '/' . $relativo;
        self::assertFileExists($caminho);

        return (string) file_get_contents($caminho);
    }

    /**
     * @param array<string, mixed> $arvore
     *
     * @return array<string, string>
     */
    private function achatar(array $arvore, string $prefixo = ''): array
    {
        $plano = [];
        foreach ($arvore as $chave => $valor) {
            if (\is_array($valor)) {
                $plano += $this->achatar($valor, $prefixo . $chave . '.');
            } else {
                $plano[$prefixo . $chave] = (string) $valor;
            }
        }

        return $plano;
    }
}
