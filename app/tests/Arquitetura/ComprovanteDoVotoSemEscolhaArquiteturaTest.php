<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Sigilo do voto (spec voto-comprovante-email-1311, restrição 7): o comprovante, por e-mail ou em PDF, é montado só com a
 * participação (unidade, pauta, hora), também no envio automático pela fila. Nenhuma das peças que o montam pode ler opção, voto nominal ou contadores.
 */
#[CoversNothing]
final class ComprovanteDoVotoSemEscolhaArquiteturaTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function pecas(): iterable
    {
        foreach ([
            'src/Voto/Service/MontadorDoComprovante.php',
            'src/Voto/Service/PdfDoComprovante.php',
            'src/Voto/Service/CorreioDoComprovantePorEmail.php',
            'src/Voto/UseCase/BaixarComprovanteUseCase.php',
            'src/Voto/UseCase/EnviarComprovantePorEmailUseCase.php',
            'src/Voto/UseCase/EnviarComprovanteDoVotoUseCase.php',
            'src/Voto/Message/EnviarComprovanteDoVoto.php',
            'src/Voto/MessageHandler/EnviarComprovanteDoVotoHandler.php',
            'templates/voto/cedula/comprovante_pdf.html.twig',
            'src/Voto/UseCase/GerarDocumentoDeAuditoriaUseCase.php',
            'src/Voto/Service/PdfDoDocumentoDeAuditoria.php',
            'src/Voto/DTO/DocumentoDeAuditoria.php',
            'src/Voto/DTO/VotanteNaAuditoria.php',
            'templates/voto/assembleia/documento_auditoria_pdf.html.twig',
        ] as $arquivo) {
            yield $arquivo => [$arquivo];
        }
    }

    #[DataProvider('pecas')]
    #[TestDox('$arquivo não lê opção, voto nominal nem contador')]
    public function testNaoLeAEscolha(string $arquivo): void
    {
        $codigo = (string) file_get_contents(__DIR__ . '/../../' . $arquivo);
        self::assertNotSame('', $codigo, $arquivo);
        foreach (['OpcaoDaPauta', 'VotoNominal', 'opcoes', 'getVotos', 'numeroNulo', 'abstencao'] as $proibido) {
            self::assertStringNotContainsString($proibido, $codigo, "$arquivo cita $proibido");
        }
    }
}
