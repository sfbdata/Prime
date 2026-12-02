<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Profile\Preferencia\CoresEContraste;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(CoresEContraste::class)]
final class CoresEContrasteTest extends TestCase
{
    #[TestDox('padrão e leitura tolerante: valor fora da lista vale o padrão')]
    public function testPadraoENormalizar(): void
    {
        self::assertSame(['cor' => 'padrao', 'dalt' => 'nao'], CoresEContraste::padrao());
        self::assertSame(CoresEContraste::padrao(), CoresEContraste::normalizar(null));
        self::assertSame(['cor' => 'forte', 'dalt' => 'nao'], CoresEContraste::normalizar(['cor' => 'forte', 'dalt' => 'x', 'lixo' => 1]));
        self::assertSame(['cor' => 'padrao', 'dalt' => 'aa'], CoresEContraste::normalizar(['cor' => 1, 'dalt' => 'aa']));
    }

    #[TestDox('patch parcial válido passa')]
    public function testPatchValido(): void
    {
        self::assertSame(['cor' => 'viva'], CoresEContraste::exigirPatchValido(['cor' => 'viva']));
        self::assertSame(['dalt' => 'vv', 'cor' => 'padrao'], CoresEContraste::exigirPatchValido(['dalt' => 'vv', 'cor' => 'padrao']));
        self::assertSame([], CoresEContraste::exigirPatchValido([]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidos(): iterable
    {
        yield 'não array' => ['forte'];
        yield 'lista' => [['forte']];
        yield 'chave desconhecida' => [['tam' => 110]];
        yield 'cor fora da lista' => [['cor' => 'neon']];
        yield 'daltonismo booleano' => [['dalt' => true]];
        yield 'daltonismo fora da lista' => [['dalt' => 'tritan']];
    }

    #[DataProvider('invalidos')]
    #[TestDox('patch inválido é recusado')]
    public function testPatchInvalido(mixed $patch): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CoresEContraste::exigirPatchValido($patch);
    }
}
