<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Participante incluído com a assembleia iniciada não faz parte das pautas já encerradas (spec
 * voto-incluir-participante-1612, seção 7). Quem pergunta "esta unidade é desta pauta?" usa `aceitaUnidade()`, que olha o
 * bloco E a versão da lista; `aceitaBloco()` sozinho poria a unidade nova como "não votou" numa pauta encerrada.
 */
#[CoversNothing]
final class UnidadeDaPautaPelaVersaoArquiteturaTest extends TestCase
{
    #[TestDox('aceitaBloco() só é chamado dentro de PautaDaAssembleia')]
    public function testSoAPautaOlhaOBlocoSozinho(): void
    {
        $raiz = \dirname(__DIR__, 2);
        $fora = [];
        foreach (['src', 'templates'] as $pasta) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz . '/' . $pasta, \FilesystemIterator::SKIP_DOTS)) as $arquivo) {
                if (\in_array($arquivo->getExtension(), ['php', 'twig'], true) && preg_match('/(->|\.)aceitaBloco\s*\(/', (string) file_get_contents($arquivo->getPathname()))) {
                    $fora[] = substr($arquivo->getPathname(), \strlen($raiz) + 1);
                }
            }
        }

        self::assertSame(['src/Voto/Entity/PautaDaAssembleia.php'], $fora, 'Use PautaDaAssembleia::aceitaUnidade($unidade).');
    }
}
