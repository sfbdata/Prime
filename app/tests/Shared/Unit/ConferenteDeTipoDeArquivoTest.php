<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use App\Shared\Service\ConferenteDeTipoDeArquivo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Arquivos legítimos que o finfo devolve como genérico (falha do Farlei, 26/12: "Tipo de arquivo não permitido:
 * application/octet-stream" ao anexar .docx). Os casos usam o finfo de verdade: o teste prova o genérico antes de
 * provar a conferência, então quebra também se o finfo do servidor mudar de comportamento.
 */
#[CoversClass(ConferenteDeTipoDeArquivo::class)]
final class ConferenteDeTipoDeArquivoTest extends TestCase
{
    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private const PPTX = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
    private const OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** @var list<string> */
    private array $arquivos = [];

    protected function tearDown(): void
    {
        foreach ($this->arquivos as $caminho) {
            @unlink($caminho);
        }
        $this->arquivos = [];
    }

    /** @return iterable<string, array{string, string, string, string}> nome, conteúdo, genérico do finfo, tipo provado */
    public static function genericosQueOConteudoProva(): iterable
    {
        yield 'docx com docProps antes de word/' => ['contrato.docx', self::ooxml(self::DOCX, 'word/document.xml'), 'application/octet-stream', self::DOCX];
        yield 'xlsx com docProps antes de xl/'   => ['calculo.XLSX', self::ooxml(self::XLSX, 'xl/workbook.xml'), 'application/octet-stream', self::XLSX];
        yield 'pptx com docProps antes de ppt/'  => ['audiencia.pptx', self::ooxml(self::PPTX, 'ppt/presentation.xml'), 'application/octet-stream', self::PPTX];
        yield 'docx que o finfo chama de zip'    => ['contrato.docx', self::zip(['_rels/.rels' => '<x/>', 'word/document.xml' => '<x/>', '[Content_Types].xml' => self::tipos(self::DOCX)]), 'application/zip', self::DOCX];
        yield 'pdf com bytes antes do %PDF-'     => ['peticao.pdf', str_repeat("\0", 20) . "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n", 'application/octet-stream', 'application/pdf'];
        yield 'csv em UTF-16 sem BOM'            => ['clientes.csv', mb_convert_encoding("nome;valor\nJoão;2\n", 'UTF-16LE', 'UTF-8'), 'application/octet-stream', 'text/csv'];
        yield 'txt em UTF-16 sem BOM'            => ['notas.txt', mb_convert_encoding("Ação de cobrança\n", 'UTF-16BE', 'UTF-8'), 'application/octet-stream', 'text/plain'];
    }

    #[DataProvider('genericosQueOConteudoProva')]
    #[TestDox('O finfo devolve o genérico e o conteúdo prova o tipo da extensão')]
    public function testOConteudoProvaOTipoDaExtensao(string $nome, string $conteudo, string $generico, string $provado): void
    {
        $caminho = $this->arquivo($conteudo);
        $mimeDoFinfo = (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($caminho);
        self::assertSame($generico, $mimeDoFinfo, 'a premissa: o finfo não chega ao tipo deste arquivo');

        self::assertSame($provado, ConferenteDeTipoDeArquivo::tipoProvado($caminho, $mimeDoFinfo, ConferenteDeTipoDeArquivo::extensao($nome)));
    }

    /** @return iterable<string, array{string, string}> extensão, MIME do Office antigo */
    public static function officeAntigo(): iterable
    {
        yield 'doc' => ['doc', 'application/msword'];
        yield 'xls' => ['xls', 'application/vnd.ms-excel'];
        yield 'ppt' => ['ppt', 'application/vnd.ms-powerpoint'];
        yield 'msg' => ['msg', 'application/vnd.ms-outlook'];
    }

    #[DataProvider('officeAntigo')]
    #[TestDox('Office antigo: o contêiner OLE (genérico ou CDFV2) vale como o tipo da extensão')]
    public function testOfficeAntigoPeloConteiner(string $extensao, string $mime): void
    {
        $caminho = $this->arquivo(self::OLE . str_repeat("\0", 504));

        self::assertSame($mime, ConferenteDeTipoDeArquivo::tipoProvado($caminho, 'application/octet-stream', $extensao));
        self::assertSame($mime, ConferenteDeTipoDeArquivo::tipoProvado($caminho, 'application/CDFV2', $extensao));
    }

    /** @return iterable<string, array{string, string, string}> nome, conteúdo, MIME do finfo */
    public static function semProva(): iterable
    {
        $binario = "\x00\x01\x02\x03\xFF\xFE\x00\x00" . str_repeat("\x00\x9C", 40);
        yield 'binário com .docx'               => ['contrato.docx', $binario, 'application/octet-stream'];
        yield 'zip genérico com .docx'          => ['contrato.docx', self::zip(['leia-me.txt' => 'oi']), 'application/octet-stream'];
        yield 'pacote de planilha com .docx'    => ['contrato.docx', self::ooxml(self::XLSX, 'xl/workbook.xml'), 'application/octet-stream'];
        yield 'binário com .pdf'                => ['peticao.pdf', $binario, 'application/octet-stream'];
        yield '%PDF- depois de 1024 bytes'      => ['peticao.pdf', str_repeat('x', 1100) . '%PDF-1.4', 'application/octet-stream'];
        yield 'binário com .doc'                => ['parecer.doc', $binario, 'application/octet-stream'];
        yield 'binário com .txt'                => ['notas.txt', $binario, 'application/octet-stream'];
        yield 'binário com .csv'                => ['clientes.csv', $binario, 'application/octet-stream'];
        yield 'binário que vira ideograma em UTF-16' => ['notas.txt', "\x01\x02\x03\xFF" . str_repeat("\x00\x9C", 40), 'application/octet-stream'];
        yield 'imagem com genérico não é imagem' => ['foto.jpg', $binario, 'application/octet-stream'];
        yield 'zip com genérico não é zip'      => ['arquivos.zip', $binario, 'application/octet-stream'];
        yield 'contêiner OLE sem extensão do Office' => ['instalador.dat', self::OLE, 'application/CDFV2'];
        yield 'o finfo já deu o tipo'           => ['contrato.docx', 'qualquer', 'text/html'];
    }

    #[DataProvider('semProva')]
    #[TestDox('Sem prova no conteúdo, nada muda: quem chamou segue com o tipo do finfo')]
    public function testSemProvaDevolveNull(string $nome, string $conteudo, string $mimeDoFinfo): void
    {
        $caminho = $this->arquivo($conteudo);

        self::assertNull(ConferenteDeTipoDeArquivo::tipoProvado($caminho, $mimeDoFinfo, ConferenteDeTipoDeArquivo::extensao($nome)));
    }

    #[TestDox('A extensão sai minúscula e sem ponto ou espaço no fim')]
    public function testExtensao(): void
    {
        self::assertSame('docx', ConferenteDeTipoDeArquivo::extensao('Contrato Final.DOCX'));
        self::assertSame('js', ConferenteDeTipoDeArquivo::extensao('x.js. '));
        self::assertSame('', ConferenteDeTipoDeArquivo::extensao('sem-extensao'));
    }

    private function arquivo(string $conteudo): string
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'conferente_');
        file_put_contents($caminho, $conteudo);
        $this->arquivos[] = $caminho;

        return $caminho;
    }

    /** Pacote OOXML na ordem que leva o finfo ao genérico: `docProps/` entre o `[Content_Types].xml` e a parte principal. */
    private static function ooxml(string $mime, string $partePrincipal): string
    {
        $propriedades = '<?xml version="1.0"?><cp:coreProperties>' . str_repeat('x', 5000) . '</cp:coreProperties>';

        return self::zip([
            '[Content_Types].xml' => self::tipos($mime),
            '_rels/.rels' => '<?xml version="1.0"?><Relationships/>',
            'docProps/core.xml' => $propriedades,
            'docProps/app.xml' => $propriedades,
            $partePrincipal => '<?xml version="1.0"?><x/>',
        ]);
    }

    private static function tipos(string $mime): string
    {
        return '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Override PartName="/x.xml" ContentType="' . $mime . '.main+xml"/></Types>';
    }

    /** @param array<string, string> $entradas */
    private static function zip(array $entradas): string
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'conferente_zip_');
        $zip = new \ZipArchive();
        if ($zip->open($caminho, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('não foi possível montar a amostra ZIP');
        }
        foreach ($entradas as $nome => $conteudo) {
            $zip->addFromString($nome, $conteudo);
        }
        $zip->close();
        $bytes = (string) file_get_contents($caminho);
        @unlink($caminho);

        return $bytes;
    }
}
