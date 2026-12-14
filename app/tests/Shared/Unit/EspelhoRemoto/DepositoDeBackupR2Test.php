<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\EspelhoRemoto;

use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;
use App\Shared\DepositoDeBackup\ChaveNoDeposito;
use App\Shared\DepositoDeBackup\FalhaNoDeposito;
use App\Shared\EspelhoRemoto\R2\ClienteR2;
use App\Shared\EspelhoRemoto\R2\DepositoDeBackupR2;
use App\Tests\Shared\Doubles\PausaSemEspera;
use App\Tests\Shared\Doubles\S3Simulado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Response\MockResponse;

/** O depósito contra o {@see S3Simulado}: sem rede, sem credencial real. */
#[CoversClass(DepositoDeBackupR2::class)]
#[CoversClass(ChaveNoDeposito::class)]
#[CoversClass(FalhaNoDeposito::class)]
final class DepositoDeBackupR2Test extends TestCase
{
    private const SEGREDO = 'SEGREDO-DE-TESTE-QUE-NUNCA-PODE-VAZAR';
    private const NOME = '0123456789abcdef0123456789abcdef.zip';

    private S3Simulado $s3;
    private PausaSemEspera $pausa;
    private DepositoDeBackupR2 $deposito;
    private string $chave;

    protected function setUp(): void
    {
        $this->s3       = new S3Simulado();
        $this->pausa    = new PausaSemEspera();
        $this->deposito = new DepositoDeBackupR2(
            $this->pausa,
            $this->s3->endpoint,
            $this->s3->bucket,
            $this->s3->chaveDeAcesso,
            self::SEGREDO,
            new NullLogger(),
            ClienteR2::criar($this->s3->endpoint, $this->s3->chaveDeAcesso, self::SEGREDO, $this->s3->cliente()),
            tamanhoDaParte: 10,
            tamanhoDoBloco: 4,
        );
        $this->chave = ChaveNoDeposito::de(7, self::NOME);
    }

    #[TestDox('a chave é core/backups/t/{escritório}/{nome}, fora do prefixo do espelho, e o nome novo não repete')]
    public function testChave(): void
    {
        self::assertSame('core/backups/t/7/' . self::NOME, $this->chave);
        self::assertTrue(ChaveNoDeposito::ehNomeDoDeposito(ChaveNoDeposito::novoNome()));
        self::assertNotSame(ChaveNoDeposito::novoNome(), ChaveNoDeposito::novoNome());
        self::assertFalse(ChaveNoDeposito::ehNomeDoDeposito('../' . self::NOME));
    }

    /** @return iterable<string, array{string}> */
    public static function chavesDeFora(): iterable
    {
        yield 'acervo do espelho' => ['core/t/7/uploads/pastas/contrato.pdf'];
        yield 'ZIP no prefixo do espelho' => ['core/t/7/uploads/pastas/backups/7/' . self::NOME];
        yield 'global do espelho' => ['core/g/uploads/perfil/foto.jpg'];
        yield 'só o prefixo' => ['core/backups/'];
        yield 'só o escritório' => ['core/backups/t/7/'];
        yield 'sobe de diretório' => ['core/backups/t/7/../../t/7/' . self::NOME];
        yield 'escritório zero' => ['core/backups/t/0/' . self::NOME];
        yield 'nome livre' => ['core/backups/t/7/contrato.zip'];
        yield 'outra extensão' => ['core/backups/t/7/0123456789abcdef0123456789abcdef.pdf'];
        yield 'quebra de linha no fim' => ['core/backups/t/7/' . self::NOME . "\n"];
        yield 'prefixo parecido' => ['core/backups2/t/7/' . self::NOME];
        yield 'barra no começo' => ['/core/backups/t/7/' . self::NOME];
        yield 'vazia' => [''];
    }

    #[DataProvider('chavesDeFora')]
    #[TestDox('recusa chave fora de core/backups/ em toda operação, sem nenhuma requisição: $_dataName')]
    public function testRecusaChaveForaDoPrefixo(string $chave): void
    {
        $this->s3->semear($chave, 'conteúdo de outro');
        $operacoes = [
            'enviar'    => fn () => $this->deposito->enviar($chave, self::stream('zip'), 3, hash('sha256', 'zip')),
            'tamanhoDe' => fn () => $this->deposito->tamanhoDe($chave),
            'ler'       => fn () => $this->deposito->ler($chave, 0, 1),
            'excluir'   => fn () => $this->deposito->excluir($chave),
        ];

        foreach ($operacoes as $nome => $operacao) {
            try {
                $operacao();
                self::fail($nome . ' aceitou chave fora do depósito');
            } catch (ChaveDeArquivoInvalida) {
            }
        }

        self::assertSame([], $this->s3->requisicoes());
        self::assertSame('conteúdo de outro', $this->s3->conteudoDe($chave));
    }

