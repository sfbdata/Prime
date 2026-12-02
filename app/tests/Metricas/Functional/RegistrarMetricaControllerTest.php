<?php

declare(strict_types=1);

namespace App\Tests\Metricas\Functional;

use App\Metricas\Controller\RegistrarMetricaController;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Tests\Auth\Doubles\RateLimiterFactoryEspiao;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * POST /metricas (spec metricas-e-consentimento-login-v137 §3): público, 204 sempre (mesmo ao descartar lixo), soma por
 * dia, 429 acima do limite sem gravar. Sem pessoa nem IP na tabela.
 */
#[CoversClass(RegistrarMetricaController::class)]
final class RegistrarMetricaControllerTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private Connection $conexao;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->conexao = static::getContainer()->get(Connection::class);
        $this->conexao->executeStatement('DELETE FROM metrica_dia');
    }

    #[TestDox('sem login: responde 204 sem corpo e soma 1 no dia')]
    public function testContaSemLogin(): void
    {
        $this->postar(['tipo' => 'acesso']);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->total('acesso', ''));
    }

    #[TestDox('a mesma contagem soma no mesmo registro (upsert), sem linha duplicada')]
    public function testSomaNoMesmoRegistro(): void
    {
        $this->postar(['tipo' => 'tela', 'chave' => '/pasta/12']);
        $this->postar(['tipo' => 'tela', 'chave' => '/pasta/99']);
        $this->postar(['tipo' => 'tela', 'chave' => '/agenda']);

        self::assertSame(2, $this->total('tela', 'Pasta'));
        self::assertSame(1, $this->total('tela', 'Agenda'));
        self::assertSame(2, (int) $this->conexao->fetchOne('SELECT COUNT(*) FROM metrica_dia'));
    }

    #[TestDox('aceita text/plain, como o navegador manda no sendBeacon')]
    public function testAceitaTextoPuro(): void
    {
        $this->client->request('POST', '/metricas', [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8'], '{"tipo":"conversao","chave":"Conta criada"}');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->total('conversao', 'Conta criada'));
    }

    #[TestDox('conta também com a pessoa logada, e a tabela não guarda quem foi')]
    public function testContaLogado(): void
    {
        $user = $this->logar();

        $this->postar(['tipo' => 'erro']);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->total('erro', ''));
        self::assertSame(['id', 'dia', 'tipo', 'chave', 'total'], array_keys($this->conexao->fetchAssociative('SELECT * FROM metrica_dia') ?: []));
    }

    #[TestDox('lixo recebe 204 e não grava: tipo fora da lista, conversão inventada, origem inválida, corpo que não é JSON')]
    public function testDescartaLixo(): void
    {
        $this->postar(['tipo' => 'clique', 'chave' => 'x']);
        $this->postar(['tipo' => 'conversao', 'chave' => 'Comprou']);
        $this->postar(['tipo' => 'origem', 'chave' => 'Meu Site!']);
        $this->postar(['tipo' => ['acesso']]);
        $this->client->request('POST', '/metricas', [], [], [], 'isto não é json');
        self::assertResponseStatusCodeSame(204);
        $this->client->request('POST', '/metricas', [], [], [], '"acesso"');
        self::assertResponseStatusCodeSame(204);

        self::assertSame(0, (int) $this->conexao->fetchOne('SELECT COUNT(*) FROM metrica_dia'));
    }

    #[TestDox('corpo acima de 2 KB: 204 sem ler nem gravar')]
    public function testCorpoGrandeDemais(): void
    {
        $this->client->request('POST', '/metricas', [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8'], json_encode(['tipo' => 'acesso', 'x' => str_repeat('a', 2100)], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, (int) $this->conexao->fetchOne('SELECT COUNT(*) FROM metrica_dia'));
    }

    #[TestDox('o caminho da tela não vai ao banco: só o nome do módulo')]
    public function testNaoGuardaOCaminho(): void
    {
        $this->postar(['tipo' => 'tela', 'chave' => '/pasta/12?cliente=Joao+da+Silva']);

        self::assertSame(['Pasta'], $this->conexao->fetchFirstColumn("SELECT chave FROM metrica_dia WHERE tipo = 'tela'"));
    }

    #[TestDox('acima do limite por IP: 429 e nada gravado')]
    public function testLimite(): void
    {
        static::getContainer()->set('limiter.metricas_publicas', new RateLimiterFactoryEspiao(aceita: false));

        $this->postar(['tipo' => 'acesso']);

        self::assertResponseStatusCodeSame(429);
        self::assertSame(0, (int) $this->conexao->fetchOne('SELECT COUNT(*) FROM metrica_dia'));
    }

    #[TestDox('a chave do limitador é o IP de quem chama')]
    public function testLimiteEPorIp(): void
    {
        $espiao = new RateLimiterFactoryEspiao(aceita: true);
        static::getContainer()->set('limiter.metricas_publicas', $espiao);

        $this->client->request('POST', '/metricas', [], [], ['REMOTE_ADDR' => '203.0.113.7'], '{"tipo":"acesso"}');

        self::assertSame(['203.0.113.7'], $espiao->chavesConsumidas);
    }

    #[TestDox('só aceita POST')]
    public function testSoPost(): void
    {
        $this->client->request('GET', '/metricas');

        self::assertResponseStatusCodeSame(405);
    }

    /** @param array<string, mixed> $corpo */
    private function postar(array $corpo): void
    {
        $this->client->request('POST', '/metricas', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($corpo, \JSON_THROW_ON_ERROR));
    }

    private function total(string $tipo, string $chave): int
    {
        return (int) $this->conexao->fetchOne('SELECT total FROM metrica_dia WHERE tipo = :t AND chave = :c', ['t' => $tipo, 'c' => $chave]);
    }

    private function logar(): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = UserFactory::createOne(['fullName' => 'Fulano', 'roles' => ['ROLE_USER'], 'isActive' => true])->_real();
        $conta = (new Tenant())->setName('Conta ' . uniqid())->setCriadoPor($user);
        $em->persist($conta);
        $perfil = (new TenantRole())->setTenant($conta)->setName('Administrador do Escritório')->setIsSystem(true);
        $em->persist($perfil);
        $em->persist((new UserTenant($user, $conta))->setTenantRole($perfil));
        $em->flush();
        $this->logarComTenant($this->client, $user, $conta);

        return $user;
    }
}
