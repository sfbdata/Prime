<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Service\CofreDasOrdensDoMed;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A cifra dos `dados` da ordem (sodium secretbox, chave do kernel.secret com rótulo próprio). */
#[CoversClass(CofreDasOrdensDoMed::class)]
final class CofreDasOrdensDoMedTest extends TestCase
{
    #[TestDox('Ida e volta: o cifrado não contém o texto e abre de volta igual')]
    public function testIdaEVolta(): void
    {
        $cofre = new CofreDasOrdensDoMed('segredo-do-kernel-de-teste');
        $texto = '{"titulo":"Manutenção","texto":"Hoje à noite"}';

        $cifrado = $cofre->cifrar($texto);

        self::assertStringNotContainsString('Manuten', $cifrado);
        self::assertNotSame($cifrado, $cofre->cifrar($texto), 'nonce novo a cada cifra');
        self::assertSame($texto, $cofre->decifrar($cifrado));
    }

    #[TestDox('Cifrado adulterado, curto, fora do base64 ou com outro segredo: nulo')]
    public function testAdulterado(): void
    {
        $cofre = new CofreDasOrdensDoMed('segredo-do-kernel-de-teste');
        $bruto = (string) base64_decode($cofre->cifrar('{"motivo":"x"}'), true);
        $bruto[\strlen($bruto) - 1] = \chr(\ord($bruto[\strlen($bruto) - 1]) ^ 1);

        self::assertNull($cofre->decifrar(base64_encode($bruto)));
        self::assertNull($cofre->decifrar(base64_encode('curto')));
        self::assertNull($cofre->decifrar('isto não é base64!'));
        self::assertNull((new CofreDasOrdensDoMed('outro-segredo'))->decifrar($cofre->cifrar('{}')));
    }
}
