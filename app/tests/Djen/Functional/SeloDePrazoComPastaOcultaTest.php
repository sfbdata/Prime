<?php

declare(strict_types=1);

namespace App\Tests\Djen\Functional;

use App\Djen\Controller\DjenController;
use App\Djen\Controller\PublicacaoPrazoController;
use App\Djen\Entity\PublicacaoDjen;
use App\Djen\Repository\PublicacaoDjenRepository;
use App\Djen\Service\PrazosDasPublicacoes;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaPrazo;
use App\Processo\Entity\Processo;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Selo de prazo da lista do Push (e do modal da publicação): o prazo que o teor gerou numa pasta oculta para a pessoa
 * (cadeado) não entra; o de pasta que ela vê, e o escolhido na própria publicação, continuam.
 */
#[CoversClass(DjenController::class)]
#[CoversClass(PublicacaoPrazoController::class)]
#[CoversClass(PublicacaoDjenRepository::class)]
#[CoversClass(PrazosDasPublicacoes::class)]
#[Group('djen')]
final class SeloDePrazoComPastaOcultaTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;
    use CriaFixturesDjenTrait;

    private const NUMERO = '07088888820268070001';
    private const PERMISSOES = ['modules.djen.view', 'modules.processos.view', 'resources.pasta.view', 'resources.pasta.edit'];

    private Tenant $tenant;
    private User $primario;
    private User $ana;
    private Processo $processo;
    private PublicacaoDjen $pub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);

        $this->processo = new Processo();
        $this->processo->setTenant($this->tenant);
        $this->processo->setNumeroProcesso(self::NUMERO);
        $this->processo->setClasseProcessual('Procedimento Comum');
        $this->em()->persist($this->processo);
        $this->em()->flush();

        $this->pub = $this->criarPublicacao($this->tenant, (string) random_int(900000000, 999999999), self::NUMERO);
        $this->pub->setProcesso($this->processo);
        $this->em()->flush();
    }

    private function pasta(string $cliente): Pasta
    {
        $pasta = $this->criarPasta($this->tenant, $cliente);
        $pasta->vincularProcesso($this->processo);
        $this->em()->flush();

        return $pasta;
    }

    private function prazoDoTeorEm(Pasta $pasta): void
    {
        $prazo = PastaPrazo::doPush($this->tenant, $pasta, (int) $this->pub->getId(), new \DateTimeImmutable('today'), PastaPrazo::TIPO_PRAZO, 'Contestação', new \DateTimeImmutable('+20 days'), null, true);
        $this->em()->persist($prazo);
        $this->em()->flush();
    }

    private function seloNaLista(User $quem): Crawler
    {
        $this->entrar($quem, $this->tenant);
        $crawler = $this->client->request('GET', '/push-processual');
        self::assertResponseIsSuccessful();

        return $crawler->filter(sprintf('[data-pp-linha][data-id="%d"] .pp-selo--prazo', $this->pub->getId()));
    }

    #[TestDox('Prazo do teor só na pasta oculta (id menor), com uma pasta visível sem prazo: a lista fica sem selo')]
    public function testPrazoDaPastaOcultaNaoViraSelo(): void
    {
        $oculta = $this->pasta('CLIENTE TRANCADO');
        $this->pasta('CLIENTE LIVRE');
        $this->prazoDoTeorEm($oculta);
        $this->trancar($oculta, $this->primario);

        self::assertCount(0, $this->seloNaLista($this->ana));
    }

    #[TestDox('Prazo do teor na pasta que a pessoa vê: o selo continua')]
    public function testPrazoDaPastaVisivelSegue(): void
    {
        $oculta = $this->pasta('CLIENTE TRANCADO');
        $visivel = $this->pasta('CLIENTE LIVRE');
        $this->prazoDoTeorEm($oculta);
        $this->prazoDoTeorEm($visivel);
        $this->trancar($oculta, $this->primario);

        self::assertCount(1, $this->seloNaLista($this->ana));
    }

    #[TestDox('Prazo escolhido na própria publicação: o selo continua, mesmo com o do teor só na pasta oculta')]
    public function testPrazoDaPublicacaoSegue(): void
    {
        $oculta = $this->pasta('CLIENTE TRANCADO');
        $this->pasta('CLIENTE LIVRE');
        $this->prazoDoTeorEm($oculta);
        $this->trancar($oculta, $this->primario);
        $this->pub->definirPrazoDias(15);
        $this->em()->flush();

        self::assertCount(1, $this->seloNaLista($this->ana));
    }

    #[TestDox('Primário vê tudo: o selo do prazo da pasta trancada segue')]
    public function testPrimarioSegueVendoOSelo(): void
    {
        $oculta = $this->pasta('CLIENTE TRANCADO');
        $this->pasta('CLIENTE LIVRE');
        $this->prazoDoTeorEm($oculta);
        $this->trancar($oculta, $this->primario);

        self::assertCount(1, $this->seloNaLista($this->primario));
    }

    #[TestDox('Modal da publicação: o prazo da pasta oculta não pinta o bloco do prazo; para o primário pinta')]
    public function testModalSegueOMesmoCriterio(): void
    {
        $oculta = $this->pasta('CLIENTE TRANCADO');
        $this->pasta('CLIENTE LIVRE');
        $this->prazoDoTeorEm($oculta);
        $this->trancar($oculta, $this->primario);
        $url = '/push-processual/publicacoes/' . $this->pub->getId() . '/detalhe';

        $this->entrar($this->ana, $this->tenant);
        $bloco = $this->client->request('GET', $url)->filter('[data-pp-prazo]');
        self::assertResponseIsSuccessful();
        self::assertNull($bloco->attr('style'));

        $this->entrar($this->primario, $this->tenant);
        $bloco = $this->client->request('GET', $url)->filter('[data-pp-prazo]');
        self::assertStringContainsString('border-left-color', (string) $bloco->attr('style'));
    }

    #[TestDox('Modal da publicação: com a pasta oculta de id menor, o vínculo e o link mostram só a pasta que a pessoa vê')]
    public function testModalMostraSoAPastaVisivel(): void
    {
        $oculta = $this->pasta('CLIENTE TRANCADO');
        $visivel = $this->pasta('CLIENTE LIVRE');
        $this->trancar($oculta, $this->primario);
        $this->entrar($this->ana, $this->tenant);

        $crawler = $this->client->request('GET', '/push-processual/publicacoes/' . $this->pub->getId() . '/detalhe');

        self::assertResponseIsSuccessful();
        self::assertLessThan($visivel->getId(), $oculta->getId());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString((string) $visivel->getNup(), $html);
        self::assertStringNotContainsString((string) $oculta->getNup(), $html);
        self::assertSame('/pasta/' . $visivel->getId(), $crawler->filter('a.pp-det__acao')->attr('href'));
    }
}
