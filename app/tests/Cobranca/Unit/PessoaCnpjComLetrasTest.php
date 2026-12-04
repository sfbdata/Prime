<?php

declare(strict_types=1);

namespace App\Tests\Cobranca\Unit;

use App\Cobranca\Entity\Pessoa;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** `Pessoa::setCnpj`: o CNPJ com letras vai sem máscara e em maiúsculas; todo o resto fica como veio. */
#[CoversClass(Pessoa::class)]
final class PessoaCnpjComLetrasTest extends TestCase
{
    /** @return array<string, array{0: ?string, 1: ?string}> */
    public static function casos(): array
    {
        return [
            'com letras, máscara e minúsculas' => ['12.abc.345/01de-35', '12ABC34501DE35'],
            'com letras, sem máscara' => ['12ABC34501DE35', '12ABC34501DE35'],
            'só números com máscara fica como veio' => ['11.444.777/0001-61', '11.444.777/0001-61'],
            'só números sem máscara fica como veio' => ['11444777000161', '11444777000161'],
            'com letras e dígito errado fica como veio' => ['12.ABC.345/01DE-36', '12.ABC.345/01DE-36'],
            'texto com letras que não é CNPJ fica como veio' => ['CPF 123.456.789-01', 'CPF 123.456.789-01'],
            'null' => [null, null],
        ];
    }

    #[Test]
    #[DataProvider('casos')]
    public function gravaOCnpjNaFormaCerta(?string $entrada, ?string $esperado): void
    {
        self::assertSame($esperado, (new Pessoa())->setCnpj($entrada)->getCnpj());
    }
}
