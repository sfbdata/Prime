<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * `BJ_T.t(chave, params)` não escapa os parâmetros. Linha de JS que monta HTML (innerHTML, insertAdjacentHTML,
 * outerHTML) com `BJ_T.t`/`T` e objeto de parâmetros precisa passar o resultado por `esc(`/`escH(` ou usar
 * `BJ_T.th(`. Os quatro usos abaixo já estão conferidos (o resultado entra num `esc(` por cima de um ternário, ou os
 * parâmetros são números): a lista é por arquivo e quantidade, para não depender do número da linha. Heurística de
 * linha única: uma chamada quebrada em várias linhas escapa daqui.
 */
#[CoversNothing]
final class RegrasDoBjTNoHtmlArquiteturaTest extends TestCase
{
    /** @var array<string, int> arquivo (relativo a public/js) => linhas já conferidas */
    private const CONFERIDOS = [
        'agenda-nova.js' => 1,
        'master/painel.js' => 2,
        'master/mapa-mundo.js' => 1,
    ];

    #[TestDox('innerHTML com BJ_T.t e parâmetros passa por esc() ou BJ_T.th()')]
    public function testHtmlComParametroDoCatalogoEscapado(): void
    {
        $achados = [];
        $chamada = '/(?<![\w.])(?:BJ_T\.t|T)\(\s*[\'"][^\'"]+[\'"]\s*,\s*\{/';
        $finder = (new Finder())->files()->in(\dirname(__DIR__, 2) . '/public/js')->name('*.js')->notName('*.min.js')->exclude(['tinymce', 'vendor']);

        foreach ($finder as $arquivo) {
            foreach (explode("\n", $arquivo->getContents()) as $linha) {
                if (preg_match('/innerHTML|insertAdjacentHTML|outerHTML/', $linha) !== 1) {
                    continue;
                }
                preg_match_all($chamada, $linha, $m, \PREG_OFFSET_CAPTURE);
                foreach ($m[0] as [, $posicao]) {
                    if (preg_match('/\b(?:esc|escH|escapar|escapeHtml)\($/', substr($linha, 0, $posicao)) !== 1) {
                        $achados[$arquivo->getRelativePathname()] = ($achados[$arquivo->getRelativePathname()] ?? 0) + 1;
                        break;
                    }
                }
            }
        }

        ksort($achados);
        $esperado = self::CONFERIDOS;
        ksort($esperado);
        self::assertSame($esperado, $achados, 'innerHTML com BJ_T.t(chave, {param}) sem esc(): use BJ_T.th() ou esc() em volta do resultado.');
    }

    #[TestDox('BJ_T.th existe e escapa os parâmetros')]
    public function testThExiste(): void
    {
        $js = (string) file_get_contents(\dirname(__DIR__, 2) . '/public/js/bj-traducao.js');

        self::assertStringContainsString('th: th', $js);
        self::assertStringContainsString("'<': '&lt;'", $js);
    }
}
