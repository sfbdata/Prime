<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Profile\Preferencia\EstadoDoGuia;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(EstadoDoGuia::class)]
final class EstadoDoGuiaTest extends TestCase
{
    private const VAZIO = ['fim' => false, 'passo' => 0, 'vezes' => 0];

    #[TestDox('padrão: os 3 níveis zerados, as 7 fases do Domínio por módulo, sem tratamento e sem sessão')]
    public function testPadrao(): void
    {
        $padrao = EstadoDoGuia::padrao();
        self::assertSame(['nao', 'fim', 'fonte', 'trat', 'base', 'av', 'pro', 'sessao'], array_keys($padrao));
        self::assertFalse($padrao['nao']);
        self::assertFalse($padrao['fim']);
        self::assertSame(0, $padrao['fonte']);
        self::assertSame('', $padrao['trat']);
        self::assertSame(self::VAZIO, $padrao['base']);
        self::assertSame(self::VAZIO, $padrao['av']);
        self::assertSame(['exp', 'dem', 'met', 'push', 'ass', 'age', 'ext'], array_keys($padrao['pro']));
        self::assertSame(self::VAZIO, $padrao['pro']['ext']);
        self::assertNull($padrao['sessao']);
    }

    #[TestDox('leitura tolerante: campo de tipo errado, fora da faixa ou desconhecido vale o padrão')]
    public function testNormalizarTolerante(): void
    {
        self::assertSame(EstadoDoGuia::padrao(), EstadoDoGuia::normalizar(null));
        $estado = EstadoDoGuia::normalizar(['nao' => true, 'fim' => 'x', 'fonte' => 2, 'lixo' => 1, 'trat' => 'Sr.',
            'base' => ['passo' => -1, 'vezes' => 'dois'], 'pro' => ['exp' => ['passo' => 3], 'outra' => ['fim' => true]],
            'sessao' => ['tr' => 'av', 'passo' => 4, 'extra' => 1]]);
        self::assertTrue($estado['nao']);
        self::assertSame(2, $estado['fonte']);
        self::assertSame('', $estado['trat']);
        self::assertSame(self::VAZIO, $estado['base']);
        self::assertSame(['fim' => false, 'passo' => 3, 'vezes' => 0], $estado['pro']['exp']);
        self::assertArrayNotHasKey('outra', $estado['pro']);
        self::assertNull($estado['sessao']);
        self::assertArrayNotHasKey('lixo', $estado);
        self::assertSame(0, EstadoDoGuia::normalizar(['fonte' => 9])['fonte']);
    }

    #[TestDox('estado antigo, de antes dos níveis: {fim: true} vira base.fim, e fim segue igual a base.fim')]
    public function testEstadoAntigo(): void
    {
        $estado = EstadoDoGuia::normalizar(['nao' => false, 'fim' => true, 'fonte' => 1]);
        self::assertTrue($estado['fim']);
        self::assertSame(['fim' => true, 'passo' => 0, 'vezes' => 0], $estado['base']);
        self::assertSame(1, $estado['fonte']);

        $novo = EstadoDoGuia::normalizar(['fim' => true, 'base' => ['fim' => false, 'passo' => 5]]);
        self::assertFalse($novo['fim'], 'com base gravado, vale base.fim');
        self::assertSame(5, $novo['base']['passo']);
    }

    #[TestDox('sessão válida volta inteira; sem fase, vale a primeira (exp)')]
    public function testSessao(): void
    {
        self::assertSame(['tr' => 'pro', 'passo' => 2, 'fase' => 'push'], EstadoDoGuia::normalizar(['sessao' => ['tr' => 'pro', 'passo' => 2, 'fase' => 'push']])['sessao']);
        self::assertSame(['tr' => 'base', 'passo' => 0, 'fase' => 'exp'], EstadoDoGuia::normalizar(['sessao' => ['tr' => 'base', 'passo' => 0]])['sessao']);
    }

