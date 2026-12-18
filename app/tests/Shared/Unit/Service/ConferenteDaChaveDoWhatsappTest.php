<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Service;

use App\Shared\Service\ConferenteDeSegredos;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A `WHATSAPP_CRYPTO_KEY` no `app:conferir-segredos` (spec whatsapp-api-oficial-1812, §3.3): 64 hexadecimais
 * próprios, como a chave do template facial; vazia é só aviso. Nenhum problema nem aviso traz o valor conferido.
 */
#[CoversClass(ConferenteDeSegredos::class)]
final class ConferenteDaChaveDoWhatsappTest extends TestCase
{
    private string $modelo = "APP_ENV=prod\nWHATSAPP_CRYPTO_KEY=\n";

    #[TestDox('64 hexadecimais próprios (também em maiúsculas): nenhum problema nem aviso; vazia é só aviso')]
    public function testOkEVazia(): void
    {
        $conferente = new ConferenteDeSegredos();
        $chave = bin2hex(random_bytes(32));

        self::assertSame([], $conferente->conferirChaveDoWhatsapp($chave, ['APP_SECRET' => bin2hex(random_bytes(32))], $this->modelo));
        self::assertSame([], $conferente->conferirChaveDoWhatsapp(strtoupper($chave), [], $this->modelo));
        self::assertSame([], $conferente->avisosDaChaveDoWhatsapp($chave));
        self::assertSame([], $conferente->conferirChaveDoWhatsapp('', [], $this->modelo));
        $avisos = $conferente->avisosDaChaveDoWhatsapp('');
        self::assertCount(1, $avisos);
        self::assertStringContainsString('WHATSAPP_CRYPTO_KEY não está definida', $avisos[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function recusadas(): iterable
    {
        yield 'curta' => [bin2hex(random_bytes(31))];
        yield 'longa' => [bin2hex(random_bytes(33))];
        yield 'fora do hexadecimal' => [str_repeat('g', 64)];
        yield 'com quebra de linha no fim' => [bin2hex(random_bytes(32)) . "\n"];
        yield 'com espaço' => [' ' . bin2hex(random_bytes(32))];
    }

    #[DataProvider('recusadas')]
    #[TestDox('fora do formato: $_dataName, só com o nome e sem o valor')]
    public function testForaDoFormato(string $chave): void
    {
        $problemas = (new ConferenteDeSegredos())->conferirChaveDoWhatsapp($chave, [], $this->modelo);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('WHATSAPP_CRYPTO_KEY fora do formato', $problemas[0]);
        self::assertStringNotContainsString(trim($chave), $problemas[0]);
    }

    #[TestDox('igual à do modelo (mesmo em maiúsculas) ou repetindo outro segredo: recusada com o nome do repetido')]
    public function testRepetida(): void
    {
        $doModelo = bin2hex(random_bytes(32));
        $modelo = "WHATSAPP_CRYPTO_KEY={$doModelo}\n";
        $conferente = new ConferenteDeSegredos();

        self::assertSame(
            ['WHATSAPP_CRYPTO_KEY é a mesma do .env.prod.example (pública no repositório). Gere outra.'],
            $conferente->conferirChaveDoWhatsapp(strtoupper($doModelo), [], $modelo),
        );

        $repetida = bin2hex(random_bytes(32));
        self::assertSame(
            ['WHATSAPP_CRYPTO_KEY repete o valor de PONTO_FACIAL_CHAVE: precisa ser própria. Gere outra com: openssl rand -hex 32'],
            $conferente->conferirChaveDoWhatsapp($repetida, ['PONTO_FACIAL_CHAVE' => strtoupper($repetida)], $this->modelo),
        );
    }
}
