<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Profile\Preferencia\AtalhosDoTopo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(AtalhosDoTopo::class)]
final class AtalhosDoTopoTest extends TestCase
{
    #[TestDox('padrão: 13 chaves na ordem do desenho (com o WhatsApp ao lado do Trabalho Externo), os 8 primeiros ligados')]
    public function testPadrao(): void
    {
        $padrao = AtalhosDoTopo::padrao();

        self::assertCount(13, $padrao);
        self::assertSame(AtalhosDoTopo::CHAVES, array_column($padrao, 'k'));
        self::assertSame([true, true, true, true, true, true, true, true, false, false, false, false, false], array_column($padrao, 'on'));
    }

    #[TestDox('normalizar descarta chave desconhecida e repetida e acrescenta a faltante no fim, com a marca do padrão')]
    public function testNormalizar(): void
    {
        $lista = AtalhosDoTopo::normalizar([
            ['k' => 'agenda', 'on' => true],
            ['k' => 'hacker', 'on' => true],
            ['k' => 'agenda', 'on' => false],
            'lixo',
            ['k' => 'voto', 'on' => true],
        ]);

        self::assertCount(13, $lista);
        self::assertSame(['agenda', 'voto'], array_column(array_slice($lista, 0, 2), 'k'));
        self::assertSame([true, true], array_column(array_slice($lista, 0, 2), 'on'));
        $resto = array_slice($lista, 2);
        self::assertSame(['expediente', 'demandas', 'metas', 'push', 'assinatura', 'trabalho', 'whatsapp', 'painel', 'ponto', 'calculo', 'servicedesk'], array_column($resto, 'k'));
        self::assertSame([true, true, true, true, true, true, true, false, false, false, false], array_column($resto, 'on'), 'faltante entra com a marca do padrão');
        $chaves = array_column($lista, 'k');
        sort($chaves);
        $todas = AtalhosDoTopo::CHAVES;
        sort($todas);
        self::assertSame($todas, $chaves);
    }

    #[TestDox('normalizar: sem nenhuma ligada ou valor que não é lista, volta ao padrão')]
    public function testNormalizarSemLigadaOuNaoLista(): void
    {
        $todasDesligadas = array_map(static fn (string $k): array => ['k' => $k, 'on' => false], AtalhosDoTopo::CHAVES);
        self::assertSame(AtalhosDoTopo::padrao(), AtalhosDoTopo::normalizar($todasDesligadas));
        self::assertSame(AtalhosDoTopo::padrao(), AtalhosDoTopo::normalizar('x'));
        self::assertSame(AtalhosDoTopo::padrao(), AtalhosDoTopo::normalizar([]));
    }

    #[TestDox('exigirValido aceita lista parcial com ao menos uma ligada')]
    public function testValido(): void
    {
        $entrada = [['k' => 'voto', 'on' => true], ['k' => 'agenda', 'on' => false]];

        self::assertSame($entrada, AtalhosDoTopo::exigirValido($entrada));
        self::assertCount(13, AtalhosDoTopo::exigirValido(AtalhosDoTopo::padrao()));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidos(): iterable
    {
        yield 'não é lista' => ['texto'];
        yield 'mapa' => [['a' => ['k' => 'voto', 'on' => true]]];
        yield 'chave desconhecida' => [[['k' => 'xis', 'on' => true]]];
        yield 'repetida' => [[['k' => 'voto', 'on' => true], ['k' => 'voto', 'on' => true]]];
        yield 'on não booleano' => [[['k' => 'voto', 'on' => 1]]];
        yield 'sem on' => [[['k' => 'voto']]];
        yield 'item não array' => [['voto']];
        yield 'nenhuma ligada' => [[['k' => 'voto', 'on' => false]]];
        yield 'vazia' => [[]];
        yield 'mais de 13' => [array_map(static fn (int $i): array => ['k' => 'voto', 'on' => true], range(1, 14))];
    }

    #[DataProvider('invalidos')]
    #[TestDox('exigirValido recusa valor inválido')]
    public function testInvalido(mixed $valor): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AtalhosDoTopo::exigirValido($valor);
    }
}
