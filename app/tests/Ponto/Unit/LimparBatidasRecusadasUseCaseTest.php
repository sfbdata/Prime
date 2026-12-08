<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Repository\BatidaRecusadaRepository;
use App\Ponto\UseCase\LimparBatidasRecusadasUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

/**
 * Spec `ponto-recusas-de-gps.md` §10.1: a guarda é de 12 meses; o corte é o agora (em segundos inteiros) menos 12
 * meses, e a linha exatamente no corte fica (G2). A contagem volta e vai para o log (G4).
 */
#[Group('ponto')]
#[CoversClass(LimparBatidasRecusadasUseCase::class)]
final class LimparBatidasRecusadasUseCaseTest extends TestCase
{
    #[TestDox('G1/G4: apaga pelo corte de 12 meses, devolve a contagem e a registra no log')]
    public function testApagaPeloCorteEDevolveAContagem(): void
    {
        $recusas = $this->createMock(BatidaRecusadaRepository::class);
        $recusas->expects(self::once())->method('apagarAnterioresA')
            ->with(self::callback(static fn (\DateTimeImmutable $corte): bool => $corte->format('Y-m-d H:i:s.u') === '2025-12-07 01:30:00.000000'))
            ->willReturn(7);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            self::stringContains('12 meses'),
            self::callback(static fn (array $contexto): bool => $contexto['apagadas'] === 7 && $contexto['corte'] === '2025-12-07 01:30:00'),
        );

        $apagadas = (new LimparBatidasRecusadasUseCase($recusas, new MockClock('2026-12-07 01:30:00.654321'), $logger))->executar();

        self::assertSame(7, $apagadas);
        self::assertSame(12, BatidaRecusada::GUARDA_EM_MESES);
    }

    /** @return iterable<string, array{string, string}> agora => corte */
    public static function cortes(): iterable
    {
        yield 'sem fração de segundo' => ['2026-12-07 08:00:00', '2025-12-07 08:00:00'];
        yield 'a fração de segundo sai (G2: a linha de 12 meses exatos fica)' => ['2026-12-07 08:00:00.999999', '2025-12-07 08:00:00'];
        yield 'virada do ano' => ['2027-01-01 00:00:05', '2026-01-01 00:00:05'];
        yield 'fim de mês' => ['2026-12-31 01:30:00', '2025-12-31 01:30:00'];
        // 29/02 menos 12 meses não existe no ano anterior: o PHP leva para 01/03. Nada sai antes de completar 12 meses.
        yield '29 de fevereiro' => ['2028-02-29 01:30:00', '2027-03-01 01:30:00'];
    }

    #[DataProvider('cortes')]
    #[TestDox('G2: o corte de $agora é $corte')]
    public function testCorte(string $agora, string $corte): void
    {
        self::assertSame($corte . '.000000', LimparBatidasRecusadasUseCase::corte(new \DateTimeImmutable($agora))->format('Y-m-d H:i:s.u'));
    }
}
