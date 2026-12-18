<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Service\LoteDePautas;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\Service\TransacaoDoVoto;
use App\Voto\UseCase\AbrirPautaUseCase;
use App\Voto\UseCase\ApagarAssembleiaUseCase;
use App\Voto\UseCase\ArquivarAssembleiaUseCase;
use App\Voto\UseCase\EncerrarPautaPorPrazoVencidoUseCase;
use App\Voto\UseCase\EncerrarPautasUseCase;
use App\Voto\UseCase\EncerrarPautaUseCase;
use App\Voto\UseCase\LiberarPautasUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Quem trava várias pautas trava em id crescente, a mesma ordem da inclusão de participante. Na ordem da tela, que muda
 * quando a mesa move uma pauta, os dois fluxos se bloqueariam (40P01).
 */
#[CoversClass(EncerrarPautaPorPrazoVencidoUseCase::class)]
#[CoversClass(ApagarAssembleiaUseCase::class)]
#[CoversClass(ArquivarAssembleiaUseCase::class)]
#[CoversClass(LoteDePautas::class)]
#[CoversClass(LiberarPautasUseCase::class)]
#[CoversClass(EncerrarPautasUseCase::class)]
#[Group('voto')]
final class OrdemDaTravaDasPautasTest extends TestCase
{
    use ComFotosDasCandidaturas;

    private Assembleia $assembleia;

    /** @var list<int> ids travados, na ordem */
    private array $travadas = [];

    protected function setUp(): void
    {
        $this->assembleia = new Assembleia(new Tenant(), 'Assembleia', PesoDoVoto::Unidade, 'Gestora');
        // Na tela: 32, 30, 31. A mesa moveu as pautas depois de criadas.
        foreach ([32, 30, 31] as $i => $id) {
            $pauta = new PautaDaAssembleia($this->assembleia, $i + 1, 'Pauta ' . $id);
            (new \ReflectionProperty(PautaDaAssembleia::class, 'id'))->setValue($pauta, $id);
            new OpcaoDaPauta($pauta, 1, 'Sim', false);
            new OpcaoDaPauta($pauta, 2, 'Não', false);
        }
        new UnidadeDaAssembleia($this->assembleia, '101', str_repeat('a', 32), str_repeat('b', 64));
        $this->assembleia->publicar(new \DateTimeImmutable('-3 hours'));
    }

    #[TestDox('O encerramento por prazo trava as vencidas em id crescente e encerra todas')]
    public function testEncerramentoPorPrazo(): void
    {
        foreach ($this->assembleia->getPautas() as $pauta) {
            $pauta->abrir('Mesa', 1, new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable('-2 hours'));
        }

        $encerradas = (new EncerrarPautaPorPrazoVencidoUseCase($this->pautas(), $this->transacao()))->executar($this->assembleia);

        self::assertSame(3, $encerradas);
        self::assertSame([30, 31, 32], $this->travadas);
        foreach ($this->assembleia->getPautas() as $pauta) {
            self::assertSame(EstadoDaPauta::Encerrada, $pauta->getEstado());
        }
    }

