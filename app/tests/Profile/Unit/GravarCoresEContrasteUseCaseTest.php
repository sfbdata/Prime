<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Exception\CoresEContrasteInvalidasException;
use App\Profile\UseCase\GravarCoresEContrasteUseCase;
use App\Profile\UseCase\ObterCoresEContrasteUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(GravarCoresEContrasteUseCase::class)]
#[CoversClass(ObterCoresEContrasteUseCase::class)]
final class GravarCoresEContrasteUseCaseTest extends TestCase
{
    private PreferenciaDoUsuarioRepository&MockObject $repositorio;
    private GravarCoresEContrasteUseCase $useCase;
    private Tenant $tenant;
    private User $usuario;

    protected function setUp(): void
    {
        $this->repositorio = $this->createMock(PreferenciaDoUsuarioRepository::class);
        $this->useCase = new GravarCoresEContrasteUseCase($this->repositorio, new ObterCoresEContrasteUseCase($this->repositorio));
        $this->tenant = new Tenant();
        $this->usuario = new User();
    }

    #[TestDox('patch parcial mescla com o que já está gravado e grava na chave aparencia.cores')]
    public function testMesclaEGrava(): void
    {
        $this->repositorio->method('valoresDoUsuario')->willReturn(['aparencia.cores' => ['cor' => 'viva', 'dalt' => 'nao']]);
        $this->repositorio->expects(self::once())->method('gravar')
            ->with($this->tenant, $this->usuario, 'aparencia.cores', ['cor' => 'viva', 'dalt' => 'aa']);

        self::assertSame(['cor' => 'viva', 'dalt' => 'aa'], $this->useCase->executar($this->tenant, $this->usuario, ['dalt' => 'aa']));
    }

    #[TestDox('null volta ao padrão apagando a linha, sem gravar')]
    public function testNullRestaura(): void
    {
        $this->repositorio->expects(self::once())->method('apagarDoUsuario')->with($this->tenant, $this->usuario, ['aparencia.cores']);
        $this->repositorio->expects(self::never())->method('gravar');

        self::assertSame(['cor' => 'padrao', 'dalt' => 'nao'], $this->useCase->executar($this->tenant, $this->usuario, null));
    }

    #[TestDox('valor inválido lança a exceção do domínio e nada é gravado')]
    public function testInvalido(): void
    {
        $this->repositorio->expects(self::never())->method('gravar');
        $this->expectException(CoresEContrasteInvalidasException::class);

        $this->useCase->executar($this->tenant, $this->usuario, ['cor' => 'neon']);
    }
}
