<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O financeiro-service-desk.js (aba Service Desk do Financeiro do Master): token no header, valor em centavos, fila de
 * gravações, volta ao estado bom na falha e texto dinâmico sempre escapado.
 */
final class FinanceiroServiceDeskJsTest extends TestCase
{
    private static function js(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/master/financeiro-service-desk.js');
    }

    #[TestDox('toda gravação é POST JSON com o token no header e entra numa fila')]
    public function testGravacao(): void
    {
        $js = self::js();

        self::assertStringContainsString("method: 'POST',", $js);
        self::assertStringContainsString("'X-CSRF-Token': raiz.dataset.token", $js);
        self::assertStringContainsString('fila = fila.then(() => fetch(url, {', $js);
        self::assertStringContainsString("raiz.dataset.urlCobranca.replace('CHAVE', encodeURIComponent(chave.dataset.fsdChave))", $js);
        self::assertStringContainsString("urlDoServico(s.id) + '/excluir'", $js);
    }

    #[TestDox('o valor digitado em reais (vírgula aceita) viaja em centavos inteiros; valor inválido não é enviado')]
    public function testValorEmCentavos(): void
    {
        $js = self::js();

        self::assertStringContainsString("parseFloat(String(campo.value).replace(',', '.'))", $js);
        self::assertStringContainsString('if (!isFinite(v) || v < 0) { avisar(T(PREFIXO', $js);
        self::assertStringContainsString('{ valorCentavos: Math.round(v * 100) }', $js);
    }

    #[TestDox('na falha, avisa e redesenha com o último estado bom; na resposta, troca o estado pelo do servidor')]
    public function testFalhaDevolveOValorAnterior(): void
    {
        $js = self::js();

        // Na recusa, até o campo com foco (Enter sem sair do campo) volta ao último valor gravado.
        self::assertStringContainsString("if (!ok) { avisar(d.erro || T(PREFIXO + 'erro.gravar')); desenhar(true); return; }", $js);
        self::assertStringContainsString("}, () => { avisar(T(PREFIXO + 'erro.gravar')); desenhar(true); }));", $js);
        self::assertStringContainsString('if (forcar || campo !== document.activeElement) campo.value = valor;', $js);
        self::assertStringContainsString('estado = d;', $js);
    }

    #[TestDox('Todo texto que entra por innerHTML passa por esc()')]
    public function testEscapaOTexto(): void
    {
        $js = self::js();

        self::assertStringContainsString("value=\"' + esc(s.nome) + '\"", $js);
        self::assertStringContainsString("'>' + esc(T(PREFIXO + 'cobrado.' + u)) + '</option>'", $js);
        self::assertStringContainsString("esc(T(PREFIXO + 'servicos.' + (s.ofertado ? 'oferecido' : 'fora')))", $js);
    }

    #[TestDox('o filtro de situação roda no navegador e sobrevive ao redesenho; a data é montada como data local')]
    public function testFiltroDeSituacao(): void
    {
        $js = self::js();

        self::assertStringContainsString("campo.matches('[data-fsd-filtro]')", $js);
        self::assertStringContainsString('estado.atendimentos.filter(a => !filtro || a.situacao === filtro)', $js);
        self::assertStringContainsString("$('[data-fsd-atend-vazio]').hidden = vistos.length > 0;", $js);
        self::assertStringContainsString('F().data(new Date(a, m - 1, d))', $js);
        self::assertStringContainsString("esc(a.servico == null ? T(PREFIXO + 'atendimentos.recarga') : a.servico)", $js);
        self::assertStringContainsString("esc(a.conta)", $js);
    }
}
