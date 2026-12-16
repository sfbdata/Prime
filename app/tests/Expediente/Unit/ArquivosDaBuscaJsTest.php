<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use App\Expediente\UseCase\BuscarArquivosDoExpedienteUseCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** As ligações que só existem no navegador: quem pede os arquivos, quando, e como a pasta abre no arquivo clicado. */
#[CoversNothing]
#[Group('expediente')]
final class ArquivosDaBuscaJsTest extends TestCase
{
    #[TestDox('os dois caminhos que desenham a lista pedem os arquivos depois dela')]
    public function testPedeDepoisDaLista(): void
    {
        $pagina = $this->ler('templates/expediente/index.html.twig');
        self::assertSame(2, substr_count($pagina, 'if (window.ExpArquivos) window.ExpArquivos.atualizar();'));
        self::assertStringContainsString("asset('js/expediente-arquivos.js')", $pagina);
        foreach (['carregarPainel', 'recarregarResultadosPastas'] as $nome) {
            $inicio = (int) strpos($pagina, 'function ' . $nome . '(');
            $funcao = substr($pagina, $inicio, (int) strpos($pagina, "\n    }\n", $inicio) - $inicio);
            self::assertGreaterThan(strrpos($funcao, 'injetarHtmlComScripts('), strpos($funcao, 'ExpArquivos.atualizar()'), $nome);
        }
    }

    #[TestDox('o mínimo de letras do navegador é o do servidor, o pedido antigo é cancelado e o mesmo texto não pede de novo')]
    public function testPedido(): void
    {
        $js = $this->ler('public/js/expediente-arquivos.js');
        self::assertStringContainsString('var MINIMO = ' . BuscarArquivosDoExpedienteUseCase::MINIMO_DE_LETRAS . ';', $js);
        self::assertStringContainsString('if (pedido) pedido.abort();', $js);
        self::assertStringContainsString('if (alvo === caixaAtual && termo === termoAtual) {', $js);
        self::assertStringContainsString('if (erro.cancelado) return;', $js);
        self::assertStringContainsString("botao.disabled || alvo.classList.contains('is-carregando')) return;", $js, 'o "Mostrar mais" não cancela a busca nova');
        self::assertStringNotContainsString('innerHTML', $js);
    }

    #[TestDox('a pasta aberta pela busca vai à subpasta do arquivo, seleciona a linha e limpa o endereço')]
    public function testAbreNoArquivo(): void
    {
        $js = $this->ler('public/js/pasta-explorador.js');
        $inicio = (int) strpos($js, '(function inicializar()');
        $inicializar = substr($js, $inicio);
        self::assertStringContainsString("url.searchParams.delete('pex_doc');", $js);
        self::assertStringContainsString('caminho = cadeiaAte(arquivo.secaoId);', $inicializar);
        self::assertGreaterThan(strpos($inicializar, 'renderizar();'), strpos($inicializar, 'if (arquivo) destacarArquivo(arquivo);'));
        self::assertStringContainsString("definirSelecao([chave], { ancora: chave, foco: chave });", $js);
    }

    private function ler(string $caminho): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $caminho);
    }
}
