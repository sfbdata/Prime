<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O nginx de produção do app dos escritórios manda uma Content-Security-Policy só com as diretivas que não quebram
 * nenhuma tela: `frame-ancestors 'self'` e `base-uri 'self'`. Sem `object-src`: a Ajuda abre o manual em PDF num
 * `<object>` e o editor de texto tem o plugin de mídia. Sem `script-src`/`default-src`: as telas usam muito script
 * inline e dependem do nonce por tela.
 */
#[CoversNothing]
final class CspBasicaNoNginxDeProducaoArquiteturaTest extends TestCase
{
    #[TestDox('o primeiro bloco (app dos escritórios) leva a CSP básica, uma vez, sem object-src nem script-src')]
    public function testCspBasicaDoAppDosEscritorios(): void
    {
        $conf = (string) file_get_contents(\dirname(__DIR__, 3) . '/nginx/conf.d/nginx.prod.conf');

        preg_match_all('/^\s*add_header Content-Security-Policy "([^"]+)" always;/m', $conf, $achados);
        self::assertSame(["frame-ancestors 'self'; base-uri 'self'"], $achados[1]);
        self::assertStringNotContainsString('object-src', $achados[1][0]);
        self::assertStringNotContainsString('script-src', $achados[1][0]);
    }

    #[TestDox('a Ajuda ainda usa <object> para o manual em PDF (motivo de não haver object-src)')]
    public function testAjudaUsaObject(): void
    {
        $twig = (string) file_get_contents(\dirname(__DIR__, 2) . '/templates/ajuda/index.html.twig');

        self::assertStringContainsString('<object class="aj-leitor"', $twig);
    }
}
