<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M9.2/P6: o "Atualizar" do painel de sugestões troca só o painel. Confere a FOLHA do JS (a
 * suíte de HTML não vê `location.reload` voltando).
 */
final class PastaDocumentosSugeridosAtualizarJsTest extends TestCase
{
    private const JS = __DIR__ . '/../../../public/js/pasta-documentos-sugeridos.js';

    private function js(): string
    {
        return (string) file_get_contents(self::JS);
    }

    private function corpoDe(string $funcao): string
    {
        $js = $this->js();
        $ini = strpos($js, 'function ' . $funcao);
        self::assertNotFalse($ini, $funcao);
        $fim = strpos($js, "\n    function ", $ini + 10);

        return substr($js, $ini, ($fim === false ? \strlen($js) : $fim) - $ini);
    }

    #[TestDox('o Atualizar busca o painel pela rota do servidor e não recarrega a página')]
    public function testAtualizarNaoRecarrega(): void
    {
        $corpo = $this->corpoDe('atualizarPainel');

        self::assertStringNotContainsString('location.reload', $corpo);
        self::assertStringNotContainsString('recarregarNaAbaDocumentos', $corpo);
        self::assertStringContainsString("getAttribute('data-url-atualizar')", $corpo);
        // A "Organização sugerida" que estava aberta continua aberta depois da troca do painel.
        self::assertStringContainsString("painel.querySelector('#documentosSugeridosPastas:not([hidden])')", $corpo);
        self::assertStringContainsString('if (orgAberta && orgBotao) { alternarOrganizacao(orgBotao); }', $corpo);
        self::assertStringContainsString("method: 'GET'", $corpo);
        self::assertStringContainsString("'X-Requested-With': 'XMLHttpRequest'", $corpo);
        self::assertStringContainsString("redirect: 'manual'", $corpo);
        self::assertStringContainsString('replaceWith', $corpo);
        self::assertStringContainsString('.focus()', $corpo, 'o foco volta ao botão');
        self::assertStringContainsString("'pasta_documentos.js.sugeridos_erro_atualizar'", $corpo);
    }

    #[TestDox('duplo clique não dispara duas buscas')]
    public function testGuardaDeDuploClique(): void
    {
        $corpo = $this->corpoDe('atualizarPainel');

        self::assertMatchesRegularExpression('/if \(atualizando \|\|/', $corpo);
        self::assertStringContainsString('atualizando = true;', $corpo);
        self::assertStringContainsString('atualizando = false;', $corpo);
        self::assertStringContainsString('botao.disabled = true;', $corpo);
    }

    #[TestDox('os handlers do painel são delegados no document: seguem valendo depois da troca')]
    public function testHandlersDelegados(): void
    {
        $js = $this->js();

        self::assertStringContainsString("document.addEventListener('click'", $js);
        self::assertStringNotContainsString("painel.addEventListener('click'", $js);
        foreach (['btnDocumentosSugeridosAtualizar', 'btnDocumentosSugeridosFechar', 'btnDocumentosSugeridosOrganizacao', 'ds-sug-origem', 'ds-sug-add-um', 'ds-sug-add-todos'] as $seletor) {
            self::assertStringContainsString($seletor, $js, $seletor);
        }
    }

    #[TestDox('o aviso de erro e o rótulo de carregando existem nos catálogos pt_BR e en, sem travessão')]
    public function testCatalogos(): void
    {
        foreach (['pt_BR', 'en'] as $locale) {
            $yaml = (string) file_get_contents(__DIR__ . '/../../../translations/pasta_documentos/messages+intl-icu.' . $locale . '.yaml');
            self::assertStringContainsString('sugeridos_atualizando:', $yaml, $locale);
            self::assertStringContainsString('sugeridos_erro_atualizar:', $yaml, $locale);
        }
    }
}
