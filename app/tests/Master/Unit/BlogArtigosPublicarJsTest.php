<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Botão "Publicar" / "Voltar para rascunho" por linha da lista de artigos dos blogs (desenho 05 - Perfis 1.2 VS 03.11.26,
 * linhas 244-247 e 831), lido como FOLHA: sem navegador no PHPUnit, prova-se o contrato do JS, do painel e do CSS.
 */
#[CoversNothing]
final class BlogArtigosPublicarJsTest extends TestCase
{
    private const RAIZ = __DIR__ . '/../../../';

    private static function ler(string $caminho): string
    {
        return (string) file_get_contents(self::RAIZ . $caminho);
    }

    #[TestDox('publicado mostra "Voltar para rascunho" (despublicar); o resto mostra "Publicar" (publicar); os dois com os ícones do desenho')]
    public function testBotaoPorLinha(): void
    {
        $js = self::ler('public/js/master/blog-artigos.js');

        self::assertStringContainsString('data-bja-despublicar="\' + a.id + \'" title="Voltar para rascunho" aria-label="Voltar para rascunho"><i class="bi bi-eye-slash"></i>', $js);
        self::assertStringContainsString('data-bja-publicar="\' + a.id + \'" title="Publicar" aria-label="Publicar"><i class="bi bi-send"></i>', $js);
        self::assertStringContainsString('postar(comId(ctx.urlPublicar, a.id)', $js);
        self::assertStringContainsString('postar(comId(ctx.urlDespublicar, a.id)', $js);
        // As ações antigas continuam todas na linha.
        foreach (['Editar', 'data-bja-agendar', 'data-bja-cancelar-agenda', 'Ver no site', 'data-bja-duplicar', 'data-bja-excluir'] as $antigo) {
            self::assertStringContainsString($antigo, $js, $antigo);
        }
    }

    #[TestDox('o erro 422 do publicar ({erros: {campo: [...]}}) vira texto na caixa de mensagem da lista')]
    public function testErro422(): void
    {
        $js = self::ler('public/js/master/blog-artigos.js');

        self::assertStringContainsString('json && j.erros ? mensagensDe(j.erros)', $js);
        self::assertStringContainsString('const mensagensDe = erros =>', $js);
    }

    #[TestDox('o painel entrega as rotas de publicar e despublicar ao JS, e o CSS usa as medidas do desenho (30x30, #c9d6df, raio 4, #0a6fa0)')]
    public function testContratoComOPainel(): void
    {
        $twig = self::ler('templates/master/painel.html.twig');
        $painel = self::ler('public/js/master/painel.js');
        $css = self::ler('public/css/master-blog.css');

        self::assertStringContainsString("blogPublicar: path('master_blog_artigos_publicar', {id: 0}),", $twig);
        self::assertStringContainsString("blogDespublicar: path('master_blog_artigos_despublicar', {id: 0}),", $twig);
        self::assertStringContainsString('urlPublicar: URLS.blogPublicar, urlDespublicar: URLS.blogDespublicar', $painel);
        self::assertStringContainsString('.mp .bja-acao-pub { width: 30px; border-color: #c9d6df; border-radius: 4px; color: #0a6fa0; }', $css);
        // Até 5 botões na linha (30 + 4 x 32 + 4 x 5 = 178px): a coluna AÇÕES não pode invadir a DATA.
        self::assertStringContainsString('120px 150px 180px; gap: 10px; }', $css);
    }
}
