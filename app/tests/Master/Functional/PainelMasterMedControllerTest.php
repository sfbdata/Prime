<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\PainelMasterMedController;
use App\Service\PermissionChecker;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Central do Med, `/master/med` (spec docs/specs/master-med-perfil-e-casca.md, MM2, MM3 e §3.3): abre para o Master do
 * BlueJus e para o Master Med; os demais recebem 403. O Master Med não ganha nada além dela: o `/master` continua
 * fechado para ele e o PermissionChecker não lhe dá bypass.
 */
#[CoversClass(PainelMasterMedController::class)]
final class PainelMasterMedControllerTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private TenantRole $perfilSecundario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório Master Med ' . uniqid());
        $this->em->persist($this->tenant);

        $this->perfilSecundario = new TenantRole();
        $this->perfilSecundario->setTenant($this->tenant);
        $this->perfilSecundario->setName('Advogado (a)');
        $this->perfilSecundario->setIsSystem(false);
        $this->em->persist($this->perfilSecundario);
        $this->em->flush();
    }

    #[TestDox('o Master do BlueJus abre a central do Med: título do desenho e o estado vazio, sem dado')]
    public function testMasterAbre(): void
    {
        $this->entrarComo(['ROLE_SUPER_ADMIN']);

        $crawler = $this->client->request('GET', '/master/med');

        self::assertResponseIsSuccessful();
        self::assertSame('Master do Sistema Med BlueJus', trim($crawler->filter('.mmed-page > .mmed-topo > h1.mmed-titulo')->text()));
        self::assertCount(1, $crawler->filter('.mmed-page > .mmed-topo > h1.mmed-titulo > i.bi.bi-heart-pulse'));
        // PR 2: o cartão provisório do PR 1 deu lugar às abas do desenho 21, cada uma com o estado vazio do desenho
        // (o conteúdo da casca está no CascaDoMasterMedTest).
        self::assertGreaterThan(0, $crawler->filter('.mmed-page .mmed-vz')->count());
        self::assertSame('Nada pendente.', trim($crawler->filter('section[data-mmed-secao="visao"] .mmed-lst > .mmed-vz')->text()));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('wireframe', mb_strtolower($html));
        self::assertStringNotContainsString('em construção', mb_strtolower($html));
    }

    #[TestDox('o Master Med (sem ser Master) abre a central do Med')]
    public function testMasterMedAbre(): void
    {
        $this->entrarComo(['ROLE_MASTER_MED']);

        $this->client->request('GET', '/master/med');

        self::assertResponseIsSuccessful();
    }

    #[TestDox('usuário comum recebe 403 na central do Med')]
    public function testComumRecebe403(): void
    {
        $this->entrarComo(['ROLE_USER']);

        $this->client->request('GET', '/master/med');

        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('anônimo vai para o login')]
    public function testAnonimoVaiAoLogin(): void
    {
        $this->client->request('GET', '/master/med');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    #[TestDox('MM2: quem só tem ROLE_MASTER_MED recebe 403 no /master e nos dados do painel do Master')]
    public function testMasterMedNaoAbreOMaster(): void
    {
        $this->entrarComo(['ROLE_MASTER_MED']);

        $this->client->request('GET', '/master');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/master/dados/contas');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('MM2: o Master Med não ganha bypass de permissão; a lista de perfis (protegida por permissão) continua recusando')]
    public function testMasterMedSemBypassDePermissao(): void
    {
        $masterMed = $this->entrarComo(['ROLE_MASTER_MED']);

        $this->client->request('GET', sprintf('/tenant/%d/roles', $this->tenant->getId()));
        self::assertResponseStatusCodeSame(403);

        $checker = static::getContainer()->get(PermissionChecker::class);
        self::assertFalse($checker->canAccessModule($masterMed, $this->tenant, 'clientes'));
        self::assertFalse($checker->canAdminister($masterMed, $this->tenant, 'roles.manage'));
        self::assertFalse($checker->hasPermission($masterMed, $this->tenant, 'admin.users.manage'));

        // Contraprova: com o mesmo vínculo, o Master do BlueJus passa (bypass do ROLE_SUPER_ADMIN, falha conhecida aceita).
        $master = (new User())->setRoles(['ROLE_SUPER_ADMIN']);
        self::assertTrue($checker->canAccessModule($master, $this->tenant, 'clientes'));
    }

    /** @param list<string> $papeis */
    private function entrarComo(array $papeis): User
    {
        $user = new User();
        $user->setEmail(uniqid('master_med_') . '@test.com');
        $user->setFullName('Usuário Master Med');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);

        $vinculo = new UserTenant($user, $this->tenant);
        $vinculo->setTenantRole($this->perfilSecundario);
        $this->em->persist($vinculo);
        $this->em->flush();

        $this->logarComTenant($this->client, $user, $this->tenant);

        return $user;
    }
}
