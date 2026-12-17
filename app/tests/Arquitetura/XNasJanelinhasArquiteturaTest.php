<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Pedido M4 do dono (17/12): toda janelinha tem um X discreto, igual ao do aviso de cookies. Um teste por aviso: o botão
 * de fechar existe, é um button com aria-label e usa o estilo comum `.bj-x-popup` (fechar-janelas.css).
 */
final class XNasJanelinhasArquiteturaTest extends TestCase
{
    private const RAIZ = __DIR__ . '/../..';

    private static function ler(string $caminho): string
    {
        return (string) file_get_contents(self::RAIZ . '/' . $caminho);
    }

    /** @return iterable<string, array{string}> */
    public static function avisosEmTemplate(): iterable
    {
        yield 'manutenção' => ['templates/layout/_globais/aviso_manutencao.html.twig'];
        yield 'falha agendada' => ['templates/layout/_globais/aviso_falha_agendada.html.twig'];
        yield 'cota de envio' => ['templates/layout/_globais/aviso_cota_de_envio.html.twig'];
        yield 'espaço (escritório e pedidos)' => ['templates/layout/_globais/aviso_espaco.html.twig'];
    }

    #[DataProvider('avisosEmTemplate')]
    #[TestDox('aviso $arquivo: tem o botão de fechar com o estilo comum')]
    public function testAvisoTemBotaoDeFechar(string $arquivo): void
    {
        $twig = self::ler($arquivo);

        self::assertMatchesRegularExpression('/<button type="(button|submit)" class="[^"]*bj-x-popup[^"]*"[^>]*aria-label="[^"]+"/', $twig);
        self::assertStringContainsString('×</button>', $twig);
    }

    #[TestDox('aviso de espaço: os dois avisos (escritório e pedidos) têm o X')]
    public function testAvisoDeEspacoTemDoisX(): void
    {
        self::assertSame(2, substr_count(self::ler('templates/layout/_globais/aviso_espaco.html.twig'), 'class="ae-fechar bj-x-popup"'));
    }

    #[TestDox('falha agendada e cota: o X é submit do mesmo formulário do "Dispensar" (faz o mesmo, nada além)')]
    public function testXDosAvisosComDispensarEnviaOMesmoFormulario(): void
    {
        foreach (['aviso_falha_agendada', 'aviso_cota_de_envio'] as $nome) {
            $twig = self::ler('templates/layout/_globais/' . $nome . '.html.twig');
            $form = substr($twig, (int) strpos($twig, '<form'), (int) strpos($twig, '</form>') - (int) strpos($twig, '<form'));

            self::assertStringContainsString('af-dispensar', $form, $nome);
            self::assertStringContainsString('<button type="submit" class="bj-x-popup"', $form, $nome . ': o X fica dentro do formulário');
        }
    }

    #[TestDox('manutenção: o X só esconde nesta aba (sessionStorage), por texto do aviso')]
    public function testManutencaoFechaSoNaAba(): void
    {
        $js = self::ler('public/js/aviso-manutencao.js');

        self::assertStringContainsString('sessionStorage', $js);
        self::assertStringNotContainsString('localStorage', $js);
        self::assertStringNotContainsString('fetch(', $js, 'fechar nunca grava no servidor');
        self::assertStringContainsString('js/aviso-manutencao.js', self::ler('templates/layout/_globais/aviso_manutencao.html.twig'));
    }

    /** @return iterable<string, array{string}> */
    public static function avisosEmJs(): iterable
    {
        yield 'toast do Push' => ['public/js/push-toast.js'];
        yield 'aviso flutuante do Ponto' => ['public/js/ponto-aviso-flutuante.js'];
        yield 'aviso do lançador da Central' => ['public/js/central-flutuante.js'];
    }

    #[DataProvider('avisosEmJs')]
    #[TestDox('$arquivo: o aviso criado pelo JS leva o botão de fechar com o estilo comum')]
    public function testAvisoDoJsTemBotaoDeFechar(string $arquivo): void
    {
        $js = self::ler($arquivo);

        self::assertStringContainsString("document.createElement('button')", $js);
        self::assertStringContainsString("'bj-x-popup bj-x-popup--canto bj-x-popup--escuro'", $js);
        // Na Central e no Ponto o texto vem do catálogo; no Push ainda é fixo em português.
        self::assertMatchesRegularExpression("/setAttribute\\('aria-label', ('Fechar'|BJ_T\\.t\\('(moldura\\.js\\.central\\.fechar_aviso|comum\\.js\\.fechar)'\\))\\)/", $js);
    }

    #[TestDox('estilo comum: o X dos avisos repete o do aviso de cookies (13px, #7b93a2, 20px, sem fundo)')]
    public function testEstiloComumIgualAoDosCookies(): void
    {
        $css = self::ler('public/css/fechar-janelas.css');

        self::assertMatchesRegularExpression('/\.bj-x-popup \{[^}]*width: 20px; height: 20px;[^}]*background: none;[^}]*color: #7b93a2; font: 13px/s', $css);
        self::assertMatchesRegularExpression('/\.bjck-x \{[^}]*width: 20px; height: 20px;[^}]*color: #7b93a2; font-size: 13px;/s', self::ler('public/css/cookies.css'));
    }

    #[TestDox('a janela da campanha já tem o X (cp-jan-fechar), sem duplicar')]
    public function testCampanhaJaTemX(): void
    {
        self::assertStringContainsString('data-cp-a="fechar" aria-label="Fechar"', self::ler('templates/contribua/campanha/_janela.html.twig'));
    }
}
