<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 7 do M9.2 (desenho "02 - EXPEDIENTES - VS 31.10.26", 01/12): teste de FOLHA (sem navegador)
 * com os valores do desenho para pílulas, faixa durante a busca, formato de tamanho, hover dentro
 * do explorador, lápis do checklist e contraste do Revisar.
 */
final class PastaExploradorM92FolhaTest extends TestCase
{
    private const RAIZ = __DIR__ . '/../../../';

    private function ler(string $relativo): string
    {
        return (string) file_get_contents(self::RAIZ . $relativo);
    }

    private function bloco(string $css, string $seletor): string
    {
        $ini = strpos($css, "\n" . $seletor . ' {');
        self::assertNotFalse($ini, $seletor . ' existe');
        $fim = strpos($css, '}', $ini);

        return substr($css, $ini, $fim - $ini);
    }

    #[TestDox('P1: confiança e contagens da sugestão com raio 4px e as medidas do desenho')]
    public function testPilulasViramQuatroPixels(): void
    {
        $css = $this->ler('public/css/pasta-documentos-sugeridos.css');

        $conf = $this->bloco($css, '.ds-sug-conf');
        self::assertStringContainsString('font-size: 11px;', $conf);
        self::assertStringContainsString('font-weight: 700;', $conf);
        self::assertStringContainsString('padding: 1px 8px;', $conf);
        self::assertStringContainsString('border-radius: 4px;', $conf);
        self::assertStringContainsString('cursor: help;', $conf);

        $chip = $this->bloco($css, '.ds-sug-chip');
        self::assertStringContainsString('font-size: 11.5px;', $chip);
        self::assertStringContainsString('font-weight: 700;', $chip);
        self::assertStringContainsString('padding: 3px 9px;', $chip);
        self::assertStringContainsString('border-radius: 4px;', $chip);
        self::assertStringNotContainsString('999px', $css);
    }

    #[TestDox('P2: a faixa "Ganhe espaço" não depende da busca e a lista do Revisar entra animada (menuIn .18s)')]
    public function testFaixaNaBuscaEEntradaAnimada(): void
    {
        $js  = $this->ler('public/js/pasta-explorador.js');
        $css = $this->ler('public/css/pasta-explorador.css');

        self::assertStringContainsString('function renderizarLimpeza() {', $js);
        self::assertStringNotContainsString('!buscando && sug.length', $js);
        self::assertStringNotContainsString('renderizarLimpeza(buscando)', $js);

        self::assertStringContainsString('animation: pexLimpezaIn .18s both;', $this->bloco($css, '.pex-limpeza-lista'));
        self::assertStringContainsString('@keyframes pexLimpezaIn { from { opacity: 0; transform: translate3d(0, -6px, 0) scale(.98); } to { opacity: 1; transform: none; } }', $css);
        self::assertStringContainsString('@media (prefers-reduced-motion: reduce) { .pex-limpeza-lista { animation: none; } }', $css);
    }

    #[TestDox('P3: formatarBytes como o fmt do desenho (KB sem casa a partir de 100, 1 casa abaixo; MB e GB)')]
    public function testFormatoDeTamanho(): void
    {
        $js = $this->ler('public/js/pasta-explorador.js');

        self::assertStringContainsString("const kb = b / 1024;", $js);
        self::assertStringContainsString("if (kb < 1024) return (kb < 100 ? kb.toFixed(1).replace('.', ',') : String(Math.round(kb))) + ' KB';", $js);
        self::assertStringContainsString("return (b / 1024 / 1024).toFixed(1).replace('.', ',') + ' MB';", $js);
        self::assertStringContainsString("return (b / 1024 / 1024 / 1024).toFixed(2).replace('.', ',') + ' GB';", $js);
        self::assertStringNotContainsString("if (b < 1024 * 1024) return (b / 1024).toFixed(1)", $js);
    }

    #[TestDox('P4: hover do desenho dentro do explorador (#eef5fa nas linhas, #fffdf7 na limpeza), sem !important e com par no escuro')]
    public function testHoverDoDesenho(): void
    {
        $css = $this->ler('public/css/pasta-explorador.css');

        self::assertStringContainsString('.pex .pex-item:hover { background: var(--pex-linha-hover); }', $css);
        self::assertStringContainsString('.pex .pex-limpeza-item:hover { background: var(--pex-limp-item-hover); }', $css);
        self::assertStringContainsString('--pex-linha-hover:    #eef5fa;', $css);
        self::assertStringContainsString('--pex-limp-item-hover:#fffdf7;', $css);
        self::assertStringContainsString('--pex-linha-hover:    rgba(255,255,255,.06);', $css);
        self::assertStringContainsString('--pex-limp-item-hover:var(--bs-tertiary-bg);', $css);
        self::assertStringNotContainsString('.pex-item:hover {', str_replace('.pex .pex-item:hover {', '', $css));
        self::assertStringNotContainsString('.pex-limpeza-item:hover {', str_replace('.pex .pex-limpeza-item:hover {', '', $css));
        self::assertStringNotContainsString('.pex-item:hover, .pex-item:hover *', $css);
    }

    #[TestDox('P7: painel de detalhes com margin-bottom 10px, lápis do checklist com 12px e dica que alterna')]
    public function testPainelELapis(): void
    {
        $css = $this->ler('public/css/pasta-explorador.css');
        self::assertStringContainsString('margin-bottom: 10px;', $this->bloco($css, '.pex-painel'));

        self::assertStringContainsString('#pexChecklist #btnChecklistEditar { font-size: 12px; }', $this->ler('public/css/pasta-checklist.css'));

        $js = $this->ler('public/js/pasta-checklist.js');
        self::assertStringContainsString("btnEditar.title = modoEdicao ? BJ_T.t('pasta_scripts.js.checklist.concluir_edicao') : BJ_T.t('pasta_scripts.js.checklist.editar_checklist');", $js);
    }

    #[TestDox('Contraste: Revisar/Fechar #a86200 com texto branco dá ao menos 4,5:1; o hover #94570a continua')]
    public function testContrasteDoRevisar(): void
    {
        $css = $this->ler('public/css/pasta-explorador.css');

        self::assertStringContainsString('--pex-limp-btn:       #a86200;', $css);
        self::assertStringContainsString('--pex-limp-btn-hover: #94570a;', $css);
        self::assertStringNotContainsString('--pex-limp-btn:       #b46a00;', $css);

        self::assertGreaterThanOrEqual(4.5, $this->contraste('#a86200', '#ffffff'));
    }

    private function contraste(string $a, string $b): float
    {
        $lum = static function (string $hex): float {
            $c = array_map(static function (string $p): float {
                $v = hexdec($p) / 255;

                return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($hex, '#'), 2));

            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        [$x, $y] = [$lum($a), $lum($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
