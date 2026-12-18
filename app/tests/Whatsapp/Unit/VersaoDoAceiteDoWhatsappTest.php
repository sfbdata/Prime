<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Service\VersaoDoAceiteDoWhatsapp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(VersaoDoAceiteDoWhatsapp::class)]
final class VersaoDoAceiteDoWhatsappTest extends TestCase
{
    #[TestDox('a versão vigente leva a base do desenho e o escritório')]
    public function testVigente(): void
    {
        self::assertSame('whatsapp-v1.0-17-12-2026-e7', VersaoDoAceiteDoWhatsapp::vigente(7)->texto());
    }

    #[TestDox('o maior id de escritório ainda cabe nos 40 caracteres da coluna')]
    public function testCabeNaColuna(): void
    {
        self::assertLessThanOrEqual(VersaoDoAceiteDoWhatsapp::TAMANHO_MAXIMO, \strlen(VersaoDoAceiteDoWhatsapp::vigente(2147483647)->texto()));
    }

    #[TestDox('ler devolve a base e o escritório do texto gravado')]
    public function testLeOQueMonta(): void
    {
        $lida = VersaoDoAceiteDoWhatsapp::ler(VersaoDoAceiteDoWhatsapp::vigente(42)->texto());

        self::assertNotNull($lida);
        self::assertSame([VersaoDoAceiteDoWhatsapp::BASE_VIGENTE, 42, true], [$lida->base, $lida->escritorioId, $lida->ehVigente()]);
    }

    #[TestDox('base antiga continua legível, mas não é a vigente')]
    public function testBaseAntiga(): void
    {
        $lida = VersaoDoAceiteDoWhatsapp::ler('whatsapp-v0.9-01-12-2026-e3');

        self::assertNotNull($lida);
        self::assertFalse($lida->ehVigente());
    }

    /** @return iterable<string, array{string}> */
    public static function textosQueNaoSaoVersao(): iterable
    {
        yield 'versão dos Termos de Uso' => ['2026-10-20'];
        yield 'sem escritório' => ['whatsapp-v1.0-17-12-2026'];
        yield 'escritório zero' => ['whatsapp-v1.0-17-12-2026-e0'];
        yield 'escritório com letra' => ['whatsapp-v1.0-17-12-2026-e7a'];
        yield 'quebra de linha no fim' => ["whatsapp-v1.0-17-12-2026-e7\n"];
    }

    #[DataProvider('textosQueNaoSaoVersao')]
    public function testNaoLeOQueNaoEVersao(string $texto): void
    {
        self::assertNull(VersaoDoAceiteDoWhatsapp::ler($texto));
    }

    public function testEscritorioSemIdRecusa(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VersaoDoAceiteDoWhatsapp::vigente(0);
    }
}
