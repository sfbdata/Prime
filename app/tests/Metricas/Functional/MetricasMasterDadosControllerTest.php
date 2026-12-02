<?php

declare(strict_types=1);

namespace App\Tests\Metricas\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Metricas\Controller\MetricasMasterDadosController;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/** GET /master/dados/metricas (spec metricas-e-consentimento-login-v137 §3): só ROLE_SUPER_ADMIN. */
#[CoversClass(MetricasMasterDadosController::class)]
final class MetricasMasterDadosControllerTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $conexao;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->conexao = $this->em->getConnection();
        $this->conexao->executeStatement('DELETE FROM metrica_dia');
        $this->conexao->executeStatement('DELETE FROM consentimento_cookies');
    }

    #[TestDox('visitante sem login vai para o login')]
    public function testSemLogin(): void
    {
        $this->client->request('GET', '/master/dados/metricas');

        self::assertResponseRedirects();
    }

    #[TestDox('usuário comum (mesmo admin do escritório) recebe 403')]
    public function testUsuarioComumNaoEntra(): void
    {
        $user = UserFactory::createOne(['fullName' => 'Fulano', 'roles' => ['ROLE_USER', 'ROLE_ADMIN'], 'isActive' => true])->_real();
        $this->logarComTenant($this->client, $user, $this->contaDe($user));

        $this->client->request('GET', '/master/dados/metricas');

        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Master: série do período sem buraco, somas de telas, conversões e origens, e totais do consentimento')]
    public function testMasterLeOsDados(): void
    {
        $hoje = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
        $antigo = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->modify('-40 days')->format('Y-m-d');
        $this->linha($hoje, 'acesso', '', 30);
        $this->linha($hoje, 'erro', '', 2);
        $this->linha($hoje, 'tela', 'Pasta', 20);
        $this->linha($hoje, 'tela', 'Agenda', 5);
        $this->linha($hoje, 'conversao', 'Conta criada', 3);
        $this->linha($hoje, 'origem', 'google', 7);
        $this->linha($antigo, 'acesso', '', 999);
        $this->linha($antigo, 'tela', 'Pasta', 999);
        $this->consentimento('aceitou', true, true, true);
        $this->consentimento('recusou', false, false, false);
        $this->consentimento('personalizou', true, false, false);

        $dados = $this->consultar('?dias=30');

        self::assertSame(30, $dados['dias']);
        self::assertCount(30, $dados['serie']);
        self::assertSame(['dia' => $hoje, 'acessos' => 30, 'erros' => 2], $dados['serie'][29]);
        self::assertSame(0, $dados['serie'][0]['acessos'], 'o dia de 40 dias atrás está fora do período de 30');
        self::assertSame([['chave' => 'Pasta', 'total' => 20], ['chave' => 'Agenda', 'total' => 5]], $dados['telas']);
        self::assertSame([['chave' => 'Conta criada', 'total' => 3]], $dados['conversoes']);
        self::assertSame([['chave' => 'google', 'total' => 7]], $dados['origens']);
        self::assertSame(['aceitou' => 1, 'recusou' => 1, 'personalizou' => 1, 'funcionalidade' => 2, 'desempenho' => 1, 'publicidade' => 1], $dados['consentimento']);
    }

    #[TestDox('sem dias, vale 14; período inválido cai em 14; 90 vale 90')]
    public function testPeriodos(): void
    {
        self::assertSame(14, $this->consultar('')['dias']);
        self::assertSame(14, $this->consultar('?dias=5')['dias']);
        self::assertSame(90, $this->consultar('?dias=90')['dias']);
    }

    /** @return array<string, mixed> */
    private function consultar(string $consulta): array
    {
        $master = UserFactory::createOne(['fullName' => 'Master ' . uniqid(), 'roles' => ['ROLE_SUPER_ADMIN'], 'isActive' => true])->_real();
        $this->logarComTenant($this->client, $master, $this->contaDe($master));

        $this->client->request('GET', '/master/dados/metricas' . $consulta);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function linha(string $dia, string $tipo, string $chave, int $total): void
    {
        $this->conexao->insert('metrica_dia', ['dia' => $dia, 'tipo' => $tipo, 'chave' => $chave, 'total' => $total]);
    }

    private function consentimento(string $escolha, bool $f, bool $d, bool $p): void
    {
        $this->conexao->insert('consentimento_cookies', ['versao' => 1, 'escolha' => $escolha, 'funcionalidade' => (int) $f, 'desempenho' => (int) $d, 'publicidade' => (int) $p, 'registrado_em' => '2026-12-02 10:00:00']);
    }

    private function contaDe(User $user): Tenant
    {
        $conta = (new Tenant())->setName('Conta ' . uniqid())->setCriadoPor($user);
        $this->em->persist($conta);
        $perfil = (new TenantRole())->setTenant($conta)->setName('Administrador do Escritório')->setIsSystem(true);
        $this->em->persist($perfil);
        $this->em->persist((new UserTenant($user, $conta))->setTenantRole($perfil));
        $this->em->flush();

        return $conta;
    }
}
