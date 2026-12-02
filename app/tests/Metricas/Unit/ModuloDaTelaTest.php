<?php

declare(strict_types=1);

namespace App\Tests\Metricas\Unit;

use App\Metricas\Service\ModuloDaTela;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(ModuloDaTela::class)]
final class ModuloDaTelaTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function caminhos(): iterable
    {
        yield 'pasta com número' => ['/pasta/12', 'Pasta'];
        yield 'só o primeiro trecho' => ['/pasta', 'Pasta'];
        yield 'maiúscula' => ['/Pasta/12', 'Pasta'];
        yield 'query e fragmento saem' => ['/expediente?x=1#topo', 'Expediente'];
        yield 'raiz do módulo com barra e query' => ['/agenda/?dia=2026-12-01', 'Agenda'];
        yield 'dois caminhos do mesmo módulo' => ['/clientes/45/editar', 'Clientes'];
        yield 'módulo desconhecido' => ['/qualquer-coisa/9', 'Outra'];
        yield 'raiz do site leva ao painel' => ['/', 'Painel'];
        yield 'não é caminho' => ['pasta/12', null];
        yield 'vazio' => ['', null];
        yield 'caminho grande demais' => ['/pasta/' . str_repeat('a', 300), null];
    }

    #[DataProvider('caminhos')]
    #[TestDox('o caminho "$caminho" vira o módulo $esperado')]
    public function testTraduzOCaminho(string $caminho, ?string $esperado): void
    {
        self::assertSame($esperado, (new ModuloDaTela())->doCaminho($caminho));
    }
}
