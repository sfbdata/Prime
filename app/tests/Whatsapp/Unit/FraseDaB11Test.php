<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Service\AvisoDeSeguranca;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Decisão B11 da spec do WhatsApp (docs/specs/whatsapp-api-oficial-1812.md): um texto único, "Nunca pedimos senha ou
 * código de banco. O código do dia serve só para você conferir que é o escritório.", na boas-vindas e no aviso de
 * segurança. O texto do protótipo que dizia "não pedimos (senha,) código" contradiz o código do dia e não pode voltar
 * em nenhum texto do sistema.
 */
#[CoversClass(AvisoDeSeguranca::class)]
final class FraseDaB11Test extends TestCase
{
    private const FRASE = 'Nunca pedimos senha ou código de banco. O código do dia serve só para você conferir que é o escritório.';

    /** "não pedimos ... código" na mesma frase, com ou sem acento. */
    private const PROIBIDO = '/n[ãa]o\s+pedimos[^.]{0,80}c[óo]digo/iu';

    #[TestDox('a boas-vindas padrão e o aviso de segurança levam a frase da B11')]
    public function testFraseNaBoasVindasENoAviso(): void
    {
        self::assertSame(self::FRASE, AvisoDeSeguranca::FRASE_B11);
        self::assertStringContainsString(self::FRASE, ConfiguracaoDoWhatsapp::BOAS_VINDAS_PADRAO);
        self::assertStringContainsString(self::FRASE, AvisoDeSeguranca::TEXTO);

        $aviso = AvisoDeSeguranca::montar('Silva Advogados', '+55 61 3333-4444');
        self::assertStringStartsWith('Aviso de segurança do escritório Silva Advogados. Este é o nosso único canal de WhatsApp: +55 61 3333-4444.', $aviso);
        self::assertStringNotContainsString('{', $aviso);
    }

    #[TestDox('"não pedimos ... código" saiu: nenhum texto de src, templates, traduções ou JS o tem')]
    public function testTextoAntigoSaiu(): void
    {
        $raiz = \dirname(__DIR__, 3);
        $achados = [];
        foreach (['src', 'templates', 'translations', 'public/js'] as $pasta) {
            $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz . '/' . $pasta, \FilesystemIterator::SKIP_DOTS));
            foreach ($arquivos as $arquivo) {
                if (!$arquivo instanceof \SplFileInfo || !\in_array($arquivo->getExtension(), ['php', 'twig', 'yaml', 'yml', 'xlf', 'js'], true)) {
                    continue;
                }
                if (1 === preg_match(self::PROIBIDO, (string) file_get_contents($arquivo->getPathname()))) {
                    $achados[] = substr($arquivo->getPathname(), \strlen($raiz) + 1);
                }
            }
        }

        self::assertSame([], $achados);
        self::assertSame(1, preg_match(self::PROIBIDO, 'Não pedimos pagamento, PIX, senha ou código por outro número.'), 'o padrão pega o texto do protótipo');
        self::assertSame(0, preg_match(self::PROIBIDO, self::FRASE));
    }
}
