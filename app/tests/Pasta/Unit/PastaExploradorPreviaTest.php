<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M9.1 (pedido do Farlei, 01/12): o painel de visualização da aba Documentos, ao lado da lista
 * (desenho 02 - EXPEDIENTES VS 31.10.26, L2404-2426, `expVals` L5220-5230, Alt+P L5188, menu de
 * contexto L5109, folha do estreito no @media de L90). Teste de FOLHA (precedente:
 * PastaExploradorVisorTest): sem harness de navegador, trava-se o texto das peças. Aparência,
 * folha no celular e o conteúdo de cada tipo de arquivo são smoke do dono.
 */
#[CoversNothing]
final class PastaExploradorPreviaTest extends TestCase
{
    use TextoDosScriptsDaPasta;

    private const JS     = __DIR__ . '/../../../public/js/pasta-explorador.js';
    private const CSS    = __DIR__ . '/../../../public/css/pasta-explorador.css';
    private const VD_CSS = __DIR__ . '/../../../public/css/visualizador-documento.css';

    private function ler(string $arquivo): string
    {
        $c = file_get_contents($arquivo);
        self::assertIsString($c, $arquivo);

        return $c;
    }

    #[TestDox('a prévia nasce ligada (dc expPrev), salvo "0" gravado ou o painel de detalhes já escolhido; os dois painéis nunca ficam juntos')]
    public function testPreferenciaEExclusao(): void
    {
        $js = $this->ler(self::JS);

        self::assertStringContainsString("const CHAVE_PREVIA      = 'pex:previa';", $js);
        self::assertStringContainsString("if (v === null || v === undefined || v === '') return lerStorage(CHAVE_PAINEL) !== '1';", $js);
        self::assertStringContainsString("return v !== '0';", $js);
        self::assertStringContainsString('if (previa && painel) previa = false;', $js);
        // Ligar um desliga o outro (dc alternarPainel / alternarPrev).
        self::assertStringContainsString('if (painel && previa) { previa = false; gravarPrevia(); }', $js);
        self::assertStringContainsString('if (previa && painel) { painel = false; gravarPainel(); }', $js);
        self::assertStringContainsString("if (e.target.closest('#pexPreviaAlternar')) alternarPrevia();", $js);
    }

    #[TestDox('Alt+P alterna a prévia; o menu de contexto do fundo traz Mostrar/Ocultar painel de visualização antes do de detalhes')]
    public function testAtalhoEMenuDeContexto(): void
    {
        $js = $this->ler(self::JS);

        self::assertStringContainsString("if (e.altKey && !ctrl && (baixa === 'p' || e.code === 'KeyP')) { e.preventDefault(); alternarPrevia(); return; }", $js);
        $previa = strpos($js, "'pasta_scripts.js.explorador.menu_mostrar_previa'), 'bi-layout-split', alternarPrevia)");
        $painel = strpos($js, "'pasta_scripts.js.explorador.menu_mostrar_painel'), 'bi-layout-sidebar-reverse', alternarPainel)");
        self::assertNotFalse($previa);
        self::assertNotFalse($painel);
        self::assertLessThan($painel, $previa, 'dc L5109: a prévia vem antes do painel de detalhes');
        self::assertTextoDoScript('Mostrar painel de visualização', 'explorador.menu_mostrar_previa', $js);
        self::assertTextoDoScript('Ocultar painel de visualização', 'explorador.menu_ocultar_previa', $js);
    }

