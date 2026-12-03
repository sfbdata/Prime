<?php

declare(strict_types=1);

namespace App\Tests\Cobranca\Unit;

use App\Cobranca\Service\Importacao\CadastroCondominosAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A coluna CPF/CNPJ da planilha: dígito errado não derruba o lote, a pessoa entra sem documento e a linha é reportada. */
#[CoversClass(CadastroCondominosAdapter::class)]
final class DocumentoDoCadastroDeCondominosTest extends TestCase
{
    /** @return array{0: ?string, 1: ?string, 2: ?string} */
    private function documento(string $valor): array
    {
        $metodo = new \ReflectionMethod(CadastroCondominosAdapter::class, 'documento');

        return $metodo->invoke(new CadastroCondominosAdapter(), $valor);
    }

    #[TestDox('CPF e CNPJ válidos entram; vazio é opcional')]
    public function testValidosEntram(): void
    {
        self::assertSame(['52998224725', null, null], $this->documento('529.982.247-25'));
        self::assertSame([null, '11222333000181', null], $this->documento('11.222.333/0001-81'));
        self::assertSame([null, null, null], $this->documento(''));
    }

    #[TestDox('CPF e CNPJ com dígito errado: sem documento e com motivo, em vez de gravar o número errado')]
    public function testDigitoErradoViraMotivo(): void
    {
        [$cpf, $cnpj, $motivo] = $this->documento('529.982.247-35');
        self::assertNull($cpf);
        self::assertNull($cnpj);
        self::assertStringContainsString('CPF inválido', (string) $motivo);

        [$cpf, $cnpj, $motivo] = $this->documento('11.222.333/0001-82');
        self::assertNull($cpf);
        self::assertNull($cnpj);
        self::assertStringContainsString('CNPJ inválido', (string) $motivo);
    }
}
