<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Functional;

use App\Entity\Auth\Invitation;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Tenant\Controller\ColaboradorDesligadoController;
use App\Tenant\Entity\SaidaDaEquipe;
use App\Tenant\Enum\MotivoDaSaida;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * O colaborador desligado (spec editar-colaborador-desenho-20 §8, M8.2 etapa 3): o motivo da confirmação (D2), o "Ver"
 * com todas as abas desabilitadas e o aviso (D4) e o "Reativar colaborador" por convite novo (D3), com as travas de
 * escritório e de permissão.
 */
#[CoversClass(ColaboradorDesligadoController::class)]
final class ColaboradorDesligadoControllerTest extends JusPrimeWebTestCase
{
    private const PERMISSOES_DO_ADMIN = ['admin.users.manage', 'admin.users.invite'];

    private KernelBrowser $client;
    private Tenant $tenant;
    private User $admin;
    private User $pessoa;
    private TenantRole $perfilDaPessoa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->tenant = $this->escritorio('Escritório Desligados');
        $this->admin = $this->criarPessoa('Admin Desligados');
        $this->vinculo($this->admin, $this->tenant, $this->perfil($this->tenant, self::PERMISSOES_DO_ADMIN));
        $this->pessoa = $this->criarPessoa('Diego Santana Farias');
        $this->perfilDaPessoa = $this->perfil($this->tenant, []);
        $this->vinculo($this->pessoa, $this->tenant, $this->perfilDaPessoa)->setCodigoFuncionario('0003');
        $this->em()->flush();

