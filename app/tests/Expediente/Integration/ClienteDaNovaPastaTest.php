<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Integration;

use App\Cliente\Repository\ClienteRepository;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Expediente\Exception\ClienteForaDoAlcanceException;
use App\Expediente\Exception\MuitasConferenciasException;
use App\Expediente\Service\ClienteDaNovaPasta;
use App\Pasta\Service\EscopoDePastas;
use App\Service\PermissionChecker;
use App\Tests\Factory\Cliente\ClientePFFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Zenstruck\Foundry\Test\Factories;

#[CoversClass(ClienteDaNovaPasta::class)]
final class ClienteDaNovaPastaTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;
    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->tenant = (new Tenant())->setName('Tenant Conferir ' . uniqid());
        $this->em->persist($this->tenant);
        $this->admin = $this->usuario(true);
    }

    private function usuario(bool $admin): User
    {
        $user = (new User())->setEmail('conf_' . uniqid() . '@test.com')->setFullName('Pessoa')->setPassword('x');
        $this->em->persist($user);
        $role = (new TenantRole())->setTenant($this->tenant)->setName('Perfil ' . uniqid());
        $role->setIsSystem($admin);
        $this->em->persist($role);
        $vinculo = new UserTenant($user, $this->tenant);
        $vinculo->setTenantRole($role);
        $this->em->persist($vinculo);
        $this->em->flush();

        return $user;
    }

    private function sut(int $limite = 10): ClienteDaNovaPasta
    {
        $c = static::getContainer();

        return new ClienteDaNovaPasta(
            $c->get(ClienteRepository::class),
            $c->get(EscopoDePastas::class),
            $c->get(PermissionChecker::class),
            new RateLimiterFactory(['id' => 'x', 'policy' => 'sliding_window', 'limit' => $limite, 'interval' => '15 minutes'], new InMemoryStorage()),
        );
    }

    #[TestDox('doEscritorio devolve o cliente do escritório; recusa outro escritório, inexistente e quem não pode ver clientes')]
    public function testDoEscritorio(): void
    {
        $meu = ClientePFFactory::createOne(['tenant' => $this->tenant])->_real();
        $alheio = ClientePFFactory::createOne()->_real();
        $this->em->flush();

        self::assertSame($meu->getId(), $this->sut()->doEscritorio((int) $meu->getId(), $this->admin, $this->tenant)->getId());

        foreach ([[(int) $alheio->getId(), $this->admin], [99999999, $this->admin], [(int) $meu->getId(), $this->usuario(false)]] as [$id, $quem]) {
            try {
                $this->sut()->doEscritorio($id, $quem, $this->tenant);
                self::fail('devia recusar o cliente ' . $id);
            } catch (ClienteForaDoAlcanceException $e) {
                self::assertSame('Cliente não encontrado.', $e->getMessage());
            }
        }
    }

    #[TestDox('conferir compara os 3 últimos dígitos (ignora pontuação) e recusa vazio, curto, longo e cliente sem documento')]
    public function testConferir(): void
    {
        $cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'cpf' => '529.982.247-25'])->_real();
        $sut = $this->sut();

        self::assertTrue($sut->conferir($cliente, '725', $this->admin, $this->tenant));
        self::assertTrue($sut->conferir($cliente, '7-2.5', $this->admin, $this->tenant));
        foreach (['', '25', '724', '4725'] as $errado) {
            self::assertFalse($sut->conferir($cliente, $errado, $this->admin, $this->tenant), $errado);
        }
        self::assertFalse($sut->conferir(new \App\Cliente\Entity\ClientePF(), '725', $this->admin, $this->tenant));
    }

    #[TestDox('conferir: o limite é por pessoa; estourado lança MuitasConferenciasException')]
    public function testLimite(): void
    {
        $cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'cpf' => '529.982.247-25'])->_real();
        $sut = $this->sut(2);

        $sut->conferir($cliente, '000', $this->admin, $this->tenant);
        $sut->conferir($cliente, '000', $this->admin, $this->tenant);
        self::assertTrue($sut->conferir($cliente, '725', $this->usuario(true), $this->tenant), 'outra pessoa tem a sua cota');

        $this->expectException(MuitasConferenciasException::class);
        $sut->conferir($cliente, '725', $this->admin, $this->tenant);
    }

    #[TestDox('conferir: só a tentativa errada gasta ficha; acertos seguidos nunca batem no limite')]
    public function testAcertoNaoGastaFicha(): void
    {
        $cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'cpf' => '529.982.247-25'])->_real();
        $sut = $this->sut(2);

        for ($i = 0; $i < 5; ++$i) {
            self::assertTrue($sut->conferir($cliente, '725', $this->admin, $this->tenant));
        }
        self::assertFalse($sut->conferir($cliente, '000', $this->admin, $this->tenant));
        self::assertTrue($sut->conferir($cliente, '725', $this->admin, $this->tenant), 'ainda sobra 1 ficha');
    }
}