    #[TestDox('O arquivamento trava as pautas em id crescente, e a ordem da tela continua a mesma')]
    public function testArquivamento(): void
    {
        $assembleias = $this->createStub(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->willReturn($this->assembleia);

        (new ArquivarAssembleiaUseCase($assembleias, $this->pautas(), $this->transacao()))->executar(new Tenant(), 9, 'Duplicada', 'Gestora');

        self::assertSame([30, 31, 32], $this->travadas);
        self::assertTrue($this->assembleia->arquivada());
        self::assertSame([32, 30, 31], array_map(static fn (PautaDaAssembleia $p): ?int => $p->getId(), $this->assembleia->getPautas()->getValues()));
    }

    #[TestDox('Apagar a assembleia trava as pautas em id crescente antes de remover')]
    public function testApagar(): void
    {
        $assembleias = $this->createMock(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->willReturn($this->assembleia);
        $assembleias->expects(self::once())->method('remover')->willReturnCallback(function (): void {
            self::assertSame([30, 31, 32], $this->travadas);
        });

        (new ApagarAssembleiaUseCase(
            $assembleias,
            $this->pautas(),
            new SerializacaoDaConfiguracao(new LockFactory(new InMemoryStore())),
            $this->transacao(),
            $this->fotosDasCandidaturas(),
        ))->executar(new Tenant(), 9, 'APAGAR');
    }

    #[TestDox('Liberar e encerrar em lote pela mesa tratam as pautas em id crescente, e a recusada não segura as outras')]
    public function testMesaEmLote(): void
    {
        $assembleias = $this->createStub(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->willReturn($this->assembleia);
        $lote = new LoteDePautas($assembleias, new NullLogger());
        $agora = new \DateTimeImmutable('2026-12-17 10:00:00');
        $liberar = new LiberarPautasUseCase(new AbrirPautaUseCase($assembleias, $this->pautas(), $this->transacao()), $lote);

        $liberadas = $liberar->executar(new Tenant(), 9, [32, 31, 30, 31], 1, null, 'Gestora', $agora);

        self::assertSame([3, []], [$liberadas->feitas, $liberadas->falhas]);
        self::assertSame([30, 31, 32], $this->travadas);

        $this->travadas = [];
        $this->assembleia->getPautas()->findFirst(static fn (int $i, PautaDaAssembleia $p): bool => 31 === $p->getId())?->encerrar('Outra pessoa', '', $agora);
        $encerrar = new EncerrarPautasUseCase(new EncerrarPautaUseCase($assembleias, $this->pautas(), $this->transacao()), $lote);

        $encerradas = $encerrar->executar(new Tenant(), 9, [32, 30, 31], 'Gestora', '', $agora->modify('+1 hour'));

        self::assertSame(2, $encerradas->feitas);
        self::assertSame('"Pauta 31" (Só a pauta aberta pode ser encerrada.)', $encerradas->falhasEmTexto());
        self::assertSame([30, 31, 32], $this->travadas);
    }

    #[TestDox('No lote, a pauta que sumiu e a que deu erro ao gravar viram falha dela: as outras seguem e o erro vai para o log')]
    public function testErroNoMeioDoLoteNaoPerdeOResumo(): void
    {
        $assembleias = $this->createStub(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->willReturn($this->assembleia);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $feitas = [];

        $resultado = (new LoteDePautas($assembleias, $logger))->executar(new Tenant(), 9, [30, 31, 32], static function (int $id) use (&$feitas): void {
            match ($id) {
                30 => throw new AssembleiaNaoEncontradaException(),
                31 => throw new \RuntimeException('conexão perdida'),
                default => $feitas[] = $id,
            };
        });

        self::assertSame([32], $feitas);
        self::assertSame(1, $resultado->feitas);
        self::assertSame('"Pauta 30" (Esta pauta não existe mais.); "Pauta 31" (Erro ao gravar. Tente de novo.)', $resultado->falhasEmTexto());
    }

    private function pautas(): PautaDaAssembleiaRepository
    {
        $pautas = $this->createStub(PautaDaAssembleiaRepository::class);
        $pautas->method('buscarTravadaDaAssembleia')->willReturnCallback(function (int $id): ?PautaDaAssembleia {
            $this->travadas[] = $id;

            return $this->assembleia->getPautas()->findFirst(static fn (int $i, PautaDaAssembleia $p): bool => $p->getId() === $id);
        });

        return $pautas;
    }

    private function transacao(): TransacaoDoVoto
    {
        $transacao = $this->createStub(TransacaoDoVoto::class);
        $transacao->method('executar')->willReturnCallback(static fn (callable $trabalho): mixed => $trabalho());

        return $transacao;
    }
}
