<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Unit;

use App\Entity\Auth\User;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaSecao;
use App\Pasta\Enum\OrigemDaAssinatura;
use App\Entity\Tenant\Tenant;
use App\Pasta\Service\ContadorDePaginasDePdf;
use App\Pasta\Service\DetectorDeAssinaturaDigital;
use App\Pasta\UseCase\ResultadoUploadPeca;
use App\Pasta\UseCase\UploadPecaUseCase;
use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\Exception\FalhaDeArmazenamento;
use App\Shared\Service\CompressaoDeArquivoArmazenado;
use App\Shared\Service\CompressorArquivoInterface;
use App\Shared\Service\ResultadoCompressao;
use App\Tests\Shared\Doubles\ArmazenamentoEmMemoria;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Upload de peça na pasta. Desde a E2.4A a gravação é da ponte HTTP + `ArmazenamentoDeArquivos` e,
 * desde a E2.6B, a compressão é pela CHAVE: o use case não conhece caminho nem diretório.
 *
 * O serviço de compressão entra REAL, com o dublê em memória fazendo os dois papéis (armazenamento e
 * materializador) — é política, não infraestrutura trocável; a costura de teste é a interface de
 * baixo, como em `RemocaoAposTransacao`.
 */
#[CoversClass(UploadPecaUseCase::class)]
final class UploadPecaUseCaseTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private EntityManagerInterface&MockObject $em;
    private CompressorArquivoInterface&MockObject $compressor;
    private ArmazenamentoEmMemoria $armazenamento;
    private UploadPecaUseCase $useCase;
    private Pasta $pasta;
    private Tenant $tenant;
    private string $diretorio;

    /** O contador de páginas de teste: devolve `$paginas` e anota com que caminho foi chamado. */
    private ContadorDePaginasDePdf $contador;

    protected function setUp(): void
    {
        $this->em            = $this->createMock(EntityManagerInterface::class);
        $this->compressor    = $this->createMock(CompressorArquivoInterface::class);
        // O serviço só materializa se o compressor disser que trata o MIME (E2.6C).
        $this->compressor->method('trata')->willReturn(true);
        $this->armazenamento = new ArmazenamentoEmMemoria();
        $this->contador      = new class implements ContadorDePaginasDePdf {
            public ?int $paginas = null;
            /** @var list<array{string, bool}> caminho recebido e se o arquivo ainda existia naquele instante */
            public array $chamadas = [];

            public function contar(string $caminhoLocal): ?int
            {
                $this->chamadas[] = [$caminhoLocal, is_file($caminhoLocal)];

                return $this->paginas;
            }
        };
        $this->useCase       = new UploadPecaUseCase(
            $this->em,
            $this->armazenamento,
            new CompressaoDeArquivoArmazenado($this->armazenamento, $this->armazenamento, $this->compressor, new NullLogger()),
            new NullLogger(),
            $this->contador,
            new DetectorDeAssinaturaDigital(),
        );
        $this->tenant        = $this->tenant(7);
        $this->pasta         = (new Pasta())->setTenant($this->tenant);

        $this->diretorio = sys_get_temp_dir() . '/e2-upload-peca-' . bin2hex(random_bytes(6));
        mkdir($this->diretorio, 0o755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->diretorio . '/*') ?: [] as $arquivo) {
            @unlink($arquivo);
        }

        @rmdir($this->diretorio);
    }

    public function testUploadValidoRetornaPastaDocumento(): void
    {
        $file = $this->upload('application/pdf', 1024, 'peticao.pdf');

        $this->compressor->expects($this->never())->method('comprimir');
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $file, 'PECA', null, null, $this->tenant);

        self::assertInstanceOf(ResultadoUploadPeca::class, $resultado);
        $doc = $resultado->documento;
        self::assertInstanceOf(PastaDocumento::class, $doc);
        self::assertSame('PETICAO.PDF', $doc->getTitulo());
        self::assertSame('PECA', $doc->getCategoria());
        self::assertSame('application/pdf', $doc->getMimeType());
        // D30: o tamanho é o que o storage mediu, não os 1024 que o upload declarou.
        self::assertSame(\strlen(self::PDF), $doc->getTamanhoBytes());
        self::assertSame('peticao.pdf', $doc->getNomeOriginal());
        self::assertSame($this->pasta, $doc->getPasta());
        self::assertNull($doc->getSecao());
        self::assertFalse($resultado->compressao->comprimido);

        // O nome guardado é o que o storage cunhou, e o conteúdo é o enviado.
        $gravada = $this->armazenamento->ultimaGravada();
        self::assertSame($gravada->nome, $doc->getCaminhoArquivo());
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.pdf$/', $doc->getCaminhoArquivo());
        self::assertSame(self::PDF, $this->armazenamento->ler($gravada));
    }

    #[TestDox('fatia C: o upload cria o arquivo_armazenado com código DOC e a mesma chave física do documento')]
    public function testUploadCriaOArquivoArmazenado(): void
    {
        $repo = $this->createStub(\App\Pasta\Repository\ArquivoArmazenadoRepository::class);
        $repo->method('existeCodigo')->willReturn(false);
        $useCase = new UploadPecaUseCase(
            $this->em,
            $this->armazenamento,
            new CompressaoDeArquivoArmazenado($this->armazenamento, $this->armazenamento, $this->compressor, new NullLogger()),
            new NullLogger(),
            $this->contador,
            new DetectorDeAssinaturaDigital(),
            null,
            new \App\Pasta\Armazenamento\GeradorDeCodigoDeDocumento($repo),
        );

        $persistidos = [];
        $this->em->method('persist')->willReturnCallback(static function (object $o) use (&$persistidos): void {
            $persistidos[] = $o;
        });

        $doc = $useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'a.pdf'), 'PECA', null, null, $this->tenant)->documento;

        $arquivo = $doc->getArquivo();
        self::assertNotNull($arquivo);
        self::assertContains($arquivo, $persistidos);
        self::assertMatchesRegularExpression('/^DOC-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $arquivo->getCodigo());
        self::assertSame($doc->getCaminhoArquivo(), $arquivo->getChaveFisica());
        self::assertSame($doc->getTamanhoBytes(), $arquivo->getTamanhoBytes());
        self::assertSame($doc->getSha256(), $arquivo->getSha256());
    }

    #[TestDox('R1: a chave gravada tem a categoria de documento e o escopo da pasta')]
    public function testChaveGravadaTemOEscopoDaPasta(): void
    {
        $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'peticao.pdf'), 'PECA', null, null, $this->tenant);

        $gravada = $this->armazenamento->ultimaGravada();
        self::assertSame(CategoriaDeArquivo::PASTA_DOCUMENTO, $gravada->categoria);
        self::assertSame(7, $gravada->escopo->tenantIdOuNull());
    }

    #[TestDox('falha do storage propaga e nada é persistido')]
    public function testFalhaDoStorageNaoPersiste(): void
    {
        $this->armazenamento->falhaAoGravar = new FalhaDeArmazenamento('disco cheio');

        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->never())->method('flush');

        $this->expectException(FalhaDeArmazenamento::class);

        $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'peticao.pdf'), 'PECA', null, null, $this->tenant);
    }

    public function testUploadComDescricaoENumero(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 512, 'doc.pdf'), 'PECA', 'Descrição da peça', '001/2026', $this->tenant);

        self::assertSame('Descrição da peça', $resultado->documento->getDescricao());
        self::assertSame('001/2026', $resultado->documento->getNumero());
    }

    public function testMimeTypeInvalidoLancaInvalidArgumentException(): void
    {
        $file = $this->upload('application/x-executable', 1024, 'malware.exe');

        $this->em->expects($this->never())->method('flush');

        $this->expectException(\InvalidArgumentException::class);

        try {
            $this->useCase->executar($this->pasta, null, $file, 'PECA', null, null, $this->tenant);
        } finally {
            self::assertSame([], $this->armazenamento->gravadas);
        }
    }

    public function testTamanhoExcedidoLancaInvalidArgumentException(): void
    {
        $file = $this->upload('application/pdf', 20 * 1024 * 1024, 'grande.pdf'); // 20 MB > limite de 10 MB

        $this->em->expects($this->never())->method('flush');

        $this->expectException(\InvalidArgumentException::class);

        try {
            $this->useCase->executar($this->pasta, null, $file, 'PECA', null, null, $this->tenant);
        } finally {
            self::assertSame([], $this->armazenamento->gravadas);
        }
    }

    public function testDescricaoENumeroVaziosViramNull(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 100, 'teste.pdf'), 'DEMAIS', '', '', $this->tenant);

        self::assertNull($resultado->documento->getDescricao());
        self::assertNull($resultado->documento->getNumero());
    }

    public function testUploadComSecaoValidaAssociaDocumentoASecao(): void
    {
        $secao = new PastaSecao();
        $secao->setPasta($this->pasta);
        $secao->setTenant($this->tenant);
        $secao->setNome('Documentos do Cliente');

        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, $secao, $this->upload('application/pdf', 512, 'doc.pdf'), 'PECA', null, null, $this->tenant);

        self::assertSame($secao, $resultado->documento->getSecao());
    }

    public function testUploadComSecaoDeTenantErradoLancaAccessDeniedException(): void
    {
        $secao = new PastaSecao();
        $secao->setPasta($this->pasta);
        $secao->setTenant($this->tenant(99));

        $this->em->expects($this->never())->method('flush');

        $this->expectException(AccessDeniedException::class);

        try {
            $this->useCase->executar($this->pasta, $secao, $this->upload('application/pdf', 512, 'doc.pdf'), 'PECA', null, null, $this->tenant);
        } finally {
            self::assertSame([], $this->armazenamento->gravadas);
        }
    }

    public function testUploadComSecaoDeOutraPastaLancaInvalidArgumentException(): void
    {
        $secao = new PastaSecao();
        $secao->setPasta((new Pasta())->setTenant($this->tenant));
        $secao->setTenant($this->tenant);

        $this->em->expects($this->never())->method('flush');

        $this->expectException(\InvalidArgumentException::class);

        try {
            $this->useCase->executar($this->pasta, $secao, $this->upload('application/pdf', 512, 'doc.pdf'), 'PECA', null, null, $this->tenant);
        } finally {
            self::assertSame([], $this->armazenamento->gravadas);
        }
    }

    public function testTextPlainEAceito(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('text/plain', 1 * 1024 * 1024, 'nota.txt'), 'DEMAIS', null, null, $this->tenant);

        self::assertInstanceOf(PastaDocumento::class, $resultado->documento);
        self::assertSame('text/plain', $resultado->documento->getMimeType());
        self::assertStringEndsWith('.txt', $resultado->documento->getCaminhoArquivo());
    }

    public function testApplicationZipEAceito(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/zip', 10 * 1024 * 1024, 'acervo.zip'), 'DEMAIS', null, null, $this->tenant);

        self::assertInstanceOf(PastaDocumento::class, $resultado->documento);
        self::assertSame('application/zip', $resultado->documento->getMimeType());
        self::assertStringEndsWith('.zip', $resultado->documento->getCaminhoArquivo());
    }

    public function testPkcs7SignatureEAceito(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pkcs7-signature', 50 * 1024, 'assinatura.p7s'), 'DEMAIS', null, null, $this->tenant);

        self::assertInstanceOf(PastaDocumento::class, $resultado->documento);
        self::assertSame('application/pkcs7-signature', $resultado->documento->getMimeType());
        self::assertStringEndsWith('.p7s', $resultado->documento->getCaminhoArquivo());
    }

    /** @return iterable<string, array{string, string}> MIME (como o finfo dá) => nome */
    public static function mimesDoDesenho(): iterable
    {
        yield 'GIF'          => ['image/gif', 'carimbo.gif'];
        yield 'WEBP'         => ['image/webp', 'foto.webp'];
        yield 'TIFF'         => ['image/tiff', 'digitalizacao.tif'];
        yield 'HEIC'         => ['image/heic', 'foto.heic'];
        yield 'HEIF'         => ['image/heif', 'foto.heic'];
        yield 'ODT'          => ['application/vnd.oasis.opendocument.text', 'parecer.odt'];
        yield 'ODS'          => ['application/vnd.oasis.opendocument.spreadsheet', 'calculo.ods'];
        yield 'ODP'          => ['application/vnd.oasis.opendocument.presentation', 'audiencia.odp'];
        yield 'PPTX'         => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'sustentacao.pptx'];
        yield 'RTF (text)'   => ['text/rtf', 'contrato.rtf'];
        yield 'RTF (app)'    => ['application/rtf', 'contrato.rtf'];
        yield 'CSV'          => ['text/csv', 'parcelas.csv'];
        yield 'EML'          => ['message/rfc822', 'email.eml'];
        // Lista ampla (decisão do dono, 11/12/2026).
        yield 'PPT'          => ['application/vnd.ms-powerpoint', 'sustentacao.ppt'];
        yield 'MSG'          => ['application/vnd.ms-outlook', 'email.msg'];
        yield 'M4A'          => ['audio/x-m4a', 'recado.m4a'];
        yield 'WAV'          => ['audio/x-wav', 'audiencia.wav'];
        yield 'WAV (audio)'  => ['audio/wav', 'audiencia.wav'];
        yield 'RAR'          => ['application/x-rar', 'provas.rar'];
        yield 'RAR (vnd)'    => ['application/vnd.rar', 'provas.rar'];
        yield '7Z'           => ['application/x-7z-compressed', 'provas.7z'];
        yield 'TAR'          => ['application/x-tar', 'provas.tar'];
        yield 'GZ'           => ['application/gzip', 'provas.tar.gz'];
        yield 'GZ (x-gzip)'  => ['application/x-gzip', 'provas.gz'];
    }

    #[DataProvider('mimesDoDesenho')]
    #[TestDox('DOC-115: os MIMEs que o desenho trata e o visor abre são aceitos e gravados como vieram')]
    public function testMimeDoDesenhoEAceito(string $mime, string $nome): void
    {
        $this->em->expects($this->once())->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload($mime, 1024, $nome), 'DEMAIS', null, null, $this->tenant);

        self::assertSame($mime, $resultado->documento->getMimeType());
        self::assertCount(1, $this->armazenamento->gravadas);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function tetosDoDesenho(): iterable
    {
        yield 'imagem: 3 MB'        => ['image/webp', 'foto.webp', 3];
        yield 'documento: 10 MB'    => ['application/vnd.oasis.opendocument.text', 'parecer.odt', 10];
        yield 'apresentação: 10 MB' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'sustentacao.pptx', 10];
        yield 'CSV: 5 MB'           => ['text/csv', 'parcelas.csv', 5];
        yield 'e-mail: 10 MB'       => ['message/rfc822', 'email.eml', 10];
        yield 'PPT: 10 MB'          => ['application/vnd.ms-powerpoint', 'sustentacao.ppt', 10];
        yield 'MSG: 10 MB'          => ['application/vnd.ms-outlook', 'email.msg', 10];
        yield 'M4A: 10 MB'          => ['audio/x-m4a', 'recado.m4a', 10];
        yield 'WAV: 50 MB'          => ['audio/x-wav', 'audiencia.wav', 50];
        yield 'RAR: 50 MB'          => ['application/x-rar', 'provas.rar', 50];
        yield '7Z: 50 MB'           => ['application/x-7z-compressed', 'provas.7z', 50];
        yield 'TAR: 50 MB'          => ['application/x-tar', 'provas.tar', 50];
        yield 'GZ: 50 MB'           => ['application/gzip', 'provas.tar.gz', 50];
    }

    /** @return iterable<string, array{string, string}> nome => MIME que fica */
    public static function officeAntigoNoConteiner(): iterable
    {
        yield 'DOC' => ['peticao.doc', 'application/msword'];
        yield 'XLS' => ['calculo.XLS', 'application/vnd.ms-excel'];
        yield 'PPT' => ['sustentacao.ppt', 'application/vnd.ms-powerpoint'];
        yield 'MSG' => ['email.msg', 'application/vnd.ms-outlook'];
    }

    #[DataProvider('officeAntigoNoConteiner')]
    #[TestDox('Office antigo que o finfo só reconhece como contêiner (application/CDFV2) vale pelo tipo da extensão')]
    public function testConteinerDoOfficeAntigoFicaComOTipoDaExtensao(string $nome, string $mimeFinal): void
    {
        $this->em->expects($this->once())->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/CDFV2', 2048, $nome), 'DEMAIS', null, null, $this->tenant);

        self::assertSame($mimeFinal, $resultado->documento->getMimeType());
        // gravado com a extensão conferida, não com o .bin que o conteúdo sugeriria
        self::assertStringEndsWith('.'.strtolower(pathinfo($nome, PATHINFO_EXTENSION)), (string) $resultado->documento->getCaminhoArquivo());
    }

    #[TestDox('o contêiner do Office antigo com outra extensão segue recusado')]
    public function testConteinerSemExtensaoDoOfficeERecusado(): void
    {
        $this->em->expects($this->never())->method('flush');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Tipo de arquivo não permitido: application/CDFV2.');
        $this->useCase->executar($this->pasta, null, $this->upload('application/CDFV2', 2048, 'dados.dat'), 'DEMAIS', null, null, $this->tenant);
    }

    /** @return iterable<string, array{string, string}> nome, MIME que o finfo daria */
    public static function programasEScripts(): iterable
    {
        yield 'JS como texto'   => ['pagamento.js', 'text/plain'];
        yield 'BAT como texto'  => ['instalar.BAT', 'text/plain'];
        yield 'VBS como texto'  => ['macro.vbs', 'text/plain'];
        yield 'PS1 como texto'  => ['script.ps1', 'text/plain'];
        yield 'CMD como texto'  => ['rodar.cmd', 'text/plain'];
        yield 'SH como texto'   => ['deploy.sh', 'text/plain'];
        yield 'MSI'             => ['instalador.msi', 'application/CDFV2'];
        yield 'EXE como zip'    => ['programa.exe', 'application/zip'];
        yield 'JS com ponto no fim (o Windows tira o ponto)' => ['pagamento.js.', 'text/plain'];
        yield 'atalho de internet .url' => ['banco.url', 'text/plain'];
    }

    #[DataProvider('programasEScripts')]
    #[TestDox('programas e scripts são recusados pela extensão, mesmo quando o conteúdo parece texto, contêiner ou zip')]
    public function testProgramaOuScriptERecusadoPelaExtensao(string $nome, string $mime): void
    {
        $this->em->expects($this->never())->method('flush');

        try {
            $this->useCase->executar($this->pasta, null, $this->upload($mime, 1024, $nome), 'DEMAIS', null, null, $this->tenant);
            self::fail($nome . ' não pode entrar');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(sprintf('Tipo de arquivo não permitido: .%s (programas e scripts não são aceitos).', strtolower(pathinfo(rtrim($nome, '.'), \PATHINFO_EXTENSION))), $e->getMessage());
        }

        self::assertSame([], $this->armazenamento->gravadas);
    }

    #[DataProvider('tetosDoDesenho')]
    #[TestDox('DOC-115: cada tipo novo tem o teto do padrão do seu tipo')]
    public function testTetoDoTipoNovo(string $mime, string $nome, int $megas): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        // No teto passa…
        $this->useCase->executar($this->pasta, null, $this->upload($mime, $megas * 1024 * 1024, $nome), 'DEMAIS', null, null, $this->tenant);

        // …um byte acima, não.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('excede o limite de %d MB', $megas));
        $this->useCase->executar($this->pasta, null, $this->upload($mime, $megas * 1024 * 1024 + 1, $nome), 'DEMAIS', null, null, $this->tenant);
    }

    /** @return iterable<string, array{string, string, string}> nome, conteúdo do pacote, MIME que fica */
    public static function pacotesCoerentes(): iterable
    {
        yield 'ODT'  => ['parecer.odt', self::odf('application/vnd.oasis.opendocument.text'), 'application/vnd.oasis.opendocument.text'];
        yield 'ODS'  => ['calculo.ODS', self::odf('application/vnd.oasis.opendocument.spreadsheet'), 'application/vnd.oasis.opendocument.spreadsheet'];
        yield 'ODP'  => ['audiencia.odp', self::odf('application/vnd.oasis.opendocument.presentation'), 'application/vnd.oasis.opendocument.presentation'];
        yield 'PPTX' => ['sustentacao.pptx', self::zip(['[Content_Types].xml' => self::TIPOS_PPTX]), 'application/vnd.openxmlformats-officedocument.presentationml.presentation'];
        yield 'DOCX' => ['contrato.docx', self::zip(['[Content_Types].xml' => '<Types><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>']), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
        yield 'XLSX' => ['calculo.xlsx', self::zip(['[Content_Types].xml' => '<Types><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>']), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
    }

    #[DataProvider('pacotesCoerentes')]
    #[TestDox('DOC-115: application/zip com extensão de documento entra quando o pacote declara o mesmo tipo, e fica com o MIME do pacote')]
    public function testZipComPacoteCoerenteFicaComOMimeDoPacote(string $nome, string $conteudo, string $mimeFinal): void
    {
        $this->em->expects($this->once())->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/zip', 2048, $nome, $conteudo), 'DEMAIS', null, null, $this->tenant);

        self::assertSame($mimeFinal, $resultado->documento->getMimeType());
        // gravado com a extensão conferida, não com o .zip que o conteúdo sugeriria
        self::assertStringEndsWith('.'.strtolower(pathinfo($nome, PATHINFO_EXTENSION)), (string) $resultado->documento->getCaminhoArquivo());
    }

    /** @return iterable<string, array{string, string}> nome, conteúdo */
    public static function pacotesIncoerentes(): iterable
    {
        yield 'zip genérico .odt'             => ['parecer.odt', self::zip(['leia-me.txt' => 'oi'])];
        yield 'pacote ODS com .odt'           => ['parecer.odt', self::odf('application/vnd.oasis.opendocument.spreadsheet')];
        yield 'mimetype com sufixo'           => ['parecer.odt', self::odf('application/vnd.oasis.opendocument.text-template')];
        yield 'zip genérico .pptx'            => ['sustentacao.pptx', self::zip(['[Content_Types].xml' => '<Types/>'])];
        yield 'DOCX com .pptx'                => ['sustentacao.pptx', self::zip(['[Content_Types].xml' => '<Types><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>'])];
        yield 'zip genérico .docx'            => ['contrato.docx', self::zip(['[Content_Types].xml' => '<Types/>'])];
        yield 'PPTX com .xlsx'                => ['calculo.xlsx', self::zip(['[Content_Types].xml' => self::TIPOS_PPTX])];
        yield 'nem zip é (finfo mentiu)'      => ['parecer.odt', 'não sou zip'];
    }

    #[DataProvider('pacotesIncoerentes')]
    #[TestDox('DOC-115: application/zip com extensão de documento e pacote que não declara o tipo é recusado antes de gravar')]
    public function testZipComPacoteIncoerenteERecusado(string $nome, string $conteudo): void
    {
        $this->em->expects($this->never())->method('flush');

        try {
            $this->useCase->executar($this->pasta, null, $this->upload('application/zip', 2048, $nome, $conteudo), 'DEMAIS', null, null, $this->tenant);
            self::fail('zip incoerente com a extensão não pode entrar');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('o conteúdo não é um arquivo .' . strtolower(pathinfo($nome, \PATHINFO_EXTENSION)) . ' válido', $e->getMessage());
        }

        self::assertSame([], $this->armazenamento->gravadas);
    }

    /** @return iterable<string, array{string, string, string}> nome, conteúdo, MIME que fica */
    public static function genericoQueOConteudoProva(): iterable
    {
        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504);
        yield 'DOCX' => ['contrato.docx', self::zip(['[Content_Types].xml' => '<Types><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>']), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
        yield 'XLSX' => ['calculo.xlsx', self::zip(['[Content_Types].xml' => '<Types><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>']), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
        yield 'PPTX' => ['sustentacao.pptx', self::zip(['[Content_Types].xml' => self::TIPOS_PPTX]), 'application/vnd.openxmlformats-officedocument.presentationml.presentation'];
        yield 'ODT'  => ['parecer.odt', self::odf('application/vnd.oasis.opendocument.text'), 'application/vnd.oasis.opendocument.text'];
        yield 'PDF com bytes antes do cabeçalho' => ['peticao.pdf', str_repeat("\0", 20) . self::PDF, 'application/pdf'];
        yield 'DOC' => ['parecer.doc', $ole, 'application/msword'];
        yield 'XLS' => ['calculo.xls', $ole, 'application/vnd.ms-excel'];
        yield 'PPT' => ['audiencia.ppt', $ole, 'application/vnd.ms-powerpoint'];
        yield 'CSV em UTF-16' => ['clientes.csv', mb_convert_encoding("nome;valor\nJoão;2\n", 'UTF-16LE', 'UTF-8'), 'text/csv'];
    }

    #[DataProvider('genericoQueOConteudoProva')]
    #[TestDox('Falha de 26/12: application/octet-stream com extensão de documento entra quando o conteúdo prova o tipo, gravado com a extensão')]
    public function testOctetStreamComConteudoQueProvaEntra(string $nome, string $conteudo, string $mimeFinal): void
    {
        $this->em->expects($this->once())->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/octet-stream', 2048, $nome, $conteudo), 'DEMAIS', null, null, $this->tenant);

        self::assertSame($mimeFinal, $resultado->documento->getMimeType());
        self::assertStringEndsWith('.' . pathinfo($nome, PATHINFO_EXTENSION), (string) $resultado->documento->getCaminhoArquivo());
    }

    #[TestDox('Falha de 26/12: application/octet-stream com .docx que não é pacote de Word é recusado antes de gravar')]
    public function testOctetStreamComPacoteIncoerenteERecusado(): void
    {
        $this->em->expects($this->never())->method('flush');

        try {
            $this->useCase->executar($this->pasta, null, $this->upload('application/octet-stream', 2048, 'contrato.docx', self::zip(['[Content_Types].xml' => self::TIPOS_PPTX])), 'DEMAIS', null, null, $this->tenant);
            self::fail('pacote de outro tipo com .docx não pode entrar');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('o conteúdo não é um arquivo .docx válido', $e->getMessage());
        }

        self::assertSame([], $this->armazenamento->gravadas);
    }

    /** @return iterable<string, array{string}> */
    public static function binarioComExtensaoDeDocumento(): iterable
    {
        foreach (['peticao.pdf', 'parecer.doc', 'calculo.xls', 'notas.txt', 'clientes.csv', 'foto.jpg', 'arquivos.zip', 'dados.rtf'] as $nome) {
            yield $nome => [$nome];
        }
    }

    #[DataProvider('binarioComExtensaoDeDocumento')]
    #[TestDox('Falha de 26/12: binário qualquer com extensão de documento segue recusado; a extensão sozinha não prova nada')]
    public function testOctetStreamSemProvaSegueRecusado(string $nome): void
    {
        $this->em->expects($this->never())->method('flush');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Tipo de arquivo não permitido: application/octet-stream.');

        $this->useCase->executar($this->pasta, null, $this->upload('application/octet-stream', 2048, $nome, "\x00\x01\x02\xFF" . str_repeat("\x00\x9C", 40)), 'DEMAIS', null, null, $this->tenant);
    }

    #[TestDox('DOC-115: executável ou HTML com nome .odt seguem recusados — o MIME é do conteúdo, não da extensão')]
    public function testExecutavelEHtmlRenomeadosSeguemRecusados(): void
    {
        $this->em->expects($this->never())->method('flush');

        foreach (['application/x-dosexec', 'application/x-executable', 'text/html'] as $mime) {
            try {
                $this->useCase->executar($this->pasta, null, $this->upload($mime, 1024, 'parecer.odt'), 'DEMAIS', null, null, $this->tenant);
                self::fail($mime . ' não pode entrar');
            } catch (\InvalidArgumentException $e) {
                self::assertSame(sprintf('Tipo de arquivo não permitido: %s.', $mime), $e->getMessage());
            }
        }

        self::assertSame([], $this->armazenamento->gravadas);
    }

    private const TIPOS_PPTX = '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/></Types>';

    private static function odf(string $mime): string
    {
        return self::zip(['content.xml' => '<?xml version="1.0"?><x/>', 'mimetype' => $mime]);
    }

    /** @param array<string, string> $entradas */
    private static function zip(array $entradas): string
    {
        $caminho = tempnam(sys_get_temp_dir(), 'doc115_unit_');
        $zip     = new \ZipArchive();
        if ($caminho === false || $zip->open($caminho, \ZipArchive::OVERWRITE) !== true) {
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

    /**
     * `audio/opus` não tem extensão no mapa do Symfony: `guessExtension()` devolve null e o nome
     * termina em `.bin` — exatamente como no `salvar()` antigo (`?? 'bin'`).
     */
    public function testAudioOpusEAceito(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('audio/opus', 5 * 1024 * 1024, 'gravacao.opus'), 'DEMAIS', null, null, $this->tenant);

        self::assertInstanceOf(PastaDocumento::class, $resultado->documento);
        self::assertSame('audio/opus', $resultado->documento->getMimeType());
        self::assertStringEndsWith('.bin', $resultado->documento->getCaminhoArquivo());
    }

    public function testReduzirTamanhoComprimeEGravaTamanhoFinal(): void
    {
        $menor      = 'pdf menor';
        $comprimido = null;
        $this->compressor->expects($this->once())
            ->method('comprimir')
            ->willReturnCallback(static function (string $caminho, string $mime) use (&$comprimido, $menor): ResultadoCompressao {
                // O que chega é uma CÓPIA gravável com o conteúdo do arquivo, fora do volume.
                $comprimido = [file_get_contents($caminho), $mime];
                file_put_contents($caminho, $menor);

                return new ResultadoCompressao(5000, 1500, true, true);
            });

        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 5000, 'grande.pdf'), 'PECA', null, null, $this->tenant, true);

        $gravada = $this->armazenamento->ultimaGravada();
        self::assertSame([self::PDF, 'application/pdf'], $comprimido, 'o compressor não recebeu o conteúdo recém-gravado');
        self::assertSame($menor, $this->armazenamento->ler($gravada), 'a versão comprimida não voltou para a chave');
        // D30: o tamanho é o MEDIDO depois da regravação, não os 1500 que o compressor relatou.
        self::assertSame(\strlen($menor), $resultado->documento->getTamanhoBytes());
        self::assertTrue($resultado->compressao->comprimido);
        self::assertTrue($resultado->compressao->eraAssinado);
    }

    #[TestDox('sha256: sem compressão, o hash persistido é o do arquivo enviado — calculado antes de mover')]
    public function testSha256EhDoArquivoEnviado(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'peticao.pdf'), 'PECA', null, null, $this->tenant);

        self::assertSame(hash('sha256', self::PDF), $resultado->documento->getSha256());
        self::assertSame(
            hash('sha256', $this->armazenamento->ler($this->armazenamento->ultimaGravada())),
            $resultado->documento->getSha256(),
            'o hash tem de descrever o que está no storage',
        );
    }

    #[TestDox('sha256: com compressão, o hash é do arquivo que FICOU no storage, não do upload')]
    public function testSha256DepoisDaCompressaoEhDoArquivoQueFicou(): void
    {
        $menor = 'pdf menor';
        $this->compressor->method('comprimir')
            ->willReturnCallback(static function (string $caminho) use ($menor): ResultadoCompressao {
                file_put_contents($caminho, $menor);

                return new ResultadoCompressao(5000, 1500, true, false);
            });
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 5000, 'grande.pdf'), 'PECA', null, null, $this->tenant, true);

        self::assertSame($menor, $this->armazenamento->ler($this->armazenamento->ultimaGravada()));
        self::assertSame(hash('sha256', $menor), $resultado->documento->getSha256());
        self::assertNotSame(hash('sha256', self::PDF), $resultado->documento->getSha256(), 'o hash do upload não descreve mais o arquivo');
    }

    #[TestDox('sha256: falha ao reler o comprimido não derruba o upload — documento gravado com sha256 null')]
    public function testFalhaAoRelerOComprimidoGravaSha256Nulo(): void
    {
        $this->compressor->method('comprimir')
            ->willReturnCallback(static function (string $caminho): ResultadoCompressao {
                file_put_contents($caminho, 'pdf menor');

                return new ResultadoCompressao(5000, 1500, true, false);
            });
        // A compressão não usa abrir() (cópia gravável + gravar); só o hash pós-compressão usa.
        $this->armazenamento->falhaAoAbrir = new FalhaDeArmazenamento('leitura indisponível');
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 5000, 'grande.pdf'), 'PECA', null, null, $this->tenant, true);

        self::assertTrue($resultado->compressao->comprimido);
        self::assertNull($resultado->documento->getSha256());
        self::assertSame('pdf menor', $this->armazenamento->ler($this->armazenamento->ultimaGravada()));
    }

    #[TestDox('sha256: reduzir pedido mas nada comprimido — o original ficou, e o hash é o dele')]
    public function testSha256QuandoACompressaoNaoAlterouOArquivo(): void
    {
        $this->compressor->method('comprimir')
            ->willReturn(new ResultadoCompressao(5000, 5000, false, false));
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 5000, 'grande.pdf'), 'PECA', null, null, $this->tenant, true);

        self::assertSame(self::PDF, $this->armazenamento->ler($this->armazenamento->ultimaGravada()));
        self::assertSame(hash('sha256', self::PDF), $resultado->documento->getSha256());
    }

    #[TestDox('D30: sem reduzir, o tamanho gravado é o medido pelo storage — não o declarado no upload')]
    public function testTamanhoVemDoStorageMesmoSemComprimir(): void
    {
        $this->armazenamento->tamanhoRelatado = 4242;
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'peticao.pdf'), 'PECA', null, null, $this->tenant);

        self::assertSame(4242, $resultado->documento->getTamanhoBytes());
    }

    #[TestDox('D1: PDF recebe as páginas do contador, chamado no caminho do upload ANTES de mover')]
    public function testPdfRecebeAsPaginasDoContador(): void
    {
        $this->contador->paginas = 7;
        $this->em->method('persist');
        $this->em->method('flush');
        $file = $this->upload('application/pdf', 1024, 'peticao.pdf');
        $caminhoDoUpload = $file->getPathname();

        $resultado = $this->useCase->executar($this->pasta, null, $file, 'PECA', null, null, $this->tenant);

        self::assertSame(7, $resultado->documento->getPaginas());
        self::assertSame([[$caminhoDoUpload, true]], $this->contador->chamadas, 'contado no temporário do upload, com o arquivo ainda lá');
    }

    #[TestDox('D1: o que não é PDF não passa pelo contador e fica com paginas NULL')]
    public function testNaoPdfNaoChamaOContador(): void
    {
        $this->contador->paginas = 7;
        $this->em->method('persist');
        $this->em->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('text/plain', 100, 'nota.txt'), 'DEMAIS', null, null, $this->tenant);

        self::assertNull($resultado->documento->getPaginas());
        self::assertSame([], $this->contador->chamadas);
    }

    #[TestDox('D1: contador que não conta (NULL) não derruba o upload — paginas fica NULL')]
    public function testContadorQueNaoContaDeixaNull(): void
    {
        $this->contador->paginas = null;
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $resultado = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'peticao.pdf'), 'PECA', null, null, $this->tenant);

        self::assertNull($resultado->documento->getPaginas());
        self::assertCount(1, $this->contador->chamadas);
    }

    #[TestDox('D1: quem enviou fica no documento; sem usuário (importação, Drive) fica NULL')]
    public function testEnviadoPor(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');
        $quem = (new User())->setEmail('quem@test.com');

        $comAutor = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'a.pdf'), 'PECA', null, null, $this->tenant, false, $quem);
        $semAutor = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'b.pdf'), 'PECA', null, null, $this->tenant);

        self::assertSame($quem, $comAutor->documento->getEnviadoPor());
        self::assertNull($semAutor->documento->getEnviadoPor());
        self::assertNull($comAutor->documento->getModificadoEm(), 'upload não é modificação');
    }

    /**
     * Upload de teste: arquivo real (a ponte o move de verdade), com MIME e tamanho DECLARADOS. O
     * que se testa aqui é a lista de tipos e o limite por tipo, e produzir conteúdo real de
     * `audio/opus` ou de 20 MB não acrescentaria nada — `isValid()`, `move()` e
     * `guessExtension()` continuam os do framework.
     *
     * Ler MIME ou tamanho DEPOIS do `move()` falha aqui como falharia no `UploadedFile` real
     * ("stat failed"): é a classe de defeito que derrubava o Kanban e o ServiceDesk, e a sobrescrita
     * não pode escondê-la.
     */
    // ── Selo "Assinado" ─────────────────────────────────────────────────────────

    private const PDF_ASSINADO = "%PDF-1.7\n1 0 obj << /Type /Catalog >> endobj\n"
        . "5 0 obj\n<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /ETSI.CAdES.detached /ByteRange [0 10 20 30] /Contents <3082> >>\nendobj\n"
        . "trailer << /Root 1 0 R >>\n%%EOF\n";

    #[TestDox('PDF com assinatura digital embutida nasce com o selo, origem digital, por quem enviou')]
    public function testPdfAssinadoNasceComSelo(): void
    {
        $autor = new User();
        $this->em->method('persist');
        $this->em->method('flush');

        $doc = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'contrato.pdf', self::PDF_ASSINADO), 'CONTRATO', null, null, $this->tenant, false, $autor)->documento;

        self::assertTrue($doc->estaAssinado());
        self::assertSame(OrigemDaAssinatura::Digital, $doc->getAssinaturaOrigem());
        self::assertSame($autor, $doc->getAssinadoPor());
        self::assertSame($doc->getCarregadoEm(), $doc->getAssinadoEm());
    }

    #[TestDox('.p7s nasce com o selo pela extensão')]
    public function testP7sNasceComSelo(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $doc = $this->useCase->executar($this->pasta, null, $this->upload('application/pkcs7-signature', 1024, 'contrato.pdf.p7s', 'binario'), 'DEMAIS', null, null, $this->tenant)->documento;

        self::assertSame(OrigemDaAssinatura::Digital, $doc->getAssinaturaOrigem());
    }

    #[TestDox('PDF comum nasce sem selo')]
    public function testPdfComumSemSelo(): void
    {
        $this->em->method('persist');
        $this->em->method('flush');

        $doc = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 1024, 'peticao.pdf'), 'PECA', null, null, $this->tenant)->documento;

        self::assertFalse($doc->estaAssinado());
        self::assertNull($doc->getAssinaturaOrigem());
    }

    #[TestDox('PDF assinado que a compressão regravou perdeu a assinatura: nasce sem selo')]
    public function testPdfAssinadoComprimidoSemSelo(): void
    {
        $this->compressor->method('comprimir')
            ->willReturnCallback(static function (string $caminho): ResultadoCompressao {
                file_put_contents($caminho, 'pdf menor');

                return new ResultadoCompressao(5000, 1500, true, true);
            });
        $this->em->method('persist');
        $this->em->method('flush');

        $doc = $this->useCase->executar($this->pasta, null, $this->upload('application/pdf', 5000, 'contrato.pdf', self::PDF_ASSINADO), 'CONTRATO', null, null, $this->tenant, true)->documento;

        self::assertFalse($doc->estaAssinado());
    }

    private function upload(string $mime, int $tamanho, string $nome, ?string $conteudo = null): UploadedFile
    {
        $caminho = $this->diretorio . '/' . bin2hex(random_bytes(4));
        file_put_contents($caminho, $conteudo ?? self::PDF);

        return new class ($caminho, $nome, $mime, $tamanho) extends UploadedFile {
            public function __construct(
                string $caminho,
                string $nome,
                private readonly string $mimeDeclarado,
                private readonly int $tamanhoDeclarado,
            ) {
                parent::__construct($caminho, $nome, $mimeDeclarado, null, true);
            }

            private bool $movido = false;

            public function move(string $directory, ?string $name = null): \Symfony\Component\HttpFoundation\File\File
            {
                $this->movido = true;

                return parent::move($directory, $name);
            }

            public function getMimeType(): ?string
            {
                $this->exigirNaoMovido();

                return $this->mimeDeclarado;
            }

            public function getSize(): int|false
            {
                $this->exigirNaoMovido();

                return $this->tamanhoDeclarado;
            }

            private function exigirNaoMovido(): void
            {
                if ($this->movido) {
                    throw new \RuntimeException('SplFileInfo::getSize(): stat failed — metadado lido depois do move()');
                }
            }
        };
    }

    private function tenant(int $id): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);

        return $tenant;
    }
}
