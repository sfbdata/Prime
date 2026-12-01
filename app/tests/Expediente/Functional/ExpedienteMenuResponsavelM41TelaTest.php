<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ExpedienteController;
use App\Pasta\Entity\Pasta;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaUsuarioComPermissoesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * M4.1, etapa 3 (H14): estrutura do menu de Responsável da linha, a que o CSS do desenho (cabeçalho claro) usa.
 * Combinador de filho direto: o arranjo importa, não "existe em algum lugar".
 */
#[CoversClass(ExpedienteController::class)]
final class ExpedienteMenuResponsavelM41TelaTest extends JusPrimeWebTestCase
{
    use CriaUsuarioComPermissoesTrait;

    #[TestDox('o menu da linha: busca e X no cabeçalho (filhos diretos), lista com "Sem responsável" de avatar vazio e o estado vazio')]
    public function testEstruturaDoMenuDaLinha(): void
    {
        $client = static::createClient();
        $em     = static::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant();
        $tenant->setName('Menu resp M41 ' . uniqid());
        $em->persist($tenant);
        $em->flush();
        $quem = $this->criarUsuarioComPermissoes($tenant, ['modules.expediente.view', 'resources.pasta.view', 'resources.pasta.edit']);
        $pasta = new Pasta();
        $pasta->setNup('NUP-M41-' . strtoupper(uniqid()));
        $pasta->setTenant($tenant);
        $em->persist($pasta);
        $em->flush();

        $this->logarComTenant($client, $quem, $tenant);
        $crawler = $client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral?busca=' . rawurlencode($pasta->getNup()));
        self::assertResponseIsSuccessful();

        $menu = '#pastaRespMenu[role="dialog"]';
        self::assertCount(1, $crawler->filter($menu . ' > .pasta-resp-busca-wrap:first-child > input.pasta-resp-busca'));
        self::assertCount(1, $crawler->filter($menu . ' > .pasta-resp-busca-wrap > i.pasta-resp-busca-icone'));
        self::assertCount(1, $crawler->filter($menu . ' > .pasta-resp-busca-wrap > button.pasta-resp-fechar[aria-label="Fechar"]'));
        self::assertCount(1, $crawler->filter($menu . ' > .pasta-resp-busca-wrap + #pastaRespLista[role="listbox"]'));
        self::assertCount(1, $crawler->filter('#pastaRespLista > .pasta-resp-opcao[data-user-id=""] > .resp-avatar-vazio'));
        self::assertCount(1, $crawler->filter('#pastaRespLista > .pasta-resp-vazio[hidden]'));
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
