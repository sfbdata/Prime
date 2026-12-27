<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * B7 da spec whatsapp-api-oficial-1812 (aprovada pelo Samuel em 18/12): a Meta não apaga a mensagem no celular do
 * contato, então a opção "Apagar no celular do contato" do desenho sai e fica só "Apagar aqui, para a equipe". Este
 * teste impede que o texto antigo volte à tela (template, tradução, JavaScript ou código).
 */
#[CoversNothing]
final class WhatsappSemApagarNoCelularArquiteturaTest extends TestCase
{
    private const TEXTO_PROIBIDO = 'apagar no celular do contato';

    #[TestDox('"Apagar no celular do contato" não aparece em templates, traduções, JavaScript nem código')]
    public function testTextoAntigoContinuaFora(): void
    {
        $raiz = \dirname(__DIR__, 2);
        $achados = [];
        foreach (['templates', 'translations', 'public/js', 'src'] as $pasta) {
            $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz . '/' . $pasta, \FilesystemIterator::SKIP_DOTS));
            foreach ($arquivos as $arquivo) {
                if (!$arquivo instanceof \SplFileInfo || !\in_array($arquivo->getExtension(), ['twig', 'yaml', 'yml', 'xlf', 'js', 'php'], true)) {
                    continue;
                }
                $conteudo = mb_strtolower((string) file_get_contents($arquivo->getPathname()));
                if (str_contains($conteudo, self::TEXTO_PROIBIDO)) {
                    $achados[] = substr($arquivo->getPathname(), \strlen($raiz) + 1);
                }
            }
        }

        self::assertSame([], $achados, 'O texto antigo voltou (B7): use "Apagar aqui, para a equipe".');
    }
}
