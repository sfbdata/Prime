<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Integration;

use App\Cliente\Exception\DocumentoJaCadastradoException;
use App\Pasta\DTO\CriarPastaDTO;
use App\Pasta\Entity\Pasta;
use App\Pasta\UseCase\CriarPastaUseCase;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Corrida da Nova Pasta com cliente novo (M1, PR 4): o controller já olhou o documento, mas outra pessoa cadastrou o
 * mesmo CPF antes do salvar. O UseCase recusa sem criar a pasta (o PastaController devolve 409).
 */
#[CoversClass(CriarPastaUseCase::class)]
final class CriarPastaComClienteNovoCorridaTest extends KernelTestCase
{
    #[TestDox('documento cadastrado no meio do caminho: lança DocumentoJaCadastrado e nenhuma pasta nasce')]
    public function testDocumentoCadastradoNoMeioDoCaminho(): void
    {
        $tenant  = TenantFactory::createOne()->_real();
        $criador = UserFactory::createOne()->_real();
        ClientePFFactory::createOne(['tenant' => $tenant, 'cpf' => '529.982.247-25']);
        $em = static::getContainer()->get(EntityManagerInterface::class);

        try {
            static::getContainer()->get(CriarPastaUseCase::class)->executar(
                new CriarPastaDTO(nomeCliente: 'MARIA NOVA', documentoNovo: '52998224725'),
                $criador,
                $tenant,
            );
            self::fail('Esperava DocumentoJaCadastradoException.');
        } catch (DocumentoJaCadastradoException) {
        }

        self::assertTrue($em->isOpen(), 'a recusa acontece antes da transação e não fecha o EntityManager');
        self::assertSame(0, $em->getRepository(Pasta::class)->count(['tenant' => $tenant]));
    }
}
