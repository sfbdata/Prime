<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Acesso guiado (M11.1, desenho bj-guia.js) e modal Configurações (M12.1): lê o texto dos arquivos para provar que
 * os 17 passos do desenho estão no JS e no catálogo (pt_BR e en), que os valores literais do desenho estão no CSS e
 * que a API pública pedida existe. Que o balão aparece e acerta o alvo é o smoke do dono.
 */
#[CoversNothing]
final class AcessoGuiadoReproduzODesenhoArquiteturaTest extends TestCase
{
    private const APP = __DIR__ . '/../..';

    #[TestDox('o JS do guia lista os 17 passos do desenho, em ordem, e expõe BJGuia.abrir e fechar')]
    public function testPassosEApi(): void
    {
        $js = $this->ler('public/js/acesso-guiado.js');
        $achou = preg_match('/const PASSOS = \[(.*?)\n  \];/s', $js, $bloco);
        self::assertSame(1, $achou);
        preg_match_all('/,\s*(\d+)\]/', $bloco[1], $numeros);
        self::assertSame(range(1, 17), array_map('intval', $numeros[1]));
        self::assertMatchesRegularExpression('/window\.BJGuia = \{[^}]*abrir[^}]*fechar[^}]*\}/', $js);
        self::assertStringContainsString("sessionStorage.setItem('bj-guia-depois'", $js);
        self::assertStringContainsString('2500', $js);
        self::assertStringContainsString('data-guia-auto', $js);
    }

    #[TestDox('o catálogo do menu (pt_BR e en) tem título e texto dos 17 passos e as 3 frases de rodapé do balão')]
    public function testCatalogo(): void
    {
        foreach (['pt_BR', 'en'] as $idioma) {
            $guia = Yaml::parseFile(self::APP . '/translations/menu/messages+intl-icu.' . $idioma . '.yaml')['menu']['usuario']['guia'];
            for ($n = 1; $n <= 17; ++$n) {
                self::assertNotSame('', trim((string) ($guia['p' . $n]['titulo'] ?? '')), "p$n titulo $idioma");
                self::assertNotSame('', trim((string) ($guia['p' . $n]['texto'] ?? '')), "p$n texto $idioma");
            }
            foreach (['passo', 'menor', 'maior', 'anterior', 'proximo', 'concluir', 'depois', 'nao'] as $chave) {
                self::assertArrayHasKey($chave, $guia);
            }
        }
        $pt = Yaml::parseFile(self::APP . '/translations/menu/messages+intl-icu.pt_BR.yaml')['menu']['usuario']['guia'];
        self::assertSame('Boas-vindas ao BlueJus', $pt['p1']['titulo']);
        self::assertSame('ACESSO GUIADO, PASSO {n} DE {m}', $pt['passo']);
    }

    #[TestDox('o CSS do guia e do modal traz os valores literais do desenho')]
    public function testValoresLiterais(): void
    {
        $guia = $this->ler('public/css/acesso-guiado.css');
        foreach (['min(430px, calc(100vw - 20px))', 'rgba(15, 32, 43, .55)', '0 0 0 9999px', '#6cc4ee', '2147483300', 'transition: all .18s'] as $valor) {
            self::assertStringContainsString($valor, $guia, $valor);
        }
        $modal = $this->ler('public/css/configuracoes-usuario.css');
        foreach (['rgba(15, 32, 43, .45)', 'min(560px, 100%)', '#0a6fa0', 'letter-spacing: 1.4px', 'max-height: 300px', '2147483200'] as $valor) {
            self::assertStringContainsString($valor, $modal, $valor);
        }
    }

    #[TestDox('o JS do modal expõe BJConfig.abrir e fechar, grava com o cabeçalho X-CSRF-Token e manda atalhos null para restaurar')]
    public function testModalJs(): void
    {
        $js = $this->ler('public/js/configuracoes-usuario.js');
        self::assertMatchesRegularExpression('/window\.BJConfig = \{[^}]*abrir[^}]*fechar[^}]*\}/', $js);
        self::assertStringContainsString("'X-CSRF-Token'", $js);
        self::assertStringContainsString('{ atalhos: null }', $js);
    }

    private function ler(string $relativo): string
    {
        $caminho = self::APP . '/' . $relativo;
        self::assertFileExists($caminho);

        return (string) file_get_contents($caminho);
    }
}
