<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M4.1, etapa 5: responsivo da lista (itens G7, G9 e B8 do desenho "03 - EXPEDIENTE - VS 30.10.26", dc L.42-44,
 * L.62 e L.213). Substitui o AUD-29 de 19/10 no Expediente. Lê o texto dos arquivos; a aparência é conferida no
 * navegador pelo dono. Minhas Demandas (desenho 15, que não mudou) fica com os cortes por janela de antes.
 */
final class ExpedienteListaM41Etapa5FolhaTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../';
    private const F = '.exp-body:where(:not(.exp-demandas))';

    private static function css(string $arquivo): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) file_get_contents(self::DIR . 'public/css/' . $arquivo));
    }

    #[TestDox('G7: o contêiner é a caixa da tabela e as colunas somem aos 960 (Responsável), 780 (Metas) e 620px (Ação)')]
    public function testColunasPorContainer(): void
    {
        $css = self::css('expediente-lista-12.css');
        $f   = self::F;
        self::assertStringContainsString($f . ' .pastas-tabela-wrap { container-type: inline-size; container-name: bjtab; }', $css);
        self::assertStringContainsString('@container bjtab (max-width: 960px) {', $css);
        self::assertStringContainsString('@container bjtab (max-width: 780px) {', $css);
        self::assertStringContainsString('@container bjtab (max-width: 620px) {', $css);
        self::assertMatchesRegularExpression('/@container bjtab \(max-width: 960px\) \{[^@]*\[data-col="resp"\] \{ display: none; \}/', $css);
        self::assertMatchesRegularExpression('/@container bjtab \(max-width: 780px\) \{[^@]*\[data-col="metas"\] \{ display: none; \}/', $css);
        self::assertMatchesRegularExpression('/@container bjtab \(max-width: 620px\) \{[^@]*\[data-col="acao"\] \{ display: none; \}/', $css);
        // O Réu nunca some pelo contêiner e as porcentagens que ficam voltam a somar 100%.
        self::assertStringNotContainsString($f . ' #tabelaPastas [data-col="reu"] { display: none; }', $css);
        self::assertStringContainsString('col[data-col="cliente"] { width: 32.8% !important; }', $css);
        self::assertStringContainsString('col[data-col="marc"] { width: 25.4% !important; }', $css);
    }

    #[TestDox('G9/B8: até 900px a tabela tem 900px e rola de lado, o cabeçalho não acompanha a rolagem, corpo e título ficam mais justos')]
    public function testAte900(): void
    {
        $css = self::css('expediente-lista-12.css');
        $f   = self::F;
        $pos = strpos($css, '@media (max-width: 900px) { ' . $f . ' .app-content-header');
        self::assertNotFalse($pos);
        $bloco = substr($css, $pos);
        self::assertStringContainsString($f . ' section.content-header { padding-top: 16px; }', $bloco);
        self::assertStringContainsString('{ padding-left: 12px; padding-right: 12px; }', $bloco);
        self::assertStringContainsString($f . ' .app-content { padding-left: 10px; padding-right: 10px; padding-bottom: 24px; }', $bloco);
        self::assertStringContainsString($f . ' section.content { padding-top: 12px; }', $bloco);
        self::assertStringContainsString('#expedienteSidebar) { gap: 12px; }', $bloco);
        self::assertStringContainsString($f . ' #tabelaPastas { min-width: 900px; }', $bloco);
        self::assertStringContainsString($f . ' #tabelaPastas thead { position: static; transform: none !important; }', $bloco);
    }

    #[TestDox('Minhas Demandas não é atingida: cortes antigos só sob .exp-demandas e nada do novo vale nelas')]
    public function testDemandasFicaComoEstava(): void
    {
        $css = self::css('expediente-lista.css');
        self::assertStringNotContainsString('.exp-body #tabelaPastas { min-width: 742px; }', $css);
        self::assertStringContainsString('@media (max-width: 900px) { .exp-body.exp-demandas #tabelaPastas { min-width: 742px; }', $css);
        self::assertStringContainsString('@media (max-width: 768px) { .exp-body.exp-demandas #tabelaPastas { min-width: 452px; }', $css);

        $novo = substr(self::css('expediente-lista-12.css'), (int) strpos(self::css('expediente-lista-12.css'), 'Responsivo do desenho 03 de 01/12'));
        self::assertStringNotContainsString('.exp-body #tabelaPastas', $novo, 'toda regra nova sai de fora das Demandas');
        self::assertStringNotContainsString('.exp-body .pastas-tabela-wrap', $novo);

        $t = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(self::DIR . 'templates/expediente/_lista.html.twig'));
        self::assertStringContainsString('@media (max-width: 900px) { .exp-demandas .col-acao-tabela,', $t);
        self::assertStringContainsString('@media (max-width: 768px) { .exp-demandas .col-marc-tabela { display: none; } }', $t);
    }
}
