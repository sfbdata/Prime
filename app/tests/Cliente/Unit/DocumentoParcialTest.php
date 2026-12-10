<?php

declare(strict_types=1);

namespace App\Tests\Cliente\Unit;

use App\Cliente\Service\DocumentoParcial;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(DocumentoParcial::class)]
final class DocumentoParcialTest extends TestCase
{
    /** @return iterable<string, array{0: ?string, 1: string, 2: string}> */
    public static function documentos(): iterable
    {
        yield 'CPF' => ['52998224725', '529.982.2**-**', 'CPF'];
        yield 'CNPJ numérico' => ['11222333000144', '11.222.333/00**-**', 'CNPJ'];
        yield 'CNPJ com letras' => ['12ABC34501DE35', '12.ABC.345/01**-**', 'CNPJ'];
        yield 'sem documento' => [null, '', ''];
        yield 'tamanho que não é CPF nem CNPJ' => ['123456', '', ''];
    }

    #[DataProvider('documentos')]
    #[TestDox('$_dataName: os 4 últimos caracteres saem escondidos, na máscara do tipo')]
    public function testMascara(?string $documento, string $esperado, string $tipo): void
    {
        self::assertSame($esperado, DocumentoParcial::de($documento));
        self::assertSame($tipo, DocumentoParcial::tipo($documento));
    }

    #[TestDox('os 3 últimos dígitos, que a pessoa confirma, nunca aparecem')]
    public function testOs3UltimosNuncaAparecem(): void
    {
        self::assertStringNotContainsString('725', DocumentoParcial::de('52998224725'));
        self::assertStringNotContainsString('144', DocumentoParcial::de('11222333000144'));
    }
}
