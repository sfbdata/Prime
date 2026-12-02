<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Exception\NomesDasColunasInvalidosException;
use App\Profile\UseCase\GravarNomesDasColunasUseCase;
use App\Profile\UseCase\ObterNomesDasColunasUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(GravarNomesDasColunasUseCase::class)]
#[CoversClass(ObterNomesDasColunasUseCase::class)]
final class GravarNomesDasColunasUseCaseTest extends TestCase
{
    private PreferenciaDoUsuarioRepository&MockObject $repositorio;
    private GravarNomesDasColunasUseCase $useCase;
    private Tenant $tenant;
    private User $usuario;

    protected function setUp(): void
    {
        $this->repositorio = $this->createMock(PreferenciaDoUsuarioRepository::class);
        $this->useCase = new GravarNomesDasColunasUseCase($this->repositorio);
        $this->tenant = new Tenant();
        $this->usuario = new User();
    }

    #[TestDox('o mapa inteiro é gravado na chave expediente.nomes_colunas, sem os nomes em branco e sem espaços nas pontas')]
    public function testGrava(): void
    {
        $this->repositorio->expects(self::once())->method('gravar')
            ->with($this->tenant, $this->usuario, 'expediente.nomes_colunas', ['reu' => 'Parte contrária']);
        $this->repositorio->expects(self::never())->method('apagarDoUsuario');

        self::assertSame(['reu' => 'Parte contrária'], $this->useCase->executar($this->tenant, $this->usuario, ['nup' => '', 'reu' => ' Parte contrária ']));
    }

    #[TestDox('null ou mapa só com nomes em branco apagam a linha, sem gravar')]
    public function testRestaura(): void
    {
        $this->repositorio->expects(self::exactly(2))->method('apagarDoUsuario')->with($this->tenant, $this->usuario, ['expediente.nomes_colunas']);
        $this->repositorio->expects(self::never())->method('gravar');

        self::assertSame([], $this->useCase->executar($this->tenant, $this->usuario, null));
        self::assertSame([], $this->useCase->executar($this->tenant, $this->usuario, ['reu' => '  ']));
    }

    #[TestDox('coluna desconhecida lança a exceção do domínio e nada é gravado nem apagado')]
    public function testInvalido(): void
    {
        $this->repositorio->expects(self::never())->method('gravar');
        $this->repositorio->expects(self::never())->method('apagarDoUsuario');
        $this->expectException(NomesDasColunasInvalidosException::class);

        $this->useCase->executar($this->tenant, $this->usuario, ['mod' => 'Data']);
    }

    #[TestDox('a leitura devolve só os nomes válidos do que está gravado')]
    public function testObter(): void
    {
        $this->repositorio->method('valoresDoUsuario')->willReturn(['expediente.nomes_colunas' => ['reu' => 'Parte', 'outra' => 'X', 'sit' => 7]]);

        self::assertSame(['reu' => 'Parte'], (new ObterNomesDasColunasUseCase($this->repositorio))->executar($this->tenant, $this->usuario));
    }
}