    #[TestDox('as operações públicas do depósito são só as que o teste de prefixo cobre')]
    public function testNenhumaOperacaoForaDoTesteDePrefixo(): void
    {
        $publicos = array_map(static fn (\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(DepositoDeBackupR2::class))->getMethods(\ReflectionMethod::IS_PUBLIC));
        sort($publicos);

        self::assertSame(['__construct', 'enviar', 'estaConfigurado', 'excluir', 'ler', 'tamanhoDe'], $publicos);
    }

    /** @return iterable<string, array{int, int}> */
    public static function tamanhos(): iterable
    {
        yield 'menor que uma parte' => [3, 1];
        yield 'exatamente uma parte' => [10, 1];
        yield 'partes cheias' => [30, 3];
        yield 'sobra na última' => [31, 4];
    }

    #[DataProvider('tamanhos')]
    #[TestDox('envia em partes e o objeto chega inteiro: $_dataName')]
    public function testEnviaEmPartes(int $tamanho, int $partes): void
    {
        $zip    = random_bytes($tamanho);
        $stream = self::stream($zip);
        fseek($stream, 2); // a posição de quem chama não importa

        $this->deposito->enviar($this->chave, $stream, $tamanho, hash('sha256', $zip));

        self::assertSame($zip, $this->s3->conteudoDe($this->chave));
        self::assertSame($tamanho, $this->deposito->tamanhoDe($this->chave));
        self::assertSame(['iniciar', ...array_fill(0, $partes, 'parte'), 'concluir', 'HEAD', 'HEAD'], $this->s3->operacoes());
        self::assertSame(0, $this->s3->enviosAbertos());
        self::assertTrue(\is_resource($stream), 'o stream é de quem chama');
        foreach ($this->s3->requisicoes() as $requisicao) {
            self::assertSame($this->chave, $requisicao['chave']);
        }
    }

    #[TestDox('cada parte leva o Content-MD5 dela')]
    public function testParteLevaMd5(): void
    {
        $this->deposito->enviar($this->chave, self::stream('0123456789abc'), 13, hash('sha256', '0123456789abc'));

        $partes = array_values(array_filter($this->s3->requisicoes(), static fn (array $r): bool => $r['metodo'] === 'PUT'));
        self::assertSame(base64_encode(md5('0123456789', true)), $partes[0]['cabecalhos']['content-md5']);
        self::assertSame(base64_encode(md5('abc', true)), $partes[1]['cabecalhos']['content-md5']);
    }

    #[TestDox('parte que falha por rede ou 5xx é repetida, com pausa, e o ZIP chega')]
    public function testRepeteParte(): void
    {
        $this->s3->falharNaOperacao('parte', new MockResponse('', ['http_code' => 503]));

        $this->deposito->enviar($this->chave, self::stream('zip'), 3, hash('sha256', 'zip'));

        self::assertSame('zip', $this->s3->conteudoDe($this->chave));
        self::assertSame([2], $this->pausa->pausas);
    }

    /** @return iterable<string, array{string, int}> */
    public static function passosQueFalham(): iterable
    {
        yield 'recusa ao iniciar' => ['iniciar', 403];
        yield 'recusa de uma parte' => ['parte', 403];
        yield 'falha ao concluir' => ['concluir', 500];
        yield 'recusa ao conferir' => ['HEAD', 403];
    }

    #[DataProvider('passosQueFalham')]
    #[TestDox('falha no envio sobe, não deixa objeto nem partes no depósito e não toca a origem: $_dataName')]
    public function testFalhaDesfazOEnvio(string $operacao, int $status): void
    {
        $stream = self::stream('0123456789abc');
        $this->s3->falharNaOperacao($operacao, new MockResponse('', ['http_code' => $status]));

        try {
            $this->deposito->enviar($this->chave, $stream, 13, hash('sha256', '0123456789abc'));
            self::fail('o envio deveria ter falhado');
        } catch (FalhaNoDeposito $e) {
            self::assertStringContainsString('HTTP ' . $status, $e->getMessage());
            self::assertStringNotContainsString(self::SEGREDO, $e->getMessage());
        }

        self::assertSame([], $this->s3->chavesGravadas());
        self::assertSame(0, $this->s3->enviosAbertos());
        self::assertSame('0123456789abc', stream_get_contents($stream, -1, 0));
    }

