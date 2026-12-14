<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Entity\Auth\User;
use App\Security\TokenDoManterConectado;
use App\Tests\Auth\Cenario\ContaComDuasEtapas;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Cookie as CookieDaResposta;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\RememberMe\PersistentRememberMeHandler;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * O cookie de "Manter conectado" assina a senha e, com a verificação em duas etapas ativa, o instante da ativação
 * (`signature_properties` do security.yaml). Os cookies daqui nascem do próprio handler do Symfony na configuração
 * ANTIGA (sem `signature_properties`: só a senha), como os que já estão nos navegadores.
 */
#[CoversMethod(User::class, 'getAssinaturaDoManterConectado')]
final class ManterConectadoEDuasEtapasTest extends JusPrimeWebTestCase
{
    use ContaComDuasEtapas;

    #[TestDox('Sem a verificação, o cookie criado antes desta mudança continua entrando')]
    public function testCookieAntigoContinuaEntrando(): void
    {
        $client = $this->cliente();
        $conta = $this->conta(false);

        $this->usarSoOCookie($client, $this->cookieDaConfiguracaoAntiga($conta));

        $this->assertEntrou($client);
        self::assertSame(1, $this->series($conta));
    }

    #[TestDox('Sem a verificação, o cookie antigo também troca de valor (mais de 60 s de uso) e o novo continua entrando')]
    public function testCookieAntigoTrocaDeValor(): void
    {
        $client = $this->cliente();
        $conta = $this->conta(false);
        $antigo = $this->cookieDaConfiguracaoAntiga($conta);
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE rememberme_token SET lastUsed = ? WHERE username = ?',
            [(new \DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s'), $conta->getEmail()],
        );

        $this->usarSoOCookie($client, $antigo);
        $this->assertEntrou($client);
        $novo = $client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($novo);
        self::assertNotSame($antigo, $novo->getValue(), 'o valor foi trocado');

        $this->usarSoOCookie($client, (string) $novo->getValue());
        $this->assertEntrou($client);
    }

    /**
     * A corrida: o login leu o usuário antes da ativação e gravou a série depois do DELETE dela. A série existe no
     * banco e o valor confere, mas a assinatura é a de antes.
     */
    #[TestDox('Quem ativou a verificação não entra pelo cookie de um login que não viu a ativação')]
    public function testCookieSemAAtivacaoCai(): void
    {
        $client = $this->cliente();
        $conta = $this->conta(false);
        $cookie = $this->cookieDaConfiguracaoAntiga($conta);
        $this->ligarDuasEtapas($conta);
        self::assertSame(1, $this->series($conta), 'a série sobreviveu à ativação');

        $this->usarSoOCookie($client, $cookie);
        $client->request('GET', '/perfil');

        self::assertResponseRedirects('/login');
        self::assertNull($this->pendencia($client), 'cookie recusado volta à senha, não ao código');
        $client->request('GET', '/login');
        self::assertResponseIsSuccessful('o /login abre, sem laço');
    }

    private function cookieDaConfiguracaoAntiga(User $conta): string
    {
        $pedido = new Request();
        $pilha = new RequestStack();
        $pilha->push($pedido);
        $series = static::getContainer()->get(TokenDoManterConectado::class);
        $handler = new PersistentRememberMeHandler($series, $this->createStub(UserProviderInterface::class), $pilha, ['lifetime' => TokenDoManterConectado::VALIDADE_EM_SEGUNDOS], null, $series);
        $handler->createRememberMeCookie($conta);
        $cookie = $pedido->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        \assert($cookie instanceof CookieDaResposta);

        return (string) $cookie->getValue();
    }

    private function usarSoOCookie(KernelBrowser $client, string $valor): void
    {
        $client->getCookieJar()->clear();
        $client->getCookieJar()->set(new Cookie('REMEMBERME', $valor));
    }

    private function assertEntrou(KernelBrowser $client): void
    {
        $client->request('GET', '/login');
        self::assertTrue($client->getResponse()->isRedirect(), 'logado, o /login leva para dentro');
        self::assertNotSame('/login', $this->destino($client));
    }
}
