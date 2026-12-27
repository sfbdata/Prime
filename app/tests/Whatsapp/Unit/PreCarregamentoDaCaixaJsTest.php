<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Support\CatalogoPtBr;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Pré-carregamento da caixa do WhatsApp (spec whatsapp-api-oficial-1812, A10; desenho 22, C33, L1203, L1204 e L1219),
 * lido como FOLHA: sem navegador no PHPUnit, prova-se o contrato do precarga.js e do central.js com o desenho e com a
 * regra de nada de conversa no navegador.
 */
#[CoversNothing]
final class PreCarregamentoDaCaixaJsTest extends TestCase
{
    private const RAIZ = __DIR__ . '/../../../';

    private static function arquivo(string $caminho): string
    {
        return (string) file_get_contents(self::RAIZ . $caminho);
    }

    #[TestDox('precarga.js: window.BJWA do desenho, chave bj-wa-cache, renova a cada 30 min e só guarda hora, origem, ciclos e dono')]
    public function testPrecarga(): void
    {
        $js = self::arquivo('public/js/whatsapp/precarga.js');

        self::assertStringContainsString("var CHAVE = 'bj-wa-cache';", $js);
        self::assertStringContainsString('var RENOVAR_MS = 30 * 60 * 1000;', $js);
        self::assertStringContainsString('window.BJWA = { preload: preload, quando: quando };', $js);
        self::assertStringContainsString("JSON.stringify({ em: agora, por: origem || 'entrada', ciclos: ciclos, dono: dono, tentouEm: agora })", $js);
        self::assertStringContainsString("{ dono: dono, tentouEm: agora }", $js);
        self::assertSame(2, substr_count($js, 'setItem('), 'só se grava o objeto da hora (a marca e a tentativa)');
        self::assertLessThan((int) strpos($js, 'fetch(url'), (int) strpos($js, 'tentouEm: agora }))'), 'a tentativa é gravada antes da consulta');
        self::assertStringNotContainsString('r.json()', $js, 'a resposta da lista não é lida nem guardada');
        self::assertStringContainsString("a.dono === dono", $js, 'outra pessoa no mesmo navegador não herda a hora');
        self::assertStringContainsString("document.querySelector('[data-whatsapp-central]')", $js, 'na central quem marca é ela');
    }

    #[TestDox('central.js: splash rápido com menos de 1 h, a lista carregada remarca a hora e o topo mostra "atualizada às HH:MM"')]
    public function testCentral(): void
    {
        $js = self::arquivo('public/js/whatsapp/central.js');

        self::assertStringContainsString('Date.now() - caixaEm < 3600000', $js);
        self::assertStringContainsString("splash.classList.add('waLoadRap')", $js);
        self::assertStringContainsString('txt.textContent = splash.dataset.textoRapido', $js);
        self::assertStringContainsString("window.BJWA.preload('central')", $js);
        self::assertStringContainsString("replace('{hora}', hm)", $js);
        $primeiraLista = strpos($js, "mostrarPainel(false);\n  pintarLista();\n  carregarLista();");
        self::assertNotFalse($primeiraLista, 'a primeira lista sai no fim da inicialização');
        self::assertLessThan($primeiraLista, (int) strpos($js, 'const caixaEm'), 'a hora é lida antes de a primeira lista remarcá-la');
    }

    #[TestDox('CSS e catálogo: .waCache do desenho (12px #5b7383) e os textos de F07 em pt_BR e en')]
    public function testCssECatalogo(): void
    {
        self::assertStringContainsString('.wa-tela .waCache { font-size: 12px; color: #5b7383; }', self::arquivo('public/css/whatsapp.css'));

        $pt = CatalogoPtBr::carregar()['whatsapp']['topo'] ?? [];
        self::assertSame('Caixa carregada na entrada do sistema', $pt['cache'] ?? null);
        self::assertSame(' · atualizada às {hora}', $pt['cache_atualizada'] ?? null);
        $en = Yaml::parseFile(self::RAIZ . 'translations/whatsapp/messages+intl-icu.en.yaml')['whatsapp']['topo'] ?? [];
        self::assertSame(array_keys($pt), array_keys($en));
        self::assertStringContainsString('{hora}', (string) ($en['cache_atualizada'] ?? ''));
    }
}
