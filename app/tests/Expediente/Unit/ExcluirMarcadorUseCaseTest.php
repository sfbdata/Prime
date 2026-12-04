<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\Entity\Marcador;
use App\Expediente\Repository\MarcadorRepository;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\TenantRole;
use App\Expediente\UseCase\ExcluirMarcadorUseCase;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExcluirMarcadorUseCase::class)]
final class ExcluirMarcadorUseCaseTest extends TestCase
{
    private MarcadorRepository&MockObject $repository;
    private EntityManagerInterface&MockObject $em;
    private ExcluirMarcadorUseCase $useCase;
    private Tenant $tenant;
    private User $usuario;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(MarcadorRepository::class);
        $this->em         = $this->createMock(EntityManagerInterface::class);
        $this->tenant  = new Tenant();
        $this->usuario = (new User())->setEmail('user@test.com');
        $this->usuario->setIsActive(true);
        $this->useCase = $this->useCaseComPerfil(true);
    }

    /** O usuário do teste tem vínculo ativo no escritório com o perfil de sistema (primário/administrador) ou com um perfil comum. */
    private function useCaseComPerfil(bool $sistema): ExcluirMarcadorUseCase
    {
        $perfil  = (new TenantRole())->setTenant($this->tenant)->setName('Perfil')->setIsSystem($sistema);
        $vinculo = (new UserTenant($this->usuario, $this->tenant))->setTenantRole($perfil);
        $vinculos = $this->createStub(UserTenantRepository::class);
        $vinculos->method('findAtivoPorUserETenant')->willReturn($vinculo);

        return new ExcluirMarcadorUseCase($this->repository, $this->em, new RegraDosPrimarios($vinculos));
    }

    public function testQuemNaoEPrimarioNemAdministradorNaoApaga(): void
    {
        $this->repository->expects($this->never())->method('findPorTenant');
        $this->em->expects($this->never())->method('remove');
        $this->em->expects($this->never())->method('flush');
        $useCase = $this->useCaseComPerfil(false);

        self::assertFalse($useCase->podeExcluir($this->usuario, $this->tenant));
        $this->expectException(AccessDeniedException::class);

        $useCase->executar(5, $this->tenant, $this->usuario);
    }

    public function testExcluirMarcadorExistente(): void
    {
        $marcador = new Marcador('Para excluir', $this->tenant, $this->usuario);

        $this->repository
            ->expects($this->once())
            ->method('findPorTenant')
            ->with(5, $this->tenant)
            ->willReturn($marcador);

        $this->em->expects($this->once())->method('remove')->with($marcador);
        $this->em->expects($this->once())->method('flush');

        $resultado = $this->useCase->executar(5, $this->tenant, $this->usuario);

        $this->assertSame($marcador, $resultado);
    }

    public function testExcluirMarcadorInexistenteLancaExcecao(): void
    {
        $this->repository
            ->expects($this->once())
            ->method('findPorTenant')
            ->with(999, $this->tenant)
            ->willReturn(null);

        $this->em->expects($this->never())->method('remove');
        $this->em->expects($this->never())->method('flush');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Marcador não encontrado.');

        $this->useCase->executar(999, $this->tenant, $this->usuario);
    }

    public function testExcluirNaoAfetaMarcadorDeOutroTenant(): void
    {
        $outraTenant = new Tenant();

        $this->repository
            ->expects($this->once())
            ->method('findPorTenant')
            ->with(1, $outraTenant)
            ->willReturn(null);

        $this->em->expects($this->never())->method('remove');

        $this->expectException(\DomainException::class);

        $this->useCase->executar(1, $outraTenant, $this->usuario);
    }
}
