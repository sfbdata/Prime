<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Service\ImagemDaFolha\CodigoDeBarras128;
use App\Tests\Ponto\Support\ConteudoDaFolhaDeExemplo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O Code 128 B do código de validação da folha (M14.1; desenho de 01/12, `c128` L654 a L662): início 104, um símbolo
 * por caractere, verificador módulo 103, parada 106 com a barra final, zona de silêncio de 10 módulos.
 */
#[Group('ponto')]
#[CoversClass(CodigoDeBarras128::class)]
final class CodigoDeBarras128Test extends TestCase
{
    /**
     * O verificador do código de exemplo, calculado à mão. Valores (ASCII menos 32): B 34, J 42, F 38, "-" 13, A 33,
     * B 34, C 35, D 36, "-" 13, E 37, F 38, G 39, H 40, "-" 13, J 42, K 43, 2 18, 3 19. Soma: 104 (início) + 1×34 +
     * 2×42 + 3×38 + 4×13 + 5×33 + 6×34 + 7×35 + 8×36 + 9×13 + 10×37 + 11×38 + 12×39 + 13×40 + 14×13 + 15×42 + 16×43 +
     * 17×18 + 18×19 = 104 + 5227 = 5331; 5331 = 51 × 103 + 78.
     */
    #[TestDox('O verificador do código BJF-ABCD-EFGH-JK23, calculado à mão, é 78')]
    public function testVerificadorConhecido(): void
    {
        $barras = new CodigoDeBarras128(ConteudoDaFolhaDeExemplo::CODIGO);

        self::assertSame(78, $barras->verificador());
        self::assertSame([104, 34, 42, 38, 13, 33, 34, 35, 36, 13, 37, 38, 39, 40, 13, 42, 43, 18, 19, 78, 106], $barras->simbolos());
    }

    #[TestDox('Começa pelo início B (2 1 1 2 1 4) e termina na parada com a barra final (2 3 3 1 1 1 2)')]
    public function testInicioEParada(): void
    {
        $larguras = (new CodigoDeBarras128('Ab 1~'))->larguras();

        self::assertSame([2, 1, 1, 2, 1, 4], array_slice($larguras, 0, 6));
        self::assertSame([2, 3, 3, 1, 1, 1, 2], array_slice($larguras, -7));
        self::assertSame(1, count($larguras) % 2, 'começa e termina em barra');
        self::assertSame(86, (new CodigoDeBarras128('Ab 1~'))->verificador(), '104 + 1×33 + 2×66 + 3×0 + 4×17 + 5×94 = 807 = 7 × 103 + 86');
    }

    /** @return iterable<string, array{string}> */
    public static function textos(): iterable
    {
        yield 'vazio' => [''];
        yield 'um caractere' => ['A'];
        yield 'código da folha' => [ConteudoDaFolhaDeExemplo::CODIGO];
        yield 'os extremos do conjunto B' => [' ~'];
    }

    #[DataProvider('textos')]
    #[TestDox('Total de módulos com a zona de silêncio: 11 × (n + 3) + 2 + 20')]
    public function testTotalDeModulos(string $texto): void
    {
        $barras = new CodigoDeBarras128($texto);

        self::assertSame(11 * (strlen($texto) + 3) + 2 + 2 * CodigoDeBarras128::ZONA_DE_SILENCIO, $barras->totalDeModulos());
        self::assertSame(11 * (strlen($texto) + 3) + 2, array_sum($barras->larguras()));
    }

    #[DataProvider('textos')]
    #[TestDox('As larguras voltam ao texto pela própria tabela, com o verificador conferido')]
    public function testDecodificaDeVolta(string $texto): void
    {
        $larguras = (new CodigoDeBarras128($texto))->larguras();
        $simbolos = [];
        foreach (array_chunk(array_slice($larguras, 0, -7), 6) as $grupo) {
            $simbolos[] = $this->simboloDe(implode('', $grupo));
        }
        $simbolos[] = $this->simboloDe(implode('', array_slice($larguras, -7)));

        self::assertSame(CodigoDeBarras128::INICIO_B, array_shift($simbolos));
        self::assertSame(CodigoDeBarras128::PARADA, array_pop($simbolos));
        $verificador = array_pop($simbolos);
        $soma = CodigoDeBarras128::INICIO_B;
        foreach ($simbolos as $i => $valor) {
            $soma += ($i + 1) * $valor;
        }
        self::assertSame($soma % 103, $verificador);
        self::assertSame($texto, implode('', array_map(static fn (int $valor): string => chr($valor + 32), $simbolos)));
    }

    #[TestDox('A tabela: 107 símbolos distintos, cada um com 11 módulos e a parada com 13')]
    public function testTabela(): void
    {
        self::assertCount(107, CodigoDeBarras128::PADROES);
        self::assertCount(107, array_unique(CodigoDeBarras128::PADROES));
        foreach (CodigoDeBarras128::PADROES as $valor => $padrao) {
            self::assertSame($valor === CodigoDeBarras128::PARADA ? 13 : 11, array_sum(str_split($padrao)), 'símbolo ' . $valor);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function foraDoConjuntoB(): iterable
    {
        yield 'acento' => ['BJF-ÁBCD'];
        yield 'tabulação' => ["BJF\tABCD"];
        yield 'quebra de linha no fim' => ["BJF-ABCD\n"];
        yield 'DEL (127)' => ["BJF\x7F"];
        yield 'nulo' => ["BJF\x00"];
    }

    #[DataProvider('foraDoConjuntoB')]
    #[TestDox('Recusa caractere fora do ASCII 32 a 126')]
    public function testRecusaCaractereForaDoConjuntoB(string $texto): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CodigoDeBarras128($texto);
    }

    private function simboloDe(string $padrao): int
    {
        $valor = array_search($padrao, CodigoDeBarras128::PADROES, true);
        self::assertIsInt($valor, 'padrão desconhecido: ' . $padrao);

        return $valor;
    }
}
