<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Os índices únicos parciais da `whatsapp_conexao`: o mesmo `phone_number_id` (ou `waba_id`) não fica conectado em
 * dois escritórios, mas a linha desconectada não prende o número.
 */
#[CoversClass(ConexaoWhatsappRepository::class)]
final class NumeroEmUmEscritorioSoTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function repetidos(): iterable
    {
        yield 'mesmo phone_number_id' => ['9001', '8001', '9001', '8002'];
        yield 'mesmo waba_id' => ['9001', '8001', '9002', '8001'];
    }

    #[DataProvider('repetidos')]
    #[TestDox('o mesmo número ou a mesma conta conectados em dois escritórios: o banco recusa ($_dataName)')]
    public function testRecusaODuplicadoConectado(string $phoneA, string $wabaA, string $phoneB, string $wabaB): void
    {
        $this->conectar($this->escritorio(), $phoneA, $wabaA);
        $this->em->flush();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->conectar($this->escritorio(), $phoneB, $wabaB);
        $this->em->flush();
    }

    #[TestDox('o número desconectado num escritório conecta em outro, e o webhook acha só a conexão ativa')]
    public function testDesconectadoLiberaONumero(): void
    {
        $antiga = $this->conectar($this->escritorio(), '9001', '8001');
        $this->em->flush();
        $antiga->desconectar(null);
        $this->em->flush();

        $nova = $this->conectar($this->escritorio(), '9001', '8001');
        $this->em->flush();

        $repositorio = static::getContainer()->get(ConexaoWhatsappRepository::class);
        self::assertSame($nova->getId(), $repositorio->buscarPorPhoneNumberId('9001')?->getId());
    }

    private function escritorio(): Tenant
    {
        return TenantFactory::createOne(['name' => 'Escritório do número ' . uniqid()])->_real();
    }

    private function conectar(Tenant $escritorio, string $phoneNumberId, string $wabaId): ConexaoWhatsapp
    {
        $conexao = new ConexaoWhatsapp($escritorio, OrigemDaConexao::CadastroMeta, null, null);
        $conexao->concluir('5561982569322', $phoneNumberId, $wabaId, 'cifrado-de-teste', 1, null);
        $this->em->persist($conexao);

        return $conexao;
    }
}
