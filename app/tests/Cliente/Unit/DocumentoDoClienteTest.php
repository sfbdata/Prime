<?php

declare(strict_types=1);

namespace App\Tests\Cliente\Unit;

use App\Cliente\Entity\ClientePJ;
use App\Cliente\Service\DocumentoDoCliente;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

final class DocumentoDoClienteTest extends TestCase
{
    #[TestDox('normalizado: CPF e CNPJ só com números ficam só com dígitos; o CNPJ com letras mantém as letras em maiúsculas')]
    public function testNormalizado(): void
    {
        self::assertSame('11144477735', DocumentoDoCliente::normalizado('111.444.777-35'));
        self::assertSame('11222333000181', DocumentoDoCliente::normalizado('11.222.333/0001-81'));
        self::assertSame('12ABC34501DE35', DocumentoDoCliente::normalizado('12.abc.345/01de-35'));
        self::assertSame('', DocumentoDoCliente::normalizado(''));
    }

    #[TestDox('o CNPJ do cliente PJ com letras vai gravado sem máscara e em maiúsculas; o resto fica como veio')]
    public function testSetCnpjDoClientePj(): void
    {
        $pj = new ClientePJ();

        self::assertSame('12ABC34501DE35', $pj->setCnpj('12.abc.345/01de-35')->getCnpj());
        self::assertSame('11222333000181', $pj->setCnpj('11222333000181')->getCnpj());
        self::assertSame('11.222.333/0001-81', $pj->setCnpj('11.222.333/0001-81')->getCnpj(), 'só com números segue como hoje');
        self::assertSame('', $pj->setCnpj('')->getCnpj());
    }
}
