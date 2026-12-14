<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * PR 9c: o JavaScript da Central de envios com a Central do Med, lido no texto dos scripts (o container não tem node; o
 * `node --check` roda no host). Sem `data-central="med"` nada muda: cada peça só age com a marca.
 */
#[CoversNothing]
final class CentralDoMedNoComercialJsTest extends TestCase
{
    private static function script(string $nome): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/master/' . $nome);
    }

    #[TestDox('O envio da campanha leva central "med" só na raiz marcada, e nunca no modo venda')]
    public function testEnvio(): void
    {
        $js = self::script('comercial-campanha.js');
        self::assertStringContainsString("const CENTRAL_DO_MED = MODO === 'com' && caixa.dataset.central === 'med';", $js);
        self::assertStringContainsString("CENTRAL_DO_MED ? { central: 'med' } : {}", $js);
        self::assertSame(1, substr_count($js, "{ central: 'med' }"), 'só o envio leva a central; a contagem e a edição não');
    }

    #[TestDox('O teste leva secao "med" na raiz marcada e continua mandando "ind" no modo venda')]
    public function testTeste(): void
    {
        $js = self::script('comercial-teste.js');
        self::assertStringContainsString("caixa.dataset.central === 'med' && caixa.dataset.modo !== 'venda'", $js);
        self::assertStringContainsString("{ secao: 'med' }", $js);
        self::assertStringContainsString("caixa.dataset.modo === 'venda' ? { secao: 'ind' } : {}", $js);
    }

    #[TestDox('O Relatório med abre com a seção Comercial (evento e hash), abre no editor e pede a lista com secao med')]
    public function testRelatorio(): void
    {
        $js = self::script('comercial-relatorio.js');
        self::assertStringContainsString("const secaoDoPainel = secao === 'med' ? 'com' : secao;", $js);
        self::assertStringContainsString("e.detail.sec === secaoDoPainel && !carregado", $js);
        self::assertStringContainsString("'[#&]sec=' + secaoDoPainel", $js);
        self::assertStringContainsString("const noEditor = secaoDoPainel === 'com';", $js);
        self::assertStringContainsString('p: String(estado.p), secao })', $js, 'a lista leva a seção `med` como está');
        self::assertStringNotContainsString("secao === 'com'", $js, 'nada de `com` fixo que deixe o Med de fora');
    }
}
