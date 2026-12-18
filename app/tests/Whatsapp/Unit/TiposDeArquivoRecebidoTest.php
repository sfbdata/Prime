<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Armazenamento\TiposDeArquivoRecebido;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(TiposDeArquivoRecebido::class)]
final class TiposDeArquivoRecebidoTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function conteudos(): iterable
    {
        // Cabeçalho de um áudio de voz do WhatsApp (Ogg com Opus) e de uma figurinha (WebP), como o finfo os vê.
        yield 'áudio de voz' => ["OggS\x00\x02" . str_repeat("\x00", 20) . "\x01\x13OpusHead\x01\x01\x38\x01\x80\xbb\x00\x00\x00\x00\x00", 'ogg'];
        yield 'figurinha' => ["RIFF\x24\x00\x00\x00WEBPVP8 " . str_repeat("\x00", 30), 'webp'];
        yield 'html disfarçado' => ['<html><script>alert(1)</script></html>', null];
        yield 'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', null];
    }

    #[DataProvider('conteudos')]
    #[TestDox('O tipo é medido pelo conteúdo: $_dataName')]
    public function testMedePeloConteudo(string $bytes, ?string $extensao): void
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'wa');
        file_put_contents($caminho, $bytes);
        try {
            self::assertSame($extensao, TiposDeArquivoRecebido::extensaoDe(TiposDeArquivoRecebido::medir($caminho)));
        } finally {
            unlink($caminho);
        }
    }

    public function testVariantesDoOggEDoVideoDoIphone(): void
    {
        self::assertSame('ogg', TiposDeArquivoRecebido::extensaoDe('application/ogg'));
        self::assertSame('ogg', TiposDeArquivoRecebido::extensaoDe('audio/opus'));
        self::assertSame('mov', TiposDeArquivoRecebido::extensaoDe('video/quicktime'));
    }
}