        static::getContainer()->set('security.csrf.token_storage', new class () implements ClearableTokenStorageInterface {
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
        });
    }

    #[TestDox('D2: o motivo da confirmação vai para a saída, e a lista leva o "Ver" do desligado')]
    public function testDesligarGuardaOMotivo(): void
    {
        $this->logarComTenant($this->client, $this->admin, $this->tenant);
        $tela = $this->client->request('GET', $this->url($this->pessoa, 'edit-role'));
        $campo = $tela->filter('#tab-perfil .conf > form.conf-form > label.f.conf-motivo > input.in[name="motivo"]');
        self::assertCount(1, $campo);
        self::assertSame('Ex.: pedido de desligamento', $campo->attr('placeholder'));
        self::assertSame('200', $campo->attr('maxlength'));

        $this->client->request('POST', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/remover', [
            '_token' => 'TOKEN_remover_' . $this->pessoa->getId(),
            'motivo' => '  Pedido de desligamento  ',
        ]);
        self::assertResponseRedirects('/tenant/' . $this->tenant->getId() . '/users');

        $this->em()->clear();
        $saida = $this->em()->getRepository(SaidaDaEquipe::class)->findOneBy(['usuario' => $this->pessoa->getId()]);
        self::assertSame('Pedido de desligamento', $saida?->getMotivoTexto());

        $lista = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/users');
        $ver = $lista->filter('.colab-lista[data-desligados] > .tr.off[data-email="' . $this->pessoa->getEmail() . '"] > span.dir > a.b.pq');
        self::assertCount(1, $ver);
        self::assertSame($this->url($this->pessoa, 'desligado'), $ver->attr('href'));
        self::assertSame('Ver', trim($ver->text()));
        self::assertCount(1, $ver->filter('i.bi-eye'));

        // O "Ver" mostra o código e o perfil do rastro da remoção, e o motivo no aviso.
        $tela = $this->client->request('GET', $this->url($this->pessoa, 'desligado'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('código 0003', $tela->filter('.cab > .cab-id > .cab-sub')->text());
        self::assertSame($this->perfilDaPessoa->getNomeExibido(), trim($tela->filter('.cab > span.pfc')->text()));
        self::assertStringContainsString('Motivo: Pedido de desligamento.', $tela->filter('.colab-off > section.colab-card > .info.cab-aviso')->text());
    }

    #[TestDox('D4: o "Ver" traz o cabeçalho do desligado, todas as abas, tudo desabilitado e só Reativar e Voltar')]
    public function testVerDoDesligado(): void
    {
        $this->desligar($this->pessoa, null);
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $tela = $this->client->request('GET', $this->url($this->pessoa, 'desligado'));

        self::assertResponseIsSuccessful();
        self::assertSame('Colaboradores', trim($tela->filter('.navtop-page-title')->text()));
        $cab = $tela->filter('.colab.colab-ed.colab-off > section.colab-card > .cab');
        self::assertCount(1, $cab->filter('.cab > span.av.av-off'));
        self::assertCount(0, $cab->filter('[data-nome-abrir], form[data-nome-form]'), 'o desligado não tem o lápis do nome');
        self::assertSame('Desligado em ' . (new \DateTimeImmutable())->format('d/m/Y'), trim($cab->filter('.cab > span.et.et-off')->text()));
        self::assertCount(1, $cab->filter('.cab > span.et.et-off > i.bi-person-dash'));
        self::assertCount(0, $cab->filter('.et-ativo'));
        $aviso = $tela->filter('.colab-off > section.colab-card > .info.cab-aviso[role="note"]');
        self::assertSame('Colaborador desligado. Motivo: não informado. Não acessa mais o sistema. O histórico abaixo continua guardado para consulta.', trim(preg_replace('/\s+/', ' ', $aviso->text()) ?? ''));
        self::assertCount(8, $tela->filter('.colab-off > section.colab-card > .tabs > button[role="tab"]'));

        // Perfil e Dados: tudo desabilitado e vazio; sem Salvar, sem Remover, sem confirmação de desligar.
        $perfil = $tela->filter('#tab-perfil');
        self::assertGreaterThan(0, $perfil->filter('form#form-perfil-colaborador input, form#form-perfil-colaborador select')->count());
        self::assertCount(0, $perfil->filter('form#form-perfil-colaborador input:not([disabled]):not([type="hidden"]), form#form-perfil-colaborador select:not([disabled])'));
        self::assertSame('', (string) $perfil->filter('input[name$="[codigoFuncionario]"]')->attr('value'));
        self::assertSame(['Reativar colaborador', 'Voltar'], $perfil->filter('.rod > .b')->each(static fn ($b): string => trim($b->text())));
        self::assertCount(0, $tela->filter('form[action$="/remover"]'));
        self::assertCount(0, $tela->filter('#tab-dados-pessoais .rod button[type="submit"]'));
        self::assertCount(0, $tela->filter('#tab-dados-pessoais input:not([disabled]):not([type="hidden"])'));

        // Acessos vazio e sem conceder; jornada e home office vazios, sem o JS que carrega; ponto e horas pagas em leitura.
        self::assertCount(1, $tela->filter('#tab-acessos .sc > .vz'));
        self::assertCount(0, $tela->filter('form[data-conceder]'));
        self::assertCount(1, $tela->filter('#tab-escala > section.colab-card > fieldset.colab-ler[disabled] > .sc #escalaLoadingMsg.d-none'));
        self::assertCount(0, $tela->filter('#btnSalvarEscala, #btnLimparEscala, #hoBtnSalvar, #hoBtnLimpar'));
        self::assertCount(1, $tela->filter('#tab-home-office > section.colab-card > fieldset.colab-ler[disabled] #hoAtivo:not([checked])'));
        // M16.1: a chave da assinatura com selfie também fica desabilitada e desligada, sem o JS que grava.
        self::assertCount(1, $tela->filter('#tab-escala > section.colab-card > fieldset.colab-ler[disabled] > .sc > label.sw > #assinaturaComSelfieChave:not([checked])'));
        self::assertStringNotContainsString('gravarChaveNaHora', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('escalaUrl', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $tela->filter('#tab-justificativas > fieldset.colab-ler[disabled]'));
        self::assertCount(1, $tela->filter('#tab-horas-pagas > fieldset.colab-ler[disabled]'));
        self::assertCount(0, $tela->filter('#modalAddBatida'));
    }

    #[TestDox('O "Ver" só abre desligado DESTE escritório: ativo e desligado de outro dão 404')]
    public function testVerSoDoDesligadoDoEscritorio(): void
    {
        $this->logarComTenant($this->client, $this->admin, $this->tenant);
        $this->client->request('GET', $this->url($this->pessoa, 'desligado'));
        self::assertResponseStatusCodeSame(404, 'ativo não é desligado');

        $outro = $this->escritorio('Outro Escritório');
        $deFora = $this->criarPessoa('De Fora');
        $this->vinculo($deFora, $outro, $this->perfil($outro, []));
        $this->desligar($deFora, 'Saiu', $outro);
        $this->client->request('GET', $this->url($deFora, 'desligado'));
        self::assertResponseStatusCodeSame(404, 'desligado de outro escritório');
    }

    #[TestDox('Quem é de fora do escritório ou não edita colaboradores leva 403, com o alvo existente ou não')]
    public function testSemPermissao(): void
    {
        $this->desligar($this->pessoa, null);
        $outro = $this->escritorio('Escritório Alheio');
        $intruso = $this->criarPessoa('Intruso');
        $this->vinculo($intruso, $outro, $this->perfil($outro, self::PERMISSOES_DO_ADMIN));
        $this->logarComTenant($this->client, $intruso, $outro);
        $this->client->request('GET', $this->url($this->pessoa, 'desligado'));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/999999999/desligado');
        self::assertResponseStatusCodeSame(403);

        $colega = $this->criarPessoa('Colega sem gestão');
        $this->vinculo($colega, $this->tenant, $this->perfil($this->tenant, []));
        $this->logarComTenant($this->client, $colega, $this->tenant);
        $this->client->request('GET', $this->url($this->pessoa, 'desligado'));
        self::assertResponseStatusCodeSame(403);
        $this->reativar($this->pessoa, (int) $this->perfilDaPessoa->getId());
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->convites($this->pessoa));
    }

    #[TestDox('D3: Reativar manda um convite novo para o e-mail, com o perfil escolhido; a pessoa segue desligada até aceitar')]
    public function testReativar(): void
    {
        $this->logarComTenant($this->client, $this->admin, $this->tenant);
        $this->client->request('POST', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/remover', [
            '_token' => 'TOKEN_remover_' . $this->pessoa->getId(),
            'motivo' => 'Fim do contrato',
        ]);

        $tela = $this->client->request('GET', $this->url($this->pessoa, 'desligado'));
        $form = $tela->filter('#tab-perfil .conf.conf-neutra[data-conf][hidden] > form.conf-form');
        self::assertSame($this->url($this->pessoa, 'reativar'), $form->attr('action'));
        self::assertSame((string) $this->perfilDaPessoa->getId(), $form->filter('select[name="tenant_role_id"] option[selected]')->attr('value'), 'o perfil de antes vem marcado');

        $this->reativar($this->pessoa, (int) $this->perfilDaPessoa->getId());

        self::assertResponseRedirects($this->url($this->pessoa, 'desligado'));
        $this->em()->clear();
        $convite = $this->em()->getRepository(Invitation::class)->findOneBy(['email' => $this->pessoa->getEmail()]);
        self::assertNotNull($convite);
        self::assertSame($this->tenant->getId(), $convite->getTenant()?->getId());
        self::assertSame($this->perfilDaPessoa->getId(), $convite->getTenantRole()?->getId());
        self::assertNull($this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $this->pessoa->getId(), 'tenant' => $this->tenant->getId()]), 'volta só com o aceite');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Convite enviado para ' . $this->pessoa->getEmail());
    }

    #[TestDox('Reativar recusa token errado, perfil de outro escritório e quem não convida')]
    public function testReativarRecusado(): void
    {
        $this->desligar($this->pessoa, null);
        $this->logarComTenant($this->client, $this->admin, $this->tenant);

        $this->client->request('POST', $this->url($this->pessoa, 'reativar'), ['_token' => 'errado', 'tenant_role_id' => (string) $this->perfilDaPessoa->getId()]);
        self::assertResponseStatusCodeSame(403);

        $alheio = $this->perfil($this->escritorio('Outro'), []);
        $this->reativar($this->pessoa, (int) $alheio->getId());
        self::assertResponseRedirects($this->url($this->pessoa, 'desligado'));
        self::assertSame(0, $this->convites($this->pessoa));

        $gestor = $this->criarPessoa('Gestor sem convite');
        $this->vinculo($gestor, $this->tenant, $this->perfil($this->tenant, ['admin.users.manage']));
        $this->logarComTenant($this->client, $gestor, $this->tenant);
        $tela = $this->client->request('GET', $this->url($this->pessoa, 'desligado'));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $tela->filter('[data-conf-abrir], form[action$="/reativar"]'));
        $this->reativar($this->pessoa, (int) $this->perfilDaPessoa->getId());
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->convites($this->pessoa));
    }

    private function url(User $pessoa, string $acao): string
    {
        return '/tenant/' . $this->tenant->getId() . '/user/' . $pessoa->getId() . '/' . $acao;
    }

    private function reativar(User $pessoa, int $perfilId): void
    {
        $this->client->request('POST', $this->url($pessoa, 'reativar'), [
            '_token' => 'TOKEN_reativar_' . $pessoa->getId(),
            'tenant_role_id' => (string) $perfilId,
        ]);
    }

    private function convites(User $pessoa): int
    {
        return $this->em()->getRepository(Invitation::class)->count(['email' => $pessoa->getEmail()]);
    }

    /** O que a remoção deixa: o vínculo apagado e a saída registrada (sem rastro no audit_log, então sem código). */
    private function desligar(User $pessoa, ?string $motivo, ?Tenant $escritorio = null): void
    {
        $escritorio = $this->em()->getReference(Tenant::class, ($escritorio ?? $this->tenant)->getId());
        $pessoa = $this->em()->getReference(User::class, $pessoa->getId());
        $vinculo = $this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $pessoa, 'tenant' => $escritorio]);
        if ($vinculo !== null) {
            $this->em()->remove($vinculo);
        }
        $this->em()->persist(new SaidaDaEquipe($escritorio, $pessoa, MotivoDaSaida::Removido, false, $motivo));
        $this->em()->flush();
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
        $user->setEmail('desligado_' . uniqid() . '@test.com');
        $user->setFullName($nome);
        $user->setRoles(['ROLE_USER']);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /** @param list<string> $permissoes */
    private function perfil(Tenant $escritorio, array $permissoes): TenantRole
    {
        // Depois de uma requisição o EntityManager pode ter sido limpo: a referência traz o escritório de volta.
        $escritorio = $this->em()->getReference(Tenant::class, $escritorio->getId());
        $perfil = (new TenantRole())->setTenant($escritorio)->setName('Equipe ' . uniqid())->setIsSystem(false);
        $this->em()->persist($perfil);
        foreach ($permissoes as $codigo) {
            $ligacao = (new TenantRolePermission())->setTenantRole($perfil)->setPermission($this->permissao($codigo));
            $perfil->getTenantRolePermissions()->add($ligacao);
            $this->em()->persist($ligacao);
        }
        $this->em()->flush();

        return $perfil;
    }

    private function vinculo(User $pessoa, Tenant $escritorio, TenantRole $perfil): UserTenant
    {
        $vinculo = (new UserTenant($this->em()->getReference(User::class, $pessoa->getId()), $this->em()->getReference(Tenant::class, $escritorio->getId())))->setTenantRole($perfil);
        $this->em()->persist($vinculo);
        $this->em()->flush();

        return $vinculo;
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
