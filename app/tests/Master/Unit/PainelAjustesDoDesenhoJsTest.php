<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ajustes do painel do Master ao desenho "05 - Perfis 1.2 - VS 03.11.26" (versão de 01/12, pedido do Farlei M10.3),
 * conferidos pelo texto do painel.js (as seções se montam no navegador).
 */
final class PainelAjustesDoDesenhoJsTest extends TestCase
{
    private static function js(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/master/painel.js');
    }

    #[TestDox('Visão geral: Mapa, Faixa etária e só então Metas de divulgação; ícone do Blog bi-journal-text')]
    public function testOrdemEIcone(): void
    {
        $js = self::js();

        $idades = strpos($js, "'<div class=\"mp-card mp-idades\" id=\"mp-idades\"></div>'");
        $metas = strpos($js, "'<div id=\"mp-metas\"></div>'");
        self::assertNotFalse($idades);
        self::assertNotFalse($metas);
        self::assertLessThan($metas, $idades);
        self::assertStringContainsString("SECS.push(['blog', T('master.blog.js.secao'), 'bi-journal-text']);", $js);
    }

    #[TestDox('Planos: a faixa de 4 números do Convênio logo depois da faixa do Convênio, só com o convênio ligado')]
    public function testResumoDosPlanos(): void
    {
        $js = self::js();

        self::assertStringContainsString("+ (convenio ? resumoDosPlanos(ativas) : '')", $js);
        self::assertStringContainsString("['contas', num(ativas.length)], ['assinaturas', num(pagantes.length)], ['receita', reais(receita)], ['free_90', num(perto)],", $js);
        self::assertStringContainsString("c.espaco.planoCodigo === 'free' && c.espaco.percentual !== null && c.espaco.percentual >= 90", $js);
        self::assertStringContainsString("'<div><span>' + T('master.js.planos.resumo.' + k) + '</span><b>' + esc(v) + '</b>", $js);
    }
}
