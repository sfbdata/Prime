<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Service\DominioDosSites;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Coluna Site de Contas (desenho 05, L349): o subdomínio do BlueJus, o domínio próprio inteiro. */
#[CoversClass(DominioDosSites::class)]
final class NomeCurtoDoSiteTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string}> */
    public static function enderecos(): iterable
    {
        yield 'subdomínio do BlueJus' => ['teste-um.bluejus.com.br', 'teste-um'];
        yield 'maiúsculas do BlueJus' => ['Geovanna.BlueJus.com.br', 'Geovanna'];
        yield 'domínio próprio do médico' => ['drgeovanna.com.br', 'drgeovanna.com.br'];
        yield 'domínio próprio com www' => ['www.drgeovanna.med.br', 'www.drgeovanna.med.br'];
        yield 'parecido que não é do BlueJus' => ['xbluejus.com.br', 'xbluejus.com.br'];
        yield 'o próprio domínio, sem subdomínio' => ['bluejus.com.br', 'bluejus.com.br'];
        yield 'nulo' => [null, null];
        yield 'vazio' => ['', null];
        yield 'só espaços' => ['   ', null];
    }

    #[DataProvider('enderecos')]
    #[TestDox('nome curto do site')]
    public function testNomeCurto(?string $endereco, ?string $esperado): void
    {
        self::assertSame($esperado, DominioDosSites::nomeCurto($endereco));
    }

    #[TestDox('outro domínio configurado vale no lugar do padrão')]
    public function testOutroDominio(): void
    {
        self::assertSame('ana', DominioDosSites::nomeCurto('ana.med.example.com', 'med.example.com'));
        self::assertSame('ana.bluejus.com.br', DominioDosSites::nomeCurto('ana.bluejus.com.br', 'med.example.com'));
    }
}
