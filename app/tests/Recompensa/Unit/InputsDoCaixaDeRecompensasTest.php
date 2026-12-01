<?php

declare(strict_types=1);

namespace App\Tests\Recompensa\Unit;

use App\Recompensa\DTO\AlterarRepasseDoCaixaInput;
use App\Recompensa\DTO\AportarNoCaixaInput;
use App\Recompensa\Exception\RecompensaRecusada;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(AportarNoCaixaInput::class)]
#[CoversClass(AlterarRepasseDoCaixaInput::class)]
final class InputsDoCaixaDeRecompensasTest extends TestCase
{
    /** @return iterable<string, array{mixed, int}> */
    public static function valoresAceitos(): iterable
    {
        yield 'com milhar e vírgula' => ['1.234,56', 123456];
        yield 'com ponto decimal' => ['1234.56', 123456];
        yield 'só vírgula' => ['10,5', 1050];
        yield 'inteiro em texto' => ['10', 1000];
        yield 'milhar sem decimais' => ['1.500', 150000];
        yield 'número do JSON' => [10.5, 1050];
        yield 'com espaços' => ['  99,99 ', 9999];
    }

    #[DataProvider('valoresAceitos')]
    #[TestDox('aporte lê o valor em reais ("1.234,56" e "1234.56") e devolve centavos')]
    public function testAporteLeOValor(mixed $valor, int $centavos): void
    {
        self::assertSame($centavos, AportarNoCaixaInput::doJson(null, ['valor' => $valor])->valorCentavos);
    }

    /** @return iterable<string, array{mixed}> */
    public static function valoresRecusados(): iterable
    {
        yield 'ausente' => [null];
        yield 'vazio' => ['   '];
        yield 'zero' => ['0,00'];
        yield 'negativo' => ['-5,00'];
        yield 'texto' => ['abc'];
        yield 'três casas' => ['1,234'];
        yield 'lista' => [[10]];
        yield 'acima do teto' => ['10000000,00'];
    }

    #[DataProvider('valoresRecusados')]
    #[TestDox('aporte recusa valor ausente, zero, negativo, texto e acima do teto')]
    public function testAporteRecusaOValor(mixed $valor): void
    {
        $this->expectException(RecompensaRecusada::class);
        AportarNoCaixaInput::doJson(null, ['valor' => $valor]);
    }

    #[TestDox('aporte: a origem é aparada; vazia ou ausente vira nula')]
    public function testAporteOrigem(): void
    {
        self::assertSame('Verba', AportarNoCaixaInput::doJson(null, ['valor' => '1', 'descricao' => '  Verba '])->descricao);
        self::assertNull(AportarNoCaixaInput::doJson(null, ['valor' => '1', 'descricao' => '  '])->descricao);
        self::assertNull(AportarNoCaixaInput::doJson(null, ['valor' => '1'])->descricao);
    }

    /** @return iterable<string, array{mixed, int}> */
    public static function percentuaisAceitos(): iterable
    {
        yield 'zero' => [0, 0];
        yield 'cem' => [100, 100];
        yield 'inteiro' => [20, 20];
        yield 'texto' => [' 35 ', 35];
    }

    #[DataProvider('percentuaisAceitos')]
    #[TestDox('repasse automático aceita inteiros de 0 a 100, em número ou texto')]
    public function testPercentualAceito(mixed $valor, int $esperado): void
    {
        self::assertSame($esperado, AlterarRepasseDoCaixaInput::doJson(null, ['percentual' => $valor])->percentual);
    }

    /** @return iterable<string, array{mixed}> */
    public static function percentuaisRecusados(): iterable
    {
        yield 'ausente' => [null];
        yield 'acima de cem' => [101];
        yield 'muito acima' => [1000];
        yield 'negativo' => [-1];
        yield 'decimal' => ['10,5'];
        yield 'decimal com ponto' => [10.5];
        yield 'texto' => ['vinte'];
        yield 'vazio' => [''];
    }

    #[DataProvider('percentuaisRecusados')]
    #[TestDox('repasse automático recusa ausente, fora de 0..100, decimal e texto')]
    public function testPercentualRecusado(mixed $valor): void
    {
        $this->expectException(RecompensaRecusada::class);
        $this->expectExceptionMessage('Informe um percentual inteiro de 0 a 100.');
        AlterarRepasseDoCaixaInput::doJson(null, ['percentual' => $valor]);
    }
}
