<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Profile\Preferencia\EstadoDoGuia;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(EstadoDoGuia::class)]
final class EstadoDoGuiaTest extends TestCase
{
    #[TestDox('padrão e leitura tolerante')]
    public function testPadraoENormalizar(): void
    {
        self::assertSame(['nao' => false, 'fim' => false, 'fonte' => 0], EstadoDoGuia::padrao());
        self::assertSame(EstadoDoGuia::padrao(), EstadoDoGuia::normalizar(null));
        self::assertSame(['nao' => true, 'fim' => false, 'fonte' => 2], EstadoDoGuia::normalizar(['nao' => true, 'fim' => 'x', 'fonte' => 2, 'lixo' => 1]));
        self::assertSame(0, EstadoDoGuia::normalizar(['fonte' => 9])['fonte']);
    }

    #[TestDox('patch parcial válido passa')]
    public function testPatchValido(): void
    {
        self::assertSame(['fim' => true], EstadoDoGuia::exigirPatchValido(['fim' => true]));
        self::assertSame(['fonte' => 1, 'nao' => false], EstadoDoGuia::exigirPatchValido(['fonte' => 1, 'nao' => false]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidos(): iterable
    {
        yield 'não array' => ['x'];
        yield 'lista' => [[true]];
        yield 'chave desconhecida' => [['outro' => true]];
        yield 'nao não booleano' => [['nao' => 1]];
        yield 'fonte fora da faixa' => [['fonte' => 3]];
        yield 'fonte texto' => [['fonte' => '1']];
    }

    #[DataProvider('invalidos')]
    #[TestDox('patch inválido é recusado')]
    public function testPatchInvalido(mixed $patch): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EstadoDoGuia::exigirPatchValido($patch);
    }
}
