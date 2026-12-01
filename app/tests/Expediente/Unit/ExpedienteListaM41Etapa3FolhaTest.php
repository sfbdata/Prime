<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M4.1, etapa 3: X dos menus e busca de responsável clara (itens D9, E4, E7, H14, H18 e J1 do desenho
 * "03 - EXPEDIENTE - VS 30.10.26", dc L.148, L.163, L.169, L.240, L.251, L.298). Lê o texto dos arquivos;
 * a aparência é conferida no navegador pelo dono. Tudo vale só fora das Demandas (desenho 15 não mudou).
 */
final class ExpedienteListaM41Etapa3FolhaTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../';
    private const FORA_DEMANDAS = '.exp-body:where(:not(.exp-demandas))';

    private static function ler(string $arquivo): string
    {
        return (string) file_get_contents(self::DIR . $arquivo);
    }

    #[TestDox('D9/E7/H18: X dos menus azuis com fundo .28 e borda 1px .55; 28px na Situação e 26px nos demais; sem tocar o menu da linha da prioridade')]
    public function testXDosMenusAzuis(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        $f   = self::FORA_DEMANDAS;
        self::assertStringContainsString($f . ' .exp-pop:not(.exp-pop--prio):not(.exp-pop--busca) .exp-pop-x { border: 1px solid rgba(255,255,255,.55); background: rgba(255,255,255,.28); }', $css);
        self::assertStringContainsString($f . ' .exp-pop--sit .exp-pop-x { width: 28px; height: 28px; }', $css);
        // O tamanho de base (26px) continua o do menu de Prioridade do filtro e do Marcador.
        self::assertStringContainsString('.exp-pop-x { width: 26px; height: 26px;', $css);
        // Situação: cabeçalho do dc L.148 (padding 11/12/11/14, 12px, ícone 16px).
        self::assertStringContainsString($f . ' .exp-pop--sit .exp-pop-cab { padding: 11px 12px 11px 14px; font-size: 12px; }', $css);

        $js = self::ler('public/js/expediente-lista.js');
        self::assertStringContainsString("(o.classe ? ' ' + o.classe : '')", $js);
        self::assertStringContainsString("largura: 290, alinhar: 'direita', classe: 'exp-pop--sit',", $js);
    }

    #[TestDox('E4: menu de Responsável do filtro com cabeçalho claro, busca de 34px com borda #c9d6df e X de 30px transparente (hover #3b8fc2)')]
    public function testBuscaDoFiltroClara(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        $f   = self::FORA_DEMANDAS;
        self::assertStringContainsString($f . ' .exp-pop--busca .exp-pop-cab { background: var(--ex-resp-cab-bg); border-bottom: 1px solid var(--ex-resp-cab-borda); padding: 10px; gap: 8px; }', $css);
        self::assertStringContainsString($f . ' .exp-pop--busca .exp-pop-busca { height: 34px; box-sizing: border-box; border: 1px solid var(--ex-resp-busca-borda); background: var(--ex-resp-busca-bg); color: var(--ex-resp-icone); }', $css);
        self::assertStringContainsString($f . ' .exp-pop--busca .exp-pop-x { width: 30px; height: 30px; border: 0; border-radius: 4px; background: transparent; color: var(--ex-resp-icone); }', $css);
        self::assertStringContainsString($f . ' .exp-pop--busca .exp-pop-x:hover,', $css);
        self::assertMatchesRegularExpression('/\.exp-pop--busca \.exp-pop-x:focus-visible \{ background: var\(--ex-hover-forte\); color: #fff; outline: 0; \}/', $css);
    }

    #[TestDox('H14: menu de Responsável da linha com o mesmo cabeçalho claro, só no Expediente (as Demandas ficam com o azul de antes)')]
    public function testMenuDaLinhaClaro(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        $f   = self::FORA_DEMANDAS;
        self::assertStringContainsString($f . ' #pastaRespMenu .pasta-resp-busca-wrap { background: var(--ex-resp-cab-bg); border-bottom: 1px solid var(--ex-resp-cab-borda); padding: 10px; }', $css);
        self::assertStringContainsString($f . ' #pastaRespMenu .pasta-resp-busca { height: 34px; box-sizing: border-box; border: 1px solid var(--ex-resp-busca-borda) !important;', $css);
        self::assertStringContainsString($f . ' #pastaRespMenu .pasta-resp-fechar { width: 30px; height: 30px; border-radius: 4px; background: transparent; color: var(--ex-resp-icone); }', $css);
        self::assertStringContainsString($f . ' #pastaRespMenu .pasta-resp-fechar:hover,', $css);
        // O azul antigo continua para as Demandas (a regra sem o escopo não foi apagada).
        self::assertStringContainsString('.exp-body #pastaRespMenu .pasta-resp-busca-wrap { background: #0a6fa0;', $css);
        // Avatar de 32px nas opções, como no dc.
        self::assertStringContainsString('.exp-body #pastaRespMenu .pasta-resp-opcao .resp-avatar { width: 32px !important; height: 32px !important;', $css);
    }

    #[TestDox('Tema escuro: todo token claro novo do menu de Responsável tem o seu par')]
    public function testTokensComPar(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        self::assertStringContainsString('--ex-resp-cab-bg: #f3f7fa;  --ex-resp-cab-borda: #e3eaef;  --ex-resp-busca-borda: #c9d6df;  --ex-resp-busca-bg: #fff;  --ex-resp-icone: #4a6373;', $css);
        self::assertStringContainsString('--ex-resp-cab-bg: var(--bs-secondary-bg);  --ex-resp-cab-borda: var(--bs-border-color);  --ex-resp-busca-borda: var(--bs-border-color);  --ex-resp-busca-bg: var(--bs-body-bg);  --ex-resp-icone: var(--bs-secondary-color);', $css);
    }

    #[TestDox('J1: X da janela Nova Pasta com 30x30, fundo .28 e borda 1px .55, só fora das Demandas')]
    public function testXDaNovaPasta(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        self::assertStringContainsString('.exp-nova-x { width: 30px; height: 30px;', $css);
        self::assertStringContainsString(self::FORA_DEMANDAS . ' .exp-nova-x { border: 1px solid rgba(255,255,255,.55); background: rgba(255,255,255,.28); }', $css);
    }
}
