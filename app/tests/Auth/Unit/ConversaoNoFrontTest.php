<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Conversão do Google Ads no front (spec cookies-google-ads-m6-2 §3 e §4): sai também no "Confirme seu e-mail"
 * (e-mail e Facebook), e a tag só existe nas 3 páginas públicas do funil, nunca no base.
 */
#[CoversNothing]
final class ConversaoNoFrontTest extends TestCase
{
    private const APP = __DIR__ . '/../../..';

    #[TestDox('entrada.js: a conversão sai antes do "Confirme seu e-mail" e antes de navegar no Google')]
    public function testConversaoNosDoisRamos(): void
    {
        $js = (string) file_get_contents(self::APP . '/public/js/auth/entrada.js');
        $noConfirmar = strpos($js, "if (conversao) { window.gtag('event', 'conversion', { send_to: conversao }); }");
        $confirmacao = strpos($js, 'mostrarConfirmacao(typeof r.dados.email');
        self::assertNotFalse($noConfirmar, 'ramo do confirmar (e-mail e Facebook)');
        self::assertNotFalse($confirmacao);
        self::assertLessThan($confirmacao, $noConfirmar);
        self::assertStringContainsString("window.gtag('event', 'conversion', { send_to: conversao, event_callback: seguir });", $js, 'ramo do Google');
        self::assertStringContainsString("typeof window.gtag === 'function'", $js, 'sem a tag, segue sem erro');
    }

    #[TestDox('a tag do Google Ads só é incluída no login, nas vagas e no véu de entrada')]
    public function testTagSoNoFunil(): void
    {
        $achados = [];
        $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::APP . '/templates', \FilesystemIterator::SKIP_DOTS));
        foreach ($arquivos as $arquivo) {
            if (str_contains((string) file_get_contents((string) $arquivo), 'cookies/_google_ads.html.twig')) {
                $achados[] = substr((string) $arquivo, strlen(self::APP . '/templates/'));
            }
        }
        sort($achados);

        self::assertSame(['security/entrando.html.twig', 'security/login.html.twig', 'trabalho_externo/vagas_publicas.html.twig'], $achados);
    }
}
