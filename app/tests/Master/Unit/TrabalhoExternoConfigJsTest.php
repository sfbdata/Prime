<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O trabalho-externo-config.js do painel do Master (seção Trabalho Externo, pedido do dono de 01/12/2026, M1.2):
 * lê e grava nas rotas do módulo, grava na hora e escapa o texto dinâmico.
 */
final class TrabalhoExternoConfigJsTest extends TestCase
{
    private static function js(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/master/trabalho-externo-config.js');
    }

    #[TestDox('Grava na hora pelo endpoint do parcial, com o valor anterior de volta se o servidor recusar')]
    public function testGravaNaHoraComReversao(): void
    {
        $js = self::js();

        self::assertStringContainsString("fetch(raiz.dataset.urlGravar, { method: 'POST'", $js);
        self::assertStringContainsString('if (reverter) reverter();', $js);
        // O motivo entra no estado na hora (a caixa remonta com o texto digitado) e grava meio segundo depois.
        self::assertStringContainsString('cfg.motivo = valor;', $js);
        self::assertStringContainsString('setTimeout(() => { gravar({ motivo: valor }); }, 500);', $js);
        // Alertas de vagas: o aviso que a tela dava ao ligar ou desligar o sininho.
        self::assertStringContainsString("'master.te.js.vagas.sino_ligado' : 'master.te.js.vagas.sino_desligado'", $js);
        self::assertStringNotContainsString('pushState', $js);
    }

    #[TestDox('A seção monta quando abre (evento mp:secao, chave te) ou já aberta pelo endereço')]
    public function testMontaAoAbrir(): void
    {
        $js = self::js();

        self::assertStringContainsString("if (e.detail && e.detail.sec === 'te') abrir();", $js);
        self::assertStringContainsString('/[#&]sec=te\\b/.test(location.hash)', $js);
    }

    #[TestDox('A caixa de vagas só aparece com a aba de vagas do Master (mesma condição do menu antigo)')]
    public function testVagasSoComAAba(): void
    {
        $js = self::js();

        self::assertStringContainsString('v && v.veAba && v.master && v.configuracao ? v.configuracao : null', $js);
        // Sem a aba, a caixa some; falha na leitura, a caixa fica e mostra o erro.
        self::assertStringContainsString('caixa.hidden = !vagas && !vagasFalhou;', $js);
        self::assertStringContainsString("T('master.te.js.erro_vagas')", $js);
    }

    #[TestDox('Todo texto dinâmico que entra por innerHTML passa por esc() e não há texto fixo de tela')]
    public function testEscapaOTextoESemTextoFixo(): void
    {
        $js = self::js();

        self::assertStringContainsString("data-valor=\"' + esc(valor) + '\"", $js);
        self::assertStringContainsString("value=\"' + esc(cfg.motivo || '') + '\"", $js);
        self::assertStringNotContainsString("\u{2014}", $js);
        self::assertSame(0, preg_match('/[\'"][A-ZÀ-Ý][a-zà-ÿ]+ [a-zà-ÿ ]+[\'"]/u', (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $js)), 'texto de tela vai no catálogo master.te.js');
    }
}