    #[TestDox('conteúdo pelo VisualizadorDocumento no #pexPreviaAlvo; meta "tipo · tamanho · data"; avisos do desenho para vários, pasta e nada')]
    public function testRenderDaPrevia(): void
    {
        $js = $this->ler(self::JS);

        self::assertStringContainsString('window.VisualizadorDocumento.abrir({', $js);
        self::assertStringContainsString('conteudo: el.previaAlvo,', $js);
        self::assertStringContainsString("[tipoDe(a.nome)[2], a.tamanho ? formatarBytes(a.tamanho) : '', formatarData(dataModificacao(a))].filter(Boolean).join(' · ')", $js);
        // Só um ARQUIVO único vai para a prévia (dc `arq = !!S && !S.pasta`).
        self::assertStringContainsString("return sel.length === 1 && sel[0].tipo === 'arquivo' ? sel[0].dado : null;", $js);
        // Mesmo arquivo: não recarrega (dc `__bjChave`).
        self::assertStringContainsString('if (chave === previaChave) return;', $js);
        self::assertStringContainsString("(multi ? 'bi-stack' : sel.length ? 'bi-folder2-open' : 'bi-file-earmark-text')", $js);
        self::assertTextoDoScript('{n} itens selecionados. Selecione um único arquivo para visualizar.', 'explorador.previa_varios', $js);
        self::assertTextoDoScript('Pasta de arquivos. Abra a pasta e selecione um arquivo para visualizar.', 'explorador.previa_pasta', $js);
        self::assertTextoDoScript('Selecione um arquivo para visualizar o conteúdo aqui, sem abrir.', 'explorador.previa_sem_selecao', $js);
        self::assertTextoDoScript('Painel de visualização', 'explorador.previa_titulo', $js);
        // Tela cheia = o mesmo visor do duplo clique; no estreito o X só fecha a folha.
        self::assertStringContainsString('if (a) abrirPreviewDe(a);', $js);
        self::assertStringContainsString('if (previaEstreita()) { limparSelecao(); return; }', $js);
        self::assertStringContainsString("const PREVIA_ESTREITA   = '(max-width: 900px)';", $js);
        self::assertStringContainsString('const mostrar = previa && (!previaEstreita() || !!a);', $js);
    }

    #[TestDox('CSS com os valores do desenho: coluna min(460px,42%), altura 100vh - 150px, mínimo 360px, #e9eef2/#d6e0e7, cabeçalho 42px; folha de 58vh até 900px')]
    public function testValoresDoDesenhoNoCss(): void
    {
        $css = $this->ler(self::CSS);

        self::assertStringContainsString('grid-template-columns: minmax(0, 1fr) min(460px, 42%);', $css);
        self::assertStringContainsString('--pex-previa-h: calc(100vh - 150px);', $css);
        self::assertStringContainsString('min-height: 360px;', $css);
        self::assertMatchesRegularExpression('/--pex-previa-bg:\s+#e9eef2;/', $css);
        self::assertMatchesRegularExpression('/--pex-previa-bd:\s+#d6e0e7;/', $css);
        self::assertMatchesRegularExpression('/--pex-previa-ico:\s+#0a6fa0;/', $css);
        self::assertStringContainsString('min-height: 42px;', $css);
        self::assertStringContainsString('padding: 6px 8px 6px 14px;', $css);
        self::assertStringContainsString('--pex-previa-h: 58vh;', $css);
        self::assertStringContainsString('border-radius: 8px 8px 0 0;', $css);

        // Cada token claro tem o par do tema escuro.
        preg_match_all('/(--pex-previa-[a-z-]+)\s*:/', $css, $m);
        $contagem = array_count_values($m[1]);
        foreach (['--pex-previa-bg', '--pex-previa-bd', '--pex-previa-cab-bg', '--pex-previa-ico', '--pex-previa-nome', '--pex-previa-meta', '--pex-previa-btn', '--pex-previa-sem', '--pex-previa-papel'] as $token) {
            self::assertSame(2, $contagem[$token] ?? 0, "{$token} precisa do par [data-bs-theme=\"dark\"]");
        }
    }

    #[TestDox('as peças .vd-* (DOCX, planilha, texto…) valem dentro da prévia, como no modal e no visor')]
    public function testVisualizadorEscopadoNaPrevia(): void
    {
        $vd = $this->ler(self::VD_CSS);

        self::assertStringNotContainsString(':is(#previewDocModal, .pex-visor)', $vd);
        self::assertGreaterThan(40, substr_count($vd, ':is(#previewDocModal, .pex-visor, .pex-previa)'));
    }
}
