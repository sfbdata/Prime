<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Functional;

use App\Controller\TenantController;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Ponto\Entity\HomeOfficeConfig;
use App\Profile\Entity\UserProfile;
use App\Tenant\UseCase\ResumirColaboradoresUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Tela "Colaboradores" (desenho 20 - Colaboradores - VS 30.11.26, pedido M8.1): arranjo por filho direto, contadores,
 * a seção "Desligados" (saída da equipe + código e perfil do rastro da remoção) e o que saiu da tela antiga.
 */
#[CoversClass(TenantController::class)]
#[CoversClass(ResumirColaboradoresUseCase::class)]
final class ColaboradoresTelaTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $em = $this->em();

        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório Colaboradores ' . uniqid());
        $em->persist($this->tenant);
        $em->flush();

        $this->admin = $this->criarPessoa('Admin Colaboradores', ['ROLE_SUPER_ADMIN']);
        $em->persist(new UserTenant($this->admin, $this->tenant));
        $em->flush();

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

        $this->logarComTenant($this->client, $this->admin, $this->tenant);
    }

    #[TestDox('Arranjo do desenho: título e botões no topo, nota, 4 contadores, busca, filtro e a lista dos ativos')]
    public function testArranjoDoDesenho(): void
    {
        $perfil = $this->criarPerfil('Advogado (a)');
        $camila = $this->vincular($this->criarPessoa('Camila Tavares Costa'), '0007', $perfil);

        $tela = $this->abrir();

        self::assertSame('Colaboradores', trim($tela->filter('.colab > .colab-topo > h1')->text()));
        self::assertCount(1, $tela->filter('.colab > .colab-topo > button.b[data-bs-target="#modalJornadaTenant"]'));
        self::assertCount(1, $tela->filter('.colab > .colab-topo > a.b.p[href="/escritorio/convites"]'));
        self::assertStringContainsString('Aqui ficam as pessoas do escritório.', $tela->filter('.colab > .info[role="note"] b')->first()->text());
        self::assertCount(4, $tela->filter('.colab > .kp > div'));
        self::assertCount(1, $tela->filter('.colab > .colab-card > .bar > label.bs > input[data-busca][placeholder="Buscar por nome, e-mail ou código"]'));
        self::assertSame(['', 'Advogado (a)'], $tela->filter('.colab > .colab-card > .bar > select[data-perfil] > option')->each(fn (Crawler $o): string => (string) $o->attr('value')));
        self::assertCount(7, $tela->filter('.colab > .colab-card > .th > *'));

        $linha = $tela->filter('.colab > .colab-card > .colab-lista[data-ativos] > .tr[data-nome="Camila Tavares Costa"]');
        self::assertCount(1, $linha);
        $editar = '/tenant/' . $this->tenant->getId() . '/user/' . $camila->getId() . '/edit-role';
        self::assertSame($editar, $linha->attr('data-href'));
        self::assertSame('0007', $linha->filter('span > b')->text());
        self::assertSame('CT', $linha->filter('.nm > .av')->text());
        self::assertSame('Advogado (a)', $linha->filter('.pfc')->text());
        self::assertSame('Nenhum', trim($linha->filter('span[data-r="Acessos específicos"]')->text()));
        self::assertCount(1, $linha->filter('.dir > a.b.pq[href="' . $editar . '"]'));
        self::assertCount(2, $tela->filter('.colab-lista[data-ativos] > .tr'));
    }

    #[TestDox('O que a tela antiga tinha e o desenho não tem saiu: tabela, botão Voltar e a lista de acessos aberta na linha')]
    public function testSemOQueSaiu(): void
    {
        $tela = $this->abrir();

        self::assertCount(0, $tela->filter('.colab table'));
        self::assertCount(0, $tela->filter('#tabelaUsuarios'));
        self::assertCount(0, $tela->filter('.colab a[href="/tenant/' . $this->tenant->getId() . '"]'));
        self::assertCount(0, $tela->filter('.colab .collapse'));
        // A janela de jornada continua: é o único caminho para a jornada do escritório.
        self::assertCount(1, $tela->filter('#modalJornadaTenant'));
    }

    #[TestDox('Contadores: ativos, desligados, home office vigente e sem ponto eletrônico')]
    public function testContadores(): void
    {
        $remota = $this->vincular($this->criarPessoa('Pessoa Remota'), '0010', null);
        $config = new HomeOfficeConfig();
        $config->setUser($remota);
        $config->setTenant($this->tenant);
        $config->setDiasSemana([1, 2, 3, 4, 5, 6, 7]);
        $config->setAtivo(true);
        $this->em()->persist($config);

        $semPonto = $this->vincular($this->criarPessoa('Sem Ponto'), '0011', null);
        $vinculo = $this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $semPonto, 'tenant' => $this->tenant]);
        $vinculo->alterarRegistroDePonto(false);
        $this->em()->flush();

        $this->remover($this->vincular($this->criarPessoa('Quem Saiu'), '0003', null));

        $tela = $this->abrir();

        self::assertSame('3', $tela->filter('.kp [data-kpi-ativos]')->text());
        self::assertSame('1', $tela->filter('.kp [data-kpi-desligados]')->text());
        self::assertSame('1', $tela->filter('.kp [data-kpi-ho]')->text());
        self::assertSame('1', $tela->filter('.kp [data-kpi-sem-ponto]')->text());
    }

    #[TestDox('Desligados: fechados de início, com o código e o perfil que a pessoa tinha, a data da saída e sem ação')]
    public function testDesligados(): void
    {
        $perfil = $this->criarPerfil('Colaborador (a)');
        $this->remover($this->vincular($this->criarPessoa('Diego Santana Farias'), '0003', $perfil));

        $tela = $this->abrir();

        $botao = $tela->filter('.colab-card > .dsl > button[data-des]');
        self::assertSame('false', $botao->attr('aria-expanded'));
        self::assertSame('Desligados (1)', trim($botao->filter('[data-des-titulo]')->text()));
        self::assertSame('Ver quem já saiu do escritório', trim($botao->filter('[data-des-dica]')->text()));
        self::assertNotNull($tela->filter('.colab-card > .dsl > [data-des-corpo]')->attr('hidden'));

        $linha = $tela->filter('.dsl > [data-des-corpo] > .colab-lista[data-desligados] > .tr.off');
        self::assertCount(1, $linha);
        self::assertSame('0003', $linha->filter('span > b')->text());
        self::assertSame('DS', $linha->filter('.nm > .av')->text());
        self::assertSame('Colaborador (a)', $linha->filter('.pfc')->text());
        self::assertNotEmpty(trim($linha->filter('span[data-r="Desligado em"]')->text()));
        // O "Ver" do desligado (M8.2 etapa 3): a linha e o botão levam à ficha em leitura.
        self::assertStringEndsWith('/desligado', (string) $linha->attr('data-href'));
        self::assertSame($linha->attr('data-href'), $linha->filter('span.dir > a.b.pq')->attr('href'));
        // Saiu da lista dos ativos e do filtro de perfis continua só o que existe.
        self::assertCount(0, $tela->filter('.colab-lista[data-ativos] > .tr[data-nome="Diego Santana Farias"]'));
    }

    #[TestDox('Quem saiu e voltou ao escritório não aparece como desligado')]
    public function testQuemVoltouNaoEDesligado(): void
    {
        $volta = $this->vincular($this->criarPessoa('Volta Logo'), '0004', null);
        $this->remover($volta);
        $this->vincular($this->em()->find(User::class, $volta->getId()), '0004', null);

        $tela = $this->abrir();

        self::assertCount(0, $tela->filter('.colab-lista[data-desligados] > .tr'));
        self::assertCount(1, $tela->filter('.colab-lista[data-ativos] > .tr[data-nome="Volta Logo"]'));
        self::assertSame('Desligados (0)', trim($tela->filter('[data-des-titulo]')->text()));
        self::assertNull($tela->filter('[data-vazio-desligados]')->attr('hidden'));
    }

    #[TestDox('Perfil de sistema de quem saiu aparece como Usuário Primário, igual aos ativos')]
    public function testPerfilDeSistemaDoDesligado(): void
    {
        $primario = $this->criarPerfil('Administrador do Escritório', true);
        $this->vincular($this->criarPessoa('Outro Primario'), '0002', $primario);
        $this->remover($this->vincular($this->criarPessoa('Primario Que Saiu'), '0001', $primario));

        $tela = $this->abrir();

        self::assertSame(TenantRole::NOME_EXIBIDO_PRIMARIO, $tela->filter('.colab-lista[data-desligados] > .tr .pfc')->text());
    }

    #[TestDox('Foto do perfil no .av: ativo e desligado com foto mostram a imagem (iniciais de reserva em data-ini); sem foto, as iniciais')]
    public function testFotoDoPerfil(): void
    {
        $this->comFoto($this->vincular($this->criarPessoa('Camila Tavares Costa'), '0007', null), 'camila.jpg');
        $this->vincular($this->criarPessoa('Bruno Sem Foto'), '0008', null);
        $this->remover($this->comFoto($this->vincular($this->criarPessoa('Diego Santana Farias'), '0003', null), 'diego.jpg'));

        $tela = $this->abrir();

        $camila = $tela->filter('.colab-lista[data-ativos] > .tr[data-nome="Camila Tavares Costa"] > .nm > .av.av-foto');
        self::assertCount(1, $camila);
        self::assertSame('CT', $camila->attr('data-ini'));
        self::assertSame($this->urlDaFoto('camila.jpg'), $camila->filter('img')->attr('src'));
        self::assertNotEmpty($camila->filter('img')->attr('onerror'));
        $bruno = $tela->filter('.colab-lista[data-ativos] > .tr[data-nome="Bruno Sem Foto"] > .nm > .av');
        self::assertSame('BS', $bruno->text());
        self::assertCount(0, $bruno->filter('img'));
        $diego = $tela->filter('.colab-lista[data-desligados] > .tr.off > .nm > .av.av-foto');
        self::assertSame('DS', $diego->attr('data-ini'));
        self::assertSame($this->urlDaFoto('diego.jpg'), $diego->filter('img')->attr('src'));
    }

    #[TestDox('Foto do perfil no "Ver" do desligado e na ficha do ativo: o .av do cabeçalho mostra a foto (desligado com av-off)')]
    public function testFotoNaFicha(): void
    {
        $ativa = $this->comFoto($this->vincular($this->criarPessoa('Camila Tavares Costa'), '0007', null), 'camila.jpg');
        $saiu = $this->comFoto($this->vincular($this->criarPessoa('Diego Santana Farias'), '0003', null), 'diego.jpg');
        $this->remover($saiu);

        $ver = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $saiu->getId() . '/desligado');
        self::assertResponseIsSuccessful();
        $av = $ver->filter('.colab-card > .cab > .av.av-foto.av-off');
        self::assertCount(1, $av);
        self::assertSame($this->urlDaFoto('diego.jpg'), $av->filter('img')->attr('src'));

        $ficha = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $ativa->getId() . '/edit-role');
        self::assertResponseIsSuccessful();
        self::assertSame($this->urlDaFoto('camila.jpg'), $ficha->filter('.colab-card > .cab > .av.av-foto > img')->attr('src'));
    }

    #[TestDox('As fotos não custam consulta por pessoa: 5 ativos e 1 desligado, todos com foto, fazem as mesmas consultas que sem foto nenhuma')]
    public function testFotosSemConsultaPorPessoa(): void
    {
        $pessoas = [];
        for ($i = 1; $i <= 6; ++$i) {
            $pessoas[] = $this->vincular($this->criarPessoa('Pessoa ' . $i . ' Foto'), '00' . $i, null);
        }
        // Um desligado só: o armazenamento de CSRF trocado no setUp não sobrevive ao reinício do kernel entre pedidos.
        $this->remover($pessoas[5]);
        $semFoto = $this->contarConsultas();

        foreach ($pessoas as $i => $pessoa) {
            $this->comFoto($this->em()->find(User::class, $pessoa->getId()), 'p' . $i . '.jpg');
        }
        $comFoto = $this->contarConsultas();

        self::assertSame($semFoto, $comFoto);
        self::assertSame(6, $this->client->getCrawler()->filter('.colab-lista > .tr > .nm > .av.av-foto')->count());
    }

    private function contarConsultas(): int
    {
        $this->client->enableProfiler();
        $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/users');
        self::assertResponseIsSuccessful();
        $perfil = $this->client->getProfile();
        self::assertNotFalse($perfil);
        /** @var \Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector $db */
        $db = $perfil->getCollector('db');

        return $db->getQueryCount();
    }

    private function abrir(): Crawler
    {
        $tela = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/users');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function comFoto(User $pessoa, string $arquivo): User
    {
        $this->em()->persist((new UserProfile($pessoa))->setFotoUrl($arquivo));
        $this->em()->flush();

        return $pessoa;
    }

    private function urlDaFoto(string $arquivo): string
    {
        return static::getContainer()->get('router')->generate('app_profile_foto_serve', ['nome' => $arquivo]);
    }

    private function remover(User $pessoa): void
    {
        $this->client->request('POST', '/tenant/' . $this->tenant->getId() . '/user/' . $pessoa->getId() . '/remover', [
            '_token' => 'TOKEN_remover_' . $pessoa->getId(),
        ]);
        self::assertResponseRedirects('/tenant/' . $this->tenant->getId() . '/users');
    }

    /** @param list<string> $papeis */
    private function criarPessoa(string $nome, array $papeis = ['ROLE_USER']): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail('colab_' . uniqid() . '@test.com');
        $user->setFullName($nome);
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function criarPerfil(string $nome, bool $sistema = false): TenantRole
    {
        $perfil = new TenantRole();
        $perfil->setTenant($this->tenant);
        $perfil->setName($nome);
        $perfil->setIsSystem($sistema);
        $this->em()->persist($perfil);
        $this->em()->flush();

        return $perfil;
    }

    private function vincular(User $pessoa, string $codigo, ?TenantRole $perfil): User
    {
        $vinculo = new UserTenant($pessoa, $this->tenant);
        $vinculo->setCodigoFuncionario($codigo);
        if ($perfil !== null) {
            $vinculo->setTenantRole($perfil);
        }
        $this->em()->persist($vinculo);
        $this->em()->flush();

        return $pessoa;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
