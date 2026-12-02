<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Profile\Preferencia\NomesDasColunas;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(NomesDasColunas::class)]
final class NomesDasColunasTest extends TestCase
{
    #[TestDox('mapa válido: aceita as 9 colunas do desenho, tira espaços das pontas e descarta nome em branco')]
    public function testMapaValido(): void
    {
        self::assertSame([], NomesDasColunas::exigirMapaValido([]));
        self::assertSame(
            ['reu' => 'Parte contrária', 'sit' => 'Fase'],
            NomesDasColunas::exigirMapaValido(['sit' => ' Fase', 'reu' => 'Parte contrária', 'nup' => '']),
        );
        // 24 caracteres com acento contam como 24, não como bytes.
        $nome = str_repeat('é', 24);
        self::assertSame(['acao' => $nome], NomesDasColunas::exigirMapaValido(['acao' => $nome]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidos(): iterable
    {
        yield 'não é mapa' => ['Parte'];
        yield 'lista' => [['Parte']];
        yield 'coluna desconhecida' => [['mod' => 'Data']];
        yield 'valor não é texto' => [['reu' => 7]];
        yield 'nulo na coluna' => [['reu' => null]];
        yield 'acima de 24' => [['reu' => str_repeat('a', 25)]];
        yield 'quebra de linha' => [['reu' => "Parte\ncontrária"]];
        yield 'tabulação' => [['reu' => "Parte\tcontrária"]];
        yield 'UTF-8 quebrado' => [['reu' => "Parte \xC3"]];
        yield 'separador de linha Unicode' => [['reu' => "Parte\u{2028}contrária"]];
        yield 'inversão de direção' => [['reu' => "\u{202E}Parte"]];
    }

    #[DataProvider('invalidos')]
    #[TestDox('mapa inválido é recusado: $_dataName')]
    public function testMapaInvalido(mixed $mapa): void
    {
        $this->expectException(\InvalidArgumentException::class);

        NomesDasColunas::exigirMapaValido($mapa);
    }

    #[TestDox('leitura tolerante: ignora o que não vale e segue a ordem das colunas')]
    public function testNormalizar(): void
    {
        self::assertSame([], NomesDasColunas::normalizar(null));
        self::assertSame([], NomesDasColunas::normalizar('x'));
        self::assertSame(
            ['nup' => 'Número', 'reu' => 'Parte'],
            NomesDasColunas::normalizar(['reu' => 'Parte', 'nup' => ' Número ', 'mod' => 'X', 'sit' => '', 'acao' => str_repeat('a', 25)]),
        );
    }
}
