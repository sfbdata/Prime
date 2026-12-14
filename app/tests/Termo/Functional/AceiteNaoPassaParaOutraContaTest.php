<?php

declare(strict_types=1);

namespace App\Tests\Termo\Functional;

use App\Entity\Auth\User;
use App\EventListener\TermoAceiteListener;
use App\Termo\Entity\AceiteTermo;
use App\Termo\EventListener\EsquecerAceiteNoLoginListener;
use App\Termo\TermoVigente;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A tela de entrada que ficou aberta em outra aba permite entrar com a conta 2 por cima da conta 1. O login migra a
 * sessão sem apagar os atributos, e a marca "já aceitou os Termos" da conta 1 valia para a conta 2.
 */
#[CoversClass(EsquecerAceiteNoLoginListener::class)]
final class AceiteNaoPassaParaOutraContaTest extends JusPrimeWebTestCase
{
    private const SENHA = 'senha-forte-123';

    #[TestDox('Quem entra por cima de outra conta, sem ter aceitado os Termos, vai para a tela de aceite')]
    public function testContaSemAceiteNaoHerdaAMarcaDaAnterior(): void
    {
        $client = static::createClient();
        $primeira = $this->criarUsuario();
        $segunda = $this->criarUsuario();
        $this->entrar($client, $primeira);
        $this->marcarTermosAceitos($client);
        $client->request('GET', '/inicio');
        self::assertFalse($client->getResponse()->isRedirect('/termos/aceitar'), 'a primeira conta já aceitou');

        $this->entrar($client, $segunda);
        $client->request('GET', '/inicio');

        self::assertResponseRedirects('/termos/aceitar');
    }

    #[TestDox('Quem entra por cima de outra conta e já aceitou os Termos segue direto, pelo aceite gravado')]
    public function testContaComAceiteSegueDireto(): void
    {
        $client = static::createClient();
        $primeira = $this->criarUsuario();
        $segunda = $this->criarUsuario();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new AceiteTermo($segunda, TermoVigente::VERSAO, '127.0.0.1', 'teste'));
        $em->flush();
        $this->entrar($client, $primeira);
        $this->marcarTermosAceitos($client);

        $this->entrar($client, $segunda);
        $client->request('GET', '/inicio');

        self::assertFalse($client->getResponse()->isRedirect('/termos/aceitar'));
        self::assertSame(TermoVigente::VERSAO, $client->getSession()?->get(TermoAceiteListener::SESSION_KEY));
    }

    private function entrar(KernelBrowser $client, User $user): void
    {
        $client->request('POST', '/login', [
            'email' => $user->getEmail(),
            'password' => self::SENHA,
            '_csrf_token' => 'csrf-token',
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login/entrando', (string) $client->getResponse()->headers->get('Location'));
    }

    private function criarUsuario(): User
    {
        $container = static::getContainer();
        $user = (new User())
            ->setEmail('aceite_' . uniqid('', true) . '@test.com')
            ->setFullName('Pessoa do Aceite')
            ->setRoles(['ROLE_SUPER_ADMIN'])
            ->setIsActive(true);
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, self::SENHA));
        $em = $container->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
