<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit\Facial;

use App\Ponto\Facial\ComparacaoFacial;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A comparação do rosto da batida com o template (M19.1, PR 4): cosseno e o limiar do SFace. */
#[CoversClass(ComparacaoFacial::class)]
#[Group('ponto')]
final class ComparacaoFacialTest extends TestCase
{
    #[TestDox('O limiar padrão é o do SFace no opencv_zoo (0,363)')]
    public function testLimiarPadrao(): void
    {
        self::assertSame(0.363, ComparacaoFacial::LIMIAR_PADRAO);
    }

    #[TestDox('O mesmo vetor confere (similaridade 1); a escala não muda o cosseno')]
    public function testMesmoVetor(): void
    {
        $vetor = self::vetor(static fn (int $i): float => cos($i));

        self::assertEqualsWithDelta(1.0, ComparacaoFacial::similaridade($vetor, array_map(static fn (float $v): float => $v * 3, $vetor)), 1e-9);
        self::assertTrue((new ComparacaoFacial())->confere($vetor, $vetor));
    }

    #[TestDox('Abaixo do limiar não confere; no limiar confere')]
    public function testLimiar(): void
    {
        $a = [1.0, 0.0];
        $noLimiar = [0.363, sqrt(1 - 0.363 ** 2)];
        $abaixo = [0.36, sqrt(1 - 0.36 ** 2)];

        self::assertTrue((new ComparacaoFacial())->confere($a, $noLimiar));
        self::assertFalse((new ComparacaoFacial())->confere($a, $abaixo));
        self::assertFalse((new ComparacaoFacial())->confere($a, [-1.0, 0.0]));
        self::assertTrue((new ComparacaoFacial(0.3))->confere($a, $abaixo), 'o limiar é ajustável');
    }

    /** @return iterable<string, array{array<mixed>, array<mixed>}> */
    public static function naoComparaveis(): iterable
    {
        yield 'vazios' => [[], []];
        yield 'tamanhos diferentes' => [[1.0, 2.0], [1.0, 2.0, 3.0]];
        yield 'norma zero' => [[0.0, 0.0], [1.0, 1.0]];
        yield 'não finito' => [[INF, 1.0], [1.0, 1.0]];
        yield 'NaN' => [[NAN, 1.0], [1.0, 1.0]];
        yield 'texto no meio' => [['1', 1.0], [1.0, 1.0]];
        yield 'não é lista' => [['a' => 1.0, 'b' => 1.0], [1.0, 1.0]];
    }

    /**
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    #[TestDox('Vetores que não dá para comparar nunca conferem')]
    #[DataProvider('naoComparaveis')]
    public function testNaoComparaveis(array $a, array $b): void
    {
        self::assertNull(ComparacaoFacial::similaridade($a, $b));
        self::assertFalse((new ComparacaoFacial(-1.0))->confere($a, $b));   // nem com o limiar mais baixo
    }

    /** @return list<float> */
    private static function vetor(\Closure $f): array
    {
        return array_map($f, range(0, 127));
    }
}
