<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Tenant\Entity\SaidaDaEquipe;
use App\Tenant\Enum\MotivoDaSaida;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** O motivo livre da saída (D2 do M8.2): sem espaço sobrando, vazio vira nulo e cabe na coluna de 200. */
#[CoversClass(SaidaDaEquipe::class)]
final class SaidaDaEquipeMotivoTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string}> */
    public static function motivos(): iterable
    {
        yield 'sem motivo' => [null, null];
        yield 'vazio' => ['', null];
        yield 'só espaço' => ['   ', null];
        yield 'com espaço em volta' => ['  Pedido de desligamento  ', 'Pedido de desligamento'];
        yield 'longo demais' => [str_repeat('á', 250), str_repeat('á', 200)];
    }

    #[DataProvider('motivos')]
    #[TestDox('Motivo $_dataName')]
    public function testNormalizaOMotivo(?string $informado, ?string $gravado): void
    {
        $saida = new SaidaDaEquipe(new Tenant(), new User(), MotivoDaSaida::Removido, false, $informado);

        self::assertSame($gravado, $saida->getMotivoTexto());
    }
}
