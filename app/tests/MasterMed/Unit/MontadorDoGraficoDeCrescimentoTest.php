<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Service\MontadorDoGraficoDeCrescimento;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(MontadorDoGraficoDeCrescimento::class)]
final class MontadorDoGraficoDeCrescimentoTest extends TestCase
{
    #[TestDox('geometria do desenho 21: viewBox 1200 x 190, margem 44, guias em 0, metade e máximo; primeiro e último mês nas margens')]
    public function testGeometriaDoDesenho(): void
    {
        $g = (new MontadorDoGraficoDeCrescimento())->montar(['2026-09', '2026-10', '2026-11', '2026-12'], [1, 2, 3, 4], [0, 2, 6, 10]);

        self::assertSame([1200, 190, 44], [$g->largura, $g->altura, $g->margem]);
        self::assertSame([0, 5, 10], array_column($g->guias, 'rotulo'));
        self::assertSame([166.0, 98.0, 30.0], array_column($g->guias, 'y'));
        self::assertSame([44.0, 414.7, 785.3, 1156.0], array_column($g->meses, 'x'));
        self::assertSame([9, 10, 11, 12], array_column($g->meses, 'mes'));
        self::assertSame(['26', '26', '26', '26'], array_column($g->meses, 'ano'));
        self::assertSame('44,152.4 414.7,138.8 785.3,125.2 1156,111.6', $g->linhaDeContas());
        self::assertSame('44,166 414.7,138.8 785.3,84.4 1156,30', $g->linhaDeAtendimentos());
    }

    #[TestDox('um mês só: o ponto fica no meio, sem divisão por zero')]
    public function testUmMesSo(): void
    {
        $g = (new MontadorDoGraficoDeCrescimento())->montar(['2026-12'], [1], [0]);

        self::assertSame([600.0], array_column($g->meses, 'x'));
        self::assertSame([1, 1, 0], [\count($g->pontosDeContas), \count($g->pontosDeAtendimentos), $g->guias[0]['rotulo']]);
    }

    #[TestDox('tudo zero: o máximo vira 1 e as guias não dividem por zero')]
    public function testTudoZero(): void
    {
        $g = (new MontadorDoGraficoDeCrescimento())->montar(['2026-11', '2026-12'], [0, 0], [0, 0]);

        self::assertSame([0, 1, 1], array_column($g->guias, 'rotulo'));
    }
}
