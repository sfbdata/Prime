<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A dica do ícone sozinho da folha (folha limpa, 16/12/2026), em `public/js/ponto-dica.js`. O PHPUnit não executa
 * script: estes testes travam no texto as escolhas de que o toque no celular depende (o smoke no navegador é do dono).
 */
#[Group('ponto')]
#[CoversNothing]
final class PontoDicaJsTest extends TestCase
{
    #[TestDox('A dica aparece no mouse, no foco e no toque (clique que dá o foco), por delegação, uma por ícone')]
    public function testAbre(): void
    {
        $js = self::arquivo('public/js/ponto-dica.js');

        self::assertStringContainsString("trigger: 'hover focus'", $js);
        self::assertStringContainsString('|| dicaDe(icone)) {', $js, 'não cria a segunda dica');
        self::assertStringContainsString("document.addEventListener('mouseover', preparar);", $js);
        self::assertStringContainsString("document.addEventListener('focusin', preparar);", $js);
        self::assertMatchesRegularExpression("/addEventListener\('click'.{0,120}icone\.focus\(\);/s", $js);
        self::assertMatchesRegularExpression('/@media \(hover: none\) \{ \.pe-tab \.pe-dica \{ cursor: pointer; \} \}/', self::arquivo('public/css/ponto-eletronico.css'), 'sem isto o iPhone não gera o clique');
    }

    #[TestDox('A dica fecha ao tocar fora, com Esc e quando o ícone sai da tela')]
    public function testFecha(): void
    {
        $js = self::arquivo('public/js/ponto-dica.js');

        self::assertMatchesRegularExpression("/addEventListener\('touchstart'.{0,260}aberta\.blur\(\);\s+fechar\(\);/s", $js);
        self::assertMatchesRegularExpression("/evento\.key === 'Escape'\) \{\s+fechar\(\);/", $js);
        self::assertMatchesRegularExpression('/!document\.contains\(aberta\)\) \{\s+fechar\(\);/', $js);
    }

    #[TestDox('O parcial da folha carrega a dica sempre, também na ficha de quem saiu da equipe (sem exportar)')]
    public function testCarregadaForaDoExportar(): void
    {
        $twig = self::arquivo('templates/ponto/_folha_table.html.twig');

        self::assertMatchesRegularExpression('/\{% endif %\}\s+\{#[^#]*#\}\s+<script src="\{\{ asset\(\'js\/ponto-dica\.js\'\) \}\}">/', $twig);
    }

    private static function arquivo(string $caminho): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../' . $caminho);
    }
}
