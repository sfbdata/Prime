<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Permission\ResourceAccess;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Pasta\Entity\CadeadoDaPasta;
use App\Pasta\Entity\ModoDoCadeado;
use App\Pasta\Entity\Pasta;
use App\Tenant\Controller\AcessoDoColaboradorController;
use App\Tests\Factory\Pasta\PastaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * "Conceder acesso a uma pasta" na aba Acessos da edição do colaborador (spec editar-colaborador-desenho-20 §7, D5):
 * a busca e o POST, com as travas de escritório, de permissão e de pasta.
 */
#[CoversClass(AcessoDoColaboradorController::class)]
final class AcessoDoColaboradorControllerTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private Tenant $tenant;
    private User $admin;
    private User $pessoa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->tenant = $this->escritorio('Escritório Acessos');
        $this->admin  = $this->criarPessoa('Admin Acessos');
        $this->vinculo($this->admin, $this->tenant, ['admin.users.manage', 'admin.access_requests.approve', 'modules.pastas.view', 'modules.pastas.edit']);
        $this->pessoa = $this->criarPessoa('Pessoa Acessos');
        $this->vinculo($this->pessoa, $this->tenant, []);

        $storage = new class () implements ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }
            public function setToken(string $tokenId, string $token): void
            {
            }
            public function removeToken(string $tokenId): ?string
            {
                return null;
            }
            public function hasToken(string $tokenId): bool
            {
                return true;
            }
            public function clear(): void
            {
            }
        };
        static::getContainer()->set('security.csrf.token_storage', $storage);
    }

    #[TestDox('Concede: grava o acesso à pasta, volta para a aba Acessos e a pasta aparece na tabela')]
    public function testConcede(): void
    {
        $pasta = $this->pasta($this->tenant, 'Maria Concedida');
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $this->postar($this->pessoa, $pasta->getId(), ['canView' => '1', 'canEdit' => '1']);

        self::assertResponseRedirects('/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/edit-role?tab=acessos');
        $acesso = $this->acesso($this->pessoa, (int) $pasta->getId());
        self::assertNotNull($acesso);
        self::assertSame([true, true, false], [$acesso->isCanView(), $acesso->isCanEdit(), $acesso->isCanDelete()]);
        self::assertSame($this->admin->getId(), $acesso->getGrantedBy()?->getId());
        self::assertSame($this->tenant->getId(), $acesso->getTenant()?->getId());

        $tela = $this->client->followRedirect();
        self::assertStringContainsString((string) $pasta->getNup(), $tela->filter('#tab-acessos > section.colab-card > .sc > table.tb > tbody')->text());
    }

    #[TestDox('A aba Acessos mostra o bloco Conceder a quem pode aprovar pedidos de acesso')]
    public function testTelaMostraOBloco(): void
    {
        $this->logarComTenant($this->client, $this->admin, $this->tenant);
        $tela = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/edit-role');

        $form = $tela->filter('#tab-acessos > section.colab-card > .sc > form.conceder[data-conceder]');
        self::assertCount(1, $form);
        self::assertSame('Conceder acesso a uma pasta', trim($form->filter('form > label.f.conceder-campo')->getNode(0)->firstChild->textContent ?? ''));
        self::assertCount(1, $form->filter('form > label.f > input.in[data-conceder-busca]'));
        self::assertCount(1, $form->filter('form > input[type="hidden"][name="pasta_id"]'));
        self::assertSame(['canView', 'canEdit', 'canDelete'], $form->filter('form > fieldset.conceder-perm > label > input[type="checkbox"]')->each(static fn ($c): string => (string) $c->attr('name')));
        self::assertSame('Conceder', trim($form->filter('form > button.b[data-conceder-botao][disabled]')->text()));
    }

    #[TestDox('Sem admin.access_requests.approve: o bloco não aparece, a busca e o POST dão 403 e nada é gravado')]
    public function testSemPermissaoDeAprovar(): void
    {
        $gestor = $this->criarPessoa('Gestor sem aprovar');
        $this->vinculo($gestor, $this->tenant, ['admin.users.manage']);
        $pasta = $this->pasta($this->tenant, 'Pasta Negada');
        $this->logarComTenant($this->client, $gestor, $this->tenant);

        $tela = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/edit-role');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $tela->filter('form[data-conceder]'));

        $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/acessos/pastas?q=Negada');
        self::assertResponseStatusCodeSame(403);
        $this->postar($this->pessoa, $pasta->getId(), ['canView' => '1']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->acesso($this->pessoa, (int) $pasta->getId()));
    }

    #[TestDox('Pasta de outro escritório: a busca não a oferece e o POST dá 404 sem gravar')]
    public function testPastaDeOutroEscritorio(): void
    {
        $outro = $this->escritorio('Outro Escritório');
        $alheia = $this->pasta($outro, 'Cliente Alheio');
        $minha = $this->pasta($this->tenant, 'Cliente Meu');
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/acessos/pastas?q=Cliente');
        self::assertResponseIsSuccessful();
        $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['results'], 'id');
        self::assertContains($minha->getId(), $ids);
        self::assertNotContains($alheia->getId(), $ids);

        $this->postar($this->pessoa, $alheia->getId(), ['canView' => '1']);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->acesso($this->pessoa, (int) $alheia->getId()));
    }

    #[TestDox('Pessoa sem vínculo no escritório da URL: 404 sem gravar')]
    public function testPessoaDeOutroEscritorio(): void
    {
        $estranha = $this->criarPessoa('Pessoa de fora');
        $this->vinculo($estranha, $this->escritorio('Escritório da pessoa'), []);
        $pasta = $this->pasta($this->tenant, 'Pasta Interna');
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $this->postar($estranha, $pasta->getId(), ['canView' => '1']);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->acesso($estranha, (int) $pasta->getId()));
    }

    #[TestDox('Nenhuma permissão marcada: volta com aviso e nada é gravado')]
    public function testSemNenhumaPermissao(): void
    {
        $pasta = $this->pasta($this->tenant, 'Pasta Sem Marca');
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $this->postar($this->pessoa, $pasta->getId(), []);

        self::assertResponseRedirects('/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/edit-role?tab=acessos');
        self::assertNull($this->acesso($this->pessoa, (int) $pasta->getId()));
        $tela = $this->client->followRedirect();
        self::assertStringContainsString('Marque ao menos uma permissão para conceder o acesso.', $tela->text());
    }

    #[TestDox('Token CSRF errado: 403 sem gravar')]
    public function testTokenErrado(): void
    {
        $pasta = $this->pasta($this->tenant, 'Pasta Token');
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $this->client->request('POST', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/acessos/conceder', [
            '_token' => 'errado', 'pasta_id' => (string) $pasta->getId(), 'canView' => '1',
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->acesso($this->pessoa, (int) $pasta->getId()));
    }

    #[TestDox('Quem é de fora do escritório: 403 com a pessoa existente ou com id inexistente (não enumera ids)')]
    public function testDeForaDa403AntesDoAlvo(): void
    {
        $estranho = $this->criarPessoa('Admin de fora');
        $dele = $this->escritorio('Escritório do estranho');
        $this->vinculo($estranho, $dele, ['admin.users.manage', 'admin.access_requests.approve']);
        $this->logarComTenant($this->client, $estranho, $dele);

        foreach ([(string) $this->pessoa->getId(), '999999999'] as $alvo) {
            $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $alvo . '/acessos/pastas?q=a');
            self::assertResponseStatusCodeSame(403, 'busca, alvo ' . $alvo);
            $this->client->request('POST', '/tenant/' . $this->tenant->getId() . '/user/' . $alvo . '/acessos/conceder', ['_token' => 'TOKEN_conceder_acesso_' . $alvo]);
            self::assertResponseStatusCodeSame(403, 'conceder, alvo ' . $alvo);
        }
    }

    #[TestDox('Acesso que já existe à mesma pasta: atualiza o mesmo registro, sem duplicar')]
    public function testAtualizaSemDuplicar(): void
    {
        $pasta = $this->pasta($this->tenant, 'Pasta Repetida');
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $this->postar($this->pessoa, $pasta->getId(), ['canView' => '1']);
        $this->postar($this->pessoa, $pasta->getId(), ['canView' => '1', 'canDelete' => '1']);

        $this->em()->clear();
        $registros = $this->em()->getRepository(ResourceAccess::class)->findBy(['user' => $this->pessoa->getId(), 'resourceType' => ResourceAccess::RESOURCE_PASTA, 'resourceId' => $pasta->getId()]);
        self::assertCount(1, $registros);
        self::assertSame([true, false, true], [$registros[0]->isCanView(), $registros[0]->isCanEdit(), $registros[0]->isCanDelete()]);
    }

    #[TestDox('Pasta excluída: a busca não a oferece e o POST dá 404 sem gravar')]
    public function testPastaExcluida(): void
    {
        $pasta = $this->pasta($this->tenant, 'Cliente Excluido');
        $pasta->marcarExcluida($this->admin, new \DateTimeImmutable());
        $this->em()->flush();
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/acessos/pastas?q=Excluido');
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true)['results']);
        $this->postar($this->pessoa, $pasta->getId(), ['canView' => '1']);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->acesso($this->pessoa, (int) $pasta->getId()));
    }

    #[TestDox('A busca e a concessão seguem o cadeado do escritório da ficha')]
    public function testCadeadoDoEscritorioDaFicha(): void
    {
        $livre = $this->pasta($this->tenant, 'Cliente Livre');
        $trancada = $this->pasta($this->tenant, 'Cliente Trancado');
        $this->em()->persist(new CadeadoDaPasta($this->tenant, $trancada, ModoDoCadeado::Todos, null, new \DateTimeImmutable()));
        $this->em()->flush();
        $aberto = $this->outroEscritorio($this->admin);

        foreach ([$this->tenant, $aberto] as $daSessao) {
            $this->logarComTenant($this->client, $this->admin, $daSessao);
            self::assertSame([$livre->getId()], $this->idsDaBusca('Cliente'), (string) $daSessao->getName());
            $this->postar($this->pessoa, $trancada->getId(), ['canView' => '1']);
            self::assertResponseStatusCodeSame(404);
            self::assertNull($this->acesso($this->pessoa, (int) $trancada->getId()));
        }

        $this->postar($this->pessoa, $livre->getId(), ['canView' => '1']);
        self::assertResponseRedirects();
        self::assertNotNull($this->acesso($this->pessoa, (int) $livre->getId()), 'a pasta livre continua sendo concedida');
    }

    #[TestDox('O primário do escritório da ficha e o Master alcançam a pasta trancada')]
    public function testPrimarioEMasterAlcancamATrancada(): void
    {
        $trancada = $this->pasta($this->tenant, 'Cliente Trancado');
        $this->em()->persist(new CadeadoDaPasta($this->tenant, $trancada, ModoDoCadeado::Todos, null, new \DateTimeImmutable()));
        $primario = $this->criarPessoa('Primária Acessos');
        $this->vinculo($primario, $this->tenant, [], true);
        $outro = $this->escritorio('Escritório onde só colabora');
        $this->vinculo($primario, $outro, []);
        $master = $this->criarPessoa('Master Acessos')->setRoles(['ROLE_SUPER_ADMIN']);
        $this->vinculo($master, $outro, []);
        $this->em()->flush();

        foreach ([[$primario, $this->tenant], [$primario, $outro], [$master, $outro]] as [$quem, $daSessao]) {
            $this->logarComTenant($this->client, $quem, $daSessao);
            self::assertSame([$trancada->getId()], $this->idsDaBusca('Cliente'), $quem->getFullName() . ' em ' . $daSessao->getName());
        }
    }

    /** @return list<int> */
    private function idsDaBusca(string $termo): array
    {
        $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/acessos/pastas?q=' . $termo);
        self::assertResponseIsSuccessful();

        return array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['results'], 'id');
    }

    private function outroEscritorio(User $pessoa): Tenant
    {
        $escritorio = $this->escritorio('Escritório próprio');
        $this->vinculo($pessoa, $escritorio, [], true);

        return $escritorio;
    }

    /** @param array<string, string> $permissoes */
    private function postar(User $alvo, ?int $pastaId, array $permissoes): void
    {
        $this->client->request('POST', '/tenant/' . $this->tenant->getId() . '/user/' . $alvo->getId() . '/acessos/conceder', [
            '_token' => 'TOKEN_conceder_acesso_' . $alvo->getId(),
            'pasta_id' => (string) $pastaId,
        ] + $permissoes);
    }

    private function acesso(User $pessoa, int $pastaId): ?ResourceAccess
    {
        $this->em()->clear();

        return $this->em()->getRepository(ResourceAccess::class)->findOneBy(['user' => $pessoa->getId(), 'resourceType' => ResourceAccess::RESOURCE_PASTA, 'resourceId' => $pastaId]);
    }

    private function pasta(Tenant $tenant, string $cliente): Pasta
    {
        return PastaFactory::createOne(['tenant' => $tenant, 'nomeCliente' => $cliente, 'criadoPor' => $this->admin])->_real();
    }

    private function escritorio(string $nome): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName($nome . ' ' . uniqid());
        $this->em()->persist($tenant);
        $this->em()->flush();

        return $tenant;
    }

    private function criarPessoa(string $nome): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail('acesso_' . uniqid() . '@test.com');
        $user->setFullName($nome);
        $user->setRoles(['ROLE_USER']);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /** @param list<string> $permissoes */
    private function vinculo(User $pessoa, Tenant $escritorio, array $permissoes, bool $primario = false): void
    {
        $perfil = (new TenantRole())->setTenant($escritorio)->setName('Equipe ' . uniqid())->setIsSystem($primario);
        $this->em()->persist($perfil);
        foreach ($permissoes as $codigo) {
            $ligacao = (new TenantRolePermission())->setTenantRole($perfil)->setPermission($this->permissao($codigo));
            $perfil->getTenantRolePermissions()->add($ligacao);
            $this->em()->persist($ligacao);
        }
        $this->em()->persist((new UserTenant($pessoa, $escritorio))->setTenantRole($perfil));
        $this->em()->flush();
    }

    private function permissao(string $codigo): Permission
    {
        $permissao = $this->em()->getRepository(Permission::class)->findOneBy(['code' => $codigo]);
        if ($permissao === null) {
            $permissao = (new Permission())->setCode($codigo)->setDescription($codigo)->setGroup(explode('.', $codigo)[0]);
            $this->em()->persist($permissao);
            $this->em()->flush();
        }

        return $permissao;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
