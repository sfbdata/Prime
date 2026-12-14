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
            foreach (['passo', 'menor', 'maior', 'anterior', 'proximo', 'concluir', 'depois', 'nao', 'setas'] as $chave) {
                self::assertArrayHasKey($chave, $guia);
            }
        }
        $pt = Yaml::parseFile(self::APP . '/translations/menu/messages+intl-icu.pt_BR.yaml')['menu']['usuario']['guia'];
        self::assertSame('{chamada}, {vindo} ao BlueJus', $pt['p1']['titulo']);
        self::assertSame('Agora o treinamento', $pt['p17']['titulo']);
        self::assertSame(['vindo_dr' => 'bem-vindo', 'vindo_dra' => 'bem-vinda', 'vindo_nome' => 'boas-vindas'], $pt['tratamento']);
        self::assertSame('ACESSO GUIADO, PASSO {n} DE {m}', $pt['passo']);
        self::assertSame('setas do teclado navegam', $pt['setas']);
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

    #[TestDox('simulação de atendimento: 16 cenas numeradas e o fim, com texto, dica, pergunta e telas do desenho')]
    public function testCenasDaSimulacao(): void
    {
        foreach (['pt_BR', 'en'] as $idioma) {
            $guia = Yaml::parseFile(self::APP . '/translations/menu/messages+intl-icu.' . $idioma . '.yaml')['menu']['usuario']['guia'];
            for ($n = 1; $n <= 17; ++$n) {
                foreach (['nome', 'titulo', 'texto'] as $campo) {
                    self::assertNotSame('', trim((string) ($guia['cena']['c' . $n][$campo] ?? '')), "cena.c$n.$campo $idioma");
                }
                // Cena 1 (pergunta) e o fim não têm dica; as outras 15 têm.
                self::assertSame(!in_array($n, [1, 17], true), isset($guia['cena']['c' . $n]['dica']), "cena.c$n.dica $idioma");
            }
            foreach (['abrir_tela', 'aviso_tela'] as $chave) {
                self::assertNotSame('', trim((string) ($guia[$chave] ?? '')), "$chave $idioma");
            }
            foreach (['dr', 'dra', 'nome', 'chamar'] as $chave) {
                self::assertNotSame('', trim((string) ($guia['pergunta'][$chave] ?? '')), "pergunta.$chave $idioma");
            }
            self::assertStringContainsString('{chamada}', $guia['pergunta']['chamar']);
        }

        $pt = Yaml::parseFile(self::APP . '/translations/menu/messages+intl-icu.pt_BR.yaml')['menu']['usuario']['guia'];
        self::assertSame('Vamos treinar juntos, {nome}?', $pt['cena']['c1']['titulo']);
        self::assertSame('O trabalho se divide', $pt['cena']['c7']['titulo']);
        self::assertSame('Quem faz o quê', $pt['cena']['c7']['nome']);
        self::assertSame('Pronto, {chamada}', $pt['cena']['c17']['titulo']);
        self::assertStringStartsWith('{chamada}, Maria foi cobrada', $pt['cena']['c2']['texto']);
        self::assertSame('Este comando não está nesta tela. Use Abrir esta tela para ver o botão destacado no lugar certo.', $pt['aviso_tela']);
        self::assertSame('Vou te chamar de {chamada}. Dá para trocar depois, é só voltar nesta cena.', $pt['pergunta']['chamar']);
        self::assertSame('Só pelo nome', $pt['pergunta']['nome']);

        $js = $this->ler('public/js/acesso-guiado-cenas.js');
        self::assertSame(17, preg_match_all('/^\s+cena\(\d+,/m', $js), '17 cenas no desenho');
        self::assertStringContainsString("cena(1, null, null, { pergunta: 1, dica: null })", $js);
        self::assertStringContainsString("cena(17, null, null, { semNumero: 1, dica: null })", $js);
        // Cena sem tela no sistema continua, só sem "Abrir esta tela" (Peticionar abre de dentro da pasta; FinBlue é outro sistema).
        self::assertStringContainsString("cena(9, null,", $js);
        self::assertStringContainsString("cena(12, null,", $js);
        foreach (['B.extras.push', 'B.acoesAntes.push', 'B.acoesDoBalao.trat', 'B.acoesDoBalao.tela'] as $ponto) {
            self::assertStringContainsString($ponto, $js, $ponto);
        }

        $modal = $this->ler('templates/menu_usuario/_configuracoes.html.twig');
        self::assertMatchesRegularExpression('#js/acesso-guiado\.js\'\) \}\}" defer></script>\s*<script src="\{\{ asset\(\'js/acesso-guiado-cenas\.js\'\) \}\}" defer>#', $modal);
        foreach (["calculo: path('calculo_index')", "ponto: path('ponto_index')", "painel: path('dashboard_index')", "servicedesk: path('service_desk_index')"] as $tela) {
            self::assertStringContainsString($tela, $modal, $tela);
        }

        $css = $this->ler('public/css/acesso-guiado.css');
        foreach (['border-radius: 18px', '#e8f3f9', '#eef6f2', '3px solid #1d7a5f', '#1f4738', '#fff7e6', '3px solid #d99f14', '#6b4e07', 'line-height: 1.45'] as $valor) {
            self::assertStringContainsString($valor, $css, $valor);
        }
    }

    #[TestDox('o CSS do guia e do modal traz os valores literais do desenho (balão do bj-guia-v3.js: anel âmbar, pulso, bico, 446px)')]
    public function testValoresLiterais(): void
    {
        $guia = $this->ler('public/css/acesso-guiado.css');
        foreach (['min(446px, calc(100vw - 20px))', 'rgba(15, 32, 43, .58)', '0 0 0 9999px', 'border: solid #ffcf4a', 'border-radius: 5px', '0 0 0 4px rgba(255, 207, 74, .35)', '0 0 0 9px rgba(255, 207, 74, .18)', 'animation: bjgpulso 1.5s ease-in-out infinite', '@keyframes bjgpulso', '2147483300', 'transition: all .2s', 'border: 11px solid transparent', 'border: 1px solid #c9d6df; border-radius: 4px; background: #fff', 'color: #8296a3'] as $valor) {
            self::assertStringContainsString($valor, $guia, $valor);
        }
        foreach (['#6cc4ee', 'rgba(15, 32, 43, .55)', '430px'] as $antigo) {
            self::assertStringNotContainsString($antigo, $guia, $antigo);
        }
        $modal = $this->ler('public/css/configuracoes-usuario.css');
        foreach (['rgba(15, 32, 43, .45)', 'min(820px, 100%)', 'max-height: 90vh', 'width: 208px', 'min-height: 390px', '@media (max-width: 700px)', '#0a6fa0', 'letter-spacing: 1.4px', 'max-height: 300px', '2147483200'] as $valor) {
            self::assertStringContainsString($valor, $modal, $valor);
        }
    }

    #[TestDox('o balão tem bico nos quatro lados, preso a 18px das quinas, anel de 3px com folga de 6px e o rodapé "setas do teclado navegam"')]
    public function testBicoAnelERodape(): void
    {
        $js = $this->ler('public/js/acesso-guiado.js');
        self::assertStringContainsString("no('div', 'bjg-bico')", $js);
        self::assertStringContainsString("{ cima: [cx - 11, y - 11], baixo: [cx - 11, y + bh], esq: [x - 11, cy - 11], dir: [x + bw, cy - 11] }", $js);
        self::assertStringContainsString('x + 18', $js);
        self::assertStringContainsString('x + bw - 18', $js);
        self::assertStringContainsString("left: (r.left - 6) + 'px'", $js);
        self::assertStringContainsString("borderWidth: '3px'", $js);
        self::assertStringContainsString("t('menu.usuario.guia.setas')", $js);
        $css = $this->ler('public/css/acesso-guiado.css');
        foreach (['cima' => 'border-bottom-color: #fff', 'baixo' => 'border-top-color: #fff', 'esq' => 'border-right-color: #fff', 'dir' => 'border-left-color: #fff'] as $lado => $cor) {
            self::assertMatchesRegularExpression('/\[data-lado="' . $lado . '"\] \{ display: block; ' . preg_quote($cor, '/') . '/', $css, $lado);
        }
    }

    #[TestDox('o bloco ADMIN do menu lateral leva as cores do desenho bj-menu-v3.js')]
    public function testBlocoAdminDoMenu(): void
    {
        $css = $this->ler('public/css/app.css');
        foreach (['.pje-menu-list > li.pje-menu-admin { background: #f1f7fc; box-shadow: inset 3px 0 0 #9fcbe6; }', 'color: #0a5c86; border-top-color: #d6e0e7;', '.pje-menu-admin > .pje-menu-link.active { background: #dfeef8; }'] as $valor) {
            self::assertStringContainsString($valor, $css, $valor);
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
