<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Linha do tempo da pasta conforme a versão atual do desenho 02 EXPEDIENTES (VS 31.10.26 republicado). */
final class PastaLinhaDoTempoDesenhoAtualCssTest extends TestCase
{
    private function css(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/public/css/pasta-andamento.css');
    }

    #[TestDox('A faixa só reserva 150px à direita quando há carimbo da situação no palco (fasesMr)')]
    public function testMargemSoComCarimbo(): void
    {
        $css = $this->css();

        self::assertMatchesRegularExpression('/\.ps-and \{[^}]*margin: 4px 0 0 0;[^}]*transition: margin \.4s ease;/', $css);
        self::assertStringContainsString('.ps-cab-palco:has(> .ps-cab-selo) > .ps-and { margin-right: 150px; }', $css);
        self::assertStringNotContainsString('margin: 4px 150px 0 0', $css);
    }

    #[TestDox('Cada fase tem no máximo 96px e o contador de registros tem canto de 4px')]
    public function testFaseEContador(): void
    {
        $css = $this->css();

        self::assertMatchesRegularExpression('/\.ps-and-fase \{[^}]*min-width: 86px; max-width: 96px;/', $css);
        self::assertMatchesRegularExpression('/\.ps-and-n \{[^}]*border-radius: 4px;/', $css);
    }

    #[TestDox('Últimos acontecimentos: fita sem barra de rolagem e setas de 26x28 que esmaecem a .3 quando desligadas')]
    public function testFitaESetas(): void
    {
        $css = $this->css();

        self::assertMatchesRegularExpression('/\.ps-and-hist-rol \{[^}]*scrollbar-width: none;[^}]*scroll-behavior: smooth;/', $css);
        self::assertStringContainsString('.bjHistRol::-webkit-scrollbar { display: none; }', $css);
        self::assertMatchesRegularExpression('/\.ps-and-hist-seta \{[^}]*width: 26px; height: 28px;/', $css);
        self::assertMatchesRegularExpression('/\.ps-and-hist-seta:disabled \{[^}]*opacity: \.3;/', $css);
        self::assertMatchesRegularExpression('/\.ps-and-hist-seta:hover \{ background: #e5f1f7; color: #0a6fa0; \}/', $css);
    }
}
