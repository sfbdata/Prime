<?php

declare(strict_types=1);

namespace App\Tests\Cliente\Unit;

use App\Cliente\Entity\Cliente;
use App\Cliente\Entity\ClientePF;
use App\Cliente\Entity\ClientePJ;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M1 (10/12): `cliente.documento` guarda o CPF ou o CNPJ sem máscara, a chave do cliente único no escritório.
 * Ele acompanha o setCpf/setCnpj, para nunca divergir do campo que a tela mostra.
 */
#[CoversClass(Cliente::class)]
final class DocumentoNormalizadoDoClienteTest extends TestCase
{
    /** @return iterable<string, array{0: ?string, 1: ?string}> */
    public static function cpfs(): iterable
    {
        yield 'com máscara' => ['529.982.247-25', '52998224725'];
        yield 'sem máscara' => ['52998224725', '52998224725'];
        yield 'com letra (dado sujo): só os dígitos, como o backfill' => ['12ABC34501DE35', '123450135'];
        yield 'vazio' => ['', null];
        yield 'só pontuação' => ['..-', null];
        yield 'nulo' => [null, null];
    }

    #[DataProvider('cpfs')]
    #[TestDox('documentoDoCpf($_dataName) fica só com os dígitos; vazio vira nulo')]
    public function testDocumentoDoCpf(?string $entrada, ?string $esperado): void
    {
        self::assertSame($esperado, Cliente::documentoDoCpf($entrada));
    }

    /** @return iterable<string, array{0: ?string, 1: ?string}> */
    public static function cnpjs(): iterable
    {
        yield 'numérico com máscara' => ['11.222.333/0001-44', '11222333000144'];
        yield 'com letras, minúsculas e máscara' => ['12.abc.345/01de-35', '12ABC34501DE35'];
        yield 'vazio' => ['', null];
        yield 'só pontuação' => ['../-', null];
        yield 'nulo' => [null, null];
    }

    #[DataProvider('cnpjs')]
    #[TestDox('documentoDoCnpj($_dataName) tira a máscara e põe as letras em maiúsculas; vazio vira nulo')]
    public function testDocumentoDoCnpj(?string $entrada, ?string $esperado): void
    {
        self::assertSame($esperado, Cliente::documentoDoCnpj($entrada));
    }

    #[TestDox('setCpf grava o documento sem máscara e o acompanha quando o CPF muda ou é apagado')]
    public function testSetCpfAcompanhaODocumento(): void
    {
        $cliente = new ClientePF();
        self::assertNull($cliente->getDocumento());

        $cliente->setCpf('529.982.247-25');
        self::assertSame('529.982.247-25', $cliente->getCpf(), 'o CPF da tela continua como foi digitado');
        self::assertSame('52998224725', $cliente->getDocumento());

        $cliente->setCpf('111.444.777-35');
        self::assertSame('11144477735', $cliente->getDocumento());

        $cliente->setCpf('');
        self::assertNull($cliente->getDocumento());
    }

    #[TestDox('setCnpj grava o documento sem máscara, com as letras do CNPJ novo em maiúsculas')]
    public function testSetCnpjAcompanhaODocumento(): void
    {
        $cliente = new ClientePJ();

        $cliente->setCnpj('12.abc.345/01de-35');
        self::assertSame('12ABC34501DE35', $cliente->getDocumento());

        $cliente->setCnpj('');
        self::assertNull($cliente->getDocumento());
    }
}