    #[TestDox('conclusão que valeu com a resposta perdida não derruba o envio: quem decide é o tamanho do objeto')]
    public function testConclusaoComRespostaPerdida(): void
    {
        $this->s3->perderARespostaDe('concluir');

        $this->deposito->enviar($this->chave, self::stream('zip'), 3, hash('sha256', 'zip'));

        self::assertSame('zip', $this->s3->conteudoDe($this->chave));
        self::assertNotContains('DELETE', $this->s3->operacoes());
    }

    #[TestDox('soluço na conferência final é repetido, sem jogar fora o ZIP que já chegou')]
    public function testRepeteConferencia(): void
    {
        $this->s3->falharNaOperacao('HEAD', new MockResponse('', ['http_code' => 503]));

        $this->deposito->enviar($this->chave, self::stream('zip'), 3, hash('sha256', 'zip'));

        self::assertSame('zip', $this->s3->conteudoDe($this->chave));
        self::assertSame([2], $this->pausa->pausas);
    }

    #[TestDox('ZIP que não é o declarado (tamanho ou SHA-256) não é concluído')]
    public function testOrigemQueNaoConfere(): void
    {
        foreach ([[3, hash('sha256', 'outro')], [4, hash('sha256', 'zip')]] as [$tamanho, $sha256]) {
            try {
                $this->deposito->enviar($this->chave, self::stream('zip'), $tamanho, $sha256);
                self::fail('o envio deveria ter falhado');
            } catch (FalhaNoDeposito) {
            }
        }

        self::assertNotContains('concluir', $this->s3->operacoes());
        self::assertSame(0, $this->s3->enviosAbertos());
    }

    #[TestDox('objeto com tamanho diferente do ZIP é falha, e o objeto errado sai')]
    public function testTamanhoDiferenteNoDestino(): void
    {
        $this->s3->falharNaOperacao('HEAD', new MockResponse('', ['http_code' => 200, 'response_headers' => ['content-length' => '2']]));

        try {
            $this->deposito->enviar($this->chave, self::stream('zip'), 3, hash('sha256', 'zip'));
            self::fail('o envio deveria ter falhado');
        } catch (FalhaNoDeposito $e) {
            self::assertStringContainsString('não confere', $e->getMessage());
        }

        self::assertSame([], $this->s3->chavesGravadas());
    }

    #[TestDox('depósito fora do ar durante a desistência não encobre a falha original')]
    public function testDesistenciaQueFalhaNaoEncobre(): void
    {
        $this->s3->falharNaOperacao('parte', new MockResponse('', ['http_code' => 403]));
        $this->s3->falharNaOperacao('desistir', new MockResponse('', ['http_code' => 500]));
        $this->s3->falharNaOperacao('DELETE', new MockResponse('', ['http_code' => 403]));

        $this->expectException(FalhaNoDeposito::class);
        $this->expectExceptionMessage('enviar uma parte');

        $this->deposito->enviar($this->chave, self::stream('zip'), 3, hash('sha256', 'zip'));
    }

    #[TestDox('sobra que não deu para apagar vai para o log, com a chave e sem o segredo')]
    public function testSobraVaiParaOLog(): void
    {
        $registros = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $linhas = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->linhas[] = $level . ' ' . $message . ' ' . json_encode($context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
            }
        };
        $cliente  = ClienteR2::criar($this->s3->endpoint, $this->s3->chaveDeAcesso, self::SEGREDO, $this->s3->cliente());
        $deposito = new DepositoDeBackupR2($this->pausa, $this->s3->endpoint, $this->s3->bucket, $this->s3->chaveDeAcesso, self::SEGREDO, $registros, $cliente);
        $this->s3->falharNaOperacao('parte', new MockResponse('', ['http_code' => 403]));
        $this->s3->falharNaOperacao('DELETE', new MockResponse('', ['http_code' => 403]));

        try {
            $deposito->enviar($this->chave, self::stream('zip'), 3, hash('sha256', 'zip'));
            self::fail('o envio deveria ter falhado');
        } catch (FalhaNoDeposito) {
        }

