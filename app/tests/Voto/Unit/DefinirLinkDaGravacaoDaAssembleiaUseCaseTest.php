<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\UseCase\DefinirLinkDaGravacaoDaAssembleiaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** Link da gravação da reunião: só https, vazio apaga, vale em qualquer estado (inclusive encerrada), posse do escritório. */
#[CoversClass(DefinirLinkDaGravacaoDaAssembleiaUseCase::class)]
final class DefinirLinkDaGravacaoDaAssembleiaUseCaseTest extends TestCase
{
    private AssembleiaRepository&MockObject $assembleias;
    private Tenant $tenant;
    private Assembleia $assembleia;

    protected function setUp(): void
    {
        $this->tenant = new Tenant();
        $this->assembleia = new Assembleia($this->tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        $pauta = new PautaDaAssembleia($this->assembleia, 1, 'Contas');
        new OpcaoDaPauta($pauta, 1, 'Sim');
        new OpcaoDaPauta($pauta, 2, 'Não');
        new UnidadeDaAssembleia($this->assembleia, '101', str_repeat('a', 32), str_repeat('b', 64));
        $this->assembleia->publicar(new \DateTimeImmutable('-1 hour'));
        $this->assembleias = $this->createMock(AssembleiaRepository::class);
        $this->assembleias->method('buscarDoEscritorio')->willReturnCallback(
            fn (int $id, Tenant $t): ?Assembleia => 5 === $id && $t === $this->tenant ? $this->assembleia : null,
        );
    }

    #[TestDox('Grava o link https, troca por outro e vazio apaga')]
    public function testGravaTrocaEApaga(): void
    {
        $this->assembleias->expects(self::exactly(3))->method('salvar');
        $caso = new DefinirLinkDaGravacaoDaAssembleiaUseCase($this->assembleias);

        $caso->executar($this->tenant, 5, 'https://meet.google.com/rec/abc');
        self::assertSame('https://meet.google.com/rec/abc', $this->assembleia->getLinkDaGravacao());
        $caso->executar($this->tenant, 5, '  https://drive.google.com/file/d/1  ');
        self::assertSame('https://drive.google.com/file/d/1', $this->assembleia->getLinkDaGravacao());
        $caso->executar($this->tenant, 5, '');
        self::assertNull($this->assembleia->getLinkDaGravacao());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function linksInvalidos(): iterable
    {
        yield 'http é recusado' => ['http://drive.google.com/x', 'O link da gravação deve começar com https://.'];
        yield 'ftp' => ['ftp://servidor/video', 'O link da gravação deve começar com https://.'];
        yield 'texto solto' => ['meu video', 'O link da gravação deve começar com https://.'];
        yield 'javascript' => ['javascript:alert(1)', 'O link da gravação deve começar com https://.'];
        yield 'sem host' => ['https://', 'O link da gravação deve começar com https://.'];
        yield '501 caracteres' => ['https://a.com/' . str_repeat('x', 487), 'O link da gravação tem no máximo 500 caracteres.'];
    }

    #[DataProvider('linksInvalidos')]
    #[TestDox('Link inválido: recusa com a mensagem certa e não salva')]
    public function testInvalidoRecusa(string $link, string $mensagem): void
    {
        $this->assembleias->expects(self::never())->method('salvar');

        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $this->expectExceptionMessage($mensagem);
        (new DefinirLinkDaGravacaoDaAssembleiaUseCase($this->assembleias))->executar($this->tenant, 5, $link);
    }

    #[TestDox('Exatamente 500 caracteres é aceito; recusa não apaga o link que já existia')]
    public function testLimiteEPreservaNaRecusa(): void
    {
        $limite = 'https://a.com/' . str_repeat('x', 486);
        $this->assembleia->definirLinkDaGravacao($limite);
        self::assertSame(500, mb_strlen((string) $this->assembleia->getLinkDaGravacao()));

        try {
            $this->assembleia->definirLinkDaGravacao('http://inseguro.com');
            self::fail('Devia recusar http.');
        } catch (OperacaoInvalidaNaAssembleiaException) {
            self::assertSame($limite, $this->assembleia->getLinkDaGravacao());
        }
    }

    #[TestDox('Votação encerrada aceita o link (o vídeo só existe depois do fim)')]
    public function testEncerradaAceita(): void
    {
        $pauta = $this->assembleia->getPautas()->first();
        $pauta->abrir('Mesa', 1, null);
        $pauta->encerrar('Mesa', 'Fim da votação');
        $this->assembleias->expects(self::once())->method('salvar');

        (new DefinirLinkDaGravacaoDaAssembleiaUseCase($this->assembleias))->executar($this->tenant, 5, 'https://meet.google.com/rec/fim');

        self::assertSame('https://meet.google.com/rec/fim', $this->assembleia->getLinkDaGravacao());
    }

    #[TestDox('Outro escritório ou id inexistente: AssembleiaNaoEncontradaException e não salva')]
    public function testPosse(): void
    {
        $this->assembleias->expects(self::never())->method('salvar');
        $caso = new DefinirLinkDaGravacaoDaAssembleiaUseCase($this->assembleias);

        foreach ([[new Tenant(), 5], [$this->tenant, 6]] as [$tenant, $id]) {
            try {
                $caso->executar($tenant, $id, 'https://meet.google.com/x');
                self::fail('Devia dar "não encontrada".');
            } catch (AssembleiaNaoEncontradaException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertNull($this->assembleia->getLinkDaGravacao());
    }
}
