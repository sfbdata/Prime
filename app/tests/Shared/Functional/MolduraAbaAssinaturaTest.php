<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional;

use App\Tests\Djen\Functional\CriaFixturesDjenTrait;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaUsuarioComPermissoesTrait;
use App\Master\Entity\RecursoEstado;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;

/** Aba ASSINATURA entre Push Processual e Agenda na moldura (desenho 03 de 01/12). */
final class MolduraAbaAssinaturaTest extends JusPrimeWebTestCase
{
    use CriaFixturesDjenTrait;
    use CriaUsuarioComPermissoesTrait;

    #[Test]
    public function abaAssinaturaFicaEntrePushEAgendaParaQuemTemOModulo(): void
    {
        $client = static::createClient();
        $tenant = $this->criarTenant();
        $this->logarComTenant($client, $this->criarUsuarioComPermissoes($tenant, [
            'modules.djen.view', 'modules.agenda.view', 'modules.assinatura_eletronica.view',
        ]), $tenant);
        $this->limparIdentityMap();

        $this->chaveDaAssinatura(true);

        $crawler = $client->request('GET', '/push-processual');

        self::assertResponseIsSuccessful();
        $abas = $crawler->filter('.navtop-subnav > a')->each(static fn ($a): string => trim($a->text()));
        $posicao = array_search('Assinatura', $abas, true);
        self::assertIsInt($posicao, 'aba Assinatura: ' . implode(' / ', $abas));
        self::assertSame(['Push Processual', 'Assinatura', 'Agenda'], array_slice($abas, $posicao - 1, 3));
        self::assertCount(1, $crawler->filter('.navtop-subnav > a[href="/assinatura"]'));
    }

    #[Test]
    public function abaAssinaturaSomeParaQuemNaoTemOModulo(): void
    {
        $client = static::createClient();
        $tenant = $this->criarTenant();
        $this->logarComTenant($client, $this->criarUsuarioComPermissoes($tenant, ['modules.tarefas.view']), $tenant);
        $this->limparIdentityMap();

        $this->chaveDaAssinatura(true);

        $crawler = $client->request('GET', '/tarefas/minhas');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.navtop-subnav a[href="/assinatura"]'));
    }

    #[Test]
    public function abaAssinaturaSomeComAChaveDoMasterDesligada(): void
    {
        $client = static::createClient();
        $tenant = $this->criarTenant();
        $this->logarComTenant($client, $this->criarUsuarioComPermissoes($tenant, ['modules.djen.view', 'modules.assinatura_eletronica.view']), $tenant);
        $this->limparIdentityMap();

        $this->chaveDaAssinatura(false);

        $crawler = $client->request('GET', '/push-processual');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.navtop-subnav a[href="/assinatura"]'));
    }

    #[Test]
    public function botaoDoMenuNasceFechado(): void
    {
        $client = static::createClient();
        $tenant = $this->criarTenant();
        $this->logarComTenant($client, $this->criarGestor($tenant, 'g_' . uniqid() . '@test.com'), $tenant);
        $this->limparIdentityMap();

        $crawler = $client->request('GET', '/push-processual');

        self::assertCount(1, $crawler->filter('.navtop-left > button#sidebarToggleBtn[aria-expanded="false"]'));

        // Quem abre e fecha o menu é o script do _sidebar (com nonce, vale também sob a CSP do Master).
        $script = (string) file_get_contents(__DIR__ . '/../../../templates/_sidebar.html.twig');
        self::assertStringContainsString("if (botaoMenu) botaoMenu.setAttribute('aria-expanded', 'true');", $script);
        self::assertStringContainsString("if (botaoMenu) botaoMenu.setAttribute('aria-expanded', 'false');", $script);
        self::assertStringNotContainsString('MutationObserver', (string) file_get_contents(__DIR__ . '/../../../templates/base.html.twig'));
    }

    /** Chave global `assinatura` do Master (nasce desligada pela migration; ligada, a aba aparece para quem tem o módulo). */
    private function chaveDaAssinatura(bool $ligada): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'assinatura']);
        if (null === $estado) {
            $estado = new RecursoEstado('assinatura');
            $this->em()->persist($estado);
        }
        if ($ligada) {
            $estado->reativar(null, new \DateTimeImmutable());
        } else {
            $estado->desativar(null, null, null, new \DateTimeImmutable());
        }
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
