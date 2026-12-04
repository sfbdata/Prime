<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Functional;

use App\Controller\TenantController;
use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Profile\Entity\VinculoNoEscritorio;
use App\Profile\Enum\VinculoColaborador;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Admissão, início do contrato e CNPJ pela ficha do colaborador: o RH e os administradores alteram aqui (no Meu Perfil
 * os três ficam só para leitura). Cada campo aparece conforme o tipo de vínculo (a admissão aparece sempre) e o que não
 * aparece ou não foi enviado não apaga o valor gravado.
 */
#[CoversClass(TenantController::class)]
final class ContratoNaFichaDoColaboradorTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();

        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório Contrato ' . uniqid());
        $this->em()->persist($this->tenant);
        $this->em()->flush();

        $this->admin = $this->criarPessoa('Admin Contrato');
        $this->admin->setRoles(['ROLE_SUPER_ADMIN']);
        $this->em()->persist(new UserTenant($this->admin, $this->tenant));
        $this->em()->flush();

        $this->logarComTenant($this->client, $this->admin, $this->tenant);
    }

    #[TestDox('CLT: a ficha mostra só a admissão; início do contrato e CNPJ ficam escondidos e não são enviados')]
    public function testCltSoAdmissao(): void
    {
        $pessoa = $this->colaborador(VinculoColaborador::Clt);

        $form = $this->abrir($pessoa)->filter('form[name=edit_user_tenant_role]');

        self::assertCount(1, $form->filter('[name="edit_user_tenant_role[dataAdmissao]"]'));
        self::assertSame('clt', $form->filter('[name="edit_user_tenant_role[tipoVinculo]"] option[selected]')->attr('value'));
        self::assertEscondido($form, 'contratoInicio', true);
        self::assertEscondido($form, 'cnpj', true);
    }

    #[TestDox('PJ: a ficha mostra admissão, início do contrato e CNPJ com o valor gravado; demais vínculos, sem CNPJ')]
    public function testPjMostraOsTres(): void
    {
        $pj = $this->colaborador(VinculoColaborador::Pj, '2021-01-01', '12345678000190');
        $form = $this->abrir($pj)->filter('form[name=edit_user_tenant_role]');
        self::assertCount(1, $form->filter('[name="edit_user_tenant_role[dataAdmissao]"]'));
        self::assertSame('2021-01-01', $form->filter('[name="edit_user_tenant_role[contratoInicio]"]')->attr('value'));
        self::assertSame('12345678000190', $form->filter('[name="edit_user_tenant_role[cnpj]"]')->attr('value'));

        self::assertEscondido($form, 'cnpj', false);

        $socio = $this->colaborador(VinculoColaborador::Socio, '2022-02-02');
        $form = $this->abrir($socio)->filter('form[name=edit_user_tenant_role]');
        self::assertEscondido($form, 'contratoInicio', false);
        self::assertEscondido($form, 'cnpj', true);
    }

    #[TestDox('RH altera os três pela ficha: grava e registra os campos no histórico do escritório')]
    public function testRhAlteraOsTres(): void
    {
        $pj = $this->colaborador(VinculoColaborador::Pj, '2021-01-01', '12345678000190');

        $this->salvar($pj, ['dataAdmissao' => '2024-02-10', 'contratoInicio' => '2026-03-01', 'cnpj' => '11.222.333/0001-81']);

        self::assertResponseRedirects();
        $this->em()->clear();
        [$userTenant, $vinculo] = $this->gravado($pj);
        self::assertSame('2024-02-10', $userTenant?->getDataAdmissao()?->format('Y-m-d'));
        self::assertSame('2026-03-01', $vinculo?->getContratoInicio()?->format('Y-m-d'));
        self::assertSame('11222333000181', $vinculo?->getCnpj());

        $registro = $this->em()->getRepository(AuditLog::class)->findOneBy(['action' => 'dados', 'entityId' => (string) $pj->getId(), 'tenantId' => $this->tenant->getId()]);
        self::assertNotNull($registro);
        self::assertSame($this->admin->getId(), $registro->getActorUserId());
        self::assertEqualsCanonicalizing(['dataAdmissao', 'contratoInicio', 'cnpj'], array_keys($registro->getChanges()['diff']['changes']));
    }

    #[TestDox('campos do contrato ausentes na requisição não apagam o que está gravado')]
    public function testAusenteNaoApaga(): void
    {
        $pj = $this->colaborador(VinculoColaborador::Pj, '2021-01-01', '12345678000190', '2020-05-04');

        $this->salvar($pj, [], retirar: ['dataAdmissao', 'contratoInicio', 'cnpj']);

        self::assertResponseRedirects();
        $this->em()->clear();
        [$userTenant, $vinculo] = $this->gravado($pj);
        self::assertSame('2020-05-04', $userTenant?->getDataAdmissao()?->format('Y-m-d'));
        self::assertSame('2021-01-01', $vinculo?->getContratoInicio()?->format('Y-m-d'));
        self::assertSame('12345678000190', $vinculo?->getCnpj());
    }

    #[TestDox('CLT: início do contrato e CNPJ enviados fora do tipo do vínculo não são gravados; a admissão é')]
    public function testCltNaoGravaInicioNemCnpj(): void
    {
        $clt = $this->colaborador(VinculoColaborador::Clt);

        $this->salvar($clt, ['dataAdmissao' => '2024-02-10', 'contratoInicio' => '2026-03-01', 'cnpj' => '11.222.333/0001-81']);

        self::assertResponseRedirects();
        $this->em()->clear();
        [$userTenant, $vinculo] = $this->gravado($clt);
        self::assertSame('2024-02-10', $userTenant?->getDataAdmissao()?->format('Y-m-d'));
        self::assertNull($vinculo?->getContratoInicio());
        self::assertNull($vinculo?->getCnpj());
    }

    #[TestDox('RH troca o tipo de CLT para PJ já com início e CNPJ; voltar para CLT não apaga os dois; cada troca fica no histórico')]
    public function testRhTrocaOTipoDeVinculo(): void
    {
        $this->logarComTenant($this->client, $this->gestorSoComGestaoDeUsuarios(), $this->tenant);
        $pessoa = $this->colaborador(VinculoColaborador::Clt);

        $this->salvar($pessoa, ['tipoVinculo' => 'pj', 'contratoInicio' => '2026-03-01', 'cnpj' => '11.222.333/0001-81']);
        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame(VinculoColaborador::Pj, $this->gravado($pessoa)[1]?->getTipo());

        $this->salvar($pessoa, ['tipoVinculo' => 'clt'], retirar: ['contratoInicio', 'cnpj']);
        self::assertResponseRedirects();
        $this->em()->clear();
        $vinculo = $this->gravado($pessoa)[1];
        self::assertSame(VinculoColaborador::Clt, $vinculo?->getTipo());
        self::assertSame('2026-03-01', $vinculo->getContratoInicio()?->format('Y-m-d'));
        self::assertSame('11222333000181', $vinculo->getCnpj());

        $registros = $this->em()->getRepository(AuditLog::class)->findBy(['action' => 'dados', 'entityId' => (string) $pessoa->getId(), 'tenantId' => $this->tenant->getId()], ['id' => 'ASC']);
        self::assertSame(
            [['tipoVinculo', 'contratoInicio', 'cnpj'], ['tipoVinculo']],
            array_map(static fn (AuditLog $r): array => array_keys($r->getChanges()['diff']['changes']), $registros),
        );
    }

    #[TestDox('Tipo de vínculo ausente na requisição continua o gravado; tipo que não existe é recusado')]
    public function testTipoAusenteOuInvalido(): void
    {
        $pj = $this->colaborador(VinculoColaborador::Pj, '2021-01-01', '12345678000190');

        $this->salvar($pj, [], retirar: ['tipoVinculo']);
        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame(VinculoColaborador::Pj, $this->gravado($pj)[1]?->getTipo());

        $this->salvar($pj, ['tipoVinculo' => 'inventado']);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame(VinculoColaborador::Pj, $this->gravado($pj)[1]?->getTipo());
    }

    #[TestDox('CNPJ com dígito errado é recusado como no Meu Perfil; com letras e dígito certo é aceito')]
    public function testCnpjValidado(): void
    {
        $pj = $this->colaborador(VinculoColaborador::Pj, '2021-01-01', '12345678000190');

        $this->salvar($pj, ['cnpj' => '12.ABC.345/01DE-36']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('CNPJ inválido', (string) $this->client->getResponse()->getContent());
        $this->em()->clear();
        self::assertSame('12345678000190', $this->gravado($pj)[1]?->getCnpj());

        $this->salvar($pj, ['cnpj' => '12.abc.345/01de-35']);
        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame('12ABC34501DE35', $this->gravado($pj)[1]?->getCnpj());
    }

    #[TestDox('Quem só tem admin.users.manage altera admissão, início e CNPJ pela ficha')]
    public function testSoComGestaoDeUsuariosAltera(): void
    {
        $gestor = $this->gestorSoComGestaoDeUsuarios();
        $this->logarComTenant($this->client, $gestor, $this->tenant);
        $pj = $this->colaborador(VinculoColaborador::Pj, '2021-01-01', '12345678000190');

        $this->salvar($pj, ['dataAdmissao' => '2024-02-10', 'contratoInicio' => '2026-03-01', 'cnpj' => '11.222.333/0001-81']);

        self::assertResponseRedirects();
        $this->em()->clear();
        [$userTenant, $vinculo] = $this->gravado($pj);
        self::assertSame('2024-02-10', $userTenant?->getDataAdmissao()?->format('Y-m-d'));
        self::assertSame('2026-03-01', $vinculo?->getContratoInicio()?->format('Y-m-d'));
        self::assertSame('11222333000181', $vinculo?->getCnpj());
    }

    #[TestDox('Reenviar a ficha de PJ com o CNPJ antigo inválido, sem mexer nele, passa e o CNPJ continua igual')]
    public function testCnpjAntigoInvalidoNaoMexidoPassa(): void
    {
        $pj = $this->colaborador(VinculoColaborador::Pj, '2021-01-01', '12345678000199');

        $this->salvar($pj, ['contratoInicio' => '2026-03-01']);

        self::assertResponseRedirects();
        $this->em()->clear();
        $vinculo = $this->gravado($pj)[1];
        self::assertSame('12345678000199', $vinculo?->getCnpj());
        self::assertSame('2026-03-01', $vinculo?->getContratoInicio()?->format('Y-m-d'));
    }

    #[TestDox('Colaborador de outro escritório não é alcançado pela ficha deste: 404 e nada é gravado')]
    public function testColaboradorDeOutroEscritorioNaoEAlcancado(): void
    {
        $gestor = $this->gestorSoComGestaoDeUsuarios();
        $this->logarComTenant($this->client, $gestor, $this->tenant);
        $outroEscritorio = new Tenant();
        $outroEscritorio->setName('Outro Escritório ' . uniqid());
        $this->em()->persist($outroEscritorio);
        $estranho = $this->criarPessoa('Colaborador de fora');
        $vinculoDeFora = new VinculoNoEscritorio($outroEscritorio, $estranho);
        $vinculoDeFora->definirTipo(VinculoColaborador::Pj);
        $vinculoDeFora->definirCnpj('12345678000190');
        $this->em()->persist($vinculoDeFora);
        $this->em()->persist(new UserTenant($estranho, $outroEscritorio));
        $this->em()->flush();

        $url = '/tenant/' . $this->tenant->getId() . '/user/' . $estranho->getId() . '/edit-role';
        $this->client->request('POST', $url, ['edit_user_tenant_role' => ['dataAdmissao' => '2024-02-10', 'contratoInicio' => '2026-03-01', 'cnpj' => '11.222.333/0001-81']]);

        self::assertResponseStatusCodeSame(404);
        $this->em()->clear();
        $linha = $this->em()->getConnection()->fetchAssociative(
            'SELECT cnpj, contrato_inicio FROM vinculo_no_escritorio WHERE tenant_id = ? AND user_id = ?',
            [$outroEscritorio->getId(), $estranho->getId()],
        );
        self::assertSame(['cnpj' => '12345678000190', 'contrato_inicio' => null], $linha);
    }

    private static function assertEscondido(Crawler $form, string $campo, bool $escondido): void
    {
        $input = $form->filter('[name="edit_user_tenant_role[' . $campo . ']"]');
        self::assertSame($escondido, $input->attr('disabled') !== null, $campo);
        self::assertSame($escondido, str_contains((string) $input->closest('label')?->attr('style'), 'display:none'), $campo);
    }

    // ── apoio ──────────────────────────────────────────────────────────────

    /** @param list<string> $retirar */
    private function salvar(User $alvo, array $valores, array $retirar = []): void
    {
        $url     = '/tenant/' . $this->tenant->getId() . '/user/' . $alvo->getId() . '/edit-role';
        $tela    = $this->client->request('GET', $url);
        $form    = $tela->filter('form[name=edit_user_tenant_role]')->form();
        $enviar  = $form->getPhpValues();
        $enviar['edit_user_tenant_role']['_token'] = (string) $tela->filter('input[name="edit_user_tenant_role[_token]"]')->attr('value');
        foreach ($valores as $campo => $valor) {
            $enviar['edit_user_tenant_role'][$campo] = $valor;
        }
        foreach ($retirar as $campo) {
            unset($enviar['edit_user_tenant_role'][$campo]);
        }
        $this->client->request('POST', $url, $enviar, [], ['HTTP_REFERER' => 'http://localhost' . $url]);
    }

    /** @return array{0: ?UserTenant, 1: ?VinculoNoEscritorio} */
    private function gravado(User $pessoa): array
    {
        return [
            $this->em()->getRepository(UserTenant::class)->findOneBy(['tenant' => $this->tenant->getId(), 'user' => $pessoa->getId()]),
            $this->em()->getRepository(VinculoNoEscritorio::class)->findOneBy(['tenant' => $this->tenant->getId(), 'usuario' => $pessoa->getId()]),
        ];
    }

    private function gestorSoComGestaoDeUsuarios(): User
    {
        $gestor = $this->criarPessoa('Gestor de usuários');
        $perfil = (new TenantRole())->setTenant($this->tenant)->setName('Gestão ' . uniqid());
        $this->em()->persist($perfil);
        $permissao = $this->em()->getRepository(Permission::class)->findOneBy(['code' => 'admin.users.manage'])
            ?? (new Permission())->setCode('admin.users.manage')->setDescription('admin.users.manage')->setGroup('admin');
        $this->em()->persist($permissao);
        $ligacao = (new TenantRolePermission())->setTenantRole($perfil)->setPermission($permissao);
        $perfil->getTenantRolePermissions()->add($ligacao);
        $this->em()->persist($ligacao);
        $this->em()->persist((new UserTenant($gestor, $this->tenant))->setTenantRole($perfil));
        $this->em()->flush();

        return $gestor;
    }

    private function abrir(User $pessoa): Crawler
    {
        $tela = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $pessoa->getId() . '/edit-role');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function colaborador(VinculoColaborador $tipo, ?string $inicio = null, ?string $cnpj = null, ?string $admissao = null): User
    {
        $pessoa = $this->criarPessoa('Colaborador ' . $tipo->value);
        $userTenant = new UserTenant($pessoa, $this->tenant);
        $userTenant->setCodigoFuncionario((string) random_int(1000, 9999));
        $perfil = new TenantRole();
        $perfil->setTenant($this->tenant);
        $perfil->setName('Perfil ' . uniqid());
        $this->em()->persist($perfil);
        $userTenant->setTenantRole($perfil);
        if ($admissao !== null) {
            $userTenant->setDataAdmissao(new \DateTimeImmutable($admissao));
        }
        $this->em()->persist($userTenant);
        $vinculo = new VinculoNoEscritorio($this->tenant, $pessoa);
        $vinculo->definirTipo($tipo);
        $vinculo->definirContratoInicio($inicio === null ? null : new \DateTimeImmutable($inicio));
        $vinculo->definirCnpj($cnpj);
        $this->em()->persist($vinculo);
        $this->em()->flush();

        return $pessoa;
    }

    private function criarPessoa(string $nome): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail('contrato_' . uniqid() . '@test.com');
        $user->setFullName($nome);
        $user->setRoles(['ROLE_USER']);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
