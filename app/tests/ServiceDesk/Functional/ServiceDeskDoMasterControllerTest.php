<?php

declare(strict_types=1);

namespace App\Tests\ServiceDesk\Functional;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\ServiceDesk\Controller\ServiceDeskDoMasterController;
use App\ServiceDesk\Entity\ServicoDoServiceDesk;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Aba Service Desk do Financeiro do Master pelo HTTP: só o Master (403), CSRF `master_service_desk` no header (403),
 * as quatro rotas de gravação devolvem o estado inteiro, recusas em 404 e 422, e a auditoria de plataforma (sem
 * escritório). Os cinco serviços de exemplo vêm da migration Version20261201180000.
 */
#[CoversClass(ServiceDeskDoMasterController::class)]
final class ServiceDeskDoMasterControllerTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private User $master;
    private User $comum;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->instalarCsrfFixo();

        $this->escritorio = TenantFactory::createOne(['name' => 'Escritório do service desk ' . uniqid()])->_real();
        $this->master = UserFactory::createOne(['fullName' => 'Master do Service Desk', 'roles' => ['ROLE_SUPER_ADMIN']])->_real();
        $this->comum = UserFactory::createOne(['fullName' => 'Dono do Escritório', 'roles' => ['ROLE_USER']])->_real();
        $this->vincular($this->master);
        $this->vincular($this->comum);
    }

    #[TestDox('GET: padrão sem gravação (cobrar desligada, as outras ligadas), os 5 serviços de exemplo na ordem do desenho')]
    public function testEstadoInicial(): void
    {
        $this->entrar($this->master);

        $this->client->request('GET', '/master/service-desk', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $json = $this->json();
        self::assertSame(['cobrar', 'pedirAceite', 'cartao', 'pix', 'saldo'], array_keys($json['chaves']));
        self::assertFalse($json['chaves']['cobrar']);
        self::assertSame([true, true, true, true], [$json['chaves']['pedirAceite'], $json['chaves']['cartao'], $json['chaves']['pix'], $json['chaves']['saldo']]);
        self::assertSame(
            [['Atendimento por chamado', 4990, 'chamado'], ['Hora técnica', 12000, 'hora'], ['Importação de pastas e clientes', 29000, 'servico'], ['Treinamento da equipe', 19000, 'hora'], ['Configuração assistida do escritório', 15000, 'servico']],
            array_map(static fn (array $s): array => [$s['nome'], $s['valorCentavos'], $s['cobradoPor']], $json['servicos']),
        );
        self::assertSame(5, $json['ofertados']);
        self::assertSame(5, $json['total']);
    }

    #[TestDox('quem não é Master: 403 no GET e nas 4 rotas de gravação, e nada muda')]
    public function testNaoMaster403(): void
    {
        $this->entrar($this->comum);
        $id = $this->primeiroServico()->getId();

        $this->client->request('GET', '/master/service-desk', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        foreach ([
            ['/master/service-desk/cobranca/cobrar', ['ligado' => true]],
            ['/master/service-desk/servicos', []],
            ['/master/service-desk/servicos/' . $id, ['nome' => 'Invasor']],
            ['/master/service-desk/servicos/' . $id . '/excluir', []],
        ] as [$url, $corpo]) {
            $this->postar($url, $corpo);
            self::assertResponseStatusCodeSame(403, $url);
        }

        $this->em->clear();
        self::assertSame('Atendimento por chamado', $this->primeiroServico()->getNome());
        self::assertSame(5, $this->em->getRepository(ServicoDoServiceDesk::class)->count([]));
    }

    #[TestDox('CSRF errado ou ausente: 403 com a mensagem nas 4 rotas, e nada muda')]
    public function testCsrf403(): void
    {
        $this->entrar($this->master);
        $id = $this->primeiroServico()->getId();

        foreach (['errado', ''] as $token) {
            foreach ([
                ['/master/service-desk/cobranca/cobrar', ['ligado' => true]],
                ['/master/service-desk/servicos', []],
                ['/master/service-desk/servicos/' . $id, ['nome' => 'Invasor']],
                ['/master/service-desk/servicos/' . $id . '/excluir', []],
            ] as [$url, $corpo]) {
                $this->postar($url, $corpo, $token);
                self::assertResponseStatusCodeSame(403, $url);
                self::assertSame('Sessão expirada. Recarregue a página.', $this->json()['erro']);
            }
        }

        $this->em->clear();
        self::assertSame(5, $this->em->getRepository(ServicoDoServiceDesk::class)->count([]));
        self::assertSame('Atendimento por chamado', $this->primeiroServico()->getNome());
    }

    #[TestDox('cobrança: liga e desliga cada chave, devolve o estado e a trilha de plataforma registra')]
    public function testCobranca(): void
    {
        $this->entrar($this->master);

        $this->postar('/master/service-desk/cobranca/cobrar', ['ligado' => true]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['chaves']['cobrar']);
        $this->postar('/master/service-desk/cobranca/pix', ['ligado' => false]);
        self::assertResponseIsSuccessful();
        self::assertSame(['cobrar' => true, 'pedirAceite' => true, 'cartao' => true, 'pix' => false, 'saldo' => true], $this->json()['chaves']);

        $this->client->request('GET', '/master/service-desk', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(['cobrar' => true, 'pedirAceite' => true, 'cartao' => true, 'pix' => false, 'saldo' => true], $this->json()['chaves'], 'persistiu');
        $this->assertAuditoriaDePlataforma(\App\Master\Entity\ConfiguracaoGlobal::class);
    }

    #[TestDox('cobrança: chave fora das 5 é 404; corpo sem "ligado" booleano é 422; nada grava')]
    public function testCobrancaInvalida(): void
    {
        $this->entrar($this->master);

        $this->postar('/master/service-desk/cobranca/outra', ['ligado' => true]);
        self::assertResponseStatusCodeSame(404);
        foreach ([[], ['ligado' => 'sim'], ['ligado' => 1]] as $corpo) {
            $this->postar('/master/service-desk/cobranca/cobrar', $corpo);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('Informe se a chave fica ligada ou desligada.', $this->json()['erro']);
        }
        $this->client->request('GET', '/master/service-desk', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertFalse($this->json()['chaves']['cobrar']);
    }

    #[TestDox('novo serviço: nasce no fim, "Novo serviço", valor 0, serviço fechado, fora da oferta; auditado sem escritório')]
    public function testCriar(): void
    {
        $this->entrar($this->master);

        $this->postar('/master/service-desk/servicos', []);

        self::assertResponseIsSuccessful();
        $json = $this->json();
        self::assertSame(6, $json['total']);
        self::assertSame(5, $json['ofertados']);
        $novo = $json['servicos'][5];
        self::assertSame(['Novo serviço', 0, 'servico', false], [$novo['nome'], $novo['valorCentavos'], $novo['cobradoPor'], $novo['ofertado']]);
        $this->assertAuditoriaDePlataforma(ServicoDoServiceDesk::class);
    }

    #[TestDox('alterar: mudança parcial de nome, valor, unidade e oferta; nome em branco mantém; devolve o estado inteiro')]
    public function testAlterar(): void
    {
        $this->entrar($this->master);
        $id = $this->primeiroServico()->getId();

        $this->postar('/master/service-desk/servicos/' . $id, ['nome' => '   ', 'valorCentavos' => 5500]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Atendimento por chamado', 5500], [$this->json()['servicos'][0]['nome'], $this->json()['servicos'][0]['valorCentavos']]);

        $this->postar('/master/service-desk/servicos/' . $id, ['nome' => 'Chamado avulso', 'cobradoPor' => 'mes', 'ofertado' => false]);
        self::assertResponseIsSuccessful();
        $json = $this->json();
        self::assertSame(['Chamado avulso', 5500, 'mes', false], [$json['servicos'][0]['nome'], $json['servicos'][0]['valorCentavos'], $json['servicos'][0]['cobradoPor'], $json['servicos'][0]['ofertado']]);
        self::assertSame(4, $json['ofertados']);
        self::assertSame(5, $json['total']);
        $this->assertAuditoriaDePlataforma(ServicoDoServiceDesk::class);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function corposRecusados(): iterable
    {
        yield 'valor negativo' => [['valorCentavos' => -100]];
        yield 'valor não numérico' => [['valorCentavos' => 'abc']];
        yield 'valor decimal' => [['valorCentavos' => 10.5]];
        yield 'nome com mais de 120' => [['nome' => str_repeat('x', 121)]];
        yield 'unidade desconhecida' => [['cobradoPor' => 'dia']];
        yield 'oferta que não é booleano' => [['ofertado' => 'sim']];
    }

    /**
     * @param array<string, mixed> $corpo
     */
    #[TestDox('alterar: pedido que a regra recusa é 422 com {erro} e o serviço fica como estava')]
    #[DataProvider('corposRecusados')]
    public function testAlterar422(array $corpo): void
    {
        $this->entrar($this->master);
        $id = $this->primeiroServico()->getId();

        $this->postar('/master/service-desk/servicos/' . $id, $corpo);

        self::assertResponseStatusCodeSame(422);
        self::assertNotEmpty($this->json()['erro']);
        $this->em->clear();
        $s = $this->primeiroServico();
        self::assertSame(['Atendimento por chamado', 4990, true], [$s->getNome(), $s->getValorCentavos(), $s->isOfertado()]);
    }

    #[TestDox('alterar e excluir um id que não existe: 404')]
    public function testIdInexistente(): void
    {
        $this->entrar($this->master);

        $this->postar('/master/service-desk/servicos/99999999', ['nome' => 'X']);
        self::assertResponseStatusCodeSame(404);
        $this->postar('/master/service-desk/servicos/99999999/excluir', []);
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('excluir: o serviço some do estado devolvido e do banco; auditado sem escritório')]
    public function testExcluir(): void
    {
        $this->entrar($this->master);
        $id = $this->primeiroServico()->getId();

        $this->postar('/master/service-desk/servicos/' . $id . '/excluir', []);

        self::assertResponseIsSuccessful();
        $json = $this->json();
        self::assertSame(4, $json['total']);
        self::assertSame('Hora técnica', $json['servicos'][0]['nome']);
        $this->em->clear();
        self::assertNull($this->em->getRepository(ServicoDoServiceDesk::class)->find($id));
        $this->assertAuditoriaDePlataforma(ServicoDoServiceDesk::class);
    }

    private function primeiroServico(): ServicoDoServiceDesk
    {
        $s = $this->em->getRepository(ServicoDoServiceDesk::class)->findOneBy(['ordem' => 1]);
        self::assertInstanceOf(ServicoDoServiceDesk::class, $s);

        return $s;
    }

    private function assertAuditoriaDePlataforma(string $classe): void
    {
        $linhas = $this->em->getRepository(AuditLog::class)->findBy(['entityClass' => $classe]);
        self::assertNotEmpty($linhas, 'a gravação entra no audit_log');
        foreach ($linhas as $linha) {
            self::assertNull($linha->getTenantId(), 'ato de plataforma: sem escritório');
        }
    }

    /** @param array<string, mixed> $corpo */
    private function postar(string $url, array $corpo, string $token = 'TOKEN_master_service_desk'): void
    {
        $this->client->request('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
        ], content: (string) json_encode($corpo));
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }

    private function vincular(User $user): void
    {
        $perfil = (new TenantRole())->setTenant($this->escritorio)->setName('Administrador do Escritório ' . uniqid())->setIsSystem(true);
        $this->em->persist($perfil);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($perfil));
        $this->em->flush();
    }

    private function instalarCsrfFixo(): void
    {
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
}
