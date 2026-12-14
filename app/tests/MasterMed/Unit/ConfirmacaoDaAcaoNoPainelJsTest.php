<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * As janelas do painel do Master Med que seguram um pedido até o "sim" (suspender e excluir conta, liberar e bloquear
 * artigo). Lido no texto do script, porque o container não tem node: cada peça da sequência é conferida dentro da função
 * ou do ouvinte em que ela precisa estar, e na ordem em que precisa acontecer.
 */
#[CoversNothing]
final class ConfirmacaoDaAcaoNoPainelJsTest extends TestCase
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

    /** @param list<string> $trechos */
    private static function assertNaOrdem(array $trechos, string $bloco): void
    {
        $anterior = -1;
        foreach ($trechos as $trecho) {
            $posicao = strpos($bloco, $trecho, $anterior + 1);
            self::assertIsInt($posicao, 'faltou ou está fora de ordem: ' . $trecho);
            $anterior = $posicao;
        }
    }

    #[TestDox('enviar um formulário com data-mmed-confirmar (suspender, excluir) para antes do envio e abre a janela')]
    public function testEnvioParaNaJanela(): void
    {
        $guarda = self::corpo("if (confirmacao && formulario.hasAttribute('data-mmed-confirmar') && formulario.dataset.mmedConfirmado !== '1') {");
        self::assertNaOrdem(['e.preventDefault();', 'abrirConfirmacao(formulario);', 'return;'], $guarda);

        $ouvinte = self::corpo("formulario.addEventListener('submit', e => {");
        self::assertNaOrdem([$guarda, "formulario.dataset.mmedEnviando = '1';", 'travarEnvios();'], $ouvinte);
    }

    #[TestDox('só o botão da janela põe confirmada em 1 e envia; fechar não envia nada')]
    public function testSoOBotaoConfirma(): void
    {
        $sim = self::corpo("confirmacao.querySelector('[data-mmed-conf-ok]').addEventListener('click', () => {");
        self::assertNaOrdem(['input[name="confirmada"]', "campo.value = '1'", "formulario.dataset.mmedConfirmado = '1';", 'enviar(formulario);'], $sim);
        self::assertSame(1, substr_count(self::script(), 'input[name="confirmada"]'), 'nenhum outro caminho confirma');

        $fechar = self::corpo('function fecharConfirmacao() {');
        self::assertStringContainsString('formularioEmConfirmacao = null;', $fechar);
        self::assertStringNotContainsString('enviar(', $fechar);
        self::assertStringNotContainsString('mmedConfirmado', $fechar);
    }

    #[TestDox('a janela mostra o título, o texto e o botão da ação, como texto puro')]
    public function testTextosDaJanela(): void
    {
        $abrir = self::corpo('function abrirConfirmacao(formulario) {');
        self::assertStringContainsString("[data-mmed-conf-titulo]').textContent = formulario.dataset.mmedConfTitulo", $abrir);
        self::assertStringContainsString("[data-mmed-conf-texto]').textContent = formulario.dataset.mmedConfTexto", $abrir);
        self::assertStringContainsString('ok.textContent = formulario.dataset.mmedConfBotao', $abrir);
    }

    #[TestDox('artigo: a ação que não cabe fica escondida e desligada, e o envio leva o token da ação do botão clicado')]
    public function testJanelaDoArtigo(): void
    {
        $preparar = self::corpo('const prepararAcao = (botao, url, token) => {');
        foreach (['botao.hidden = !url;', 'botao.disabled = !url;', "botao.formAction = url || '';", "botao.dataset.mmedArtToken = token || '';"] as $peca) {
            self::assertStringContainsString($peca, $preparar);
        }

        $abrir = self::corpo('const abrirArtigo = botao => {');
        self::assertStringContainsString('prepararAcao(botaoLiberar, d.mmedArtLiberarUrl, d.mmedArtLiberarToken);', $abrir);
        self::assertStringContainsString('prepararAcao(botaoBloquear, d.mmedArtBloquearUrl, d.mmedArtBloquearToken);', $abrir);
        self::assertStringContainsString('campoDoMotivo.disabled = !d.mmedArtBloquearUrl;', $abrir);

        $clique = self::corpo("[botaoLiberar, botaoBloquear].forEach(botao => botao.addEventListener('click', () => {");
        self::assertStringContainsString("formularioDoArtigo.querySelector('input[name=\"_token\"]').value = botao.dataset.mmedArtToken", $clique);
    }
}
