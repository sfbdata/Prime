<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\DTO\PedirNomeDoPerfilInput;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\UseCase\PedirNomeDoPerfilUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(PedirNomeDoPerfilUseCase::class)]
final class PedirNomeDoPerfilUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    private ClienteDaMetaFalso $meta;
    private ConexaoWhatsappRepository&MockObject $conexoes;

    protected function setUp(): void
    {
        $this->meta = new ClienteDaMetaFalso();
        $this->conexoes = $this->createMock(ConexaoWhatsappRepository::class);
    }

    #[TestDox('pede à Meta e guarda o nome em análise; o nome exibido continua o antigo')]
    public function testPede(): void
    {
        $conexao = self::conexaoConectada(self::escritorio());
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects(self::once())->method('salvar')->with($conexao, true);

        $saida = $this->useCase(true)->executar(new PedirNomeDoPerfilInput(self::pessoa(), self::escritorio(), '  Advocacia Silva  '));

        self::assertSame(['Advocacia Silva'], $this->meta->nomesPedidos);
        self::assertSame('Advocacia Silva', $conexao->getNomeEmAnalise());
        self::assertSame('Escritório de Teste', $conexao->getNomeExibido());
        self::assertSame('Advocacia Silva', $saida->nomeEmAnalise);
    }

    /** @return iterable<string, array{string}> */
    public static function tamanhos(): iterable
    {
        yield '2 caracteres' => ['ab'];
        yield '121 caracteres' => [str_repeat('n', 121)];
        yield 'só espaços' => ['     '];
    }

    #[DataProvider('tamanhos')]
    #[TestDox('nome com $_dataName: 422 sem chamar a Meta')]
    public function testTamanho(string $nome): void
    {
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectada(self::escritorio()));

        $this->expectException(PedidoDaConexaoInvalido::class);
        $this->expectExceptionMessage('whatsapp.conexao.recusa.nome_tamanho');
        try {
            $this->useCase(true)->executar(new PedirNomeDoPerfilInput(self::pessoa(), self::escritorio(), $nome));
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    #[TestDox('sem número conectado: 409')]
    public function testNaoConectada(): void
    {
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectando(self::escritorio()));

        $this->expectException(ConexaoNaoPermiteAAcao::class);
        $this->expectExceptionMessage('whatsapp.conexao.recusa.nao_conectada');
        $this->useCase(true)->executar(new PedirNomeDoPerfilInput(self::pessoa(), self::escritorio(), 'Advocacia Silva'));
    }

    #[TestDox('a Meta recusa o pedido: nada muda')]
    public function testMetaRecusa(): void
    {
        $conexao = self::conexaoConectada(self::escritorio());
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects(self::never())->method('salvar');
        $this->meta->falhaEm['pedirNomeExibido'] = new FalhaNaMeta(100, 'nome recusado', 400);

        $this->expectException(MetaNaoConcluiuOPedido::class);
        try {
            $this->useCase(true)->executar(new PedirNomeDoPerfilInput(self::pessoa(), self::escritorio(), 'Advocacia Silva'));
        } finally {
            self::assertNull($conexao->getNomeEmAnalise());
        }
    }

    #[TestDox('colaborador: 403')]
    public function testColaborador(): void
    {
        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        $this->useCase(false)->executar(new PedirNomeDoPerfilInput(self::pessoa(), self::escritorio(), 'Advocacia Silva'));
    }

    private function useCase(bool $primario): PedirNomeDoPerfilUseCase
    {
        return new PedirNomeDoPerfilUseCase($this->guarda($primario), $this->conexoes, $this->meta, self::passos($this->meta, $this->conexoes));
    }
}
