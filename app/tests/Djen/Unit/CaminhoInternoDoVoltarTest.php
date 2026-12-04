<?php

declare(strict_types=1);

namespace App\Tests\Djen\Unit;

use App\Djen\Controller\DjenController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(DjenController::class)]
final class CaminhoInternoDoVoltarTest extends TestCase
{
    #[DataProvider('internos')]
    #[TestDox('Caminho interno "$caminho" continua aceito')]
    public function testCaminhoInternoContinuaAceito(string $caminho): void
    {
        self::assertSame($caminho, DjenController::caminhoInterno($caminho));
    }

    /** @return iterable<string, array{string}> */
    public static function internos(): iterable
    {
        yield 'pasta com fragmento' => ['/pasta/223#push'];
        yield 'lista com filtros' => ['/push-processual?tribunal=TRT10&pagina=2'];
        yield 'raiz' => ['/'];
        yield 'espaço codificado' => ['/pasta?q=a%20b'];
    }

    #[DataProvider('recusados')]
    #[TestDox('Destino fora do sistema ou com caractere de controle é recusado: $descricao')]
    public function testDestinoRecusado(string $descricao, string $caminho): void
    {
        self::assertNull(DjenController::caminhoInterno($caminho));
    }

    /** @return iterable<string, array{string, string}> */
    public static function recusados(): iterable
    {
        yield 'vazio' => ['vazio', ''];
        yield 'sem barra' => ['sem barra', 'pasta/1'];
        yield 'url completa' => ['url completa', 'https://outro.example/'];
        yield 'barra dupla' => ['barra dupla', '//outro.example/'];
        yield 'barra e invertida' => ['barra e invertida', '/\\outro.example'];
        yield 'barra, tab, barra' => ['barra, tab, barra', "/\t/outro.example"];
        yield 'barra, quebra de linha, barra' => ['barra, quebra de linha, barra', "/\n/outro.example"];
        yield 'barra, retorno, barra' => ['barra, retorno, barra', "/\r/outro.example"];
        yield 'invertida no meio' => ['invertida no meio', '/a\\/outro.example'];
        yield 'tab codificado' => ['tab codificado', '/%09/outro.example'];
        yield 'invertida codificada' => ['invertida codificada', '/%5Coutro.example'];
        yield 'barra dupla codificada' => ['barra dupla codificada', '/%2Foutro.example'];
    }
}
