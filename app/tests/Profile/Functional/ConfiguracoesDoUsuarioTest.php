<?php

declare(strict_types=1);

namespace App\Tests\Profile\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Profile\Controller\ConfiguracoesDoUsuarioController;
use App\Profile\Preferencia\AtalhosDoTopo;
use App\Profile\Preferencia\EstadoDoGuia;
use App\Profile\Twig\ConfiguracoesDoUsuarioExtension;
use App\Profile\UseCase\ObterAtalhosDoTopoUseCase;
use App\Profile\UseCase\ObterCoresEContrasteUseCase;
use App\Profile\UseCase\ObterEstadoDoGuiaUseCase;
use App\Profile\UseCase\ObterNomesDasColunasUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Gravação dos atalhos do topo e do estado do acesso guiado (spec menu-config-guia-m11-m12, §1, §3 e §4):
 * CSRF 'ajax' no X-CSRF-Token, 409 sem escritório, 422 no inválido, `null` restaura, isolamento por pessoa e escritório.
 */
#[CoversClass(ConfiguracoesDoUsuarioController::class)]
#[CoversClass(ConfiguracoesDoUsuarioExtension::class)]
final class ConfiguracoesDoUsuarioTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    #[TestDox('sem token: 403 {erro}; token errado também; nada é gravado')]
    public function testCsrf(): void
    {
        [$a, $tenant] = $this->cenario();
        $this->logarComTenant($this->client, $a, $tenant);

        foreach (['/perfil/configuracoes/atalhos' => '{"atalhos":null}', '/perfil/configuracoes/guia' => '{"fim":true}', '/perfil/configuracoes/cores' => '{"cores":{"cor":"forte"}}', '/perfil/configuracoes/colunas' => '{"colunas":{"reu":"Parte"}}'] as $url => $corpo) {
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json'], $corpo);
            self::assertResponseStatusCodeSame(403);
            self::assertArrayHasKey('erro', $this->resposta());
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'errado'], $corpo);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(0, $this->linhas($a));
    }

    #[TestDox('sem escritório na sessão: não grava (o listener redireciona antes; o 409 do controller é a segunda trava)')]
    public function testSemEscritorio(): void
    {
        // Master fora de conta: logado, sem escritório na sessão.
        $master = (new User())->setEmail(uniqid('config_master_') . '@test.com')->setFullName('Master')->setRoles(['ROLE_SUPER_ADMIN'])->setIsActive(true);
        $master->setPassword('x');
        $this->em->persist($master);
        $this->em->flush();
        $this->client->loginUser($master);
        $token = 'TOKEN_ajax';

        foreach (['/perfil/configuracoes/atalhos' => '{"atalhos":null}', '/perfil/configuracoes/guia' => '{"fim":true}', '/perfil/configuracoes/cores' => '{"cores":{"cor":"forte"}}', '/perfil/configuracoes/colunas' => '{"colunas":{"reu":"Parte"}}'] as $url => $corpo) {
            $this->postar($url, $corpo, $token);
            // O TenantContextValidatorListener manda quem está sem escritório para a seleção (302) antes do controller:
            // o 409 {erro} do controller é só a segunda trava. Em ambos os casos nada é gravado.
            self::assertContains($this->client->getResponse()->getStatusCode(), [302, 409]);
        }
        self::assertSame(0, $this->linhas($master));
    }

    #[TestDox('atalhos inválidos: 422 {erro} e nada gravado')]
    public function testAtalhosInvalidos(): void
    {
        [$a, $tenant] = $this->cenario();
        $token = $this->entrar($a, $tenant);

        $desligados = array_map(static fn (string $k): array => ['k' => $k, 'on' => false], AtalhosDoTopo::CHAVES);
        foreach ([
            '{"atalhos":"x"}', '{"outro":1}', '{"atalhos":[{"k":"xis","on":true}]}',
            '{"atalhos":[{"k":"voto","on":true},{"k":"voto","on":true}]}', '{"atalhos":[{"k":"voto","on":"sim"}]}',
            (string) json_encode(['atalhos' => $desligados]), '{quebrado', '[]',
        ] as $corpo) {
            $this->postar('/perfil/configuracoes/atalhos', $corpo, $token);
            self::assertResponseStatusCodeSame(422, $corpo);
            self::assertArrayHasKey('erro', $this->resposta());
        }
        self::assertSame(0, $this->linhas($a));
    }

    #[TestDox('atalhos: grava e lê de volta (12, ordem gravada); null restaura o padrão e apaga a linha')]
    public function testAtalhosGravarERestaurar(): void
    {
        [$a, $tenant] = $this->cenario();
        $token = $this->entrar($a, $tenant);

        $this->postar('/perfil/configuracoes/atalhos', (string) json_encode(['atalhos' => [['k' => 'voto', 'on' => true], ['k' => 'agenda', 'on' => false]]]), $token);
        self::assertResponseIsSuccessful();
        $resposta = $this->resposta();
        self::assertTrue($resposta['ok']);
        self::assertCount(12, $resposta['atalhos']);
        self::assertSame(['voto', 'agenda'], array_column(array_slice($resposta['atalhos'], 0, 2), 'k'));
        self::assertSame([true, false], array_column(array_slice($resposta['atalhos'], 0, 2), 'on'));
        self::assertSame($resposta['atalhos'], $this->atalhosGravados($a, $tenant));

        $this->postar('/perfil/configuracoes/atalhos', '{"atalhos":null}', $token);
        self::assertResponseIsSuccessful();
        self::assertSame(AtalhosDoTopo::padrao(), $this->resposta()['atalhos']);
        self::assertSame(0, $this->linhas($a));
    }

    #[TestDox('guia: patch parcial mescla com o gravado; inválido dá 422')]
    public function testGuia(): void
    {
        [$a, $tenant] = $this->cenario();
        $token = $this->entrar($a, $tenant);

        $this->postar('/perfil/configuracoes/guia', '{"fonte":2}', $token);
        self::assertResponseIsSuccessful();
        $esperado = EstadoDoGuia::mesclar(EstadoDoGuia::padrao(), ['fonte' => 2]);
        self::assertSame(['ok' => true, 'guia' => $esperado], $this->resposta());

        $this->postar('/perfil/configuracoes/guia', '{"fim":true}', $token);
        $esperado = EstadoDoGuia::mesclar($esperado, ['fim' => true]);
        self::assertSame(['ok' => true, 'guia' => $esperado], $this->resposta());
        self::assertTrue($esperado['base']['fim']);
        self::assertSame($esperado, $this->guiaGravado($a, $tenant));

        foreach (['{"fonte":5}', '{"nao":"sim"}', '{"outro":true}', '"x"', '{quebrado', '{"base":{"passo":-1}}', '{"pro":{"x":{"passo":1}}}', '{"trat":"Sr."}'] as $corpo) {
            $this->postar('/perfil/configuracoes/guia', $corpo, $token);
            self::assertResponseStatusCodeSame(422, $corpo);
            self::assertArrayHasKey('erro', $this->resposta());
        }
        self::assertSame($esperado, $this->guiaGravado($a, $tenant));
    }

    #[TestDox('guia em 3 níveis: o passo de um nível e de uma fase grava sem apagar os outros, e o tratamento fica guardado')]
    public function testGuiaPorNivel(): void
    {
        [$a, $tenant] = $this->cenario();
        $token = $this->entrar($a, $tenant);

        $this->postar('/perfil/configuracoes/guia', '{"trat":"Dra.","base":{"passo":4},"sessao":{"tr":"base","passo":4,"fase":"exp"}}', $token);
        self::assertResponseIsSuccessful();
        $this->postar('/perfil/configuracoes/guia', '{"av":{"fim":true,"passo":0,"vezes":1},"pro":{"age":{"passo":2}}}', $token);
        self::assertResponseIsSuccessful();
        $this->postar('/perfil/configuracoes/guia', '{"pro":{"exp":{"fim":true}},"sessao":null}', $token);
        self::assertResponseIsSuccessful();

        $gravado = $this->guiaGravado($a, $tenant);
        self::assertSame('Dra.', $gravado['trat']);
        self::assertSame(['fim' => false, 'passo' => 4, 'vezes' => 0], $gravado['base']);
        self::assertSame(['fim' => true, 'passo' => 0, 'vezes' => 1], $gravado['av']);
        self::assertSame(['fim' => false, 'passo' => 2, 'vezes' => 0], $gravado['pro']['age']);
        self::assertSame(['fim' => true, 'passo' => 0, 'vezes' => 0], $gravado['pro']['exp']);
        self::assertNull($gravado['sessao']);
        self::assertFalse($gravado['fim']);
    }

    #[TestDox('cores e contraste: patch parcial mescla com o gravado; inválido dá 422; null volta ao padrão e apaga a linha; vale só para a pessoa naquele escritório')]
    public function testCores(): void
    {
        [$a, $um] = $this->cenario();
        $dois = $this->novoEscritorio();
        $this->vincular($a, $dois);
        $b = $this->novoUsuario($um);
        $token = $this->entrar($a, $um);

        $this->postar('/perfil/configuracoes/cores', '{"cores":{"cor":"viva"}}', $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true, 'cores' => ['cor' => 'viva', 'dalt' => 'nao']], $this->resposta());
        $this->postar('/perfil/configuracoes/cores', '{"cores":{"dalt":"aa"}}', $token);
        self::assertSame(['ok' => true, 'cores' => ['cor' => 'viva', 'dalt' => 'aa']], $this->resposta());
        self::assertSame(['cor' => 'viva', 'dalt' => 'aa'], $this->coresGravadas($a, $um));

        foreach (['{"cores":{"cor":"neon"}}', '{"cores":{"dalt":true}}', '{"cores":{"outro":"x"}}', '{"cores":"forte"}', '{"cor":"forte"}', '{quebrado'] as $corpo) {
            $this->postar('/perfil/configuracoes/cores', $corpo, $token);
            self::assertResponseStatusCodeSame(422, $corpo);
            self::assertArrayHasKey('erro', $this->resposta());
        }
        self::assertSame(['cor' => 'viva', 'dalt' => 'aa'], $this->coresGravadas($a, $um));
        self::assertSame(['cor' => 'padrao', 'dalt' => 'nao'], $this->coresGravadas($b, $um));
        self::assertSame(['cor' => 'padrao', 'dalt' => 'nao'], $this->coresGravadas($a, $dois));

        $this->postar('/perfil/configuracoes/cores', '{"cores":null}', $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true, 'cores' => ['cor' => 'padrao', 'dalt' => 'nao']], $this->resposta());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM preferencia_usuario WHERE user_id = :u AND chave = 'aparencia.cores'", ['u' => $a->getId()]));
    }

    #[TestDox('nomes das colunas: o mapa inteiro substitui o gravado; nome em branco sai; inválido dá 422; null apaga a linha; vale só para a pessoa naquele escritório')]
    public function testNomesDasColunas(): void
    {
        [$a, $um] = $this->cenario();
        $dois = $this->novoEscritorio();
        $this->vincular($a, $dois);
        $b = $this->novoUsuario($um);
        $token = $this->entrar($a, $um);

        $this->postar('/perfil/configuracoes/colunas', '{"colunas":{"reu":"  Parte contrária ","acao":"Vara"}}', $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true, 'colunas' => ['reu' => 'Parte contrária', 'acao' => 'Vara']], $this->resposta());
        $this->postar('/perfil/configuracoes/colunas', '{"colunas":{"nup":"","reu":"Parte contrária","acao":""}}', $token);
        self::assertSame(['ok' => true, 'colunas' => ['reu' => 'Parte contrária']], $this->resposta());
        self::assertSame(['reu' => 'Parte contrária'], $this->nomesGravados($a, $um));

        $invalidos = ['{"colunas":{"mod":"X"}}', '{"colunas":{"reu":7}}', '{"colunas":{"reu":"' . str_repeat('a', 25) . '"}}',
            '{"colunas":{"reu":"a\nb"}}', '{"colunas":["Parte"]}', '{"colunas":"Parte"}', '{"reu":"Parte"}', '{quebrado'];
        foreach ($invalidos as $corpo) {
            $this->postar('/perfil/configuracoes/colunas', $corpo, $token);
            self::assertResponseStatusCodeSame(422, $corpo);
            self::assertArrayHasKey('erro', $this->resposta());
        }
        self::assertSame(['reu' => 'Parte contrária'], $this->nomesGravados($a, $um));
        self::assertSame([], $this->nomesGravados($b, $um));
        self::assertSame([], $this->nomesGravados($a, $dois));

        // Todos em branco: mesma coisa que restaurar (sem linha).
        $this->postar('/perfil/configuracoes/colunas', '{"colunas":{"reu":" "}}', $token);
        self::assertSame('{"ok":true,"colunas":{}}', $this->client->getResponse()->getContent());
        self::assertSame(0, $this->linhas($a));

        $this->postar('/perfil/configuracoes/colunas', '{"colunas":{"sit":"Fase"}}', $token);
        $this->postar('/perfil/configuracoes/colunas', '{"colunas":null}', $token);
        self::assertResponseIsSuccessful();
        self::assertSame('{"ok":true,"colunas":{}}', $this->client->getResponse()->getContent());
        self::assertSame(0, $this->linhas($a));
    }

    #[TestDox('isolamento: o ajuste de A não aparece para B no mesmo escritório nem para A em outro escritório')]
    public function testIsolamento(): void
    {
        [$a, $um] = $this->cenario();
        $dois = $this->novoEscritorio();
        $this->vincular($a, $dois);
        $b = $this->novoUsuario($um);

        $token = $this->entrar($a, $um);
        $this->postar('/perfil/configuracoes/atalhos', '{"atalhos":[{"k":"voto","on":true}]}', $token);
        self::assertResponseIsSuccessful();
        $this->postar('/perfil/configuracoes/guia', '{"nao":true}', $token);
        self::assertResponseIsSuccessful();

        self::assertSame('voto', $this->atalhosGravados($a, $um)[0]['k']);
        self::assertSame(AtalhosDoTopo::padrao(), $this->atalhosGravados($b, $um));
        self::assertSame(AtalhosDoTopo::padrao(), $this->atalhosGravados($a, $dois));
        self::assertFalse($this->guiaGravado($b, $um)['nao']);
        self::assertFalse($this->guiaGravado($a, $dois)['nao']);
    }

    #[TestDox('funções Twig: sem usuário ou sem escritório devolvem o padrão; com o ajuste gravado devolvem a lista dele')]
    public function testFuncoesTwig(): void
    {
        $extensao = static::getContainer()->get(ConfiguracoesDoUsuarioExtension::class);
        self::assertSame(AtalhosDoTopo::padrao(), $extensao->atalhosDoTopo());
        self::assertSame(EstadoDoGuia::padrao(), $extensao->estadoDoGuia());
        $nomes = array_map(static fn ($f): string => $f->getName(), $extensao->getFunctions());
        self::assertSame(['atalhos_do_topo', 'estado_do_guia', 'cores_e_contraste', 'nomes_das_colunas'], $nomes);
        self::assertSame(['cor' => 'padrao', 'dalt' => 'nao'], $extensao->coresEContraste());
        self::assertSame([], $extensao->nomesDasColunas());
    }

    // ── Apoio ───────────────────────────────────────────────────────────

    /** Loga no escritório e devolve o token CSRF 'ajax' (meta da página do perfil). */
    private function entrar(User $user, Tenant $tenant): string
    {
        $this->logarComTenant($this->client, $user, $tenant);

        return $this->tokenDoPerfil($user, $tenant);
    }

    private function tokenDoPerfil(User $user, Tenant $tenant): string
    {
        $this->logarComTenant($this->client, $user, $tenant);
        $tela = $this->client->request('GET', '/perfil');
        self::assertResponseIsSuccessful();

        return (string) $tela->filter('meta[name="csrf-token"]')->attr('content');
    }

    private function postar(string $url, string $corpo, string $token): void
    {
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], $corpo);
    }

    /** @return array<string, mixed> */
    private function resposta(): array
    {
        $dados = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($dados) ? $dados : [];
    }

    /** @return list<array{k: string, on: bool}> */
    private function atalhosGravados(User $user, Tenant $tenant): array
    {
        return static::getContainer()->get(ObterAtalhosDoTopoUseCase::class)->executar($this->em->find(Tenant::class, $tenant->getId()), $this->em->find(User::class, $user->getId()));
    }

    /** @return array<string, mixed> */
    private function guiaGravado(User $user, Tenant $tenant): array
    {
        return static::getContainer()->get(ObterEstadoDoGuiaUseCase::class)->executar($this->em->find(Tenant::class, $tenant->getId()), $this->em->find(User::class, $user->getId()));
    }

    /** @return array{cor: string, dalt: string} */
    private function coresGravadas(User $user, Tenant $tenant): array
    {
        return static::getContainer()->get(ObterCoresEContrasteUseCase::class)->executar($this->em->find(Tenant::class, $tenant->getId()), $this->em->find(User::class, $user->getId()));
    }

    /** @return array<string, string> */
    private function nomesGravados(User $user, Tenant $tenant): array
    {
        return static::getContainer()->get(ObterNomesDasColunasUseCase::class)->executar($this->em->find(Tenant::class, $tenant->getId()), $this->em->find(User::class, $user->getId()));
    }

    private function linhas(User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM preferencia_usuario WHERE user_id = :u AND chave IN ('topo.atalhos', 'guia.estado', 'aparencia.cores', 'expediente.nomes_colunas')",
            ['u' => $user->getId()],
        );
    }

    /** @return array{0: User, 1: Tenant} */
    private function cenario(): array
    {
        $tenant = $this->novoEscritorio();

        return [$this->novoUsuario($tenant), $tenant];
    }

    private function novoEscritorio(): Tenant
    {
        $tenant = (new Tenant())->setName('Escritório Config ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function novoUsuario(Tenant $tenant): User
    {
        $user = (new User())->setEmail(uniqid('config_') . '@test.com')->setFullName('Ana Souza')->setRoles(['ROLE_USER'])->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $this->vincular($user, $tenant);

        return $user;
    }

    private function vincular(User $user, Tenant $tenant): void
    {
        $papel = (new TenantRole())->setTenant($tenant)->setName('Advogado ' . uniqid())->setIsSystem(false);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();
    }
}
