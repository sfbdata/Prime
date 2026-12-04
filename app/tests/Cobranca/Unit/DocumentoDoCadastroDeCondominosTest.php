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

    #[TestDox('CNPJ com letras válido entra, sem máscara e em maiúsculas')]
    public function testCnpjComLetrasValidoEntra(): void
    {
        self::assertSame([null, '12ABC34501DE35', null], $this->documento('12.ABC.345/01DE-35'));
        self::assertSame([null, '12ABC34501DE35', null], $this->documento('  12abc34501de35 '));
        self::assertSame([null, 'AB12CD34EF5602', null], $this->documento('AB.12C.D34/EF56-02'));
    }

    #[TestDox('CNPJ com letras e dígito errado: sem documento, com o mesmo motivo de sempre para dígito errado')]
    public function testCnpjComLetrasInvalidoNaoEntra(): void
    {
        [$cpf, $cnpj, $motivo] = $this->documento('12.ABC.345/01DE-36');
        self::assertNull($cpf);
        self::assertNull($cnpj);
        self::assertStringContainsString('CNPJ', (string) $motivo);
    }

    #[TestDox('Texto com letras que não é CNPJ com letras segue o tratamento de sempre (só dígitos)')]
    public function testTextoComLetrasSegueOTratamentoAtual(): void
    {
        // Os dígitos são um CPF válido: vira CPF, como antes.
        self::assertSame(['52998224725', null, null], $this->documento('CPF 529.982.247-25'));
        self::assertSame(['52998224725', null, null], $this->documento('CPF: 52998224725'));
        // Lixo com poucos dígitos: motivo de tamanho, como antes.
        [$cpf, $cnpj, $motivo] = $this->documento('abc 123');
        self::assertNull($cpf);
        self::assertNull($cnpj);
        self::assertStringContainsString('3 dígitos', (string) $motivo);
    }
}
