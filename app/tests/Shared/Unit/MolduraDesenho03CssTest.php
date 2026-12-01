<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Moldura global (cabeçalho e abas) contra o desenho "03 - EXPEDIENTE - VS 30.10.26" de 01/12:
 * cabeçalho 61px, abas 43px, hambúrguer 40x40 com borda de 2px, logo de 30px.
 */
final class MolduraDesenho03CssTest extends TestCase
{
    private function css(): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(__DIR__ . '/../../../public/css/app.css'));
    }

    private function corpo(string $seletor): string
    {
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $this->css(), $m, PREG_SET_ORDER);
        foreach ($m as [, $seletores, $corpo]) {
            $lista = array_map(static fn (string $s): string => trim((string) preg_replace('/\s+/', ' ', $s)), explode(',', $seletores));
            if (in_array($seletor, $lista, true)) {
                return (string) preg_replace('/\s+/', ' ', $corpo);
            }
        }

        return '';
    }

    #[Test]
    public function alturasDoCabecalhoEDasAbas(): void
    {
        self::assertMatchesRegularExpression('/--header-height:\s*61px;/', $this->css());
        self::assertMatchesRegularExpression('/--subnav-height:\s*43px;/', $this->css());
    }

    #[Test]
    public function botaoDoMenuTem40x40ComBordaDe2px(): void
    {
        $base = $this->corpo('.sidebar-toggle-btn');
        self::assertStringContainsString('width: 40px;', $base);
        self::assertStringContainsString('height: 40px;', $base);
        self::assertStringContainsString('margin-left: -8px;', $base);
        self::assertStringContainsString('border: 2px solid transparent;', $base);
        self::assertStringContainsString('font-size: 21px;', $base);
        $aberto = $this->corpo('.sidebar-toggle-btn[aria-expanded="true"]');
        self::assertStringContainsString('rgba(0,0,0,.28)', $aberto);
        self::assertStringContainsString('border-color: #fff;', $aberto);
    }

    #[Test]
    public function linkDaAbaSegueOPaddingDoDesenho(): void
    {
        $link = $this->corpo('.navtop-subnav-link');
        self::assertStringContainsString('padding: 14px 12px 11px;', $link);
        self::assertStringContainsString('font-size: 12px;', $link);
        self::assertStringContainsString('letter-spacing: .2px;', $link);
    }

    #[Test]
    public function abaAtivaEHoverNoAzulDoDesenho(): void
    {
        // dc L78-80: ativa `color:#0a6fa0; border-bottom:3px solid #0a6fa0`; hover `color:#0a6fa0`.
        self::assertStringContainsString('color: #0a6fa0 !important; border-bottom-color: #0a6fa0;', $this->corpo('.navtop-subnav-link:hover'));
        self::assertStringContainsString('color: #0a6fa0 !important; border-bottom-color: #0a6fa0;', $this->corpo('.navtop-subnav-link.active'));
    }

    #[Test]
    public function logoDoCabecalhoTem30pxENaoTem32px(): void
    {
        $base = (string) file_get_contents(__DIR__ . '/../../../templates/base.html.twig');
        self::assertStringContainsString('class="navtop-brand-logo" style="height:30px;"', $base);
        self::assertStringNotContainsString('class="navtop-brand-logo" style="height:32px;"', $base);
    }

    #[Test]
    public function barraDeAbasTemGapESombraDoDesenhoEParNoTemaEscuro(): void
    {
        $barra = $this->corpo('.navtop-subnav');
        self::assertStringContainsString('gap: 6px;', $barra);
        self::assertStringContainsString('box-shadow: 0 2px 4px rgba(18,36,47,.06);', $barra);
        self::assertStringContainsString('box-shadow', $this->corpo('html[data-bs-theme="dark"] .navtop-subnav'));
        self::assertStringContainsString('border-bottom: 3px solid transparent;', $this->corpo('.navtop-subnav-link'));
    }

    #[Test]
    public function painelDeAcessoRestritoDoPerfilSegueAAlturaDoCabecalho(): void
    {
        $perfis = (string) file_get_contents(__DIR__ . '/../../../public/css/perfis.css');
        self::assertStringContainsString('inset: var(--header-height) 0 0 0', $perfis);
    }

    #[Test]
    public function abasComDicaNoCatalogoEmPtBrEEn(): void
    {
        foreach (['pt_BR', 'en'] as $idioma) {
            $yaml = (string) file_get_contents(__DIR__ . '/../../../translations/moldura/messages+intl-icu.' . $idioma . '.yaml');
            foreach (['dica_minhas_metas', 'dica_push_processual', 'dica_assinatura', 'dica_agenda', 'dica_trabalho_externo'] as $chave) {
                self::assertStringContainsString($chave . ':', $yaml, $idioma . ' ' . $chave);
            }
        }
        // A barra sai de menu_usuario/_atalhos_topo.html.twig (M12.1: ordem e marcas por pessoa); as 5 dicas moram lá.
        $atalhos = (string) file_get_contents(__DIR__ . '/../../../templates/menu_usuario/_atalhos_topo.html.twig');
        self::assertSame(5, substr_count($atalhos, "dica: 'moldura.cabecalho.subnav.dica_"));
        self::assertStringContainsString('data-tip="{{ _b.dica|trans }}"', $atalhos);
    }
}