        self::assertCount(1, $registros->linhas);
        self::assertStringContainsString($this->chave, $registros->linhas[0]);
        self::assertStringNotContainsString(self::SEGREDO, $registros->linhas[0]);
    }

    #[TestDox('lê o intervalo pedido em blocos, cada um numa requisição com Range')]
    public function testLeIntervalo(): void
    {
        $this->s3->semear($this->chave, '0123456789');

        $blocos = [...$this->deposito->ler($this->chave, 1, 9)];

        self::assertSame(['1234', '5678', '9'], $blocos);
        self::assertSame(['bytes=1-4', 'bytes=5-8', 'bytes=9-9'], array_map(static fn (array $r): string => $r['cabecalhos']['range'], $this->s3->requisicoes()));
    }

    #[TestDox('leitura: 5xx é repetido, objeto ausente e intervalo além do fim sobem na hora')]
    public function testFalhasDeLeitura(): void
    {
        $this->s3->semear($this->chave, '012345');
        $this->s3->falharNaOperacao('GET', new MockResponse('', ['http_code' => 500]));
        self::assertSame(['0123'], [...$this->deposito->ler($this->chave, 0, 3)]);
        self::assertSame([2], $this->pausa->pausas);

        foreach ([[$this->chave, 4, 7], [$this->chave, 8, 9], [ChaveNoDeposito::de(8, self::NOME), 0, 3]] as [$chave, $inicio, $fim]) {
            try {
                [...$this->deposito->ler($chave, $inicio, $fim)];
                self::fail('a leitura deveria ter falhado');
            } catch (FalhaNoDeposito) {
            }
        }
        self::assertSame([2], $this->pausa->pausas, 'falha definitiva não espera');
    }

    #[TestDox('a terceira falha passageira seguida sobe, depois das duas pausas')]
    public function testDesisteDepoisDeTresTentativas(): void
    {
        $this->s3->semear($this->chave, '0123');
        for ($i = 0; $i < 3; ++$i) {
            $this->s3->falharAProxima(new MockResponse('', ['http_code' => 503]));
        }

        try {
            [...$this->deposito->ler($this->chave, 0, 3)];
            self::fail('a leitura deveria ter falhado');
        } catch (FalhaNoDeposito $e) {
            self::assertTrue($e->passageira);
        }
        self::assertSame([2, 10], $this->pausa->pausas);
        self::assertSame(['GET', 'GET', 'GET'], $this->s3->operacoes());
    }

    #[TestDox('apaga só o objeto pedido, confere que saiu, e ausente conta como apagado')]
    public function testExclui(): void
    {
        $outro = ChaveNoDeposito::de(8, self::NOME);
        $this->s3->semear($this->chave, 'a');
        $this->s3->semear($outro, 'b');

        $this->deposito->excluir($this->chave);
        $this->deposito->excluir($this->chave);

        self::assertSame([$outro], $this->s3->chavesGravadas());
        self::assertNull($this->deposito->tamanhoDe($this->chave));
    }

    #[TestDox('soluço ao apagar é repetido: a exclusão não fica para depois')]
    public function testRepeteExclusao(): void
    {
        $this->s3->semear($this->chave, 'a');
        $this->s3->falharNaOperacao('DELETE', new MockResponse('', ['http_code' => 503]));

        $this->deposito->excluir($this->chave);

        self::assertSame([], $this->s3->chavesGravadas());
        self::assertSame([2], $this->pausa->pausas);
    }

    #[TestDox('objeto que continua lá depois da exclusão é falha')]
    public function testExclusaoQueNaoApaga(): void
    {
        $this->s3->semear($this->chave, 'a');
        $this->s3->falharNaOperacao('DELETE', new MockResponse('', ['http_code' => 204]));

        $this->expectException(FalhaNoDeposito::class);
        $this->deposito->excluir($this->chave);
    }

    #[TestDox('sem as variáveis o depósito se diz não configurado e não chama a rede')]
    public function testSemConfiguracao(): void
    {
        $vazio = new DepositoDeBackupR2($this->pausa);

        self::assertFalse($vazio->estaConfigurado());
        self::assertTrue($this->deposito->estaConfigurado());
        $this->expectException(FalhaNoDeposito::class);
        $vazio->tamanhoDe($this->chave);
    }

    /** @return resource */
    private static function stream(string $conteudo): mixed
    {
        $stream = fopen('php://memory', 'r+b');
        \assert($stream !== false);
        fwrite($stream, $conteudo);

        return $stream;
    }
}
