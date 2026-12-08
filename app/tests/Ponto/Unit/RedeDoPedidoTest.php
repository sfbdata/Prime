<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Service\ChavesDoHmacDoPonto;
use App\Ponto\Service\RedeDoPedido;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Spec `ponto-sem-gps-rede-do-escritorio.md` §3.1: só o IP público tem rede, o IPv6 vale pelo prefixo /64, e o que sai
 * é o valor embaralhado com o escritório dentro, nunca o IP.
 */
#[Group('ponto')]
#[CoversClass(RedeDoPedido::class)]
final class RedeDoPedidoTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string}> IP => rede */
    public static function redes(): iterable
    {
        yield 'IPv4 público' => ['200.160.2.3', '200.160.2.3'];
        yield 'IPv4 público com espaço em volta' => [' 200.160.2.3 ', '200.160.2.3'];
        yield 'IPv6 público: só o prefixo /64' => ['2804:14c:1:2:aaaa:bbbb:cccc:dddd', '2804014c00010002/64'];
        yield 'ausente' => [null, null];
        yield 'vazio' => ['', null];
        yield 'não é IP' => ['escritorio.local', null];
        yield 'privado 10/8' => ['10.0.0.5', null];
        yield 'privado 172.16/12 (o nginx no Docker)' => ['172.18.0.4', null];
        yield 'privado 192.168/16' => ['192.168.1.20', null];
        yield 'loopback' => ['127.0.0.1', null];
        yield 'link local' => ['169.254.10.10', null];
        yield 'CGNAT 100.64/10' => ['100.64.1.1', null];
        yield 'IPv6 loopback' => ['::1', null];
        yield 'IPv6 local único' => ['fd00::1', null];
        yield 'IPv6 link local' => ['fe80::1', null];
        yield 'IPv4 mapeado em IPv6: sem rede, de propósito (na dúvida, não ensina)' => ['::ffff:200.160.2.3', null];
        yield 'IPv6 de documentação' => ['2001:db8::1', null];
        yield 'IPv6 6to4: global, vale pelo /64' => ['2002:c8a0:203:1::5', '2002c8a002030001/64'];
    }

    #[DataProvider('redes')]
    #[TestDox('N1/N2: a rede de $ip é $rede')]
    public function testRedePublica(?string $ip, ?string $rede): void
    {
        self::assertSame($rede, RedeDoPedido::redePublica($ip));
    }

    #[TestDox('N2: dois aparelhos do mesmo prefixo /64 de IPv6 são a mesma rede; outro prefixo é outra')]
    public function testMesmoPrefixoMesmaRede(): void
    {
        $rede = self::servico();

        self::assertSame($rede->embaralhada('2804:14c:1:2::1', 7), $rede->embaralhada('2804:14c:1:2:ffff:ffff:ffff:ffff', 7));
        self::assertNotSame($rede->embaralhada('2804:14c:1:2::1', 7), $rede->embaralhada('2804:14c:1:3::1', 7));
    }

    #[TestDox('N3/N4: o valor tem 64 caracteres hexadecimais, não contém o IP, repete para o mesmo pedido e muda com o escritório')]
    public function testEmbaralhada(): void
    {
        $rede = self::servico();
        $valor = $rede->embaralhada('200.160.2.3', 7);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $valor);
        self::assertStringNotContainsString('200.160.2.3', (string) $valor);
        self::assertSame($valor, $rede->embaralhada('200.160.2.3', 7));
        self::assertNotSame($valor, $rede->embaralhada('200.160.2.3', 8), 'N4: a mesma rede em outro escritório dá outro valor');
        self::assertNotSame($valor, $rede->embaralhada('200.160.2.4', 7));
        self::assertNotSame($valor, (new RedeDoPedido(new ChavesDoHmacDoPonto('outro-segredo')))->embaralhada('200.160.2.3', 7));
    }

    #[TestDox('N1/N5: sem rede pública ou sem o segredo do Ponto, não há valor')]
    public function testSemRede(): void
    {
        self::assertNull(self::servico()->embaralhada('172.18.0.4', 7));
        self::assertNull(self::servico()->embaralhada(null, 7));
        self::assertNull((new RedeDoPedido(new ChavesDoHmacDoPonto(null)))->embaralhada('200.160.2.3', 7));
        self::assertNull((new RedeDoPedido(new ChavesDoHmacDoPonto('')))->embaralhada('200.160.2.3', 7));
    }

    private static function servico(): RedeDoPedido
    {
        return new RedeDoPedido(new ChavesDoHmacDoPonto('segredo-de-teste'));
    }
}