    #[TestDox('patch parcial válido passa, inclusive aninhado e com objeto vazio')]
    public function testPatchValido(): void
    {
        self::assertSame(['fim' => true], EstadoDoGuia::exigirPatchValido(['fim' => true]));
        self::assertSame(['fonte' => 1, 'nao' => false], EstadoDoGuia::exigirPatchValido(['fonte' => 1, 'nao' => false]));
        foreach (['', 'Dr.', 'Dra.', 'nome'] as $trat) {
            self::assertSame(['trat' => $trat], EstadoDoGuia::exigirPatchValido(['trat' => $trat]));
        }
        $aninhado = ['base' => ['passo' => 3], 'av' => ['fim' => true, 'passo' => 0, 'vezes' => 2], 'pro' => ['age' => ['passo' => 1]],
            'sessao' => ['tr' => 'av', 'passo' => 7, 'fase' => 'exp']];
        self::assertSame($aninhado, EstadoDoGuia::exigirPatchValido($aninhado));
        self::assertSame(['sessao' => null], EstadoDoGuia::exigirPatchValido(['sessao' => null]));
        self::assertSame([], EstadoDoGuia::exigirPatchValido([]));
        self::assertSame(['base' => []], EstadoDoGuia::exigirPatchValido(['base' => []]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidos(): iterable
    {
        yield 'não array' => ['x'];
        yield 'lista' => [[true]];
        yield 'chave desconhecida' => [['outro' => true]];
        yield 'nao não booleano' => [['nao' => 1]];
        yield 'fonte fora da faixa' => [['fonte' => 3]];
        yield 'fonte texto' => [['fonte' => '1']];
        yield 'tratamento fora da lista' => [['trat' => 'Sr.']];
        yield 'nível como lista' => [['base' => [1, 2]]];
        yield 'campo desconhecido no nível' => [['av' => ['passo' => 1, 'cena' => 2]]];
        yield 'passo negativo' => [['base' => ['passo' => -1]]];
        yield 'passo acima do máximo' => [['base' => ['passo' => 100]]];
        yield 'passo texto' => [['av' => ['passo' => '2']]];
        yield 'vezes acima do máximo' => [['av' => ['vezes' => 10000]]];
        yield 'fim do nível não booleano' => [['av' => ['fim' => 1]]];
        yield 'fase desconhecida' => [['pro' => ['financeiro' => ['passo' => 1]]]];
        yield 'fase com campo desconhecido' => [['pro' => ['exp' => ['mais' => true]]]];
        yield 'pro como lista' => [['pro' => [['passo' => 1]]]];
        yield 'sessão sem trilha' => [['sessao' => ['passo' => 1]]];
        yield 'sessão de trilha desconhecida' => [['sessao' => ['tr' => 'x', 'passo' => 1]]];
        yield 'sessão com fase desconhecida' => [['sessao' => ['tr' => 'pro', 'passo' => 1, 'fase' => 'x']]];
        yield 'sessão com campo a mais' => [['sessao' => ['tr' => 'base', 'passo' => 1, 'url' => '/x']]];
        yield 'sessão texto' => [['sessao' => 'base']];
    }

    #[DataProvider('invalidos')]
    #[TestDox('patch inválido é recusado')]
    public function testPatchInvalido(mixed $patch): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EstadoDoGuia::exigirPatchValido($patch);
    }

    #[TestDox('mesclar: o patch de um nível ou de uma fase muda só os campos dele, sem apagar os irmãos')]
    public function testMesclagemProfunda(): void
    {
        $estado = EstadoDoGuia::normalizar(['trat' => 'Dra.', 'base' => ['fim' => true, 'vezes' => 2], 'av' => ['passo' => 4],
            'pro' => ['exp' => ['passo' => 2], 'dem' => ['fim' => true, 'vezes' => 1]]]);

        $novo = EstadoDoGuia::mesclar($estado, ['base' => ['passo' => 3], 'pro' => ['exp' => ['fim' => true]]]);

        self::assertSame(['fim' => true, 'passo' => 3, 'vezes' => 2], $novo['base']);
        self::assertSame(['fim' => false, 'passo' => 4, 'vezes' => 0], $novo['av']);
        self::assertSame(['fim' => true, 'passo' => 2, 'vezes' => 0], $novo['pro']['exp']);
        self::assertSame(['fim' => true, 'passo' => 0, 'vezes' => 1], $novo['pro']['dem']);
        self::assertSame('Dra.', $novo['trat']);
        self::assertTrue($novo['fim']);
    }

    #[TestDox('mesclar: fim (nome antigo) e base.fim andam juntos, nos dois sentidos')]
    public function testFimEBaseFimJuntos(): void
    {
        $concluido = EstadoDoGuia::mesclar(EstadoDoGuia::padrao(), ['fim' => true]);
        self::assertTrue($concluido['fim']);
        self::assertTrue($concluido['base']['fim']);

        $reaberto = EstadoDoGuia::mesclar($concluido, ['base' => ['fim' => false]]);
        self::assertFalse($reaberto['fim']);
        self::assertFalse($reaberto['base']['fim']);

        // No mesmo patch, `fim` vence `base.fim` em qualquer ordem (igual ao JS).
        foreach ([['fim' => true, 'base' => ['fim' => false]], ['base' => ['fim' => false], 'fim' => true]] as $patch) {
            self::assertTrue(EstadoDoGuia::mesclar(EstadoDoGuia::padrao(), $patch)['base']['fim']);
        }
    }

    #[TestDox('mesclar: a sessão é trocada inteira e null a apaga')]
    public function testSessaoNaMesclagem(): void
    {
        $aberta = EstadoDoGuia::mesclar(EstadoDoGuia::padrao(), ['sessao' => ['tr' => 'pro', 'passo' => 1, 'fase' => 'age']]);
        self::assertSame(['tr' => 'pro', 'passo' => 1, 'fase' => 'age'], $aberta['sessao']);

        $outra = EstadoDoGuia::mesclar($aberta, ['sessao' => ['tr' => 'av', 'passo' => 0]]);
        self::assertSame(['tr' => 'av', 'passo' => 0, 'fase' => 'exp'], $outra['sessao']);

        self::assertNull(EstadoDoGuia::mesclar($outra, ['sessao' => null])['sessao']);
    }
}
