<?php

declare(strict_types=1);

namespace App\Tests\Djen\Functional;

use App\Djen\Controller\DjenController;
use App\Djen\Entity\PublicacaoDjen;
use App\Djen\Repository\PublicacaoDjenRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Processo\Entity\Processo;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Lista do Push: o número e o link da pasta de cada publicação saem só das pastas que a pessoa vê pelo cadeado
 * (a de menor id do processo pode ser oculta para ela), com o mesmo critério da tela da publicação.
 */
#[CoversClass(DjenController::class)]
#[CoversClass(PublicacaoDjenRepository::class)]
#[Group('djen')]
final class ListaDoPushComPastaOcultaTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;
    use CriaFixturesDjenTrait;

    private const NUMERO = '07066666620268070001';
    private const PERMISSOES = ['modules.djen.view', 'modules.processos.view', 'resources.pasta.view', 'resources.pasta.edit'];

    private Tenant $tenant;
    private User $primario;
    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);
    }

    private function processo(): Processo
    {
        $processo = new Processo();
        $processo->setTenant($this->tenant);
        $processo->setNumeroProcesso(self::NUMERO);
        $processo->setClasseProcessual('Procedimento Comum');
        $processo->setOrgaoJulgador('1ª Vara Cível');
        $this->em()->persist($processo);
        $this->em()->flush();

        return $processo;
    }

    private function publicacaoDoProcesso(Processo $processo): PublicacaoDjen
    {
        $pub = $this->criarPublicacao($this->tenant, (string) random_int(900000000, 999999999), self::NUMERO);
        $pub->setProcesso($processo);
        $this->em()->flush();

        return $pub;
    }

    /** @return list<Pasta> as pastas na ordem dada, todas com o processo */
    private function pastasComOProcesso(Processo $processo, string ...$clientes): array
    {
        $pastas = [];
        foreach ($clientes as $cliente) {
            $pasta = $this->criarPasta($this->tenant, $cliente);
            $pasta->vincularProcesso($processo);
            $pastas[] = $pasta;
        }
        $this->em()->flush();

        return $pastas;
    }

    private function lista(User $quem): Crawler
    {
        $this->entrar($quem, $this->tenant);
        $crawler = $this->client->request('GET', '/push-processual');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function linha(Crawler $crawler, PublicacaoDjen $pub): Crawler
    {
        return $crawler->filter(sprintf('[data-pp-linha][data-id="%d"]', $pub->getId()));
    }

    #[TestDox('Cadeado: com uma pasta oculta (id menor) e uma visível, a lista mostra só o número e o link da visível')]
    public function testMostraSoAPastaVisivel(): void
    {
        $processo = $this->processo();
        [$oculta, $visivel] = $this->pastasComOProcesso($processo, 'CLIENTE TRANCADO', 'CLIENTE LIVRE');
        $this->trancar($oculta, $this->primario);
        $pub = $this->publicacaoDoProcesso($processo);

        $linha = $this->linha($this->lista($this->ana), $pub);

        self::assertLessThan($visivel->getId(), $oculta->getId());
        self::assertCount(1, $linha);
        self::assertSame((string) $visivel->getId(), $linha->attr('data-pasta-id'));
        self::assertSame($visivel->getNup(), $linha->attr('data-pasta-nup'));
        self::assertSame('/pasta/' . $visivel->getId(), $linha->attr('data-pasta-url'));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString((string) $oculta->getNup(), $html);
        self::assertStringNotContainsString('/pasta/' . $oculta->getId() . '"', $html);
    }

    #[TestDox('Cadeado: processo só em pastas ocultas segue como hoje, a publicação não entra na lista')]
    public function testTodasAsPastasOcultasSegueForaDaLista(): void
    {
        $processo = $this->processo();
        [$oculta] = $this->pastasComOProcesso($processo, 'CLIENTE TRANCADO');
        $this->trancar($oculta, $this->primario);
        $pub = $this->publicacaoDoProcesso($processo);

        self::assertCount(0, $this->linha($this->lista($this->ana), $pub));
    }

    #[TestDox('Com duas pastas visíveis, o número mostrado é o da mesma pasta do link (a de menor id)')]
    public function testNumeroEOLinkSaemDaMesmaPasta(): void
    {
        $processo = $this->processo();
        [$oculta, $primeira, $segunda] = $this->pastasComOProcesso($processo, 'CLIENTE TRANCADO', 'CLIENTE UM', 'CLIENTE DOIS');
        $this->trancar($oculta, $this->primario);
        $primeira->setNup('CADZZZ999');
        $segunda->setNup('CADAAA111');
        $this->em()->flush();
        $pub = $this->publicacaoDoProcesso($processo);

        $linha = $this->linha($this->lista($this->ana), $pub);

        self::assertSame((string) $primeira->getId(), $linha->attr('data-pasta-id'));
        self::assertSame('CADZZZ999', $linha->attr('data-pasta-nup'));
    }

    #[TestDox('Primário vê tudo: a lista segue mostrando a pasta de menor id, mesmo trancada')]
    public function testPrimarioSegueVendoAPastaDeMenorId(): void
    {
        $processo = $this->processo();
        [$oculta] = $this->pastasComOProcesso($processo, 'CLIENTE TRANCADO', 'CLIENTE LIVRE');
        $this->trancar($oculta, $this->primario);
        $pub = $this->publicacaoDoProcesso($processo);

        $linha = $this->linha($this->lista($this->primario), $pub);

        self::assertSame((string) $oculta->getId(), $linha->attr('data-pasta-id'));
        self::assertSame($oculta->getNup(), $linha->attr('data-pasta-nup'));
    }
}
