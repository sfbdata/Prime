<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Teste de FOLHA: a cor do marcador entra no `style` de um HTML montado em JS, e passa pelo mesmo escape que o nome
 * (a lista de cores permitidas ao gravar continua valendo; isto é a segunda barreira, na hora de mostrar).
 */
#[CoversNothing]
final class CorDoMarcadorEscapadaNasTelasTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function telas(): iterable
    {
        yield 'lista do Expediente' => ['expediente/_lista.html.twig', "var bg    = escHtmlSimples(m.cor || 'var(--bs-tertiary-bg)');"];
        yield 'índice do Expediente' => ['expediente/index.html.twig', "var bg    = escHtmlPop(m.cor || 'var(--bs-tertiary-bg)');"];
        yield 'janela Mover marcador' => ['_partials/modal_mover_marcador.html.twig', "style=\"background:' + escHtml(stripe) + ';\""];
    }

    #[DataProvider('telas')]
    #[TestDox('A cor do marcador sai escapada no HTML de $tela')]
    public function testCorSaiEscapada(string $tela, string $trecho): void
    {
        $conteudo = file_get_contents(__DIR__ . '/../../../templates/' . $tela);

        self::assertIsString($conteudo);
        self::assertStringContainsString($trecho, $conteudo);
    }
}
