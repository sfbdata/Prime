<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Validacao\RestricoesAnexoJustificativa;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;

/** A regra do anexo de justificativa: até 10 MB, PDF/JPEG/PNG pelo conteúdo, com as mensagens do catálogo. */
#[CoversClass(RestricoesAnexoJustificativa::class)]
final class RestricoesAnexoJustificativaTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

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
        yield 'PDF' => ['atestado.pdf', self::PDF];
        yield 'PDF com bytes antes do %PDF- (o finfo lê como genérico)' => ['atestado.pdf', str_repeat("\0", 20) . self::PDF];
        yield 'PNG' => ['atestado.png', (string) base64_decode(self::PNG_1X1, true)];
    }

    #[DataProvider('aceitos')]
    #[TestDox('Aceita: $_dataName')]
    public function testAceita(string $nome, string $conteudo): void
    {
        $violacoes = Validation::createValidator()->validate($this->upload($conteudo, $nome), RestricoesAnexoJustificativa::constraint());

        self::assertCount(0, $violacoes);
    }

    /** @return iterable<string, array{string, string}> */
    public static function tiposRecusados(): iterable
    {
        yield 'binário com extensão .pdf' => ['atestado.pdf', str_repeat("\0\x01\x02", 40)];
        yield 'texto' => ['atestado.txt', "atestado\n"];
    }

    #[DataProvider('tiposRecusados')]
    #[TestDox('Recusa o tipo com a mensagem do catálogo: $_dataName')]
    public function testRecusaOTipo(string $nome, string $conteudo): void
    {
        $violacoes = Validation::createValidator()->validate($this->upload($conteudo, $nome), RestricoesAnexoJustificativa::constraint());

        self::assertCount(1, $violacoes);
        self::assertSame(RestricoesAnexoJustificativa::MENSAGEM_TIPO, $violacoes[0]->getMessage());
    }

    #[TestDox('Acima de 10 MB: só a mensagem do tamanho, sem conferir o tipo')]
    public function testRecusaOTamanhoAntesDoTipo(): void
    {
        $caminho = $this->temporario('');
        $arquivo = fopen($caminho, 'r+');
        self::assertNotFalse($arquivo);
        ftruncate($arquivo, 10_000_001);
        fclose($arquivo);

        $violacoes = Validation::createValidator()->validate(new UploadedFile($caminho, 'atestado.pdf', null, null, true), RestricoesAnexoJustificativa::constraint());

        self::assertCount(1, $violacoes);
        self::assertSame(RestricoesAnexoJustificativa::MENSAGEM_TAMANHO, $violacoes[0]->getMessage());
    }

    private function upload(string $conteudo, string $nome): UploadedFile
    {
        return new UploadedFile($this->temporario($conteudo), $nome, null, null, true);
    }

    private function temporario(string $conteudo): string
    {
        $caminho = tempnam(sys_get_temp_dir(), 'anexo-justificativa-');
        self::assertIsString($caminho);
        file_put_contents($caminho, $conteudo);
        $this->temporarios[] = $caminho;

        return $caminho;
    }
}
