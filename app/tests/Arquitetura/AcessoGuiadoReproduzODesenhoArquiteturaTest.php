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
        self::assertSame('{chamada}, {vindo} ao BlueJus', $pt['p1']['titulo']);
        self::assertSame('Agora o treinamento', $pt['p17']['titulo']);
        self::assertSame(['vindo_dr' => 'bem-vindo', 'vindo_dra' => 'bem-vinda', 'vindo_nome' => 'boas-vindas'], $pt['tratamento']);
        self::assertSame('ACESSO GUIADO, PASSO {n} DE {m}', $pt['passo']);
    }

    #[TestDox('a janela de escolha (3 níveis) tem os textos do desenho no catálogo (pt_BR e en) e o JS expõe BJGuia.escolher e trata [data-bj-guia]')]
    public function testJanelaDeEscolha(): void
    {
        $chaves = ['rotulo', 'titulo', 'texto', 'base_titulo', 'base_texto', 'av_titulo', 'av_texto', 'pro_titulo', 'pro_texto', 'selo_concluido',
            'selo_vezes', 'selo_parou', 'selo_nao_visto', 'selo_fases', 'continuar', 'comecar', 'ver_de_novo', 'escolher_modulo', 'nota', 'depois_da_base'];
        foreach (['pt_BR', 'en'] as $idioma) {
            $escolha = Yaml::parseFile(self::APP . '/translations/menu/messages+intl-icu.' . $idioma . '.yaml')['menu']['usuario']['guia']['escolha'];
            foreach ($chaves as $chave) {
                self::assertNotSame('', trim((string) ($escolha[$chave] ?? '')), "escolha.$chave $idioma");
            }
        }
        $pt = Yaml::parseFile(self::APP . '/translations/menu/messages+intl-icu.pt_BR.yaml')['menu']['usuario']['guia']['escolha'];
        self::assertSame('{chamada}, por onde começamos?', $pt['titulo']);
        self::assertSame('Os três ficam guardados no ponto em que você parar, e dá para voltar, pular e repetir quantas vezes quiser.', $pt['texto']);
        self::assertSame('PAROU NO {n}º', $pt['selo_parou']);
        self::assertSame('fica no seu perfil, em Acesso guiado', $pt['nota']);

        $js = $this->ler('public/js/acesso-guiado.js');
        self::assertMatchesRegularExpression('/window\.BJGuia = \{[^}]*escolher[^}]*\}/', $js);
        self::assertStringContainsString("closest('[data-bj-guia]')", $js);
        self::assertStringContainsString('data-guia-estado', $this->ler('templates/menu_usuario/_configuracoes.html.twig'));
        $css = $this->ler('public/css/acesso-guiado.css');
        foreach (['min(470px, 100%)', 'rgba(15, 32, 43, .5)', '0 18px 50px rgba(15, 32, 43, .4)', '#e4f3ec', '#1d6b52', '#fdf1dc', '#8a5a00', '#eef2f5', '#8296a3'] as $valor) {
            self::assertStringContainsString($valor, $css, $valor);
        }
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
