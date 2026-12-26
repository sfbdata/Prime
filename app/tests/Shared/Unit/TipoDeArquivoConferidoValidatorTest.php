<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use App\Shared\Validacao\TipoDeArquivoConferido;
use App\Shared\Validacao\TipoDeArquivoConferidoValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[CoversClass(TipoDeArquivoConferido::class)]
#[CoversClass(TipoDeArquivoConferidoValidator::class)]
final class TipoDeArquivoConferidoValidatorTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    private const MENSAGEM = 'Tipo não aceito.';

    /** @var list<string> */
    private array $temporarios = [];

    protected function tearDown(): void
    {
        foreach ($this->temporarios as $caminho) {
            @unlink($caminho);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function aceitos(): iterable
    {
        yield 'PDF comum' => ['peticao.pdf', self::PDF];
        yield 'PDF com bytes antes do %PDF-' => ['peticao.pdf', str_repeat("\0", 20) . self::PDF];
        yield 'DOCX com docProps antes de word' => ['contrato.docx', self::docxComDocPropsAntes()];
        yield 'DOC antigo (assinatura OLE)' => ['peticao.doc', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504)];
    }

    #[DataProvider('aceitos')]
    #[TestDox('Aceita: $_dataName')]
    public function testAceita(string $nome, string $conteudo): void
    {
        $violacoes = self::validador()->validate($this->upload($conteudo, $nome), self::restricao());

        self::assertCount(0, $violacoes);
    }

    /** @return iterable<string, array{string, string}> */
    public static function recusados(): iterable
    {
        yield 'binário com extensão .pdf' => ['peticao.pdf', str_repeat("\0\x01\x02", 40)];
        yield 'binário com extensão .docx' => ['contrato.docx', str_repeat("\0\x01\x02", 40)];
        yield 'HTML com extensão .pdf' => ['peticao.pdf', "<html><body>oi</body></html>\n"];
    }

    #[DataProvider('recusados')]
    #[TestDox('Recusa com a mensagem dada: $_dataName')]
    public function testRecusa(string $nome, string $conteudo): void
    {
        $violacoes = self::validador()->validate($this->upload($conteudo, $nome), self::restricao());

        self::assertCount(1, $violacoes);
        self::assertSame(self::MENSAGEM, $violacoes[0]->getMessage());
    }

    #[TestDox('Vazio e upload que falhou ficam com o Assert\File: nenhuma violação daqui')]
    public function testVazioEUploadQueFalhouNaoSaoDaqui(): void
    {
        $caminho = $this->temporario('');
        $falhou = new UploadedFile($caminho, 'peticao.pdf', null, \UPLOAD_ERR_INI_SIZE, true);

        self::assertCount(0, self::validador()->validate(null, self::restricao()));
        self::assertCount(0, self::validador()->validate($falhou, self::restricao()));
    }

    #[TestDox('O que o finfo já aceitava continua valendo: .pptx que o finfo lê como zip, numa lista com zip e sem pptx')]
    public function testOTipoDoFinfoNaListaSegueValendo(): void
    {
        $caminho = $this->temporario(self::pptxComRelsAntes());
        self::assertSame('application/zip', (new \finfo(\FILEINFO_MIME_TYPE))->file($caminho), 'premissa: o finfo lê como zip');
        $restricao = new TipoDeArquivoConferido(tipos: ['application/zip'], mensagem: self::MENSAGEM);

        $violacoes = self::validador()->validate(new UploadedFile($caminho, 'audiencia.pptx', null, null, true), $restricao);

        self::assertCount(0, $violacoes);
    }

    #[TestDox('Caminho em texto, como o Assert\File aceita, também é conferido')]
    public function testCaminhoEmTextoEConferido(): void
    {
        $binario = $this->temporario(str_repeat("\0\x01\x02", 40));

        self::assertCount(1, self::validador()->validate($binario, self::restricao()));
    }

    private static function restricao(): TipoDeArquivoConferido
    {
        return new TipoDeArquivoConferido(tipos: ['application/pdf', self::DOCX, 'application/msword'], mensagem: self::MENSAGEM);
    }

    /** O .pptx que o finfo 5.46 lê como application/zip: `_rels/` antes do `[Content_Types].xml`. */
    private static function pptxComRelsAntes(): string
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'tipo_conferido_pptx_');
        $zip = new \ZipArchive();
        if ($zip->open($caminho, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('não foi possível montar a amostra ZIP');
        }
        $zip->addFromString('_rels/.rels', '<x/>');
        $zip->addFromString('ppt/presentation.xml', '<x/>');
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Override PartName="/x.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/></Types>');
        $zip->close();
        $bytes = (string) file_get_contents($caminho);
        @unlink($caminho);

        return $bytes;
    }

    private static function validador(): ValidatorInterface
    {
        return Validation::createValidator();
    }

    private function upload(string $conteudo, string $nome): UploadedFile
    {
        return new UploadedFile($this->temporario($conteudo), $nome, null, null, true);
    }

    private function temporario(string $conteudo): string
    {
        $caminho = tempnam(sys_get_temp_dir(), 'tipo-conferido-');
        self::assertIsString($caminho);
        file_put_contents($caminho, $conteudo);
        $this->temporarios[] = $caminho;

        return $caminho;
    }

    /** O .docx que o finfo 5.46 lê como application/octet-stream: `docProps/` entre o `[Content_Types].xml` e `word/`. */
    private static function docxComDocPropsAntes(): string
    {
        $propriedades = '<?xml version="1.0"?><cp:coreProperties>' . str_repeat('x', 5000) . '</cp:coreProperties>';
        $caminho = (string) tempnam(sys_get_temp_dir(), 'tipo_conferido_zip_');
        $zip = new \ZipArchive();
        if ($zip->open($caminho, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('não foi possível montar a amostra ZIP');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Override PartName="/x.xml" ContentType="' . self::DOCX . '.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships/>');
        $zip->addFromString('docProps/core.xml', $propriedades);
        $zip->addFromString('docProps/app.xml', $propriedades);
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><x/>');
        $zip->close();
        $bytes = (string) file_get_contents($caminho);
        @unlink($caminho);

        return $bytes;
    }
}
