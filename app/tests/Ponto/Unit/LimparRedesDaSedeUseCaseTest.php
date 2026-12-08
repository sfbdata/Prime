<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Ponto\UseCase\LimparRedesDaSedeUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

/** Spec `ponto-sem-gps-rede-do-escritorio.md` §3.4: a guarda de 14 dias das redes vistas nas sedes. */
#[Group('ponto')]
#[CoversClass(LimparRedesDaSedeUseCase::class)]
final class LimparRedesDaSedeUseCaseTest extends TestCase
{
    #[TestDox('L1/L2: apaga o que é de dia anterior a hoje menos 14 dias, devolve a contagem e a registra no log')]
    public function testApagaPeloCorte(): void
    {
        $redes = $this->createMock(RedeDaSedeRepository::class);
        $redes->expects(self::once())->method('apagarAnterioresA')
            ->with(self::callback(static fn (\DateTimeImmutable $dia): bool => $dia->format('Y-m-d H:i:s.u') === '2026-11-24 00:00:00.000000'))
            ->willReturn(3);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('redes das sedes'), ['corte' => '2026-11-24', 'apagadas' => 3]);

        self::assertSame(3, (new LimparRedesDaSedeUseCase($redes, new MockClock('2026-12-08 01:40:00.250000'), $logger))->executar());
        self::assertSame(14, RedeDaSede::GUARDA_EM_DIAS);
    }

    /** @return iterable<string, array{string, string}> agora => dia do corte */
    public static function cortes(): iterable
    {
        yield 'de madrugada' => ['2026-12-08 01:40:00', '2026-11-24'];
        yield 'no fim do dia' => ['2026-12-08 23:59:59.999999', '2026-11-24'];
        yield 'virada do mês' => ['2026-12-10 00:00:00', '2026-11-26'];
        yield 'virada do ano' => ['2027-01-05 12:00:00', '2026-12-22'];
    }

    #[DataProvider('cortes')]
    #[TestDox('O corte de $agora é o dia $corte, à meia-noite')]
    public function testCorte(string $agora, string $corte): void
    {
        self::assertSame($corte . ' 00:00:00.000000', LimparRedesDaSedeUseCase::corte(new \DateTimeImmutable($agora))->format('Y-m-d H:i:s.u'));
    }
}
