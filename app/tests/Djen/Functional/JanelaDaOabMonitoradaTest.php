<?php

declare(strict_types=1);

namespace App\Tests\Djen\Functional;

use App\Djen\Twig\JanelaDaOabMonitoradaExtension;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Produto\Entity\ModuloDoEscritorio;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A janela que pede o cadastro da OAB no Push Processual (decisão A38): aparece depois da entrada para quem vê o Push
 * no menu e não tem OAB monitorada; "Cadastrar agora" leva ao cadastro das OABs; não aparece na própria tela do
 * cadastro, para quem não vê o Push no menu, com o módulo push desligado nem quando a OAB já é monitorada.
 */
#[CoversClass(JanelaDaOabMonitoradaExtension::class)]
final class JanelaDaOabMonitoradaTest extends JusPrimeWebTestCase
{
    use CriaFixturesDjenTrait;

    private const JANELA = 'body > .jo-ov[data-janela-oab]';

    private KernelBrowser $client;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->tenant = $this->criarTenant();
    }

    #[TestDox('Escritório sem OAB monitorada: a janela vem fechada (o JS abre), com título, texto, "Agora não" e "Cadastrar agora" para o cadastro das OABs')]
    public function testAparecePraQuemNaoTemOabMonitorada(): void
    {
        $gestor = $this->criarGestor($this->tenant, uniqid('oab_') . '@test.com');

        $janela = $this->abrir($gestor)->filter(self::JANELA);

        self::assertCount(1, $janela);
        self::assertNotNull($janela->attr('hidden'), 'nasce escondida: quem abre é o JS, uma vez por dia');
        self::assertSame($gestor->getId() . ':' . $this->tenant->getId(), $janela->attr('data-eu'));
        self::assertSame('Cadastre a sua OAB no Push Processual', trim($janela->filter('.jo-caixa > .jo-topo > b')->text()));
        self::assertStringContainsString('Diário de Justiça Eletrônico (DJEN)', $janela->filter('.jo-corpo > .jo-linha')->text());
        self::assertCount(0, $janela->filter('.jo-perfil'), 'perfil sem OAB: sem a linha da OAB do perfil');
        $botoes = $janela->filter('.jo-corpo > .jo-botoes > .jo-btn');
        self::assertSame(['Agora não', 'Cadastrar agora'], $botoes->each(static fn (Crawler $b): string => trim($b->text())));
        self::assertSame('button', $botoes->eq(0)->nodeName());
        self::assertSame('/push-processual/oabs', $botoes->eq(1)->attr('href'));
        self::assertCount(1, $janela->filter('.jo-topo > button.jo-x[data-jo-fechar]'));
        self::assertCount(0, $this->client->getCrawler()->filter('.modal[data-janela-oab], [data-janela-oab] .modal-dialog'), 'sem modal do Bootstrap');
    }

    #[TestDox('A OAB do perfil fora do monitoramento: a janela mostra o número e a UF dela')]
    public function testMostraAOabDoPerfil(): void
    {
        $gestor = $this->criarGestor($this->tenant, uniqid('oab_') . '@test.com');
        $gestor->setOabNumero('123456')->setOabUf('SP');
        $this->criarOab($this->tenant, '999', 'RJ');

        $janela = $this->abrir($gestor)->filter(self::JANELA);

        self::assertSame('A OAB 123456/SP do seu perfil ainda não está no monitoramento do escritório.', trim($janela->filter('.jo-perfil')->text()));
    }

    #[TestDox('Com a OAB do perfil monitorada, ou com o escritório monitorando alguma e o perfil sem OAB, a janela não aparece')]
    public function testNaoApareceComOabMonitorada(): void
    {
        $gestor = $this->criarGestor($this->tenant, uniqid('oab_') . '@test.com');
        $gestor->setOabNumero('123456')->setOabUf('SP');
        $semOab = $this->criarGestor($this->tenant, uniqid('oab_') . '@test.com');
        $this->criarOab($this->tenant, '123456', 'SP');

        self::assertCount(0, $this->abrir($gestor)->filter('[data-janela-oab]'));

        $this->client->getCookieJar()->clear();
        self::assertCount(0, $this->abrir($semOab)->filter('[data-janela-oab]'));
    }

    #[TestDox('OAB monitorada desativada conta como nenhuma: a janela aparece')]
    public function testOabDesativadaNaoConta(): void
    {
        $gestor = $this->criarGestor($this->tenant, uniqid('oab_') . '@test.com');
        $oab = $this->criarOab($this->tenant, '123456', 'SP');
        $oab->setAtivo(false);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertCount(1, $this->abrir($gestor)->filter(self::JANELA));
    }

    #[TestDox('A OAB monitorada de outro escritório não conta: a janela aparece')]
    public function testOabDeOutroEscritorioNaoConta(): void
    {
        $gestor = $this->criarGestor($this->tenant, uniqid('oab_') . '@test.com');
        $gestor->setOabNumero('123456')->setOabUf('SP');
        $this->criarOab($this->criarTenant(), '123456', 'SP');

        self::assertCount(1, $this->abrir($gestor)->filter(self::JANELA));
    }

    #[TestDox('Na própria tela do cadastro das OABs a janela não aparece')]
    public function testNaoApareceNaTelaDoCadastro(): void
    {
        $gestor = $this->criarGestor($this->tenant, uniqid('oab_') . '@test.com');

        self::assertCount(0, $this->abrir($gestor, '/push-processual/oabs')->filter('[data-janela-oab]'));
    }

    #[TestDox('Quem não vê o Push no menu (sem o módulo djen) não vê a janela')]
    public function testNaoApareceSemOModuloDjen(): void
    {
        $comum = $this->criarUsuarioComum($this->tenant);

        self::assertCount(0, $this->abrir($comum)->filter('[data-janela-oab]'));
    }

    #[TestDox('Com o módulo Push desligado no escritório a janela não aparece')]
    public function testNaoApareceComOPushDesligado(): void
    {
        $gestor = $this->criarGestor($this->tenant, uniqid('oab_') . '@test.com');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $push = new ModuloDoEscritorio($this->tenant, 'push');
        $push->alterar(false, null, new \DateTimeImmutable());
        $em->persist($push);
        $em->flush();

        self::assertCount(0, $this->abrir($gestor)->filter('[data-janela-oab]'));
    }

    private function abrir(User $user, string $tela = '/perfil'): Crawler
    {
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->logarComTenant($this->client, $user, $this->tenant);
        $this->limparIdentityMap();
        $crawler = $this->client->request('GET', $tela);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
