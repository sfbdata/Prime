<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit\Facial;

use App\Ponto\Facial\AjustesDaFacial;
use App\Shared\Contract\ConfiguracaoDaPlataforma;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(AjustesDaFacial::class)]
#[Group('ponto')]
final class AjustesDaFacialTest extends TestCase
{
    /** @return iterable<string, array{string, string, float, int}> */
    public static function valores(): iterable
    {
        yield 'os do Master' => ['0.420', '9', 0.42, 9];
        yield 'as pontas de baixo' => ['0.300', '8', 0.3, 8];
        yield 'as pontas de cima' => ['0.700', '12', 0.7, 12];
        yield 'vazios: os padrões' => ['', '', 0.363, 12];
        yield 'abaixo da faixa: os padrões' => ['0.1', '6', 0.363, 12];
        yield 'acima da faixa: os padrões' => ['1.0', '13', 0.363, 12];
        yield 'ilegíveis: os padrões' => ['abc', '-9', 0.363, 12];
    }

    #[DataProvider('valores')]
    #[TestDox('Limiar e quadros: $_dataName')]
    public function testValores(string $limiar, string $quadros, float $limiarEsperado, int $quadrosEsperados): void
    {
        $configuracao = $this->createStub(ConfiguracaoDaPlataforma::class);
        $configuracao->method('valor')->willReturnMap([[AjustesDaFacial::CAMPO_LIMIAR, $limiar], [AjustesDaFacial::CAMPO_QUADROS, $quadros]]);

        $ajustes = new AjustesDaFacial($configuracao);

        self::assertSame([$limiarEsperado, $quadrosEsperados], [$ajustes->limiar(), $ajustes->quadros()]);
    }
}
