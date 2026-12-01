<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Configurações globais > Tela de entrada (pedido do dono de 01/12, M1.2c): o JS grava nas mesmas rotas que a tela de
 * login usava, com o token `entrada_ajuste` no `_token`, e a tela de login não guarda mais as ferramentas do Master.
 */
#[CoversNothing]
final class ConfiguracoesEntradaJsTest extends TestCase
{
    private static function ler(string $caminho): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../' . $caminho);
    }

    #[TestDox('grava pelas rotas da tela de entrada, com o token no corpo, e repinta os links pela resposta')]
    public function testGravaNasRotasDeSempre(): void
    {
        $js = self::ler('public/js/master/configuracoes-entrada.js');

        self::assertStringContainsString("body: JSON.stringify(Object.assign(corpo, { _token: D.token }))", $js);
        self::assertStringContainsString('postar(form.dataset.url, corpo)', $js);
        self::assertStringContainsString('postar(D.urlDestinatario, { userId: Number(op.dataset.userId) })', $js);
        self::assertStringContainsString("{ acao: 'salvar', url: v }", $js);
        self::assertStringContainsString("{ acao: 'restaurar' }", $js);
        self::assertStringContainsString("form.dataset.oculto === '1' ? 'mostrar' : 'ocultar'", $js);
        self::assertStringContainsString('r.dados.links.forEach(', $js);
    }

    #[TestDox('sem texto fixo no JS: os textos chegam do parcial (data-t-*); sem travessão')]
    public function testSemTextoFixo(): void
    {
        $js = self::ler('public/js/master/configuracoes-entrada.js');

        self::assertStringNotContainsString("\u{2014}", $js);
        self::assertSame(0, preg_match('/[\'"][A-ZÀ-Ý][a-zà-ÿ]+ [a-zà-ÿ ]+[\'"]/u', (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $js)));
    }

    #[TestDox('a tela de login não tem mais a edição do link nem o "Quem recebe"')]
    public function testLoginSemFerramentasDoMaster(): void
    {
        $js = self::ler('public/js/auth/entrada.js');
        $css = self::ler('public/css/auth/entrada.css');

        foreach (['lgLk', 'lgDlg', 'tokens.ajuste', '/login/links/', '/login/suporte/destinatario', 'contextmenu'] as $sobra) {
            self::assertStringNotContainsString($sobra, $js, $sobra);
        }
        self::assertStringNotContainsString('.lg-lk', $css);
        self::assertStringNotContainsString('.lg-dlg', $css);
    }
}
