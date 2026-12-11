<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Integration;

use App\Pasta\DTO\CriarPastaDTO;
use App\Pasta\Entity\Pasta;
use App\Pasta\UseCase\CriarPastaUseCase;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * M1, PR 5b: o CriarPastaUseCase grava o código de origem e o processo (CNJ) lidos do nome da pasta pelo "Importar em
 * lote". O processo só grava com formato e dígito verificador válidos; inválido é ignorado. Integração porque o UseCase
 * usa o EntityManager direto (tests/CLAUDE.md).
 */
#[CoversClass(CriarPastaUseCase::class)]
final class CriarPastaComOrigemEProcessoTest extends KernelTestCase
{
    private const CNJ = '0001234-08.2023.8.26.0100';

    #[TestDox('grava o código de origem e o processo CNJ válido, já mascarado')]
    public function testGravaOrigemEProcesso(): void
    {
        $pasta = $this->criar(new CriarPastaDTO(nomeCliente: 'Maria', codigoOrigem: ' 123 ', processoOrigem: '00012340820238260100'));

        self::assertSame('123', $pasta->getCodigoOrigem());
        self::assertSame(self::CNJ, $pasta->getProcessoOrigem());
    }

    #[TestDox('processo com dígito verificador errado ou fora do formato não grava; o código grava')]
    public function testProcessoInvalidoNaoGrava(): void
    {
        $errado = $this->criar(new CriarPastaDTO(nomeCliente: 'Joao', codigoOrigem: '7', processoOrigem: '0001234-99.2023.8.26.0100'));
        $curto = $this->criar(new CriarPastaDTO(nomeCliente: 'Ana', processoOrigem: '12345'));

        self::assertNull($errado->getProcessoOrigem());
        self::assertSame('7', $errado->getCodigoOrigem());
        self::assertNull($curto->getProcessoOrigem());
    }

    #[TestDox('sem origem nem processo (Nova Pasta, acervo, Drive): as duas colunas ficam nulas')]
    public function testSemOrigemFicaNulo(): void
    {
        $pasta = $this->criar(new CriarPastaDTO(nomeCliente: 'Cliente Comum', codigoOrigem: '  '));

        self::assertNull($pasta->getCodigoOrigem());
        self::assertNull($pasta->getProcessoOrigem());
    }

    private function criar(CriarPastaDTO $dto): Pasta
    {
        $tenant  = TenantFactory::createOne()->_real();
        $criador = UserFactory::createOne()->_real();
        $pasta   = static::getContainer()->get(CriarPastaUseCase::class)->executar($dto, $criador, $tenant);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $id = $pasta->getId();
        $em->clear();
        $relida = $em->find(Pasta::class, $id);
        self::assertInstanceOf(Pasta::class, $relida);

        return $relida;
    }
}
