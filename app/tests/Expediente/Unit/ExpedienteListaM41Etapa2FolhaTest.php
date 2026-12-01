<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use App\Tests\Support\CatalogoPtBr;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M4.1, etapa 2: prioridade editável na linha do Expediente (itens H10 e H11 do desenho "03 - EXPEDIENTE - VS 30.10.26",
 * dc L.228-236). Lê o texto dos arquivos; a aparência é conferida no navegador pelo dono.
 */
final class ExpedienteListaM41Etapa2FolhaTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../';

    private static function ler(string $arquivo): string
    {
        return (string) file_get_contents(self::DIR . $arquivo);
    }

    #[TestDox('H10: botão de 26px, fundo transparente, hover #dfeaf1, chevron #7b93a2, cor só no texto (#1f3644, #9a5208, #a3232b)')]
    public function testBotaoDaPrioridade(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        self::assertMatchesRegularExpression('/tbody \.exp-prio-btn \{[^}]*gap: 6px;\s*height: 26px; padding: 0 6px; border: 0; border-radius: 4px;\s*background: transparent; font: inherit; font-size: 11\.5px; font-weight: 700; letter-spacing: \.6px;/s', $css);
        self::assertStringContainsString('.exp-prio-btn > .bi-flag-fill { font-size: 11px; }', $css);
        self::assertStringContainsString('.exp-prio-btn:hover { background: var(--ex-chip-hover); }', $css);
        self::assertStringContainsString('.exp-prio-btn[data-prio="normal"]     { color: var(--ex-prio-normal-tx); }', $css);
        self::assertStringContainsString('.exp-prio-btn:not(.js-prio-pop):hover { background: transparent; }', $css);

        $tokens = self::ler('public/css/expediente-lista.css');
        self::assertStringContainsString('--ex-chev:         #7b93a2;', $tokens);
        self::assertStringContainsString('--ex-chip-hover:   #dfeaf1;', $tokens);
        self::assertStringContainsString('--ex-prio-normal-bg: #eef2f5;  --ex-prio-normal-tx: #1f3644;', $tokens);
        self::assertStringContainsString('--ex-prio-alta-bg:   #fdf0e1;  --ex-prio-alta-tx:   #9a5208;', $tokens);
        self::assertStringContainsString('--ex-prio-urg-bg:    #fbe7e7;  --ex-prio-urg-tx:    #a3232b;', $tokens);
    }

    #[TestDox('H11: menu de 190px, a 42px do topo e 10px da célula; PRIORIDADE 11px com 1.2px; X de 24px com hover #3b8fc2; 3 opções menuitemradio')]
    public function testMenuDaLinha(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        self::assertStringContainsString('letter-spacing: 1.2px; }', $css);
        self::assertMatchesRegularExpression('/\.exp-pop--prio \.exp-pop-x \{ width: 24px; height: 24px;/', $css);
        self::assertMatchesRegularExpression('/\.exp-pop--prio \.exp-pop-x:hover[^{]*\{ background: var\(--ex-hover-forte\); color: #fff;/', $css);
        self::assertStringContainsString('box-shadow: 0 10px 28px rgba(18,36,47,.16)', $css);
        self::assertStringContainsString('.exp-pop--prio .exp-pop-item { gap: 9px; padding: 8px 12px;', $css);

        $js = self::ler('public/js/expediente-lista.js');
        self::assertStringContainsString("largura: 190, papel: 'menu'", $js);
        self::assertStringContainsString('rc.top + 42', $js);
        self::assertStringContainsString('rc.left + 10', $js);
        self::assertStringContainsString("b.setAttribute('role', 'menuitemradio');", $js);
        // Cores do item vêm das variáveis do tema (par escuro em expediente-lista.css), nunca hex fixo.
        self::assertStringContainsString("[['normal', 'expediente.js.lista.prioridade.normal', 'var(--ex-prio-normal-tx)'], ['prioridade', 'expediente.js.lista.prioridade.alta', 'var(--ex-prio-alta-tx)'], ['urgente', 'expediente.js.lista.prioridade.urgente', 'var(--ex-prio-urg-tx)']]", $js);
        // Sessão expirada: não segue o redirect e só aceita o JSON do controller como gravado.
        self::assertStringContainsString("redirect: 'manual'", $js);
        self::assertStringContainsString("typeof res.j.label !== 'string'", $js);
        // ARIA: role="menu" só no contêiner dos itens; o pop (com o X) é dialog; foco volta à âncora; Home e End.
        self::assertStringContainsString("pop.setAttribute('role', 'dialog');", $js);
        self::assertStringContainsString("corpo.setAttribute('role', o.papel === 'menu' ? 'menu' : 'listbox');", $js);
        self::assertStringContainsString("fecharPop(o.papel === 'menu');", $js);
        self::assertStringContainsString("e.key === 'Home' || e.key === 'End'", $js);
        self::assertStringContainsString("closest('.js-prio-pop')", $js);
        self::assertStringContainsString("BJ_T.t('expediente.js.lista.prioridade.erro')", $js);
        self::assertStringContainsString('aplicarPrioNaLinha(botao, valor);', $js);
        self::assertStringContainsString("cel.setAttribute('data-sort'", $js);
    }

    #[TestDox('tema escuro: o token novo do hover do X tem o par em [data-bs-theme="dark"]')]
    public function testTemaEscuro(): void
    {
        $css = self::ler('public/css/expediente-lista.css');
        self::assertStringContainsString('--ex-hover-forte:  #3b8fc2;', $css);
        self::assertMatchesRegularExpression('/\[data-bs-theme="dark"\] \.exp-body \{[^}]*--ex-hover-forte:  #1d6aa5;/s', $css);
    }

    #[TestDox('textos novos no catálogo pt_BR e en, sem travessão')]
    public function testCatalogo(): void
    {
        $no = CatalogoPtBr::carregar()['expediente']['js']['lista']['prioridade'];
        foreach (['dica_normal', 'dica_prioridade', 'dica_urgente', 'atualizada', 'erro', 'falha_conexao'] as $chave) {
            self::assertArrayHasKey($chave, $no);
            self::assertDoesNotMatchRegularExpression('/[–—]/u', $no[$chave]);
        }
        self::assertStringContainsString('{nup}', $no['atualizada']);
        self::assertStringContainsString('{rotulo}', $no['atualizada']);
        $en = self::ler('translations/expediente/messages+intl-icu.en.yaml');
        self::assertStringContainsString('Could not change the priority', $en);
    }

    #[TestDox('a linha não usa mais o selo estático na tabela: botão com seta só quando edita (template)')]
    public function testTemplate(): void
    {
        $twig = self::ler('templates/expediente/_lista.html.twig');
        self::assertStringContainsString("pasta_alterar_prioridade", $twig);
        self::assertStringContainsString("csrf_token('pasta_prioridade_' ~ pasta.id)", $twig);
        self::assertStringContainsString('{% set editaPrioridade = (pastasEditaveis ?? {})[pasta.id] is defined %}', $twig);
        self::assertStringContainsString('{% if editaPrioridade %}<i class="bi bi-chevron-down exp-chip-seta"', $twig);
    }
}
