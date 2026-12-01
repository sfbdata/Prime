<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O financeiro.js do painel do Master (seção Financeiro, pedido do Farlei de 01/12/2026): sub-aba no endereço,
 * volta à sub-aba que estava na tela e texto dinâmico sempre escapado.
 */
final class FinanceiroJsTest extends TestCase
{
    private static function js(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/master/financeiro.js');
    }

    #[TestDox('A sub-aba vai no endereço (&fin=) sem entrada nova no histórico e, sem &fin=, reabre a que estava na tela')]
    public function testSubAbaNoEndereco(): void
    {
        $js = self::js();

        self::assertStringContainsString("history.replaceState(null, '', (/[#&]sec=custos\\b/.test(sem) ? sem : '#aba=painel&sec=custos') + '&fin=' + aba);", $js);
        self::assertStringNotContainsString('pushState', $js);
        self::assertStringContainsString('mostrar(doEndereco || atual, !doEndereco && atual !== ABAS[0]);', $js);
        self::assertStringContainsString("if (e.detail && e.detail.sec === 'custos') abrir();", $js);
    }

    #[TestDox('Todo texto que entra por innerHTML passa por esc()')]
    public function testEscapaOTexto(): void
    {
        $js = self::js();

        self::assertStringContainsString("'<div class=\"fin-kpi\"><div class=\"fin-kpi-rotulo\">' + esc(rotulo)", $js);
        self::assertStringContainsString("'<div class=\"fin-res\"><div class=\"fin-res-rotulo\">' + esc(r) + '</div><div class=\"fin-res-valor ' + tom + '\">' + esc(v)", $js);
        self::assertStringContainsString("'<div class=\"fin-linha\"><b>' + esc(rot) + '</b><span>'", $js);
    }

    #[TestDox('Tela Contribuição: cada interruptor posta na rota do catálogo com o token no header e atualiza o resumo')]
    public function testInterruptoresDaTelaContribuicao(): void
    {
        $js = self::js();

        self::assertStringContainsString("fetch(ctb.dataset.url.replace('CHAVE', encodeURIComponent(b.dataset.finCtbChave)), {", $js);
        self::assertStringContainsString("'X-CSRF-Token': ctb.dataset.token", $js);
        self::assertStringContainsString("body: JSON.stringify(ligar ? { ativo: true } : { ativo: false, motivo: T('master.financeiro.js.ctb.motivo') }),", $js);
        self::assertStringContainsString("T('master.financeiro.js.ctb.resumo', { n: ligados, total: chaves.length })", $js);
    }
}
