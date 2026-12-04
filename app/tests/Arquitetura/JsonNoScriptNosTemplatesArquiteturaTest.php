<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Valor que o Twig põe dentro de um `<script>` passa por `|json_no_script` (JSON_HEX_TAG|AMP|APOS|QUOT), nunca por
 * `|json_encode|raw` puro.
 */
#[CoversNothing]
final class JsonNoScriptNosTemplatesArquiteturaTest extends TestCase
{
    #[TestDox('nenhum template usa |json_encode|raw (sem as flags de script)')]
    public function testNenhumJsonEncodeRawPuro(): void
    {
        $achados = [];
        foreach ((new Finder())->files()->in(\dirname(__DIR__, 2) . '/templates')->name('*.twig') as $arquivo) {
            foreach (explode("\n", $arquivo->getContents()) as $i => $linha) {
                if (preg_match('/\|\s*json_encode\s*\|\s*raw\b/', $linha) === 1) {
                    $achados[] = $arquivo->getRelativePathname() . ':' . ($i + 1);
                }
            }
        }

        self::assertSame([], $achados, 'Troque |json_encode|raw por |json_no_script.');
    }
}
