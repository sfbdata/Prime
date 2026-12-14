<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\DoisFatores\PendenciaDaSegundaEtapa;
use App\Auth\Infra\FacebookLoginApi;
use App\Controller\SecurityController;
use App\Tests\Auth\Cenario\ContaComDuasEtapas;
use App\Tests\Auth\FacebookLoginFalso;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A janela do código na tela de entrada (desenho "10 - Login - VS 11.12.26", spec duas-etapas): quando ela existe,
 * os textos e o arranjo do desenho, e o caminho sem JavaScript. O comportamento do script está em
 * tests/js/segunda-etapa.test.cjs; posição e cor são do smoke.
 */
#[CoversClass(SecurityController::class)]
final class JanelaDoCodigoNaEntradaTest extends JusPrimeWebTestCase
{
    use ContaComDuasEtapas;

    #[TestDox('Sem senha conferida, a tela de entrada não traz nada da janela')]
    public function testSemPendenciaNaoHaJanela(): void
    {
        $crawler = $this->cliente()->request('GET', '/login');

        self::assertCount(0, $crawler->filter('#lg2f, .bj2f, script[src*="segunda-etapa.js"], link[href*="duas-etapas.css"]'));
    }

    #[TestDox('Senha conferida: a janela abre com os textos e o arranjo do desenho')]
    public function testJanelaDoDesenho(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));
        $crawler = $client->request('GET', '/login');

        $janela = $crawler->filter('body > .bj2f#lg2f > .bj2f__janela--codigo[role="dialog"][aria-modal="true"] > form#lg2fForm');
        self::assertCount(1, $janela);
        self::assertSame(
            ['bj2f__topo', 'bj2f__corpo', 'bj2f__acoes'],
            $janela->children()->each(static fn (Crawler $no): string => (string) $no->attr('class')),
        );
        self::assertSame('Verificação em duas etapas', $janela->filter('.bj2f__topo > .bj2f__titulos > .bj2f__titulo')->text());
        self::assertSame('Senha conferida. Falta o código do seu aplicativo autenticador.', $janela->filter('.bj2f__titulos > .bj2f__sub')->text());

        $codigo = $janela->filter('.bj2f__corpo > [data-2f-modo="codigo"]');
        self::assertSame('Abra o aplicativo autenticador e digite o código de seis dígitos da conta do BlueJus.', $codigo->filter('.bj2f__texto')->text());
        self::assertSame('CÓDIGO DE SEIS DÍGITOS', $codigo->filter('.bj2f__rotulo')->text());
        self::assertCount(1, $codigo->filter('input[name="codigo"][inputmode="numeric"][maxlength="6"][placeholder="000000"][autocomplete="one-time-code"]'));

        $recuperacao = $janela->filter('.bj2f__corpo > [data-2f-modo="recuperacao"][hidden]');
        self::assertSame('Digite um dos códigos de recuperação que você guardou ao ativar a verificação. Cada código serve uma vez.', $recuperacao->filter('.bj2f__texto')->text());
        self::assertSame('CÓDIGO DE RECUPERAÇÃO', $recuperacao->filter('.bj2f__rotulo')->text());
        self::assertCount(1, $recuperacao->filter('input[name="recuperacao"][maxlength="9"][placeholder="XXXX-XXXX"]'));

        self::assertSame('Não estou com o celular: usar código de recuperação', $janela->filter('.bj2f__corpo > .bj2f__troca')->text());
        self::assertCount(1, $janela->filter('#lg2fErro[hidden]'));
        self::assertSame(
            ['Cancelar', 'Entrar'],
            $janela->filter('.bj2f__acoes > button')->each(static fn (Crawler $no): string => $no->text()),
        );
        self::assertCount(1, $crawler->filter('link[href*="/css/duas-etapas.css"]'));
        self::assertCount(1, $crawler->filter('script[src*="/js/auth/segunda-etapa.js"][defer]'));
        // O bj-traducao.js só troca {x}: plural do ICU apareceria cru no contador.
        $textos = [];
        foreach ($crawler->filter('script[data-bj-t]') as $no) {
            $textos += json_decode($no->textContent, true, 512, \JSON_THROW_ON_ERROR);
        }
        self::assertSame('O código troca em {segundos} segundos.', $textos['entrada.js.duas_etapas.troca_em'] ?? null);
        self::assertSame('O código troca em 1 segundo.', $textos['entrada.js.duas_etapas.troca_em_um'] ?? null);
        // O formulário da senha continua na página, atrás da janela.
        self::assertCount(1, $crawler->filter('#lgForm input[name="password"]'));
    }

    #[TestDox('Sem JavaScript: o formulário da janela recusa o código errado dentro dela e entra com o certo')]
    public function testFormularioDaJanela(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));

        $client->submit($client->request('GET', '/login')->filter('#lg2fForm')->form(['codigo' => $this->codigoErrado()]));
        self::assertResponseRedirects('/login');
        $crawler = $client->request('GET', '/login');
        self::assertSame(
            'Código incorreto ou já expirado. Use o código que o aplicativo mostra agora.',
            $crawler->filter('#lg2fErro:not([hidden])')->text(),
        );
        self::assertCount(1, $crawler->filter('#lg2fCodigo[aria-invalid="true"]'));
        self::assertCount(0, $crawler->filter('.lg-flash'), 'o aviso não fica atrás do fundo escuro');

        $client->submit($crawler->filter('#lg2fForm')->form(['codigo' => $this->codigo()]));
        self::assertTrue($this->logado($client));
    }

    #[TestDox('Sem JavaScript: o campo do código de recuperação fica à vista e entra')]
    public function testRecuperacaoPeloFormulario(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));
        $crawler = $client->request('GET', '/login');
        self::assertStringContainsString('#lg2f [data-2f-modo="recuperacao"]{display:block !important', $crawler->filter('head > noscript')->html());

        $client->submit($crawler->filter('#lg2fForm')->form(['recuperacao' => $this->recuperacao[0]]));

        self::assertTrue($this->logado($client));
    }

    #[TestDox('Sem JavaScript: Cancelar e o X desistem, e o login mostra o aviso do desenho')]
    public function testCancelarPelaJanela(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));
        $crawler = $client->request('GET', '/login');
        self::assertCount(2, $crawler->filter('#lg2fForm button[type="submit"][form="lg2fCancelar"][data-2f-cancelar]'));

        $client->submit($crawler->filter('#lg2fCancelar')->form());

        self::assertNull($this->pendencia($client));
        $crawler = $client->request('GET', '/login');
        self::assertCount(0, $crawler->filter('#lg2f'));
        self::assertSame('Entrada cancelada: a verificação em duas etapas está ativa nesta conta.', $crawler->filter('.lg-flash')->text());
    }

    #[TestDox('Pendência vencida: a tela volta a pedir só a senha')]
    public function testPendenciaVencidaNaoAbreAJanela(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));
        $sessao = $client->getSession();
        \assert(null !== $sessao);
        $sessao->set(PendenciaDaSegundaEtapa::SESSAO, ['desde' => time() - 3600] + (array) $sessao->get(PendenciaDaSegundaEtapa::SESSAO));
        $sessao->save();

        self::assertCount(0, $client->request('GET', '/login')->filter('#lg2f'));
    }

    #[TestDox('Entrada pelo Facebook: o subtítulo não fala em senha')]
    public function testSubtituloDaEntradaSemSenha(): void
    {
        $client = $this->cliente();
        $facebook = new FacebookLoginFalso();
        static::getContainer()->set(FacebookLoginApi::class, $facebook->api());
        $user = $this->conta(true);
        $facebook->id = uniqid('fb-');
        $user->ligarAoFacebook($facebook->id);
        $this->em()->flush();

        $client->request('GET', (string) $client->request('GET', '/login?abrir=cadastro')->filter('#lgCdFacebook')->attr('href'));
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $ida);
        $client->request('GET', '/login/facebook/callback?code=abc&state=' . $ida['state']);

        self::assertSame('Mais um passo para confirmar que é você.', $client->request('GET', '/login')->filter('#lg2f .bj2f__sub')->text());
    }
}
