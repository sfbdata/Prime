<?php

declare(strict_types=1);

namespace App\Tests\AssinaturaEletronica\Unit;

use App\AssinaturaEletronica\DTO\PdfAssinadoEnviado;
use App\AssinaturaEletronica\Exception\AcaoRecusada;
use App\AssinaturaEletronica\Service\ConferenciaDeUpload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * O PDF com bytes antes do `%PDF-` (o finfo lê como application/octet-stream) entra no rascunho e no PDF assinado
 * enviado; o binário com extensão .pdf continua recusado.
 */
#[CoversClass(ConferenciaDeUpload::class)]
#[CoversClass(PdfAssinadoEnviado::class)]
final class TipoDoPdfEnviadoTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

    /** @var list<string> */
    private array $temporarios = [];

    protected function tearDown(): void
    {
        foreach ($this->temporarios as $caminho) {
            @unlink($caminho);
        }
    }

    #[TestDox('Rascunho: PDF com bytes antes do cabeçalho passa na conferência')]
    public function testRascunhoAceitaPdfComBytesAntesDoCabecalho(): void
    {
        $upload = $this->upload(str_repeat("\0", 20) . self::PDF, 'contrato.pdf');

        ConferenciaDeUpload::pdf($upload);

        self::assertTrue($upload->isValid(), 'passou sem AcaoRecusada');
    }

    #[TestDox('Rascunho: binário com extensão .pdf segue recusado')]
    public function testRascunhoRecusaBinarioComExtensaoPdf(): void
    {
        $this->expectException(AcaoRecusada::class);

        ConferenciaDeUpload::pdf($this->upload(str_repeat("\0\x01\x02", 40), 'contrato.pdf'));
    }

    #[TestDox('PDF assinado enviado: com bytes antes do cabeçalho entra com os mesmos bytes')]
    public function testPdfAssinadoComBytesAntesDoCabecalho(): void
    {
        $conteudo = str_repeat("\0", 20) . self::PDF;

        $enviado = PdfAssinadoEnviado::de($this->upload($conteudo, 'assinado.pdf'));

        self::assertSame(hash('sha256', $conteudo), $enviado->sha256);
    }

    #[TestDox('PDF assinado enviado: binário com extensão .pdf segue ilegível')]
    public function testPdfAssinadoBinarioSegueRecusado(): void
    {
        $this->expectException(AcaoRecusada::class);

        PdfAssinadoEnviado::de($this->upload(str_repeat("\0\x01\x02", 40), 'assinado.pdf'));
    }

    private function upload(string $conteudo, string $nome): UploadedFile
    {
        $caminho = tempnam(sys_get_temp_dir(), 'pdf-enviado-');
        self::assertIsString($caminho);
        file_put_contents($caminho, $conteudo);
        $this->temporarios[] = $caminho;

        return new UploadedFile($caminho, $nome, null, null, true);
    }
}
