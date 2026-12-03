<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use App\Shared\Service\DigitoVerificador;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(DigitoVerificador::class)]
final class DigitoVerificadorTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function cpfs(): iterable
    {
        yield 'válido com máscara' => ['529.982.247-25', true];
        yield 'válido só dígitos' => ['52998224725', true];
        yield 'primeiro dígito errado' => ['529.982.247-35', false];
        yield 'segundo dígito errado' => ['529.982.247-26', false];
        yield 'sequência repetida' => ['111.111.111-11', false];
        yield 'curto' => ['5299822472', false];
        yield 'vazio' => ['', false];
    }

    #[DataProvider('cpfs')]
    #[TestDox('CPF $cpf → $valido')]
    public function testCpf(string $cpf, bool $valido): void
    {
        self::assertSame($valido, DigitoVerificador::cpfValido($cpf));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function cnpjs(): iterable
    {
        yield 'válido com máscara' => ['11.222.333/0001-81', true];
        yield 'dígito errado' => ['11.222.333/0001-82', false];
        yield 'repetido' => ['00.000.000/0000-00', false];
        yield 'alfanumérico válido com máscara (exemplo oficial)' => ['12.ABC.345/01DE-35', true];
        yield 'alfanumérico válido sem máscara' => ['12ABC34501DE35', true];
        yield 'alfanumérico em minúsculas' => ['12abc34501de35', true];
        yield 'alfanumérico outro válido' => ['AB12CD34EF5602', true];
        yield 'alfanumérico dígito errado' => ['12.ABC.345/01DE-36', false];
        yield 'alfanumérico com letra no dígito verificador' => ['12.ABC.345/01DE-3X', false];
        yield 'alfanumérico com letra trocada' => ['12.ABD.345/01DE-35', false];
        yield 'curto' => ['1122233300018', false];
        yield 'vazio' => ['', false];
    }

    public function testSoCnpjComLetraContaComoAlfanumerico(): void
    {
        self::assertTrue(DigitoVerificador::ehCnpjAlfanumerico('12.ABC.345/01DE-35'));
        self::assertFalse(DigitoVerificador::ehCnpjAlfanumerico('11.222.333/0001-81'));
        self::assertFalse(DigitoVerificador::ehCnpjAlfanumerico('529.982.247-25'));
    }

    #[TestDox('Sem máscara: o CNPJ com letras fica em maiúsculas; o resto fica só com os dígitos, como sempre')]
    public function testCnpjSemMascara(): void
    {
        self::assertSame('12ABC34501DE35', DigitoVerificador::cnpjSemMascara('12.abc.345/01de-35'));
        self::assertSame('11222333000181', DigitoVerificador::cnpjSemMascara('CNPJ 11.222.333/0001-81'));
        self::assertSame('', DigitoVerificador::cnpjSemMascara(null));
        self::assertSame('', DigitoVerificador::cnpjSemMascara('abc'));
    }

    #[DataProvider('cnpjs')]
    #[TestDox('CNPJ $cnpj → $valido')]
    public function testCnpj(string $cnpj, bool $valido): void
    {
        self::assertSame($valido, DigitoVerificador::cnpjValido($cnpj));
    }
}
