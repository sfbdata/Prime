<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Service\HorarioDoBloco;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(HorarioDoBloco::class)]
final class HorarioDoBlocoTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function aceitos(): iterable
    {
        yield 'bloco completo' => [['entrada' => '08:00', 'repouso' => '12:00', 'retorno' => '13:00', 'saida' => '17:48']];
        yield 'repouso e retorno vazios' => [['entrada' => '00:00', 'repouso' => '', 'retorno' => '', 'saida' => '23:59']];
        yield 'repouso e retorno nulos' => [['entrada' => '08:00', 'repouso' => null, 'retorno' => null, 'saida' => '12:00']];
        yield 'campos ausentes (valem os padrões)' => [['diasSemana' => [1]]];
        yield 'hora com um dígito' => [['entrada' => '8:00', 'saida' => '17:00']];
    }

    /** @param array<string, mixed> $bloco */
    #[DataProvider('aceitos')]
    #[TestDox('Aceita hora e minuto, vazio, nulo e ausente')]
    public function testAceita(array $bloco): void
    {
        self::assertTrue(HorarioDoBloco::formatoValido($bloco));
    }

    /** @return iterable<string, array{mixed}> */
    public static function recusados(): iterable
    {
        yield 'texto' => ['ab:cd'];
        yield 'hora que não existe' => ['25:00'];
        yield 'minuto que não existe' => ['08:60'];
        yield 'só a hora' => ['08'];
        yield 'quebra de linha no fim' => ["8:00\n"];
        yield 'lista' => [['08:00']];
    }

    #[DataProvider('recusados')]
    #[TestDox('Recusa o que não é hora e minuto, em qualquer um dos quatro campos')]
    public function testRecusa(mixed $horario): void
    {
        foreach (['entrada', 'repouso', 'retorno', 'saida'] as $campo) {
            self::assertFalse(HorarioDoBloco::formatoValido([$campo => $horario]), $campo);
        }
    }
}
