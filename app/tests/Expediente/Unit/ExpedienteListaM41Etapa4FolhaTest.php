<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M4.1, etapa 4: título e Lixeira (itens B1, B2, B5, B6, J4, J6, J7, J8 e J9 do desenho "03 - EXPEDIENTE - VS 30.10.26",
 * dc L.87-92 e L.437-455). Lê o texto dos arquivos; a aparência é conferida no navegador pelo dono.
 */
final class ExpedienteListaM41Etapa4FolhaTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../';
    private const FORA_DEMANDAS = '.exp-body:where(:not(.exp-demandas))';

    private static function ler(string $arquivo): string
    {
        return (string) file_get_contents(self::DIR . $arquivo);
    }

    #[TestDox('B1/B2: H1 de 37px, ícone de 36px em caixa 40x37 e 30px no topo, só no Expediente (as Demandas dividem .exp-titulo)')]
    public function testTitulo(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        $f   = self::FORA_DEMANDAS;
        self::assertStringContainsString($f . ' section.content-header { padding-top: 30px; }', $css);
        self::assertStringContainsString($f . ' .exp-titulo { font-size: 37px; }', $css);
        self::assertStringContainsString($f . ' .exp-titulo-icone { width: 40px; height: 37px; }', $css);
        self::assertStringContainsString($f . ' .exp-titulo-icone .bi { font-size: 36px; }', $css);
        // O 40px/44x40 de antes fica para as Demandas.
        self::assertStringContainsString('font-size: 40px; font-weight: 400; line-height: 1.15;', self::ler('public/css/expediente-lista.css'));
    }

    #[TestDox('B5/B6: botão Lixeira com classe própria (38px, #e2e9ee, 15px negrito, 0 18px, gap 9, ícone 17px, hover #3b8fc2 sem escala nem sombra) e a dica do desenho')]
    public function testBotaoLixeira(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        self::assertMatchesRegularExpression('/\.exp-body \.exp-lix-abrir \{\s*height: 38px; flex: none; display: inline-flex; align-items: center; gap: 9px;\s*border: 0; border-radius: 4px; background: var\(--ex-botao\); color: var\(--ex-corpo\);\s*font: inherit; font-size: 15px; font-weight: 700; padding: 0 18px;/', $css);
        self::assertStringContainsString('.exp-body .exp-lix-abrir .bi { font-size: 17px; }', $css);
        self::assertStringContainsString('.exp-body .exp-lix-abrir:hover,', $css);
        self::assertMatchesRegularExpression('/\.exp-lix-abrir:focus-visible \{ background: var\(--ex-hover-forte\); color: #fff; \}/', $css);
        self::assertStringNotContainsString('exp-lix-abrir:hover { transform', $css);

        $twig = self::ler('templates/expediente/index.html.twig');
        self::assertStringContainsString('class="exp-lix-abrir" id="expLixeiraAbrir"', $twig);
        self::assertStringNotContainsString('exp-nova-pasta exp-lix-abrir', $twig);

        self::assertStringContainsString('botao_dica: Pastas com itens na lixeira que você pode restaurar', self::ler('translations/expediente/messages+intl-icu.pt_BR.yaml'));
        self::assertStringContainsString('botao_dica: Matters with items in the trash that you can restore', self::ler('translations/expediente/messages+intl-icu.en.yaml'));
    }

    #[TestDox('J4: janela de 720px com X de 30px (.28 e borda .55), nota e linhas com divisor, sem cartão')]
    public function testJanela(): void
    {
        $css = self::ler('public/css/expediente-lixeira.css');
        self::assertStringContainsString('width: min(720px, 100%); max-height: calc(100vh - 48px);', $css);
        self::assertStringContainsString('.exp-lix-x { width: 30px; height: 30px; border: 1px solid rgba(255,255,255,.55); border-radius: 3px; background: rgba(255,255,255,.28);', $css);
        self::assertStringContainsString('.exp-modal--lixeira .exp-modal-cab { padding: 12px 12px 12px 18px; }', $css);
        self::assertStringContainsString('.exp-lix-grupo { display: flex; gap: 14px; align-items: center; flex-wrap: wrap; padding: 14px 20px; border-bottom: 1px solid var(--lix-div); }', $css);
        self::assertStringNotContainsString('border: 1px solid #d6e0e7; border-radius: 4px; padding: 11px 13px;', $css);
        self::assertStringContainsString('.exp-lix-nota { margin: 0; padding: 14px 20px; font-size: 13.5px; line-height: 1.5;', $css);
        self::assertStringContainsString('.exp-lix-titulo { font-size: 15px; font-weight: 700;', $css);
        self::assertStringContainsString('--lix-div: #e3eaef;', $css);
        self::assertStringContainsString('--lix-div: var(--bs-border-color);', $css);
    }

    #[TestDox('J6: Restaurar tudo com contorno azul de 34px; Excluir de vez tudo em vermelho cheio #b3261e com texto branco')]
    public function testBotoes(): void
    {
        $css = self::ler('public/css/expediente-lixeira.css');
        self::assertStringContainsString('.exp-lix-acoes .exp-btn { height: 34px; padding: 0 12px; gap: 7px; font-size: 13.5px; }', $css);
        self::assertStringContainsString('.exp-lix-restaurar { background: transparent; color: var(--lix-rest-tx); border: 1px solid var(--lix-rest-borda); }', $css);
        self::assertStringContainsString('--lix-rest-tx: #0a6fa0;   --lix-rest-borda: #0a6fa0;', $css);
        self::assertStringContainsString('.exp-lix-excluir-de-vez { background: #b3261e; color: #fff; border: 0; }', $css);
        self::assertStringContainsString('.exp-lix-excluir-de-vez:hover, .exp-lix-excluir-de-vez:focus-visible { background: #8f1d17; color: #fff; }', $css);
    }

    #[TestDox('J6: o vermelho do botão tem contraste de pelo menos 4,5:1 com o branco (WCAG), também no hover')]
    public function testContraste(): void
    {
        foreach (['b3261e', '8f1d17'] as $hex) {
            self::assertGreaterThanOrEqual(4.5, 1.05 / (self::luminancia($hex) + 0.05), '#' . $hex);
        }
    }

    #[TestDox('J7: confirmação NA LINHA (faixa #fdf1f0, Cancelar e Excluir de vez) no lugar da janela, com a mesma chamada ao servidor')]
    public function testConfirmacaoNaLinha(): void
    {
        $css = self::ler('public/css/expediente-lixeira.css');
        self::assertStringContainsString('--lix-conf-bg: #fdf1f0;   --lix-conf-borda: #e5b5b1; --lix-conf-tx: #7a1a15;', $css);
        self::assertStringContainsString('.exp-lix-conf { flex: 1 1 100%;', $css);
        self::assertStringContainsString('.exp-lix-conf-cancelar { background: var(--lix-btn-bg); color: var(--lix-btn-tx); }', $css);
        self::assertStringContainsString('.exp-lix-conf-ok { background: #b3261e; color: #fff; }', $css);

        $js = self::ler('public/js/expediente-lixeira.js');
        self::assertStringContainsString("'data-lix-acao': 'excluir-cancelar'", $js);
        self::assertStringContainsString("'data-lix-acao': 'excluir-confirmar'", $js);
        self::assertStringContainsString("BJ_T.t('expediente.js.lixeira.confirmar_excluir_de_vez', { n: inteiro(g.documentos + g.subpastas) })", $js);
        // O botão "Excluir de vez tudo" só abre a faixa; a janela de confirmação do navegador não é mais usada nesta ação.
        self::assertStringContainsString('else pedirExclusao(li);', $js);
        self::assertSame(1, preg_match('/function excluirDeVezTudo\(li\) \{\n(.*?)\n    \}\n/s', $js, $corpo), 'corpo de excluirDeVezTudo');
        self::assertStringNotContainsString('confirmar(', $corpo[1]);
        self::assertStringContainsString("[icone('bi-trash3'), h('span', { text: BJ_T.t('expediente.js.lixeira.excluir_de_vez_tudo') })]", $js);
        // Revisão de 01/12: o Esc não "cancela" exclusão em andamento; uma faixa por vez; foco volta ao Fechar.
        self::assertStringContainsString("e.preventDefault();\n        // Exclusão em andamento: o Esc não finge cancelar o que já foi ao servidor.\n        if (ocupado) return;", $js);
        self::assertStringContainsString('if (outra !== li && outra._confirmando) { outra._confirmando = false; montarGrupo(outra); }', $js);
        self::assertStringContainsString("if (!janela.contains(document.activeElement)) {", $js);
        // A chamada ao servidor é a de antes: as rodadas na rota de excluir de vez do grupo, com o token de lote.
        self::assertStringContainsString('emRodadas(g, g.urlExcluirDeVez, function (t, j) { return { n: t.n + contar(j.excluidos), pulados: t.pulados + contar(j.pulados) }; }, itens)', $js);

        foreach (['pt_BR' => ["confirmar_excluir_de_vez: 'Excluir de vez {n} item(ns) desta pasta? Essa ação não pode ser desfeita.'", 'confirmar_cancelar: Cancelar', 'confirmar_excluir: Excluir de vez'],
            'en' => ["confirmar_excluir_de_vez: 'Permanently delete {n} item(s) in this matter? This action cannot be undone.'", 'confirmar_cancelar: Cancel', 'confirmar_excluir: Delete permanently']] as $lingua => $linhas) {
            $yaml = self::ler('translations/expediente/messages+intl-icu.' . $lingua . '.yaml');
            foreach ($linhas as $linha) {
                self::assertStringContainsString($linha, $yaml);
            }
        }
    }

    #[TestDox('J8/J9: vazio com ícone de 26px e "A lixeira está vazia."; resultado verde #1e7b45 no rodapé, ao lado do Fechar')]
    public function testVazioERodape(): void
    {
        $css = self::ler('public/css/expediente-lixeira.css');
        self::assertStringContainsString('.exp-lix-vazia > .bi { display: block; font-size: 26px; margin-bottom: 8px; color: var(--lix-vazio-ico); }', $css);
        self::assertStringContainsString('--lix-ok: #1e7b45;', $css);
        self::assertStringContainsString('--lix-ok: #6ddaa2;', $css);
        self::assertStringContainsString('.exp-lix-aviso { flex: 1; font-size: 13px; color: var(--lix-ok); }', $css);
        self::assertStringContainsString('.exp-lix-fechar { height: 36px; margin-left: auto;', $css);
        self::assertStringContainsString('vazia: A lixeira está vazia.', self::ler('translations/expediente/messages+intl-icu.pt_BR.yaml'));
        self::assertStringContainsString('vazia: The trash is empty.', self::ler('translations/expediente/messages+intl-icu.en.yaml'));
    }

    private static function luminancia(string $hex): float
    {
        $c = array_map(static function (string $p): float {
            $v = hexdec($p) / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }
}
