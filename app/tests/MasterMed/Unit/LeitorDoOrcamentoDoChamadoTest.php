<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Exception\MudancaDoChamadoRecusada;
use App\MasterMed\Service\LeitorDoOrcamentoDoChamado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** P8a: as horas e o valor da hora digitados na janela do orçamento viram minutos e centavos, ou recusa. */
#[CoversClass(LeitorDoOrcamentoDoChamado::class)]
final class LeitorDoOrcamentoDoChamadoTest extends TestCase
{
    /** @return iterable<string, array{string, string, int, int}> */
    public static function validos(): iterable
    {
        yield 'sugestão da janela' => ['4', '180,00', 240, 18000];
        yield 'vírgula nas horas' => ['4,5', '180,5', 270, 18050];
        yield 'ponto nas horas' => ['1.5', '99.99', 90, 9999];
        yield 'com R$ e espaços' => [' 2 ', 'R$ 1.250,00', 120, 125000];
        yield 'milhar com vírgula e decimal com ponto' => ['2', '1,250.50', 120, 125050];
        yield 'mínimo de um minuto' => ['0,01', '0,01', 1, 1];
        yield 'teto' => ['1000', '100.000,00', 60000, 10_000_000];
    }

    #[DataProvider('validos')]
    #[TestDox('lê horas e valor da hora válidos')]
    public function testValidos(string $horas, string $valor, int $minutos, int $centavos): void
    {
        self::assertSame(['minutos' => $minutos, 'valorDaHoraCentavos' => $centavos], (new LeitorDoOrcamentoDoChamado())->ler($horas, $valor));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidos(): iterable
    {
        yield 'horas vazias' => ['', '180', MudancaDoChamadoRecusada::HORAS_INVALIDAS];
        yield 'horas zero' => ['0', '180', MudancaDoChamadoRecusada::HORAS_INVALIDAS];
        yield 'horas negativas' => ['-1', '180', MudancaDoChamadoRecusada::HORAS_INVALIDAS];
        yield 'horas texto' => ['abc', '180', MudancaDoChamadoRecusada::HORAS_INVALIDAS];
        yield 'horas acima do teto' => ['1000,01', '180', MudancaDoChamadoRecusada::HORAS_INVALIDAS];
        yield 'horas com três casas' => ['1,234', '180', MudancaDoChamadoRecusada::HORAS_INVALIDAS];
        yield 'valor vazio' => ['4', '', MudancaDoChamadoRecusada::VALOR_INVALIDO];
        yield 'valor zero' => ['4', '0,00', MudancaDoChamadoRecusada::VALOR_INVALIDO];
        yield 'valor acima do teto' => ['4', '100.000,01', MudancaDoChamadoRecusada::VALOR_INVALIDO];
        yield 'milhar sem decimal não vira R$ 1,00' => ['4', '1.000', MudancaDoChamadoRecusada::VALOR_INVALIDO];
        yield 'valor texto' => ['4', 'caro', MudancaDoChamadoRecusada::VALOR_INVALIDO];
    }

    #[DataProvider('invalidos')]
    #[TestDox('recusa horas ou valor inválidos com o código certo')]
    public function testInvalidos(string $horas, string $valor, string $codigo): void
    {
        try {
            (new LeitorDoOrcamentoDoChamado())->ler($horas, $valor);
        } catch (MudancaDoChamadoRecusada $e) {
            self::assertSame($codigo, $e->codigo);

            return;
        }
        self::fail('esperava recusa');
    }
}
