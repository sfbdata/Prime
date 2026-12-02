<?php

declare(strict_types=1);

namespace App\Tests\Legal\Functional;

use App\Legal\Controller\ConsentimentoDeCookiesController;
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
 * POST /cookies/consentimento (spec metricas-e-consentimento-login-v137 §3): público, grava o usuário da sessão quando há,
 * 204 sempre (mesmo ao descartar lixo), 429 acima do limite. Sem IP nem navegador na tabela.
 */
#[CoversClass(ConsentimentoDeCookiesController::class)]
final class ConsentimentoDeCookiesControllerTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private Connection $conexao;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->conexao = static::getContainer()->get(Connection::class);
        $this->conexao->executeStatement('DELETE FROM consentimento_cookies');
    }

    #[TestDox('visitante sem login: 204 e registro sem usuário')]
    public function testVisitante(): void
    {
        $this->postar(['escolha' => 'personalizou', 'funcionalidade' => true, 'desempenho' => false, 'publicidade' => true, 'versao' => 1]);

        self::assertResponseStatusCodeSame(204);
        $linha = $this->conexao->fetchAssociative('SELECT * FROM consentimento_cookies');
        self::assertIsArray($linha);
        self::assertNull($linha['usuario_id']);
        self::assertSame('personalizou', $linha['escolha']);
        self::assertSame(1, (int) $linha['versao']);
        self::assertTrue($linha['funcionalidade']);
        self::assertFalse($linha['desempenho']);
        self::assertTrue($linha['publicidade']);
        self::assertSame(['id', 'versao', 'escolha', 'funcionalidade', 'desempenho', 'publicidade', 'registrado_em', 'usuario_id'], array_keys($linha), 'nada de IP nem navegador');
    }

    #[TestDox('logado: o registro guarda o usuário da sessão')]
    public function testLogado(): void
    {
        $user = $this->logar();

        $this->postar(['escolha' => 'aceitou', 'funcionalidade' => true, 'desempenho' => true, 'publicidade' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame($user->getId(), (int) $this->conexao->fetchOne('SELECT usuario_id FROM consentimento_cookies'));
    }

    #[TestDox('lixo recebe 204 e não grava (inclusive corpo acima de 2 KB)')]
    public function testDescartaLixo(): void
    {
        $this->postar(['escolha' => 'talvez', 'funcionalidade' => true, 'desempenho' => true, 'publicidade' => true]);
        $this->postar(['escolha' => 'aceitou', 'funcionalidade' => 'sim', 'desempenho' => true, 'publicidade' => true]);
        $this->postar(['escolha' => 'recusou', 'funcionalidade' => true, 'desempenho' => false, 'publicidade' => false]);
        $this->client->request('POST', '/cookies/consentimento', [], [], [], 'não é json');
        self::assertResponseStatusCodeSame(204);
        $this->client->request('POST', '/cookies/consentimento', [], [], [], json_encode(['escolha' => 'aceitou', 'funcionalidade' => true, 'desempenho' => true, 'publicidade' => true, 'x' => str_repeat('a', 2100)], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(204);

        self::assertSame(0, (int) $this->conexao->fetchOne('SELECT COUNT(*) FROM consentimento_cookies'));
    }

    #[TestDox('acima do limite por IP: 429 e nada gravado')]
    public function testLimite(): void
    {
        static::getContainer()->set('limiter.consentimento_cookies', new RateLimiterFactoryEspiao(aceita: false));

        $this->postar(['escolha' => 'recusou', 'funcionalidade' => false, 'desempenho' => false, 'publicidade' => false]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame(0, (int) $this->conexao->fetchOne('SELECT COUNT(*) FROM consentimento_cookies'));
    }

    #[TestDox('excluir o usuário não apaga o registro: o usuário vira nulo')]
    public function testExcluirUsuarioMantemORegistro(): void
    {
        $user = $this->logar();
        $this->postar(['escolha' => 'recusou', 'funcionalidade' => false, 'desempenho' => false, 'publicidade' => false]);

        $this->conexao->executeStatement('DELETE FROM "user" WHERE id = :id', ['id' => $user->getId()]);

        self::assertSame(1, (int) $this->conexao->fetchOne('SELECT COUNT(*) FROM consentimento_cookies WHERE usuario_id IS NULL'));
    }

    /** @param array<string, mixed> $corpo */
    private function postar(array $corpo): void
    {
        $this->client->request('POST', '/cookies/consentimento', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($corpo, \JSON_THROW_ON_ERROR));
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
