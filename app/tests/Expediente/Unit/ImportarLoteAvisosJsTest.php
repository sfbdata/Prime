<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Avisos do "Importar em lote" na tela (docs/specs/importar-lote-avisos-cliente-e-origem.md; desenho 03 VS 09.12.26,
 * `achaCli`, `jaVeio`, `marcL`, `avisos`). O script, o modal e as traduções lidos como folha: a rota em si está em
 * tests/Expediente/Functional/ImportarLoteConferirTest.php.
 */
#[CoversNothing]
#[Group('expediente')]
final class ImportarLoteAvisosJsTest extends TestCase
{
    #[TestDox('o modal entrega a rota da conferência ao JS')]
    public function testModalTemARota(): void
    {
        self::assertStringContainsString("data-url-conferir=\"{{ path('expediente_importar_lote_conferir') }}\"", $this->ler('templates/expediente/_importar_lote_modal.html.twig'));
    }

    #[TestDox('a lista montada (regra ou IA) e o nome trocado conferem; resposta velha é ignorada; nada depois de importar')]
    public function testQuandoConfere(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        self::assertSame(2, substr_count($js, "        conferirLote();\n"), 'montar e aplicarSugestao');
        self::assertStringContainsString('p.cli = cli.value.toUpperCase(); conferirDepoisDeDigitar();', $js);

        $conferir = $this->funcao($js, 'conferirLote');
        self::assertStringContainsString('raiz.dataset.urlConferir', $conferir);
        self::assertStringContainsString("{ nome: p.cli || '', documento: p.doc || '', codigo_origem: p.codigo || '' }", $conferir);
        self::assertStringContainsString('lote.slice(0, LIMITE_DA_CONFERENCIA)', $conferir);
        self::assertStringContainsString('vez !== s.vezConferir || s.lote !== lote || s.iniciou', $conferir);
        self::assertStringContainsString('if (!url || !s.lote || s.iniciou || s.rodando) { return; }', $conferir, 'depois de começar a importar, não confere (a pasta nova acusaria a si mesma)');
        self::assertStringContainsString("var linhasDaResposta = d && Array.isArray(d.linhas) ? d.linhas : [];", $conferir, 'falha limpa o aviso velho');
        self::assertStringContainsString('_token: raiz.dataset.token', $conferir);
        self::assertStringContainsString('var LIMITE_DA_CONFERENCIA = 500;', $js);
    }

    #[TestDox('etiqueta verde por último entre os chips e aviso âmbar depois dos avisos de leitura, sem redesenhar a lista')]
    public function testPintura(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        $linhas = $this->funcao($js, 'renderLinhas');
        self::assertStringContainsString("var ja = chip('doc', '');", $linhas);
        self::assertLessThan(strpos($linhas, 'nome.appendChild(chips);'), strpos($linhas, 'chips.appendChild(ja);'));
        self::assertLessThan(strpos($linhas, 'var jaVeio'), strpos($linhas, '(p.avisos || []).forEach'));

        $pintar = $this->funcao($js, 'pintarConferencia');
        self::assertStringContainsString("BJ_T.t('expediente.js.lote.chip_cliente_ja_tem', { n: ja.pastas, nups: ja.nups.join(', ') })", $pintar);
        self::assertStringContainsString("BJ_T.t('expediente.js.lote.aviso_origem_ja_importada', { nup: p.origemJa })", $pintar);
        self::assertStringContainsString('p.ref.chips.hidden = !p.ref.temChips && !ja;', $pintar);
        self::assertStringContainsString('pintarConferencia(p);', $this->funcao($js, 'atualizarLinha'));
    }

    #[TestDox('os textos do Farlei (M8) nas duas línguas')]
    public function testTextos(): void
    {
        $pt = $this->ler('translations/expediente/messages+intl-icu.pt_BR.yaml');
        self::assertStringContainsString("chip_cliente_ja_tem: 'cliente já tem {n} pasta(s): {nups}'", $pt);
        self::assertStringContainsString("aviso_origem_ja_importada: 'Esta mesma pasta de origem já foi importada antes, na pasta {nup}. Importar de novo cria uma segunda pasta.'", $pt);
        $en = $this->ler('translations/expediente/messages+intl-icu.en.yaml');
        self::assertStringContainsString('chip_cliente_ja_tem:', $en);
        self::assertStringContainsString('aviso_origem_ja_importada:', $en);
    }

    private function funcao(string $js, string $nome): string
    {
        $inicio = strpos($js, 'function ' . $nome . '(');
        self::assertNotFalse($inicio, "a função {$nome} existe");
        $fim = strpos($js, "\n    }\n", $inicio);
        self::assertNotFalse($fim);

        return substr($js, $inicio, $fim - $inicio);
    }

    private function ler(string $arquivo): string
    {
        $caminho = dirname(__DIR__, 3) . '/' . $arquivo;
        self::assertFileExists($caminho);

        return (string) file_get_contents($caminho);
    }
}
