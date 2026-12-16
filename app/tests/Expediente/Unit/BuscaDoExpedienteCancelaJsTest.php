<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Busca do Expediente (M3, 16/12/2026): um pedido da lista por vez. A resposta atrasada de um termo antigo não pode
 * aparecer por cima do termo novo. O script da página lido como texto.
 */
#[CoversNothing]
#[Group('expediente')]
final class BuscaDoExpedienteCancelaJsTest extends TestCase
{
    #[TestDox('abrir painel e recarregar a lista cancelam o pedido anterior e ignoram a resposta dele')]
    public function testUmPedidoPorVez(): void
    {
        foreach (['carregarPainel', 'recarregarResultadosPastas'] as $nome) {
            $funcao = $this->funcao($nome);
            self::assertMatchesRegularExpression('/var sinal += novoPedidoDaLista\(\);/', $funcao, $nome);
            self::assertStringContainsString("{ headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: sinal }", $funcao, $nome);
            self::assertSame(2, substr_count($funcao, 'if (sinal.aborted) return;'), $nome . ': na resposta e no erro');
            self::assertLessThan(strpos($funcao, 'injetarHtmlComScripts('), strpos($funcao, 'if (sinal.aborted) return;'), $nome);
        }
        self::assertStringContainsString('if (pedidoDaLista) pedidoDaLista.abort();', $this->funcao('novoPedidoDaLista'));
    }

    #[TestDox('o controle existe antes do bootstrap, que já abre um painel, e a busca pendente não passa para o painel novo')]
    public function testOrdemNaPagina(): void
    {
        $pagina = $this->pagina();
        self::assertLessThan(strpos($pagina, 'if (tentarAbrirPainelDoDeepLink()) return;'), strpos($pagina, 'var pedidoDaLista = null;'));
        self::assertStringContainsString('clearTimeout(buscaFiltroTimer);', $this->funcao('carregarPainel'));
    }

    private function funcao(string $nome): string
    {
        $pagina = $this->pagina();
        $inicio = strpos($pagina, 'function ' . $nome . '(');
        self::assertNotFalse($inicio, "a função {$nome} existe");
        $fim = strpos($pagina, "\n    }\n", $inicio);
        self::assertNotFalse($fim);

        return substr($pagina, $inicio, $fim - $inicio);
    }

    private function pagina(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/templates/expediente/index.html.twig');
    }
}
