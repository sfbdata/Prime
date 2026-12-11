<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Service\EsperaDoReenvioDaOrdem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A espera crescente entre as tentativas de envio de uma ordem ao Med (spec master-med 7.2(b)). */
#[CoversClass(EsperaDoReenvioDaOrdem::class)]
final class EsperaDoReenvioDaOrdemTest extends TestCase
{
    #[TestDox('60, 120, 240, 480, 960, 1920 s e depois o teto de 1 h')]
    public function testCrescente(): void
    {
        $esperas = array_map(static fn (int $t): int => EsperaDoReenvioDaOrdem::segundos($t), range(1, 9));

        self::assertSame([60, 120, 240, 480, 960, 1920, 3600, 3600, 3600], $esperas);
        self::assertSame(3600, EsperaDoReenvioDaOrdem::segundos(1000));
        self::assertSame(60, EsperaDoReenvioDaOrdem::segundos(0));
    }

    #[TestDox('Retry-After: vale o maior, com teto de 1 h; zero ou nulo não muda nada')]
    public function testRetryAfter(): void
    {
        self::assertSame(300, EsperaDoReenvioDaOrdem::segundos(1, 300));
        self::assertSame(120, EsperaDoReenvioDaOrdem::segundos(2, 30));
        self::assertSame(3600, EsperaDoReenvioDaOrdem::segundos(1, 86400));
        self::assertSame(60, EsperaDoReenvioDaOrdem::segundos(1, 0));
        self::assertSame(60, EsperaDoReenvioDaOrdem::segundos(1, null));
    }
}
