<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Listas do Voto (M4 do Farlei, 16/12/26): a zebra conta só as linhas da lista que estão à vista. Com
 * `nth-child(even)` puro, faixa escondida e texto de ajuda entravam na conta e o listrado mudava de fase sozinho.
 */
final class VotoZebraDasListasArquiteturaTest extends TestCase
{
    private const RAIZ = __DIR__ . '/../../';

    #[TestDox('Nenhum CSS do Voto listra .vLin contando todos os irmãos')]
    public function testZebraNaoContaTodosOsIrmaos(): void
    {
        $arquivos = (array) glob(self::RAIZ . 'public/css/voto*.css');
        self::assertNotEmpty($arquivos);
        foreach ($arquivos as $arquivo) {
            self::assertDoesNotMatchRegularExpression('/\.vLin:nth-child\((?:even|odd|2n[^)]*)\)/', (string) file_get_contents((string) $arquivo), basename((string) $arquivo));
        }
    }

    #[TestDox('Toda classe da regra da zebra existe numa linha .vLin dos templates, e a linha escondida não conta')]
    public function testClassesDaZebraExistemNosTemplates(): void
    {
        self::assertSame(1, preg_match('/\.vLin:nth-child\(even of :is\(([^)]+)\):not\(\[hidden\]\)\)/', (string) file_get_contents(self::RAIZ . 'public/css/voto.css'), $regra));
        $templates = '';
        foreach ((array) glob(self::RAIZ . 'templates/voto/{assembleia,cedula,equipe}/*.twig', \GLOB_BRACE) as $arquivo) {
            $templates .= (string) file_get_contents((string) $arquivo);
        }
        foreach (explode(', ', $regra[1]) as $seletor) {
            $procura = str_starts_with($seletor, '.')
                ? '/class="(?=[^"]*\bvLin\b)[^"]*(?<![\w-])' . preg_quote(substr($seletor, 1), '/') . '(?![\w-])/'
                : '/class="vLin" ' . preg_quote(trim($seletor, '[]'), '/') . '=/';
            self::assertMatchesRegularExpression($procura, $templates, $seletor);
        }
    }
}
