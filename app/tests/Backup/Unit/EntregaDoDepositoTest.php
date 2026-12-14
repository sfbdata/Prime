<?php

declare(strict_types=1);

namespace App\Tests\Backup\Unit;

use App\Backup\DTO\ZipNoDeposito;
use App\Backup\Http\EntregaDoDeposito;
use App\Tests\Shared\Doubles\DepositoNoR2Simulado;
use App\Tests\Shared\Doubles\S3Simulado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** O download do ZIP que está no R2: em blocos, com Range, como a entrega do disco. */
#[CoversClass(EntregaDoDeposito::class)]
final class EntregaDoDepositoTest extends TestCase
{
    private const CONTEUDO = '0123456789';

    private S3Simulado $s3;
    private ZipNoDeposito $zip;

    protected function setUp(): void
    {
        $this->s3  = new S3Simulado();
        $this->zip = new ZipNoDeposito('core/backups/t/7/' . str_repeat('a', 32) . '.zip', \strlen(self::CONTEUDO), hash('sha256', self::CONTEUDO));
        $this->s3->semear($this->zip->chave, self::CONTEUDO);
    }

    /** @param array<string, string> $cabecalhos */
    private function pedir(array $cabecalhos = [], string $metodo = 'GET'): Response
    {
        $requisicao = Request::create('/perfil/backup/1/baixar', $metodo);
        $requisicao->headers->add($cabecalhos);

        return (new EntregaDoDeposito(DepositoNoR2Simulado::com($this->s3), new NullLogger()))
            ->resposta($this->zip, 'backup-bluejus-2026-12-14.zip', $requisicao)
            ->prepare($requisicao);
    }

    private static function corpo(Response $resposta): string
    {
        ob_start();
        $resposta->sendContent();

        return (string) ob_get_clean();
    }

    #[TestDox('arquivo inteiro: 200, tamanho, tipo, anexo com nome, ETag, e o corpo em blocos')]
    public function testInteiro(): void
    {
        $resposta = $this->pedir();

        self::assertSame(200, $resposta->getStatusCode());
        self::assertSame('10', $resposta->headers->get('Content-Length'));
        self::assertSame('application/zip', $resposta->headers->get('Content-Type'));
        self::assertSame('bytes', $resposta->headers->get('Accept-Ranges'));
        self::assertSame('"' . $this->zip->sha256 . '"', $resposta->headers->get('ETag'));
        self::assertSame('attachment; filename=backup-bluejus-2026-12-14.zip', $resposta->headers->get('Content-Disposition'));
        self::assertSame([], $this->s3->requisicoes(), 'nada é lido antes do envio');
        self::assertSame(self::CONTEUDO, self::corpo($resposta));
        self::assertSame(['GET', 'GET', 'GET'], $this->s3->operacoes());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function intervalos(): iterable
    {
        yield 'do meio ao fim (retomada)' => ['bytes=4-', 'bytes 4-9/10', '456789'];
        yield 'começo e fim' => ['bytes=2-5', 'bytes 2-5/10', '2345'];
        yield 'fim além do arquivo' => ['bytes=8-99', 'bytes 8-9/10', '89'];
        yield 'últimos bytes' => ['bytes=-3', 'bytes 7-9/10', '789'];
        yield 'últimos, mais que o arquivo' => ['bytes=-50', 'bytes 0-9/10', self::CONTEUDO];
        yield 'um byte' => ['bytes=0-0', 'bytes 0-0/10', '0'];
    }

    #[DataProvider('intervalos')]
    #[TestDox('Range atendido com 206: $_dataName')]
    public function testIntervalo(string $range, string $contentRange, string $corpo): void
    {
        $resposta = $this->pedir(['Range' => $range]);

        self::assertSame(206, $resposta->getStatusCode());
        self::assertSame($contentRange, $resposta->headers->get('Content-Range'));
        self::assertSame((string) \strlen($corpo), $resposta->headers->get('Content-Length'));
        self::assertSame($corpo, self::corpo($resposta));
    }

    #[TestDox('intervalo que começa depois do fim, ou de zero bytes: 416, sem ler nada')]
    public function testIntervaloImpossivel(): void
    {
        foreach (['bytes=10-', 'bytes=50-60', 'bytes=-0'] as $range) {
            $resposta = $this->pedir(['Range' => $range]);

            self::assertSame(416, $resposta->getStatusCode(), $range);
            self::assertSame('bytes */10', $resposta->headers->get('Content-Range'));
        }
        self::assertSame([], $this->s3->requisicoes());
    }

    #[TestDox('Range malformado, invertido ou de vários intervalos é ignorado: vai o arquivo inteiro')]
    public function testIntervaloIgnorado(): void
    {
        foreach (['bytes=-', 'bytes=5-2', 'bytes=0-1,4-5', 'linhas=0-1', 'bytes=a-b'] as $range) {
            $resposta = $this->pedir(['Range' => $range]);

            self::assertSame(200, $resposta->getStatusCode(), $range);
            self::assertNull($resposta->headers->get('Content-Range'));
        }
    }

    #[TestDox('If-Range do mesmo ZIP retoma; de outro, recomeça do zero')]
    public function testSeMesmoArquivo(): void
    {
        self::assertSame(206, $this->pedir(['Range' => 'bytes=4-', 'If-Range' => '"' . $this->zip->sha256 . '"'])->getStatusCode());
        self::assertSame(200, $this->pedir(['Range' => 'bytes=4-', 'If-Range' => '"outro"'])->getStatusCode());
    }

    #[TestDox('HEAD responde os cabeçalhos sem baixar nada do depósito')]
    public function testHead(): void
    {
        $resposta = $this->pedir(metodo: 'HEAD');

        self::assertSame('10', $resposta->headers->get('Content-Length'));
        self::assertSame('', self::corpo($resposta));
        self::assertSame([], $this->s3->requisicoes());
    }

    #[TestDox('depósito que cai no meio: a transmissão para, sem página de erro dentro do ZIP')]
    public function testQuedaNoMeio(): void
    {
        $resposta = $this->pedir();
        $this->s3->falharNaOperacao('GET', new MockResponse('', ['http_code' => 403]));

        self::assertSame('', self::corpo($resposta));
    }
}
