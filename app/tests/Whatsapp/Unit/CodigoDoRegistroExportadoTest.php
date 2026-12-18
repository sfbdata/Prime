<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Repository\RegistroExportadoDoWhatsappRepository;
use App\Whatsapp\Service\CodigoDoRegistroExportado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** O código `WA-<ano>-<8>` do registro exportado: formato, alfabeto, ano de Brasília e nova tentativa na colisão. */
#[CoversClass(CodigoDoRegistroExportado::class)]
final class CodigoDoRegistroExportadoTest extends TestCase
{
    #[TestDox('Formato WA-<ano>-<8>, só com o alfabeto sem 0, 1, I e O')]
    public function testFormatoEAlfabeto(): void
    {
        $registros = $this->createStub(RegistroExportadoDoWhatsappRepository::class);
        $registros->method('existeCodigo')->willReturn(false);
        $codigos = new CodigoDoRegistroExportado($registros);

        for ($i = 0; $i < 200; ++$i) {
            $codigo = $codigos->novo(new \DateTimeImmutable('2026-06-01 12:00:00 UTC'));
            self::assertMatchesRegularExpression(CodigoDoRegistroExportado::FORMATO, $codigo);
            self::assertStringStartsWith('WA-2026-', $codigo);
            self::assertSame('', str_replace(str_split(CodigoDoRegistroExportado::ALFABETO), '', substr($codigo, 8)));
        }
    }

    #[TestDox('O ano é o da emissão no horário de Brasília (virada do ano em UTC ainda é o ano anterior)')]
    public function testAnoDeBrasilia(): void
    {
        $registros = $this->createStub(RegistroExportadoDoWhatsappRepository::class);
        $registros->method('existeCodigo')->willReturn(false);

        $codigo = (new CodigoDoRegistroExportado($registros))->novo(new \DateTimeImmutable('2027-01-01 02:00:00 UTC'));

        self::assertStringStartsWith('WA-2026-', $codigo);
    }

    #[TestDox('Na colisão sorteia de novo, até achar um livre; cada byte vira um símbolo pelo & 31')]
    public function testRepeteNaColisao(): void
    {
        $registros = $this->createMock(RegistroExportadoDoWhatsappRepository::class);
        $registros->expects(self::exactly(2))->method('existeCodigo')->willReturnOnConsecutiveCalls(true, false);
        $sorteios = [str_repeat("\x00", 8), str_repeat("\x21", 8)];
        $codigos = new CodigoDoRegistroExportado($registros, static function (int $quantos) use (&$sorteios): string {
            self::assertSame(8, $quantos);

            return (string) array_shift($sorteios);
        });

        self::assertSame('WA-2026-BBBBBBBB', $codigos->novo(new \DateTimeImmutable('2026-03-01 12:00:00 UTC')));
    }

    #[TestDox('Sem código livre depois das tentativas: erro, nunca código repetido')]
    public function testDesisteDepoisDasTentativas(): void
    {
        $registros = $this->createStub(RegistroExportadoDoWhatsappRepository::class);
        $registros->method('existeCodigo')->willReturn(true);

        $this->expectException(\RuntimeException::class);
        (new CodigoDoRegistroExportado($registros))->novo(new \DateTimeImmutable());
    }

    #[TestDox('Normalizar: trim e maiúsculas; fora do formato é null')]
    #[DataProvider('digitados')]
    public function testNormalizar(string $digitado, ?string $esperado): void
    {
        self::assertSame($esperado, CodigoDoRegistroExportado::normalizar($digitado));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function digitados(): iterable
    {
        yield 'minúsculas e espaços' => ['  wa-2026-abcdefgh ', 'WA-2026-ABCDEFGH'];
        yield 'letra ambígua O' => ['WA-2026-ABCDEFGO', null];
        yield 'dígito 0' => ['WA-2026-ABCDEFG0', null];
        yield 'curto' => ['WA-2026-ABC', null];
        yield 'vazio' => ['', null];
    }
}
