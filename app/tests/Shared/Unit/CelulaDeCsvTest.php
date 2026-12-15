<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use App\Comercial\UseCase\ExportarDestinatariosUseCase;
use App\Shared\Formato\CelulaDeCsv;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(CelulaDeCsv::class)]
final class CelulaDeCsvTest extends TestCase
{
    #[TestDox('a célula que a planilha leria como fórmula leva apóstrofo; separador, aspas e quebra vão entre aspas')]
    public function testCelulaSegura(): void
    {
        self::assertSame("'=SOMA(A1)", CelulaDeCsv::segura('=SOMA(A1)'));
        self::assertSame('"\'=HYPERLINK(""x"")"', CelulaDeCsv::segura('=HYPERLINK("x")'));
        foreach (CelulaDeCsv::PERIGOSOS as $perigoso) {
            self::assertStringStartsWith("'", ltrim(CelulaDeCsv::segura($perigoso . 'x'), '"'), bin2hex($perigoso));
        }
        self::assertSame('"a;b"', CelulaDeCsv::segura('a;b'));
        self::assertSame("\"a\nb\"", CelulaDeCsv::segura("a\nb"));
        self::assertSame('Ana Lima', CelulaDeCsv::segura('Ana Lima'));
        self::assertSame('', CelulaDeCsv::segura(''));
    }

    #[TestDox('o Comercial segue com o mesmo comportamento: o método antigo delega à célula compartilhada')]
    public function testComercialDelega(): void
    {
        foreach (['=1+1', '@x', 'a;b', 'normal', ''] as $valor) {
            self::assertSame(CelulaDeCsv::segura($valor), ExportarDestinatariosUseCase::celula($valor));
        }
        self::assertSame(CelulaDeCsv::PERIGOSOS, ExportarDestinatariosUseCase::PERIGOSOS);
    }
}
