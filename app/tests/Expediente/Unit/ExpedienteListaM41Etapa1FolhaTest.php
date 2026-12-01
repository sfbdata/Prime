<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use App\Tests\Support\CatalogoPtBr;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M4.1, etapa 1: lista do Expediente contra o desenho "03 - EXPEDIENTE - VS 30.10.26" (itens H1, H2, H3, H16, H17,
 * G2, G3, G4, D4, D5, D6 e I5). Lê o texto dos arquivos; a aparência é conferida no navegador pelo dono.
 */
final class ExpedienteListaM41Etapa1FolhaTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../';

    private static function ler(string $arquivo): string
    {
        return (string) file_get_contents(self::DIR . $arquivo);
    }

    private static function texto(string $chave): string
    {
        $no = CatalogoPtBr::carregar();
        foreach (explode('.', $chave) as $parte) {
            $no = $no[$parte];
        }

        return $no;
    }

    #[TestDox('H1: padding vertical das linhas 16/16/12/10 no modo normal; o compacto segue 7/7/4/2')]
    public function testPaddingDasLinhas(): void
    {
        $css = self::ler('public/css/expediente-lista.css');
        self::assertStringContainsString(':where(:not(.exp-demandas)) #tabelaPastas tbody td { padding: 16px 14px; }', $css);
        // As Demandas (desenho 15) seguem com 14px, 10px e 8px.
        self::assertStringContainsString("tbody td {\n    padding: 14px;", $css);
        self::assertMatchesRegularExpression('/:not\(\.exp-demandas\)\) #tabelaPastas tbody td:last-child \{ padding-top: 12px; padding-bottom: 12px; \}/', $css);
        self::assertStringContainsString('td.col-resp-tabela { padding-top: 10px; padding-bottom: 10px; }', $css);
        self::assertStringContainsString('tbody td.col-resp-tabela { padding-top: 8px; padding-bottom: 8px; }', $css);

        $css12 = self::ler('public/css/expediente-lista-12.css');
        self::assertStringContainsString('.pastas-view--compacto #tabelaPastas tbody td { padding-top: 7px; padding-bottom: 7px; }', $css12);
        self::assertStringContainsString('td[data-col="sit"] { padding-top: 4px; padding-bottom: 4px; }', $css12);
        self::assertStringContainsString('td[data-col="resp"] { padding-top: 2px; padding-bottom: 2px; }', $css12);
    }

    #[TestDox('H2 e H3: botão de republicar 22x22, margem direita 6px, ícone 16px, gap de 2px, contador de raio 4px')]
    public function testBotaoRepublicar(): void
    {
        $css = self::ler('public/css/expediente-compartilhar.css');
        self::assertMatchesRegularExpression('/:not\(\.exp-demandas\)\) \.exp-rp \{\s*width: 22px; height: 22px; margin-left: 0; margin-right: 6px;/s', $css);
        self::assertMatchesRegularExpression('/:not\(\.exp-demandas\)\) \.exp-rp \{[^}]*color: var\(--cp-rotulo\); font-size: 16px;/s', $css);
        self::assertStringContainsString('--cp-rotulo:       #4a6373;', $css);
        self::assertStringContainsString('--cp-verde:        #1e7b45;', $css);
        self::assertStringContainsString('--cp-hover-forte:  #3b8fc2;', $css);
        self::assertMatchesRegularExpression('/\.exp-rp:hover,\s*\.exp-body:where\(:not\(\.exp-demandas\)\) \.exp-rp:focus-visible \{ background: var\(--cp-hover-forte\); color: #fff;/', $css);
        self::assertMatchesRegularExpression('/:not\(\.exp-demandas\)\) \.exp-rp-n \{ border-radius: 4px; \}/', $css);
        // Tema escuro: o token novo tem o par.
        self::assertMatchesRegularExpression('/\[data-bs-theme="dark"\] \.exp-body \{[^}]*--cp-hover-forte:/s', $css);

        $css12 = self::ler('public/css/expediente-lista-12.css');
        self::assertStringContainsString('> .exp-nup-cel { column-gap: 2px; }', $css12);
        // M5.7 preservado: cadeado absoluto à esquerda e NUP nowrap.
        self::assertStringContainsString('> .exp-nup-cel > .exp-cadeado { position: absolute; left: -16px;', $css12);
        self::assertStringContainsString('td[data-col="nup"] { white-space: nowrap; }', $css12);
    }

    #[TestDox('H16 e H17: chip de marcador 26px transparente com chevron; sem marcador, etiqueta 24x24 raio 4 e chevron')]
    public function testChipDeMarcador(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        self::assertMatchesRegularExpression('/#tabelaPastas tbody \.exp-chip-marc \{[^}]*height: 26px; padding: 0 6px; gap: 6px; max-width: 170px; border-radius: 4px;[^}]*background: transparent !important; color: var\(--ex-texto-2\) !important;[^}]*font-size: 12px !important;/s', $css);
        self::assertStringContainsString('.exp-chip-marc:hover { background: var(--ex-chip-hover) !important;', $css);
        self::assertStringContainsString('.exp-chip-marc > .bi-folder-fill { flex: none; color: var(--mk-cor); }', $css);
        self::assertStringContainsString('.exp-chip-seta { flex: none; font-size: 11px; color: var(--ex-chev); margin-left: 4px; }', $css);
        self::assertMatchesRegularExpression('/\.exp-tag-caixa \{[^}]*width: 24px; height: 24px;[^}]*border: 1px solid var\(--ex-borda-etiqueta\); border-radius: 4px;/s', $css);
        self::assertStringContainsString('.exp-tag-vazio:hover { border-color: transparent; }', $css);

        $base = self::ler('public/css/expediente-lista.css');
        self::assertStringContainsString('--ex-chev:         #7b93a2;', $base);
        self::assertStringContainsString('--ex-chip-hover:   #dfeaf1;', $base);
        self::assertStringContainsString('--ex-borda-etiqueta: #d6e0e7;', $base);
        self::assertSame(2, substr_count($base, '--ex-chip-hover:'), 'claro e escuro');
        self::assertSame(2, substr_count($base, '--ex-borda-etiqueta:'), 'claro e escuro');
        self::assertSame(2, substr_count($base, '--ex-chev:'), 'claro e escuro');

        $twig = self::ler('templates/expediente/_lista.html.twig');
        self::assertStringContainsString('{% if desenhoExpediente ?? false %}<span class="exp-tag-caixa"><i class="bi bi-tag" aria-hidden="true"></i></span><i class="bi bi-chevron-down exp-chip-seta"', $twig);
        self::assertStringContainsString('{% if editaMarcadores and (desenhoExpediente ?? false) %}<i class="bi bi-chevron-down exp-chip-seta" aria-hidden="true"></i>{% endif %}', $twig);
    }

    #[TestDox('G2, G3 e G4: coluna "Réu/Parte" na tabela, no menu de colunas e no CSV, com as dicas do desenho')]
    public function testColunaReuParte(): void
    {
        self::assertSame('Réu/Parte', self::texto('expediente.lista.coluna.reu_parte'));
        self::assertSame('Réu/Parte', self::texto('expediente.js.lista.coluna.reu_parte'));
        self::assertSame('Réu ou parte contrária do cliente · clique para ordenar', self::texto('expediente.lista.coluna_dica.reu_parte'));
        self::assertSame('Réus/Partes: {reus}', self::texto('expediente.lista.reus_parte_dica'));
        // As Demandas (desenho 15) mantêm as chaves antigas.
        self::assertSame('Réu', self::texto('expediente.lista.coluna.reu'));
        self::assertSame('Réu', self::texto('expediente.js.lista.coluna.reu'));
        self::assertSame('Réus: {reus}', self::texto('expediente.lista.reus_dica'));

        $en = self::ler('translations/expediente/messages+intl-icu.en.yaml');
        self::assertStringContainsString('reu_parte: Defendant/Party', $en);
        self::assertStringContainsString("reus_parte_dica: 'Defendants/Parties: {reus}'", $en);

        $csv = self::ler('src/Expediente/Service/CsvDaListaDoExpediente.php');
        self::assertStringContainsString("'reu'     => 'Réu',", $csv);
        self::assertStringContainsString("ROTULO_REU_PARTE = 'Réu/Parte'", $csv);
    }

    #[TestDox('D4, D5 e D6: Recebidas sempre cinza, número de pendentes raio 4px #c0392b, hover próprio sem escala')]
    public function testBotaoRecebidas(): void
    {
        $css = self::ler('public/css/expediente-compartilhar.css');
        self::assertStringNotContainsString('exp-rc-btn--pend {', $css, 'o verde de pendência saiu');
        self::assertStringNotContainsString('--cp-rc-pend-bg', $css);
        self::assertMatchesRegularExpression('/\.exp-rc-n \{[^}]*border-radius: 4px; background: var\(--cp-rc-selo\)/s', $css);
        self::assertSame(2, substr_count($css, '--cp-rc-selo:      #c0392b;'), 'o mesmo vermelho no claro e no escuro');
        self::assertStringNotContainsString('#e05a4c', $css, 'o vermelho antigo do tema escuro saiu');
        self::assertMatchesRegularExpression('/\.exp-nova-pasta\.exp-rc-btn:hover,\s*\.exp-body \.exp-nova-pasta\.exp-rc-btn:focus-visible \{ background: var\(--cp-hover-forte\); color: #fff; transform: none; box-shadow: none; \}/', $css);
    }

    #[TestDox('I5: selo do "Quem colabora" no menu de contexto com raio 4px, 18px e #1e7b45')]
    public function testSeloQuemColabora(): void
    {
        $css = self::ler('public/css/expediente-compartilhar.css');
        self::assertMatchesRegularExpression('/\.exp-ctx \.exp-ctx-selo \{\s*min-width: 18px; height: 18px; padding: 0 5px; border-radius: 4px; background: var\(--cp-verde\)/', $css);
    }

    #[TestDox('Texto novo sem travessão')]
    public function testSemTravessao(): void
    {
        foreach (['public/css/expediente-lista-12.css', 'public/css/expediente-compartilhar.css'] as $arq) {
            self::assertStringNotContainsString('—', self::ler($arq), $arq);
        }
    }
}
