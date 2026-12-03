<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit\Facial;

use App\Ponto\Facial\HttpMotorFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\MotorFacialNaoConfigurado;
use App\Ponto\Facial\PoseDoRosto;
use App\Ponto\Facial\ResultadoFacial;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * O cliente do serviço facial do Ponto (M19.1): o pedido do protocolo e cada resposta, com o `MockHttpClient` (nenhuma
 * chamada real). Toda falha do serviço vira "indisponível", nunca exceção: a batida segue pelo sistema (P2).
 */
#[CoversClass(HttpMotorFacial::class)]
#[CoversClass(ResultadoFacial::class)]
#[CoversClass(PoseDoRosto::class)]
#[Group('ponto')]
final class HttpMotorFacialTest extends TestCase
{
    private const URL = 'http://facial:8080';
    private const TOKEN = 'token-de-teste-do-servico-facial';

    private TestHandler $log;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function configuracoes(): iterable
    {
        yield 'URL e token' => [self::URL, self::TOKEN, true];
        yield 'as duas vazias' => ['', '', false];
        yield 'sem token' => [self::URL, '', false];
        yield 'sem URL' => ['', self::TOKEN, false];
        yield 'token só com espaços e avanço de página' => [self::URL, " \x0C\t", false];
        yield 'URL só com espaços' => ['   ', self::TOKEN, false];
    }

    #[DataProvider('configuracoes')]
    #[TestDox('configurado() só com URL e token, sem os espaços das pontas: $_dataName')]
    public function testConfigurado(string $url, string $token, bool $esperado): void
    {
        self::assertSame($esperado, $this->motor(new MockHttpClient(), $url, $token)->configurado());
    }

    #[TestDox('não configurado: indisponível sem pedido nenhum')]
    public function testNaoConfiguradoNaoChama(): void
    {
        $http = new MockHttpClient(static fn () => self::fail('Não devia chamar o serviço facial.'));

        $resultado = $this->motor($http, self::URL, '')->analisar(MotorFacial::LADO_ESQUERDA, self::quadros());

        self::assertTrue($resultado->estaIndisponivel());
    }

    #[TestDox('o pedido: POST /analisar, Bearer com o token sem espaços, JSON com o lado e os quadros em base64; 200 aprovado vira o vetor')]
    public function testCaminhoFeliz(): void
    {
        $pedido = [];
        $http = new MockHttpClient(static function (string $metodo, string $url, array $opcoes) use (&$pedido): MockResponse {
            $pedido = ['metodo' => $metodo, 'url' => $url, 'cabecalhos' => $opcoes['headers'], 'corpo' => $opcoes['body']];

            return self::json(200, ['ok' => true, 'vetor' => self::vetor(), 'vida' => ['passou' => true]]);
        });
        $quadros = self::quadros(8);

        $resultado = $this->motor($http, ' ' . self::URL . "/\x0C", "\x0C" . self::TOKEN . "\n")->analisar(MotorFacial::LADO_DIREITA, $quadros);

        self::assertSame('POST', $pedido['metodo']);
        self::assertSame(self::URL . '/analisar', $pedido['url']);
        self::assertContains('Authorization: Bearer ' . self::TOKEN, $pedido['cabecalhos']);
        self::assertContains('Content-Type: application/json', $pedido['cabecalhos']);
        self::assertSame(['desafio' => 'direita', 'quadros' => array_map(base64_encode(...), $quadros)], json_decode($pedido['corpo'], true));
        self::assertTrue($resultado->ok);
        self::assertNull($resultado->motivo);
        self::assertSame(self::vetor(), $resultado->vetor);
        self::assertFalse($resultado->estaIndisponivel());
    }

    #[TestDox('números inteiros no vetor (0 ou 1 no JSON) viram float')]
    public function testVetorComInteiros(): void
    {
        $vetor = self::vetor();
        $vetor[0] = 0;
        $vetor[1] = 1;

        $resultado = $this->motor(self::responde(200, ['ok' => true, 'vetor' => $vetor, 'vida' => ['passou' => true]]))
            ->analisar(MotorFacial::LADO_ESQUERDA, self::quadros());

        self::assertTrue($resultado->ok);
        self::assertSame(0.0, $resultado->vetor[0]);
        self::assertSame(1.0, $resultado->vetor[1]);
    }

