<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Unit;

use App\Entity\Auth\User;
use App\Entity\Permission\ResourceAccess;
use App\Entity\Tenant\Tenant;
use App\Pasta\Repository\PastaRepository;
use App\Repository\ResourceAccessRepository;
use App\Tenant\DTO\ConcederAcessoAPastaInput;
use App\Tenant\Exception\ConcessaoDeAcessoRecusada;
use App\Tenant\UseCase\ConcederAcessoAPastaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConcederAcessoAPastaUseCase::class)]
#[CoversClass(ConcederAcessoAPastaInput::class)]
#[CoversClass(ConcessaoDeAcessoRecusada::class)]
final class ConcederAcessoAPastaUseCaseTest extends TestCase
{
    private PastaRepository&MockObject $pastas;
    private ResourceAccessRepository&MockObject $acessos;
    private Tenant $tenant;
    private User $admin;
    private User $pessoa;

    protected function setUp(): void
    {
        $this->pastas  = $this->createMock(PastaRepository::class);
        $this->acessos = $this->createMock(ResourceAccessRepository::class);
        $this->tenant  = new Tenant();
        $this->admin   = new User();
        $this->pessoa  = new User();
    }

    #[TestDox('Sem acesso anterior: cria o registro da pasta com as permissões, quem concedeu e o escritório')]
    public function testCriaOAcesso(): void
    {
        $this->pastaNoAlcance(42);
        $this->acessos->method('findForUserAndResource')->with($this->pessoa, ResourceAccess::RESOURCE_PASTA, 42)->willReturn(null);
        $gravado = null;
        $this->acessos->expects(self::once())->method('save')
            ->with(self::callback(static function (ResourceAccess $a) use (&$gravado): bool {
                $gravado = $a;

                return true;
            }), true);

        $texto = $this->useCase()->executar($this->input(42, true, true, false));

        self::assertSame('0042/2026 - Maria Silva - Trabalhista', $texto);
        self::assertInstanceOf(ResourceAccess::class, $gravado);
        self::assertSame($this->pessoa, $gravado->getUser());
        self::assertSame($this->tenant, $gravado->getTenant());
        self::assertSame(ResourceAccess::RESOURCE_PASTA, $gravado->getResourceType());
        self::assertSame(42, $gravado->getResourceId());
        self::assertSame([true, true, false], [$gravado->isCanView(), $gravado->isCanEdit(), $gravado->isCanDelete()]);
        self::assertSame($this->admin, $gravado->getGrantedBy());
    }

    #[TestDox('Com acesso anterior à mesma pasta: atualiza o mesmo registro, como a aprovação de pedido')]
    public function testAtualizaOAcessoQueJaExiste(): void
    {
        $this->pastaNoAlcance(42);
        $existente = (new ResourceAccess())->setUser($this->pessoa)->setTenant($this->tenant)->setResourceType(ResourceAccess::RESOURCE_PASTA)->setResourceId(42)->setCanView(true)->setCanEdit(true);
        $this->acessos->method('findForUserAndResource')->willReturn($existente);
        $this->acessos->expects(self::once())->method('save')->with($existente, true);

        $this->useCase()->executar($this->input(42, true, false, true));

        self::assertSame([true, false, true], [$existente->isCanView(), $existente->isCanEdit(), $existente->isCanDelete()]);
        self::assertSame($this->admin, $existente->getGrantedBy());
    }

    #[TestDox('Nenhuma permissão marcada: recusa sem consultar a pasta nem gravar')]
    public function testSemPermissaoRecusa(): void
    {
        $this->pastas->expects(self::never())->method('buscarParaVinculoEmCampos');
        $this->acessos->expects(self::never())->method('save');

        try {
            $this->useCase()->executar($this->input(42, false, false, false));
            self::fail('Devia recusar.');
        } catch (ConcessaoDeAcessoRecusada $recusa) {
            self::assertFalse($recusa->pastaForaDoAlcance);
        }
    }

    #[TestDox('Pasta fora do alcance (outro escritório, excluída ou fora do cadeado de quem concede): recusa sem gravar')]
    public function testPastaForaDoAlcanceRecusa(): void
    {
        $this->pastas->method('buscarParaVinculoEmCampos')->with('', $this->tenant, $this->admin, 1, [77])->willReturn([]);
        $this->acessos->expects(self::never())->method('save');

        try {
            $this->useCase()->executar($this->input(77, true, false, false));
            self::fail('Devia recusar.');
        } catch (ConcessaoDeAcessoRecusada $recusa) {
            self::assertTrue($recusa->pastaForaDoAlcance);
        }
    }

    private function pastaNoAlcance(int $id): void
    {
        $this->pastas->method('buscarParaVinculoEmCampos')->with('', $this->tenant, $this->admin, 1, [$id])
            ->willReturn([['id' => $id, 'nup' => '0042/2026', 'cliente' => 'Maria Silva', 'acao' => 'Trabalhista']]);
    }

    private function input(int $pastaId, bool $ver, bool $editar, bool $excluir): ConcederAcessoAPastaInput
    {
        return new ConcederAcessoAPastaInput($this->tenant, $this->admin, $this->pessoa, $pastaId, $ver, $editar, $excluir);
    }

    private function useCase(): ConcederAcessoAPastaUseCase
    {
        return new ConcederAcessoAPastaUseCase($this->pastas, $this->acessos);
    }
}
