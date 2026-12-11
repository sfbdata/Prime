<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A resposta do Med com Content-Length acima de 4096 (ou que não é número) nem é lida. */
#[CoversClass(EnviadorDeOrdensAoMed::class)]
final class RespostaDeclaradaGrandeTest extends TestCase
{
    #[TestDox('Até 4096 ou sem o cabeçalho: lê; acima, ou fora do formato: não lê')]
    public function testLimite(): void
    {
        self::assertFalse(EnviadorDeOrdensAoMed::declaradaGrande([]));
        self::assertFalse(EnviadorDeOrdensAoMed::declaradaGrande(['content-length' => ['4096']]));
        self::assertFalse(EnviadorDeOrdensAoMed::declaradaGrande(['content-length' => [' 26 ']]));
        self::assertTrue(EnviadorDeOrdensAoMed::declaradaGrande(['content-length' => ['4097']]));
        self::assertTrue(EnviadorDeOrdensAoMed::declaradaGrande(['content-length' => ['99999999999999']]));
        self::assertTrue(EnviadorDeOrdensAoMed::declaradaGrande(['content-length' => ['-1']]));
    }
}
