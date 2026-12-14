<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A janela "Novo aviso" do painel do Master Med (P9b). Lido no texto do script, porque o container não tem node: cada peça
 * é conferida dentro da função ou do ouvinte em que precisa estar. A janela é um formulário de verdade: o script só a abre e
 * a fecha, nunca envia, nunca monta HTML e nunca grava o texto em lugar nenhum.
 */
#[CoversNothing]
final class JanelaDoNovoAvisoNoPainelJsTest extends TestCase
{
    private static function script(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/master/med-painel.js');
    }

    /** O bloco que começa na assinatura e termina na chave que a fecha. */
    private static function corpo(string $assinatura): string
    {
        $fonte = self::script();
        $inicio = strpos($fonte, $assinatura);
        self::assertIsInt($inicio, 'faltou: ' . $assinatura);
        $profundidade = 0;
        for ($i = $inicio + \strlen($assinatura) - 1, $n = \strlen($fonte); $i < $n; ++$i) {
            if ($fonte[$i] === '{') {
                ++$profundidade;
            } elseif ($fonte[$i] === '}' && --$profundidade === 0) {
                return substr($fonte, $inicio, $i - $inicio + 1);
            }
        }

        self::fail('o bloco não fecha: ' . $assinatura);
    }

    /** Do comentário "novo aviso" até o comentário do artigo: o bloco inteiro da janela. */
    private static function regiaoDoAviso(): string
    {
        $fonte = self::script();
        $inicio = strpos($fonte, '/* ---------- novo aviso');
        $fim = strpos($fonte, '/* ---------- artigo');
        self::assertIsInt($inicio);
        self::assertIsInt($fim);
        self::assertGreaterThan($inicio, $fim);

        return substr($fonte, $inicio, $fim - $inicio);
    }

    #[TestDox('o botão da aba abre a janela e leva o foco ao título; os botões de fechar a escondem e devolvem o foco')]
    public function testAbreEFecha(): void
    {
        $abrir = self::corpo("raiz.querySelectorAll('[data-mmed-aviso-abrir]').forEach(botao => botao.addEventListener('click', () => {");
        self::assertStringContainsString('quemAbriuOAviso = botao;', $abrir);
        self::assertStringContainsString('novoAviso.hidden = false;', $abrir);
        self::assertStringContainsString("querySelector('[data-mmed-aviso-primeiro]')", $abrir);

        $fechar = self::corpo('function fecharAviso() {');
        self::assertStringContainsString('novoAviso.hidden = true;', $fechar);
        self::assertStringContainsString('quemAbriuOAviso.focus();', $fechar);
        self::assertStringContainsString("novoAviso.querySelectorAll('[data-mmed-aviso-fechar]').forEach(el => el.addEventListener('click', fecharAviso));", self::script());
    }

    #[TestDox('Esc fecha, e o Tab fica preso na janela (inclusive na caixa de texto)')]
    public function testTecladoPresoNaJanela(): void
    {
        $teclado = self::regiaoDoAviso();

        self::assertStringContainsString("if (e.key === 'Escape') { fecharAviso(); return; }", $teclado);
        self::assertStringContainsString("querySelectorAll('button, input, textarea')", $teclado);
        self::assertStringContainsString('ultimo.focus();', $teclado);
        self::assertStringContainsString('primeiro.focus();', $teclado);
    }

    #[TestDox('o script não envia, não monta HTML e não guarda o texto do aviso')]
    public function testNaoEnviaNemGuarda(): void
    {
        $bloco = self::regiaoDoAviso();

        foreach (['submit(', 'enviar(', 'innerHTML', 'localStorage', 'fetch(', 'XMLHttpRequest', 'prompt(', 'alert(', 'textarea.value'] as $proibido) {
            self::assertStringNotContainsString($proibido, $bloco, $proibido);
        }
    }
}
