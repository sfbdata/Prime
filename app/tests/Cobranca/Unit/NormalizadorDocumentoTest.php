<?php

declare(strict_types=1);

namespace App\Tests\Cobranca\Unit;

use App\Cobranca\Service\NormalizadorDocumento;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(NormalizadorDocumento::class)]
final class NormalizadorDocumentoTest extends TestCase
{
    /**
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public static function documentos(): array
    {
        return [
            'cpf formatado' => ['529.982.247-25', '52998224725'],
            'cpf já em dígitos' => ['52998224725', '52998224725'],
            'cnpj formatado' => ['11.444.777/0001-61', '11444777000161'],
            'com espaços ao redor' => ['  123.456.789-01  ', '12345678901'],
            'null permanece null' => [null, null],
            'string vazia vira null' => ['', null],
            'só pontuação vira null' => ['.-/ ', null],
            'letras são descartadas' => ['CPF: 12a34', '1234'],
        ];
    }

    #[Test]
    #[DataProvider('documentos')]
    public function reduzDocumentoApenasAosDigitos(?string $entrada, ?string $esperado): void
    {
        self::assertSame($esperado, NormalizadorDocumento::apenasDigitos($entrada));
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    public static function cnpjs(): array
    {
        return [
            'só números com máscara: igual a hoje' => ['11.444.777/0001-61', '11444777000161'],
            'só números sem máscara' => ['11444777000161', '11444777000161'],
            'com letras, com máscara e minúsculas' => ['12.abc.345/01de-35', '12ABC34501DE35'],
            'com letras, sem máscara' => ['12ABC34501DE35', '12ABC34501DE35'],
            'letras diferentes, mesmos números: valores diferentes' => ['12XYZ34501DE35', '12XYZ34501DE35'],
            'texto com letras que não é CNPJ segue por dígitos' => ['CPF: 12a34', '1234'],
            'null permanece null' => [null, null],
            'só pontuação vira null' => ['.-/ ', null],
        ];
    }

    #[Test]
    #[DataProvider('cnpjs')]
    public function cnpjParaComparacaoMantemLetrasSoNoFormatoNovo(?string $entrada, ?string $esperado): void
    {
        self::assertSame($esperado, NormalizadorDocumento::cnpjParaComparacao($entrada));
    }

    #[Test]
    public function cnpjSemMascaraSqlEspelhaORegraDoPhpEUsaOTenantDaConsultaSemParametroNovo(): void
    {
        $sql = NormalizadorDocumento::cnpjSemMascaraSql('p.cnpj');

        self::assertStringContainsString("'[^0-9A-Za-z]'", $sql);
        self::assertStringContainsString("'^[0-9A-Z]{12}[0-9]{2}$'", $sql);
        self::assertStringContainsString("regexp_replace(coalesce(p.cnpj, ''), '\\D', '', 'g')", $sql, 'o ramo só-números é o SQL de sempre');
        self::assertStringNotContainsString(':', $sql, 'sem parâmetro: não interfere nos binds da consulta');
    }
}
