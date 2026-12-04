<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Unit;

use App\Entity\Tenant\Tenant;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

final class CnpjDoEscritorioTest extends TestCase
{
    #[TestDox('o CNPJ com letras vai gravado em maiúsculas e sem máscara; o só com números segue como veio')]
    public function testGravaSemMascara(): void
    {
        $tenant = new Tenant();

        self::assertSame('12ABC34501DE35', $tenant->setCnpj('12.abc.345/01de-35')->getCnpj());
        self::assertSame('11222333000181', $tenant->setCnpj('11222333000181')->getCnpj());
        self::assertSame('11.222.333/0001-81', $tenant->setCnpj('11.222.333/0001-81')->getCnpj(), 'só com números segue como veio');
        self::assertNull($tenant->setCnpj(null)->getCnpj());
    }
}
