<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Clique direito do Voto (desenho "18 - Voto - VS 09.12.26", kCtx): a linha marcada com data-voto-menu-linha abre o
 * menu de três pontos dela no clique direito; linha sem menu deixa o menu do navegador. As telas marcam as linhas que o
 * desenho marca: Acompanhar, cartão da aba Votar e linha da pauta na gestão.
 */
#[CoversNothing]
final class VotoMenuCliqueDireitoArquiteturaTest extends TestCase
{
    private const APP = __DIR__ . '/../..';

    #[TestDox('voto-menu.js ouve contextmenu na linha (fora de link, campo e do menu aberto), só intercepta com item no menu e abre pela mesma função do botão')]
    public function testJsAbreOMenuNoCliqueDireito(): void
    {
        $js = (string) file_get_contents(self::APP . '/public/js/voto-menu.js');
        self::assertMatchesRegularExpression(
            "#addEventListener\\('contextmenu', function \\(ev\\) \\{\\s*if \\(!ev\\.target\\.closest \\|\\| ev\\.target\\.closest\\('a\\[href\\], input, textarea, select, \\.vKm'\\)\\) \\{ return; \\}\\s*var linha = ev\\.target\\.closest\\('\\[data-voto-menu-linha\\]'\\);\\s*var menu = linha \\? linha\\.querySelector\\('\\[data-voto-menu\\]'\\) : null;\\s*if \\(!menu \\|\\| !itens\\(menu\\)\\.length\\) \\{ return; \\}\\s*ev\\.preventDefault\\(\\);\\s*ev\\.stopPropagation\\(\\);\\s*abrir\\(menu\\);#",
            $js,
        );
    }

    #[TestDox('as três linhas do desenho levam data-voto-menu-linha')]
    public function testLinhasMarcadas(): void
    {
        foreach ([
            'templates/voto/assembleia/_acompanhar.html.twig' => '<div class="vLin voto-aco-linha" data-pauta="{{ linha.p.id }}" data-voto-menu-linha>',
            'templates/voto/assembleia/_votar.html.twig' => '<div class="vH voto-votar-faixa" data-voto-menu-linha>',
            'templates/voto/assembleia/_pauta_linha.html.twig' => '<div class="voto-pauta-topo" data-voto-menu-linha>',
        ] as $arquivo => $linha) {
            self::assertStringContainsString($linha, (string) file_get_contents(self::APP . '/' . $arquivo), $arquivo);
        }
    }
}
