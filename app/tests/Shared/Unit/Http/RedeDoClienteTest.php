<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Http;

use App\Shared\Http\RedeDoCliente;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[CoversClass(RedeDoCliente::class)]
final class RedeDoClienteTest extends TestCase
{
    /** @return iterable<string, array{?string, string}> */
    public static function enderecos(): iterable
    {
        yield 'IPv4 público, inteiro' => ['203.0.113.9', '203.0.113.9'];
        yield 'IPv4 privado, inteiro' => ['172.18.0.1', '172.18.0.1'];
        yield 'IPv6 pelo /64' => ['2001:db8:1:1:aaaa:bbbb:cccc:dddd', '2001:db8:1:1::/64'];
        yield 'IPv6 em maiúsculas e por extenso' => ['2001:0DB8:0001:0001:0000:0000:0000:0001', '2001:db8:1:1::/64'];
        yield 'IPv6 de loopback' => ['::1', '::/64'];
        yield 'IPv4 escrito em IPv6' => ['::ffff:203.0.113.9', '203.0.113.9'];
        yield 'IPv4 escrito em IPv6, em hexadecimal' => ['::ffff:cb00:7109', '203.0.113.9'];
        yield 'texto que não é IP' => ['unix:', 'unix:'];
        yield 'sem IP' => [null, 'sem-ip'];
        yield 'vazio' => ['', 'sem-ip'];
    }

    #[DataProvider('enderecos')]
    public function testChave(?string $ip, string $esperada): void
    {
        self::assertSame($esperada, RedeDoCliente::chave($ip));
    }

    #[TestDox('Num limite de 2: o vizinho do mesmo /64 é barrado, outro /64 e outro IPv4 ficam livres')]
    public function testNoLimitador(): void
    {
        $limite = new RateLimiterFactory(['id' => 'x', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 hour'], new InMemoryStorage());
        $cabe = static fn (string $ip): bool => $limite
            ->create(RedeDoCliente::chaveDoPedido(Request::create('/', server: ['REMOTE_ADDR' => $ip])))
            ->consume()->isAccepted();

        self::assertTrue($cabe('2001:db8:1:1::1'));
        self::assertTrue($cabe('2001:db8:1:1::2'));
        self::assertFalse($cabe('2001:db8:1:1::3'));
        self::assertTrue($cabe('2001:db8:1:2::1'));

        self::assertTrue($cabe('203.0.113.9'));
        self::assertTrue($cabe('::ffff:203.0.113.9'));
        self::assertFalse($cabe('203.0.113.9'));
        self::assertTrue($cabe('203.0.113.10'));
    }
}
