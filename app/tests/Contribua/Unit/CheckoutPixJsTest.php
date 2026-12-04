<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Pix recorrente no checkout (desenho 08 v136, coMeios/coPixIni/coPixAg) e na caixa "Compra de espaço" do Master: textos e
 * comportamentos que só o navegador exercita, travados no código-fonte (o smoke na tela é do Samuel).
 */
#[CoversNothing]
final class CheckoutPixJsTest extends TestCase
{
    private static function arquivo(string $caminho): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../' . $caminho);
    }

    #[TestDox('O JS do checkout: cartão ao abrir, Pix com documento de 11 ou 14 dígitos, forma=pix, QR por data URL e cópia do código')]
    public function testJsDoCheckout(): void
    {
        $js = self::arquivo('public/js/contribua-checkout.js');

        self::assertStringContainsString("const pixLiberado = modal.dataset.pix === '1';", $js);
        self::assertStringContainsString("let meio = 'cartao';", $js);
        self::assertStringContainsString("meio = 'cartao';\n        passoDoPix = 1;", $js, 'abrir() volta ao cartão e ao passo 1');
        self::assertStringContainsString("'Autorizar Pix de '", $js);
        self::assertStringContainsString("'Assinar por '", $js, 'o cartão continua "Assinar por R$ X/mês"');
        self::assertStringContainsString("erro('Informe o CPF ou CNPJ do pagador.');", $js);
        self::assertStringContainsString("forma: 'pix'", $js);
        self::assertStringContainsString("'data:image/png;base64,' + qr.imagem", $js);
        self::assertStringContainsString("'Copiar código Pix'", $js);
        self::assertStringContainsString("'Código copiado'", $js);
        self::assertStringContainsString("'Não foi possível gerar o QR agora. Tente de novo em instantes.'", $js);
        self::assertStringContainsString('tentativa >= 3', $js, 'até 3 pedidos do QR');
        self::assertStringContainsString('}, 2000);', $js, 'de 2 em 2 segundos');
        self::assertStringContainsString("replace(/\\/0\\/pix\$/, '/' + pedidoDoPix + '/pix')", $js);
        self::assertStringContainsString("pix() ? 'por Pix' : 'no cartão'", $js, 'coluna esquerda (Q4)');
        self::assertStringContainsString("$('[data-co-pagar]', modal).hidden = pix() && passoDoPix === 2;", $js, 'coBtnVis: o botão some no passo 2');
        self::assertStringContainsString('mostrarSucesso(true);', $js, '"Já autorizei no banco" vai ao Pagamento enviado');
        self::assertStringNotContainsString('Demonstração de tela', $js);
    }

    #[TestDox('O JS do checkout mantém as letras do CNPJ novo no campo e avisa que o pagamento ainda não as aceita')]
    public function testCnpjComLetrasNoJs(): void
    {
        $js = self::arquivo('public/js/contribua-checkout.js');
        $twig = self::arquivo('templates/contribua/_checkout.html.twig');

        self::assertStringContainsString("const MSG_CNPJ_COM_LETRAS = 'O pagamento ainda não aceita CNPJ com letras. Use o CPF do responsável pelo escritório.';", $js);
        self::assertStringContainsString("mascarar('[data-pix-documento]', (v) => soAlfanumerico(v).slice(0, 14));", $js);
        self::assertStringContainsString("mascarar('[data-cartao-documento]', (v) => soAlfanumerico(v).slice(0, 14));", $js);
        self::assertGreaterThanOrEqual(3, substr_count($js, 'erro(MSG_CNPJ_COM_LETRAS);'), 'ao sair do campo, no Pix e no cartão');
        self::assertStringNotContainsString('data-pix-documento inputmode="numeric"', $twig, 'letras precisam do teclado completo');
        self::assertStringNotContainsString('data-cartao-documento inputmode="numeric"', $twig);
    }

    #[TestDox('Tempo limite do Pix: contagem mm:ss com os segundos do servidor, sem leitura a cada segundo, encerramento no servidor e "Gerar outro QR"')]
    public function testTempoLimiteDoPix(): void
    {
        $js = self::arquivo('public/js/contribua-checkout.js');
        $twig = self::arquivo('templates/contribua/_checkout.html.twig');

        self::assertStringContainsString("typeof d.segundosRestantes === 'number'", $js, 'a contagem sai dos segundos do servidor');
        self::assertStringContainsString('performance.now() + segundos * 1000', $js, 'relógio monotônico, não a hora do computador');
        self::assertStringNotContainsString('new Date().getTime() +', $js);
        self::assertStringContainsString("'O tempo para pagar acabou. Nada foi cobrado.'", $js);
        self::assertStringContainsString("d.ok && d.estado === 'encerrado'", $js, '"Nada foi cobrado" só com o servidor confirmando');
        self::assertStringContainsString("d.estado === 'pago'", $js);
        self::assertStringContainsString("replace(/\\/0\\/pix\\/encerrar\$/, '/' + pedidoDoPix + '/pix/encerrar')", $js);
        self::assertStringContainsString("d.estado === 'autorizado'", $js, 'autorizado no banco: mostra o pagamento em confirmação, sem "Nada foi cobrado"');
        self::assertStringContainsString('tentativa >= 8', $js, 'sem resposta clara: repete, sem afirmar nada');

        self::assertStringContainsString('Tempo limite para conclusão do pagamento', $twig);
        self::assertStringContainsString('role="timer" aria-live="off"', $twig, 'o relógio não é lido a cada segundo');
        self::assertStringContainsString('aria-live="polite"', $twig, 'só os avisos de 5 minutos e 1 minuto');
        self::assertStringContainsString('Gerar outro QR', $twig);
        self::assertStringContainsString('data-url-pix-encerrar="{{ pg.pixEncerrarUrl }}"', $twig);
    }

    #[TestDox('O CSS do checkout traz os valores do desenho para o rádio e o passo 2 (borda #0a6fa0, fundo #f2f8fc, tracejado #b9c8d2)')]
    public function testCssDoCheckout(): void
    {
        $css = self::arquivo('public/css/contribua-checkout.css');

        self::assertMatchesRegularExpression('/\.co-meio-op\[aria-checked="true"\] \{[^}]*border-color: #0a6fa0; background: #f2f8fc; color: #0a6fa0;/', $css);
        self::assertMatchesRegularExpression('/\.co-pix-ag \{[^}]*border: 1px dashed #b9c8d2; border-radius: 4px; padding: 16px 12px;/', $css);
        self::assertMatchesRegularExpression('/\.co-pix-aviso \{[^}]*background: #f2f8fc; border: 1px solid #cfe3f0;/', $css);
        self::assertStringContainsString('.co-meio { display: flex;', $css, 'a .co-meio do cartão continua');
    }

    #[TestDox('Master: a linha "Pix recorrente" fica acima da fixa "Cartão de crédito", com a chave gravada junto da liberação automática')]
    public function testMaster(): void
    {
        $twig = self::arquivo('templates/master/_financeiro.html.twig');
        $js = self::arquivo('public/js/master/financeiro.js');

        self::assertLessThan(strpos($twig, "k ~ 'cartao.rotulo'"), strpos($twig, "k ~ 'pix.rotulo'"));
        self::assertGreaterThan(strpos($twig, "k ~ 'auto.rotulo'"), strpos($twig, "k ~ 'pix.rotulo'"));
        self::assertStringContainsString('bi bi-qr-code fin-chave-ic', $twig);
        self::assertStringNotContainsString('frente própria', $twig);
        self::assertStringContainsString("dados.set('pixRecorrente', pix ? '1' : '0');", $js);
        self::assertStringContainsString('[data-fin-compra-pix]', $js);

        foreach (['pt_BR', 'en'] as $idioma) {
            $yaml = self::arquivo('translations/master/messages+intl-icu.' . $idioma . '.yaml');
            self::assertMatchesRegularExpression('/\n {12}pix:\n {16}rotulo: .+\n {16}desc: .+\n/', $yaml, $idioma);
        }
        self::assertStringContainsString('rotulo: Pix recorrente', self::arquivo('translations/master/messages+intl-icu.pt_BR.yaml'));
        self::assertStringContainsString('O usuário autoriza uma vez no banco e a mensalidade é debitada por Pix todo mês. Aparece acima do cartão.', self::arquivo('translations/master/messages+intl-icu.pt_BR.yaml'));
    }
}