    /** @return iterable<string, array{string}> */
    public static function motivos(): iterable
    {
        foreach (ResultadoFacial::MOTIVOS_DO_SERVICO as $motivo) {
            yield $motivo => [$motivo];
        }
    }

    #[DataProvider('motivos')]
    #[TestDox('recusa do serviço com o motivo $_dataName: volta recusado com o motivo, sem erro no log')]
    public function testRecusa(string $motivo): void
    {
        $resultado = $this->motor(self::responde(200, ['ok' => false, 'motivo' => $motivo]))
            ->analisar(MotorFacial::LADO_ESQUERDA, self::quadros());

        self::assertFalse($resultado->ok);
        self::assertSame($motivo, $resultado->motivo);
        self::assertSame([], $resultado->vetor);
        self::assertFalse($resultado->estaIndisponivel());
        self::assertFalse($this->log->hasErrorRecords());
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function passageiros(): iterable
    {
        yield '500 erro_interno' => [self::json(500, ['erro' => 'erro_interno'])];
        yield '503 ocupado' => [self::json(503, ['erro' => 'ocupado'])];
        yield '503 nao_configurado' => [self::json(503, ['erro' => 'nao_configurado'])];
        yield '502 do caminho, em HTML' => [new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502])];
        yield 'fora do ar (falha de transporte)' => [new MockResponse('', ['error' => 'Não foi possível conectar.'])];
    }

    #[DataProvider('passageiros')]
    #[TestDox('passageiro ($_dataName): indisponível com aviso no log, sem erro e sem exceção')]
    public function testPassageiro(MockResponse $resposta): void
    {
        $resultado = $this->motor(new MockHttpClient($resposta))->analisar(MotorFacial::LADO_ESQUERDA, self::quadros());

        self::assertTrue($resultado->estaIndisponivel());
        self::assertFalse($resultado->ok);
        self::assertTrue($this->log->hasWarningRecords());
        self::assertFalse($this->log->hasErrorRecords());
    }

    #[TestDox('tempo do cliente esgotado: indisponível com aviso de TimeoutException no log, sem exceção')]
    public function testTempoEsgotado(): void
    {
        // O MockResponse que rende um pedaço vazio vira na hora o ErrorChunk de tempo esgotado. Os 5 s em si são
        // provados no MotorFacialNoContainerTest.
        $semResposta = new MockResponse((static function (): \Generator {
            yield '';
        })());

        $resultado = $this->motor(new MockHttpClient($semResposta))->analisar(MotorFacial::LADO_ESQUERDA, self::quadros());

        self::assertTrue($resultado->estaIndisponivel());
        self::assertTrue($this->log->hasWarningThatPasses(static fn (LogRecord $r): bool => ($r->context['falha'] ?? null) === TimeoutException::class));
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function foraDoProtocolo(): iterable
    {
        yield '401 nao_autorizado (token diferente)' => [self::json(401, ['erro' => 'nao_autorizado'])];
        yield '400 json_invalido' => [self::json(400, ['erro' => 'json_invalido'])];
        yield '413 quadro_grande_demais' => [self::json(413, ['erro' => 'quadro_grande_demais'])];
        yield '404 em HTML' => [new MockResponse('<html>404</html>', ['http_code' => 404])];
        yield '200 que não é JSON' => [new MockResponse('ok', ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain']])];
        yield '200 JSON quebrado' => [new MockResponse('{"ok": tr', ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']])];
        yield '200 JSON que não é objeto' => [self::json(200, [1, 2, 3])];
        yield '200 sem ok' => [self::json(200, ['vetor' => self::vetor()])];
        yield '200 recusa com motivo desconhecido' => [self::json(200, ['ok' => false, 'motivo' => 'outro'])];
        yield '200 recusa sem motivo' => [self::json(200, ['ok' => false])];
        yield '200 aprovado sem a vida' => [self::json(200, ['ok' => true, 'vetor' => self::vetor()])];
        yield '200 aprovado com a vida reprovada' => [self::json(200, ['ok' => true, 'vetor' => self::vetor(), 'vida' => ['passou' => false]])];
        yield '200 aprovado com vetor curto' => [self::json(200, ['ok' => true, 'vetor' => \array_slice(self::vetor(), 0, 127), 'vida' => ['passou' => true]])];
        yield '200 aprovado com texto no vetor' => [self::json(200, ['ok' => true, 'vetor' => ['0.1', ...\array_slice(self::vetor(), 1)], 'vida' => ['passou' => true]])];
        yield '200 aprovado com vetor em objeto' => [self::json(200, ['ok' => true, 'vetor' => ['a' => 1.0], 'vida' => ['passou' => true]])];
        yield '200 com ok em texto' => [self::json(200, ['ok' => 'true', 'vetor' => self::vetor(), 'vida' => ['passou' => true]])];
        yield '302 redirecionamento' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://outro/']])];
    }

    #[DataProvider('foraDoProtocolo')]
    #[TestDox('do nosso lado ou fora do protocolo ($_dataName): indisponível com erro no log, sem exceção')]
    public function testForaDoProtocolo(MockResponse $resposta): void
    {
        $resultado = $this->motor(new MockHttpClient($resposta))->analisar(MotorFacial::LADO_ESQUERDA, self::quadros());

        self::assertTrue($resultado->estaIndisponivel());
        self::assertSame([], $resultado->vetor);
        self::assertTrue($this->log->hasErrorRecords());
    }

    #[TestDox('URL que o cliente HTTP recusa (sem http://): indisponível, sem exceção')]
    public function testUrlSemEsquema(): void
    {
        // Sem a base padrão do MockHttpClient (https://example.com): a URL relativa falha como no cliente real.
        $http = new MockHttpClient(self::json(200, ['ok' => false, 'motivo' => 'sem_rosto']), null);

        $resultado = $this->motor($http, 'facial')->analisar(MotorFacial::LADO_ESQUERDA, self::quadros());

        self::assertTrue($resultado->estaIndisponivel());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function quadrosForaDoProtocolo(): iterable
    {
        yield 'nenhum quadro' => [[]];
        yield '5 quadros' => [self::quadros(5)];
        yield '13 quadros' => [self::quadros(13)];
        yield 'quadro acima de 60 KB' => [[...self::quadros(5), str_repeat('x', MotorFacial::QUADRO_MAXIMO + 1)]];
        yield 'quadro vazio' => [[...self::quadros(5), '']];
    }

    /** @param list<string> $quadros */
    #[DataProvider('quadrosForaDoProtocolo')]
    #[TestDox('quadros fora do protocolo ($_dataName): recusa quadros_invalidos sem pedido nenhum')]
    public function testQuadrosForaDoProtocolo(array $quadros): void
    {
        $http = new MockHttpClient(static fn () => self::fail('Não devia chamar o serviço facial.'));

        $resultado = $this->motor($http)->analisar(MotorFacial::LADO_ESQUERDA, $quadros);

        self::assertFalse($resultado->ok);
        self::assertSame(ResultadoFacial::MOTIVO_QUADROS_INVALIDOS, $resultado->motivo);
    }

    #[TestDox('quadro de exatamente 60 KB e 12 quadros: enviados')]
    public function testQuadrosNoLimite(): void
    {
        $quadros = [...self::quadros(11), str_repeat('x', MotorFacial::QUADRO_MAXIMO)];

        $resultado = $this->motor(self::responde(200, ['ok' => false, 'motivo' => 'sem_rosto']))->analisar(MotorFacial::LADO_ESQUERDA, $quadros);

        self::assertSame(ResultadoFacial::MOTIVO_SEM_ROSTO, $resultado->motivo);
    }

    #[TestDox('lado fora do protocolo é erro de programação: InvalidArgumentException, sem pedido')]
    public function testLadoInvalido(): void
    {
        $http = new MockHttpClient(static fn () => self::fail('Não devia chamar o serviço facial.'));

        $this->expectException(\InvalidArgumentException::class);
        $this->motor($http)->analisar('cima', self::quadros());
    }

    #[TestDox('pose: POST /pose com o token, o lado e um quadro em base64, prazo de 2 s, e a pose volta como veio')]
    public function testPose(): void
    {
        foreach (MotorFacial::POSES as $pose) {
            $pedido = [];
            $http = new MockHttpClient(static function (string $metodo, string $url, array $opcoes) use (&$pedido, $pose): MockResponse {
                $pedido = ['metodo' => $metodo, 'url' => $url] + $opcoes;

                return self::json(200, ['pose' => $pose]);
            });

            self::assertSame($pose, $this->motor($http)->pose(MotorFacial::LADO_DIREITA, self::quadros()[0])->situacao);
            self::assertSame(['POST', self::URL . '/pose'], [$pedido['metodo'], $pedido['url']]);
            self::assertContains('Authorization: Bearer ' . self::TOKEN, $pedido['headers']);
            self::assertSame(['desafio' => 'direita', 'quadro' => base64_encode(self::quadros()[0])], json_decode($pedido['body'], true));
            self::assertEquals([2, 2], [$pedido['timeout'], $pedido['max_duration']]);
        }
    }

    /** @return iterable<string, array{mixed, array<string, float>|null}> */
    public static function posicoesDoRosto(): iterable
    {
        $certa = ['x' => 0.512, 'y' => 0.437, 'largura' => 0.391, 'altura' => 0.613];
        yield 'os 4 números' => [$certa, $certa];
        yield 'inteiros nas pontas e campo a mais' => [['x' => 0, 'largura' => 1, 'outro' => 'x'] + $certa, ['x' => 0.0, 'largura' => 1.0] + $certa];
        yield 'sem a posição' => [null, null];
        yield 'faltando um' => [array_diff_key($certa, ['altura' => 0]), null];
        yield 'texto' => [['x' => '0.5'] + $certa, null];
        yield 'nulo' => [['y' => null] + $certa, null];
        yield 'que não é objeto' => ['0.5', null];
    }

    /** @param array<string, float>|null $esperada */
    #[DataProvider('posicoesDoRosto')]
    #[TestDox('pose com a posição do rosto ($_dataName): só fica se forem 4 números; a pose sai de qualquer jeito e nada vai a log')]
    public function testPoseComAPosicaoDoRosto(mixed $recebida, ?array $esperada): void
    {
        $pose = $this->motor(self::responde(200, ['pose' => 'frente', 'rosto' => $recebida]))->pose(MotorFacial::LADO_ESQUERDA, 'x');

        self::assertSame('frente', $pose->situacao);
        self::assertEquals($esperada, $pose->rosto);
        self::assertSame([], $this->log->getRecords());
    }

    #[TestDox('pose com número que estoura para infinito na posição do rosto: a pose sai sem a posição')]
    public function testPoseComPosicaoInfinita(): void
    {
        $corpo = '{"pose":"virado","rosto":{"x":1e999,"y":0.5,"largura":0.3,"altura":0.4}}';
        $http = new MockHttpClient(new MockResponse($corpo, ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']]));

        self::assertEquals(new PoseDoRosto('virado'), $this->motor($http)->pose(MotorFacial::LADO_ESQUERDA, 'x'));
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function posesIndisponiveis(): iterable
    {
        yield '404 da imagem antiga do serviço, sem a rota' => [self::json(404, ['erro' => 'nao_encontrado'])];
        yield '503 ocupado' => [self::json(503, ['erro' => 'ocupado'])];
        yield '500 erro_interno' => [self::json(500, ['erro' => 'erro_interno'])];
        yield '401 nao_autorizado' => [self::json(401, ['erro' => 'nao_autorizado'])];
        yield '400 json_invalido' => [self::json(400, ['erro' => 'json_invalido'])];
        yield '200 com pose desconhecida' => [self::json(200, ['pose' => 'de_lado'])];
        yield '200 sem pose' => [self::json(200, ['ok' => true])];
        yield '200 em HTML' => [new MockResponse('<html></html>', ['http_code' => 200])];
        yield 'fora do ar' => [new MockResponse('', ['error' => 'Não foi possível conectar.'])];
        yield 'tempo esgotado' => [new MockResponse((static function (): \Generator {
            yield '';
        })())];
    }

    #[DataProvider('posesIndisponiveis')]
    #[TestDox('pose ($_dataName): indisponível, sem exceção e sem nada acima de depuração no log')]
    public function testPoseIndisponivel(MockResponse $resposta): void
    {
        self::assertSame(ResultadoFacial::MOTIVO_INDISPONIVEL, $this->motor(new MockHttpClient($resposta))->pose(MotorFacial::LADO_ESQUERDA, self::quadros()[0])->situacao);
        self::assertSame([], array_filter($this->log->getRecords(), static fn (LogRecord $r): bool => $r->level->value > 100));
    }

    #[TestDox('pose: quadro que o serviço não lê (400 quadro_invalido), vazio ou acima de 60 KB é quadros_invalidos; sem configuração é indisponível, sem pedido')]
    public function testPoseQuadroInvalidoENaoConfigurado(): void
    {
        $invalido = ResultadoFacial::MOTIVO_QUADROS_INVALIDOS;
        self::assertSame($invalido, $this->motor(new MockHttpClient(self::json(400, ['erro' => 'quadro_invalido'])))->pose(MotorFacial::LADO_ESQUERDA, 'x')->situacao);

        $semPedido = new MockHttpClient(static fn () => self::fail('Não devia chamar o serviço facial.'));
        foreach (['', str_repeat('x', MotorFacial::QUADRO_MAXIMO + 1)] as $quadro) {
            self::assertSame($invalido, $this->motor($semPedido)->pose(MotorFacial::LADO_ESQUERDA, $quadro)->situacao);
        }
        self::assertSame(ResultadoFacial::MOTIVO_INDISPONIVEL, $this->motor($semPedido, '')->pose(MotorFacial::LADO_ESQUERDA, 'x')->situacao);
        self::assertSame(ResultadoFacial::MOTIVO_INDISPONIVEL, (new MotorFacialNaoConfigurado())->pose(MotorFacial::LADO_ESQUERDA, 'x')->situacao);
    }

    #[TestDox('o log nunca leva quadro, vetor nem token')]
    public function testLogSemDadoDoRosto(): void
    {
        $quadros = self::quadros();
        $this->motor(self::responde(200, ['ok' => true, 'vetor' => self::vetor(), 'vida' => ['passou' => true]]))
            ->analisar(MotorFacial::LADO_ESQUERDA, $quadros);
        $this->motor(new MockHttpClient(self::json(401, ['erro' => 'nao_autorizado'])))->analisar(MotorFacial::LADO_ESQUERDA, $quadros);

        $registros = json_encode(array_map(static fn (LogRecord $r): array => [$r->message, $r->context], $this->log->getRecords()), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::TOKEN, $registros);
        self::assertStringNotContainsString(base64_encode($quadros[0]), $registros);
        self::assertStringNotContainsString('0.0123', $registros);
        self::assertStringContainsString('"quadros":6', $registros);
    }

    private function motor(MockHttpClient $http, string $url = self::URL, string $token = self::TOKEN): HttpMotorFacial
    {
        return new HttpMotorFacial($http, new Logger('teste', [$this->log]), $url, $token);
    }

    /** @param array<mixed> $corpo */
    private static function responde(int $situacao, array $corpo): MockHttpClient
    {
        return new MockHttpClient(self::json($situacao, $corpo));
    }

    /** @param array<mixed> $corpo */
    private static function json(int $situacao, array $corpo): MockResponse
    {
        return new MockResponse((string) json_encode($corpo), [
            'http_code' => $situacao,
            'response_headers' => ['Content-Type: application/json'],
        ]);
    }

    /** @return list<float> */
    private static function vetor(): array
    {
        return array_map(static fn (int $i): float => 0.0123 + $i / 1000, range(0, ResultadoFacial::TAMANHO_DO_VETOR - 1));
    }

    /** @return list<string> bytes que fazem as vezes de JPEG (o cliente não decodifica) */
    private static function quadros(int $quantidade = 6): array
    {
        return array_map(static fn (int $i): string => "\xFF\xD8\xFF" . str_repeat(\chr(65 + $i), 500), range(0, $quantidade - 1));
    }
}
