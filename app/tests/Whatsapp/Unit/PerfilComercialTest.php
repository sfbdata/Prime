<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Meta\PerfilComercial;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(PerfilComercial::class)]
final class PerfilComercialTest extends TestCase
{
    #[TestDox('URL https passa como veio')]
    public function testHttps(): void
    {
        $url = 'https://pps.whatsapp.net/v/t61/foto.jpg?ccb=11-4&oh=abc';

        self::assertSame($url, (new PerfilComercial($url))->fotoUrl);
    }

    /** @return iterable<string, array{?string}> */
    public static function recusadas(): iterable
    {
        yield 'nula' => [null];
        yield 'vazia' => [''];
        yield 'http' => ['http://pps.whatsapp.net/foto.jpg'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:image/png;base64,AAAA'];
        yield 'sem host' => ['https:///foto.jpg'];
        yield 'com espaço' => ['https://pps.whatsapp.net/foto 1.jpg'];
        yield 'relativa' => ['/foto.jpg'];
    }

    #[DataProvider('recusadas')]
    #[TestDox('URL $_dataName vira nula')]
    public function testRecusada(?string $url): void
    {
        self::assertNull((new PerfilComercial($url))->fotoUrl);
    }
}
