<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\ResultadoDoCodigo;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Service\CodigoDoDia;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Código do dia (F09, F120, F64, C27; spec docs/specs/whatsapp-api-oficial-1812.md §3 e §11): duas letras sem I e O
 * e três números, muda à meia-noite do fuso do escritório, cada escritório tem o seu, e a conferência separa hoje,
 * ontem, falso e formato inválido.
 */
#[CoversClass(CodigoDoDia::class)]
#[CoversClass(ResultadoDoCodigo::class)]
final class CodigoDoDiaTest extends TestCase
{
    private const SEGREDO = 'segredo-de-teste';

    #[TestDox('o código tem duas letras sem I e O e três números de 100 a 999, e aparece com espaço')]
    public function testFormato(): void
    {
        $codigo = $this->servico('2026-12-18 12:00:00');
        $dia = new \DateTimeImmutable('2026-01-01');
        for ($i = 0; $i < 400; ++$i) {
            $c = $codigo->doDia(self::escritorio(7), $dia->modify("+{$i} days"));
            self::assertMatchesRegularExpression('/^[A-HJ-NP-Z]{2}[1-9][0-9]{2}$/', $c);
        }

        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z]{2} [1-9][0-9]{2}$/', $codigo->deHoje(self::escritorio(7)));
    }

    #[TestDox('muda à meia-noite de Brasília, não à meia-noite UTC')]
    public function testMudaAMeiaNoiteDoFuso(): void
    {
        $escritorio = self::escritorio(7);
        $antes = $this->servico('2026-12-19 02:59:59')->deHoje($escritorio); // 23:59:59 do dia 18 em Brasília
        $depois = $this->servico('2026-12-19 03:00:00')->deHoje($escritorio); // 00:00 do dia 19
        $tarde = $this->servico('2026-12-19 23:00:00')->deHoje($escritorio); // 20:00 do dia 19

        self::assertNotSame($antes, $depois);
        self::assertSame($depois, $tarde);
    }

    #[TestDox('o fuso é o da configuração do WhatsApp do escritório')]
    public function testUsaOFusoDoEscritorio(): void
    {
        $escritorio = self::escritorio(7);
        $configuracao = new ConfiguracaoDoWhatsapp($escritorio);
        (new \ReflectionProperty(ConfiguracaoDoWhatsapp::class, 'fuso'))->setValue($configuracao, 'America/Manaus');

        // 03:30 UTC: já é dia 19 em Brasília, ainda é dia 18 em Manaus.
        $manaus = $this->servico('2026-12-19 03:30:00', $configuracao)->deHoje($escritorio);
        $brasilia = $this->servico('2026-12-19 03:30:00')->deHoje($escritorio);

        self::assertSame($this->servico('2026-12-18 15:00:00')->deHoje($escritorio), $manaus);
        self::assertNotSame($manaus, $brasilia);
    }

    #[TestDox('outro escritório, outro código; outro segredo do servidor, outro código')]
    public function testOutroEscritorioEOutroSegredo(): void
    {
        $dia = new \DateTimeImmutable('2026-12-18');
        $codigo = $this->servico('2026-12-18 12:00:00');
        $diferentes = 0;
        for ($id = 1; $id <= 50; ++$id) {
            $diferentes += $codigo->doDia(self::escritorio($id), $dia) === $codigo->doDia(self::escritorio($id + 1000), $dia) ? 0 : 1;
        }
        self::assertGreaterThanOrEqual(49, $diferentes);

        $outro = new CodigoDoDia('outro-segredo', $this->configuracoes(null), new MockClock('2026-12-18 12:00:00'));
        self::assertNotSame($codigo->doDia(self::escritorio(7), $dia), $outro->doDia(self::escritorio(7), $dia));
    }

    #[TestDox('confere o de hoje com espaço, hífen ou minúsculas; o de ontem venceu; o de anteontem não confere')]
    public function testConferir(): void
    {
        $escritorio = self::escritorio(7);
        $codigo = $this->servico('2026-12-18 12:00:00');
        $hoje = $codigo->doDia($escritorio, new \DateTimeImmutable('2026-12-18'));
        $ontem = $codigo->doDia($escritorio, new \DateTimeImmutable('2026-12-17'));
        $anteontem = $codigo->doDia($escritorio, new \DateTimeImmutable('2026-12-16'));

        self::assertSame(ResultadoDoCodigo::Confere, $codigo->conferir($escritorio, $hoje));
        self::assertSame(ResultadoDoCodigo::Confere, $codigo->conferir($escritorio, ' ' . CodigoDoDia::paraMostrar($hoje) . ' '));
        self::assertSame(ResultadoDoCodigo::Confere, $codigo->conferir($escritorio, strtolower(substr($hoje, 0, 2)) . '-' . substr($hoje, 2)));
        self::assertSame(ResultadoDoCodigo::Vencido, $codigo->conferir($escritorio, $ontem));
        self::assertNotContains($anteontem, [$hoje, $ontem], 'com o segredo de teste, os três dias têm códigos diferentes');
        self::assertSame(ResultadoDoCodigo::NaoConfere, $codigo->conferir($escritorio, $anteontem));
        $doOutro = $codigo->doDia(self::escritorio(8), new \DateTimeImmutable('2026-12-18'));
        self::assertNotSame($hoje, $doOutro);
        self::assertSame(ResultadoDoCodigo::NaoConfere, $codigo->conferir(self::escritorio(8), $hoje), 'o código de um escritório não vale no outro');
    }

    #[TestDox('a conferência de uma mensagem usa o dia da mensagem: o código de ontem, mandado ontem, confere')]
    public function testConferirNoDiaDaMensagem(): void
    {
        $escritorio = self::escritorio(7);
        $codigo = $this->servico('2026-12-18 12:00:00');
        $ontem = $codigo->doDia($escritorio, new \DateTimeImmutable('2026-12-17'));

        self::assertSame(ResultadoDoCodigo::Confere, $codigo->conferir($escritorio, $ontem, new \DateTimeImmutable('2026-12-17 20:00:00', new \DateTimeZone('America/Sao_Paulo'))));
    }

    /** @return iterable<string, array{string}> */
    public static function formatosInvalidos(): iterable
    {
        yield 'vazio' => [''];
        yield 'só números' => ['12345'];
        yield 'três letras' => ['ABC12'];
        yield 'dois números' => ['AB12'];
        yield 'quatro números' => ['AB1234'];
        yield 'letra com acento' => ['ÁB123'];
    }

    #[DataProvider('formatosInvalidos')]
    #[TestDox('formato inválido: $informado')]
    public function testFormatoInvalido(string $informado): void
    {
        self::assertSame(ResultadoDoCodigo::FormatoInvalido, $this->servico('2026-12-18 12:00:00')->conferir(self::escritorio(7), $informado));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function textos(): iterable
    {
        yield 'com espaço' => ['o código que me passaram foi KP 482, confere?', ['KP482']];
        yield 'com hífen e minúsculas' => ['recebi kp-482 agora', ['KP482']];
        yield 'dois trechos' => ['XY123 ou ZW 456?', ['XY123', 'ZW456']];
        yield 'número de processo não' => ['processo 0001234-56.2026', []];
        yield 'palavra longa não' => ['ABACATE 123', []];
        yield 'quatro números não' => ['KP 4821', []];
        yield 'sem código' => ['bom dia, tudo bem?', []];
    }

    #[DataProvider('textos')]
    #[TestDox('trechos com cara de código no texto (achaCod do desenho): $texto')]
    public function testTrechosNoTexto(string $texto, array $esperado): void
    {
        self::assertSame($esperado, CodigoDoDia::trechosNoTexto($texto));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function mensagens(): iterable
    {
        yield 'formato exato, falso' => ['Me passaram o XY482 para pagar', true];
        yield 'formato exato colado na pontuação' => ['O código é XY482.', true];
        yield 'valor em reais' => ['O valor de 500 reais já foi pago?', false];
        yield 'maiúsculas com espaço, falso' => ['PAGUEI DE 500 ONTEM', false];
        yield 'minúsculas, falso' => ['recebi xy482', false];
        yield 'quatro números' => ['XY4821', false];
        yield 'colado em palavra' => ['ABXY482', false];
    }

    #[DataProvider('mensagens')]
    #[TestDox('F64, mensagem com código falso só no formato exato do gerado: $texto')]
    public function testEstaNoTextoComCodigoFalso(string $texto, bool $esperado): void
    {
        $escritorio = self::escritorio(7);
        $codigo = $this->servico('2026-12-18 12:00:00');
        $momento = new \DateTimeImmutable('2026-12-18 12:00:00');
        foreach (CodigoDoDia::trechosNoTexto($texto) as $trecho) {
            self::assertSame(ResultadoDoCodigo::NaoConfere, $codigo->conferir($escritorio, $trecho, $momento), 'o exemplo tem de ser um código falso');
        }

        self::assertSame($esperado, $codigo->estaNoTexto($escritorio, $texto, $momento));
    }

    #[TestDox('F64, o código de hoje ou de ontem marca mesmo em minúsculas ou com espaço; o dia é o da mensagem')]
    public function testEstaNoTextoComCodigoVerdadeiro(): void
    {
        $escritorio = self::escritorio(7);
        $codigo = $this->servico('2026-12-20 12:00:00');
        $mensagem = new \DateTimeImmutable('2026-12-18 15:00:00');
        $hoje = $codigo->doDia($escritorio, new \DateTimeImmutable('2026-12-18'));
        $ontem = $codigo->doDia($escritorio, new \DateTimeImmutable('2026-12-17'));

        self::assertTrue($codigo->estaNoTexto($escritorio, 'recebi ' . strtolower(CodigoDoDia::paraMostrar($hoje)), $mensagem));
        self::assertTrue($codigo->estaNoTexto($escritorio, 'foi ' . substr($ontem, 0, 2) . '-' . substr($ontem, 2), $mensagem));
    }

    #[TestDox('F64, o selo do balão: confere, vencido, não confere ou nenhum, no dia da mensagem')]
    public function testResultadoNoTexto(): void
    {
        $escritorio = self::escritorio(7);
        $codigo = $this->servico('2026-12-20 12:00:00');
        $mensagem = new \DateTimeImmutable('2026-12-18 15:00:00');
        $hoje = $codigo->doDia($escritorio, new \DateTimeImmutable('2026-12-18'));
        $ontem = $codigo->doDia($escritorio, new \DateTimeImmutable('2026-12-17'));
        $falso = 'ZZ' . substr($hoje, 2);
        if (\in_array($falso, [$hoje, $ontem], true)) {
            $falso = 'YY' . substr($hoje, 2);
        }

        self::assertSame(ResultadoDoCodigo::Confere, $codigo->resultadoNoTexto($escritorio, 'o código é ' . strtolower($hoje), $mensagem));
        self::assertSame(ResultadoDoCodigo::Vencido, $codigo->resultadoNoTexto($escritorio, 'me passaram ' . CodigoDoDia::paraMostrar($ontem), $mensagem));
        self::assertSame(ResultadoDoCodigo::Confere, $codigo->resultadoNoTexto($escritorio, $ontem . ' e depois ' . $hoje, $mensagem), 'o que confere vale sobre o vencido');
        self::assertSame(ResultadoDoCodigo::NaoConfere, $codigo->resultadoNoTexto($escritorio, 'pediram o ' . $falso, $mensagem));
        self::assertNull($codigo->resultadoNoTexto($escritorio, 'valor de 500 reais', $mensagem), '"de 500" não é código');
        self::assertNull($codigo->resultadoNoTexto($escritorio, 'bom dia', $mensagem));
    }

    public function testVencidoENaoConferePedemAviso(): void
    {
        self::assertTrue(ResultadoDoCodigo::Vencido->pedeAviso());
        self::assertTrue(ResultadoDoCodigo::NaoConfere->pedeAviso());
        self::assertFalse(ResultadoDoCodigo::Confere->pedeAviso());
        self::assertFalse(ResultadoDoCodigo::FormatoInvalido->pedeAviso());
    }

    private function servico(string $agoraUtc, ?ConfiguracaoDoWhatsapp $configuracao = null): CodigoDoDia
    {
        return new CodigoDoDia(self::SEGREDO, $this->configuracoes($configuracao), new MockClock(new \DateTimeImmutable($agoraUtc, new \DateTimeZone('UTC'))));
    }

    private function configuracoes(?ConfiguracaoDoWhatsapp $configuracao): ConfiguracaoDoWhatsappRepository
    {
        $repositorio = $this->createStub(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->method('doEscritorio')->willReturn($configuracao);

        return $repositorio;
    }

    private static function escritorio(int $id): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);

        return $tenant;
    }
}
