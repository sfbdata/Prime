<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Enum\AcaoDaTrilhaDoPonto;
use App\Ponto\Service\DetalheDaTrilhaDoPonto;
use App\Ponto\Service\DivergenciaDeHora;
use App\Ponto\Service\EnvioDaBatida;
use App\Ponto\Service\EnvioLidoDaBatida;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A hora da batida guardada sem internet ancorada no servidor (spec `docs/specs/ponto-gps-melhor-leitura.md` §4.2).
 *
 * A tela guarda, ao abrir, a hora do servidor e o relógio de tempo decorrido daquele instante; no toque, manda a hora
 * ancorada (`horaAncorada`) e o deslocamento medido (`deslocamentoDoServidor`). Com os dois válidos, na batida da fila:
 * H1 (o aparelho corrigido bate com a ancorada) vale a maior entre a corrigida e a ancorada; H2 (o relógio do aparelho foi atrasado depois da
 * abertura) vale a ancorada; H3 (o relógio foi adiantado, ou o tempo decorrido parou) vale a hora do aparelho, como
 * hoje. Os limites de hoje (72 h, 2 min à frente) valem sobre o momento escolhido. Campo ausente ou inválido: os dois
 * são ignorados e nada muda. Nunca recusam.
 */
#[Group('ponto')]
#[CoversClass(EnvioDaBatida::class)]
#[CoversClass(EnvioLidoDaBatida::class)]
#[CoversClass(DivergenciaDeHora::class)]
#[CoversClass(DetalheDaTrilhaDoPonto::class)]
#[CoversClass(AcaoDaTrilhaDoPonto::class)]
final class HoraAncoradaDaFilaTest extends TestCase
{
    private const ID = '3f2b8c1e-9a4d-4e6f-8b7a-1c2d3e4f5a6b';
    private const USUARIO = 41;
    private const ESCRITORIO = 7;
    private const DOIS_MINUTOS_MS = 120000;

    private \DateTimeImmutable $chegada;

    protected function setUp(): void
    {
        $this->chegada = new \DateTimeImmutable('2026-11-09 10:00:00');
    }

    #[TestDox('H1 sem divergência: a corrigida 30 s à frente da ancorada e o relógio certo; vale a maior, a corrigida')]
    public function testH1SemDivergencia(): void
    {
        $ancorada = $this->ms('-1 hour');
        $envio = $this->ler($this->fila($ancorada + 30000, $ancorada, 0));

        self::assertNull($envio->recusaDoPedido);
        self::assertNull($envio->recusaDaFila);
        self::assertSame($ancorada + 30000, $this->emMs($envio->momento), 'vale a corrigida, a maior das duas');
        self::assertSame($ancorada + 30000, $this->emMs($envio->horaAparelho), 'a hora do aparelho fica guardada como veio');
        self::assertNull($envio->divergenciaDeHora);
    }

    #[TestDox('H1 com o aparelho dormindo 90 s: a corrigida 90 s à frente da ancorada; vale a corrigida, sem divergência')]
    public function testH1AparelhoDormiuNoventaSegundos(): void
    {
        $ancorada = $this->ms('-1 hour');
        $aparelho = $ancorada + 90000 - 2500;   // o relógio do aparelho 2,5 s atrás do servidor desde a abertura
        $envio = $this->ler($this->fila($aparelho, $ancorada, 2500));

        self::assertNull($envio->recusaDaFila);
        self::assertSame($ancorada + 90000, $this->emMs($envio->momento), 'a ancorada ficou 90 s para trás com o sono; valer ela gravaria a batida 90 s antes do real');
        self::assertNull($envio->divergenciaDeHora);
    }

    #[TestDox('H1 com a ancorada à frente da corrigida: vale a ancorada, a maior das duas')]
    public function testH1AncoradaAFrente(): void
    {
        $ancorada = $this->ms('-1 hour');
        $envio = $this->ler($this->fila($ancorada - 60000, $ancorada, 0));

        self::assertSame($ancorada, $this->emMs($envio->momento));
        self::assertNull($envio->divergenciaDeHora);
    }

    #[TestDox('H1 com divergência: o relógio do aparelho estava 10 min adiantado desde a abertura; vale a ancorada, com a divergência')]
    public function testH1ComORelogioErradoDesdeAAbertura(): void
    {
        $ancorada = $this->ms('-1 hour');
        $envio = $this->ler($this->fila($ancorada + 600000, $ancorada, -600000));

        self::assertNull($envio->recusaDaFila);
        self::assertSame($ancorada, $this->emMs($envio->momento));
        self::assertNotNull($envio->divergenciaDeHora);
        self::assertSame(DivergenciaDeHora::CASO_H1, $envio->divergenciaDeHora->caso);
        self::assertSame(DivergenciaDeHora::VALEU_ANCORADA, $envio->divergenciaDeHora->valeu, 'a corrigida é igual à ancorada');
        self::assertSame($ancorada, $envio->divergenciaDeHora->momentoMs);
        self::assertSame(600, $envio->divergenciaDeHora->diferencaDoAparelhoParaOMomentoEmSegundos());
        self::assertSame($ancorada + 600000, $envio->divergenciaDeHora->horaAparelhoMs);
        self::assertSame($ancorada, $envio->divergenciaDeHora->horaAncoradaMs);
        self::assertSame(-600000, $envio->divergenciaDeHora->deslocamentoMs);
        self::assertSame(600, $envio->divergenciaDeHora->diferencaDoAparelhoEmSegundos());
        self::assertSame(0, $envio->divergenciaDeHora->diferencaCorrigidaEmSegundos());
    }

    #[TestDox('Relógio 10 min adiantado desde a abertura, batida recente: hoje recusa; com a âncora, grava pela ancorada e registra a divergência')]
    public function testRelogioAdiantadoDesdeAAberturaPassaAGravar(): void
    {
        $ancorada = $this->ms('-30 seconds');
        $aparelho = $ancorada + 600000;

        $hoje = $this->ler($this->fila($aparelho));
        self::assertNotNull($hoje->recusaDaFila, 'sem a âncora, o relógio adiantado recusa (a regra de hoje)');
        self::assertSame(EnvioDaBatida::MENSAGEM_RELOGIO_ADIANTADO, $hoje->recusaDaFila->mensagem);

        $envio = $this->ler($this->fila($aparelho, $ancorada, -600000));
        self::assertNull($envio->recusaDaFila);
        self::assertSame($ancorada, $this->emMs($envio->momento));
        self::assertSame(DivergenciaDeHora::CASO_H1, $envio->divergenciaDeHora?->caso);
    }

    #[TestDox('H2: o relógio do aparelho foi atrasado depois da abertura; vale a ancorada, com a divergência')]
    public function testH2RelogioAtrasadoDepoisDaAbertura(): void
    {
        $ancorada = $this->ms('-1 hour');
        $envio = $this->ler($this->fila($ancorada - 600000, $ancorada, 0));

        self::assertNull($envio->recusaDaFila);
        self::assertSame($ancorada, $this->emMs($envio->momento));
        self::assertSame($ancorada - 600000, $this->emMs($envio->horaAparelho));
        self::assertSame(DivergenciaDeHora::CASO_H2, $envio->divergenciaDeHora?->caso);
        self::assertSame(DivergenciaDeHora::VALEU_ANCORADA, $envio->divergenciaDeHora?->valeu);
        self::assertSame(-600, $envio->divergenciaDeHora?->diferencaCorrigidaEmSegundos());
        self::assertSame($ancorada, $envio->divergenciaDeHora?->momentoMs);
    }

    #[TestDox('H3: o aparelho corrigido está à frente da ancorada (relógio adiantado ou tempo decorrido parado); vale a hora do aparelho, como hoje, com a divergência')]
    public function testH3ValeAHoraDoAparelho(): void
    {
        $aparelho = $this->ms('-1 hour');
        $envio = $this->ler($this->fila($aparelho, $aparelho - 1800000, 0));

        self::assertNull($envio->recusaDaFila);
        self::assertSame($aparelho, $this->emMs($envio->momento), 'trocar a hora do aparelho pela ancorada atrasada inventaria um horário');
        self::assertSame(DivergenciaDeHora::CASO_H3, $envio->divergenciaDeHora?->caso);
        self::assertSame(DivergenciaDeHora::VALEU_APARELHO, $envio->divergenciaDeHora?->valeu);
        self::assertSame(1800, $envio->divergenciaDeHora?->diferencaCorrigidaEmSegundos());
        self::assertSame($aparelho, $envio->divergenciaDeHora?->momentoMs);
    }

    /** @return iterable<string, array{int, int, ?string, string}> diferença corrigida menos ancorada, deslocamento, caso, qual vale */
    public static function bordasDaTolerancia(): iterable
    {
        yield 'exatamente 2 min à frente: H1, vale a corrigida, sem divergência' => [self::DOIS_MINUTOS_MS, 0, null, 'corrigida'];
        yield '2 min e 1 ms à frente: H3' => [self::DOIS_MINUTOS_MS + 1, 0, DivergenciaDeHora::CASO_H3, 'aparelho'];
        yield 'exatamente 2 min atrás: H1, sem divergência' => [-self::DOIS_MINUTOS_MS, 0, null, 'ancorada'];
        yield '2 min e 1 ms atrás: H2' => [-self::DOIS_MINUTOS_MS - 1, 0, DivergenciaDeHora::CASO_H2, 'ancorada'];
        yield 'aparelho 2 min à frente desde a abertura: H1 sem divergência' => [0, -self::DOIS_MINUTOS_MS, null, 'ancorada'];
        yield 'aparelho 2 min e 1 ms à frente desde a abertura: H1 com divergência' => [0, -self::DOIS_MINUTOS_MS - 1, DivergenciaDeHora::CASO_H1, 'ancorada'];
        yield 'aparelho 2 min atrás desde a abertura: H1 sem divergência' => [0, self::DOIS_MINUTOS_MS, null, 'ancorada'];
        yield 'aparelho 2 min e 1 ms atrás desde a abertura: H1 com divergência' => [0, self::DOIS_MINUTOS_MS + 1, DivergenciaDeHora::CASO_H1, 'ancorada'];
        yield 'corrigida 1 min à frente e aparelho 2 min à frente dela: H1 pela corrigida, sem divergência' => [60000, -self::DOIS_MINUTOS_MS, null, 'corrigida'];
        yield 'corrigida 1 min à frente e aparelho 2 min e 1 ms à frente dela: H1 pela corrigida, com divergência' => [60000, -self::DOIS_MINUTOS_MS - 1, DivergenciaDeHora::CASO_H1, 'corrigida'];
        yield 'corrigida 1 min à frente e aparelho 2 min e 1 ms atrás dela: H1 pela corrigida, com divergência' => [60000, self::DOIS_MINUTOS_MS + 1, DivergenciaDeHora::CASO_H1, 'corrigida'];
    }

    #[DataProvider('bordasDaTolerancia')]
    #[TestDox('Bordas de 120 s: $_dataName')]
    public function testBordasDaTolerancia(int $diferenca, int $deslocamento, ?string $caso, string $vale): void
    {
        $ancorada = $this->ms('-1 hour');
        $aparelho = $ancorada + $diferenca - $deslocamento;
        $envio = $this->ler($this->fila($aparelho, $ancorada, $deslocamento));

        $esperado = match ($vale) {
            'ancorada' => $ancorada,
            'corrigida' => $aparelho + $deslocamento,
            default => $aparelho,
        };
        self::assertNull($envio->recusaDaFila);
        self::assertSame($caso, $envio->divergenciaDeHora?->caso);
        self::assertSame($esperado, $this->emMs($envio->momento));
        if ($envio->divergenciaDeHora !== null) {
            self::assertSame($vale, $envio->divergenciaDeHora->valeu);
            self::assertSame($esperado, $envio->divergenciaDeHora->momentoMs);
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function camposInvalidos(): iterable
    {
        yield 'só a hora ancorada' => [['deslocamentoDoServidor' => null]];
        yield 'só o deslocamento' => [['horaAncorada' => null]];
        yield 'hora ancorada em texto' => [['horaAncorada' => 'agora']];
        yield 'hora ancorada fracionada' => [['horaAncorada' => 1762682460000.5]];
        yield 'hora ancorada negativa' => [['horaAncorada' => -1]];
        yield 'hora ancorada além do ano 9999' => [['horaAncorada' => 253402300800000]];
        yield 'hora ancorada booleana' => [['horaAncorada' => true]];
        yield 'deslocamento em texto' => [['deslocamentoDoServidor' => '0']];
        yield 'deslocamento fracionado' => [['deslocamentoDoServidor' => 0.5]];
        yield 'deslocamento além de 10 anos' => [['deslocamentoDoServidor' => EnvioDaBatida::DESLOCAMENTO_MAXIMO_MS + 1]];
        yield 'deslocamento negativo além de 10 anos' => [['deslocamentoDoServidor' => -EnvioDaBatida::DESLOCAMENTO_MAXIMO_MS - 1]];
        yield 'deslocamento booleano' => [['deslocamentoDoServidor' => false]];
    }

    /** @param array<string, mixed> $troca */
    #[DataProvider('camposInvalidos')]
    #[TestDox('Campo ausente ou inválido: os dois são ignorados, vale a hora do aparelho como hoje e nada recusa ($_dataName)')]
    public function testCamposInvalidosSaoIgnorados(array $troca): void
    {
        $aparelho = $this->ms('-1 hour');
        $envio = $this->ler(array_merge($this->fila($aparelho, $aparelho + 60000, 0), $troca));

        self::assertNull($envio->recusaDoPedido);
        self::assertNull($envio->recusaDaFila);
        self::assertSame($aparelho, $this->emMs($envio->momento), 'a regra de hoje: vale a hora do aparelho');
        self::assertNull($envio->divergenciaDeHora);
    }

    #[TestDox('Deslocamento de exatamente 10 anos ainda vale')]
    public function testDeslocamentoDeDezAnosVale(): void
    {
        $ancorada = $this->ms('-1 hour');
        $envio = $this->ler($this->fila($ancorada - EnvioDaBatida::DESLOCAMENTO_MAXIMO_MS, $ancorada, EnvioDaBatida::DESLOCAMENTO_MAXIMO_MS));

        self::assertSame($ancorada, $this->emMs($envio->momento));
        self::assertSame(DivergenciaDeHora::CASO_H1, $envio->divergenciaDeHora?->caso, 'o relógio do aparelho estava anos atrás');
    }

    #[TestDox('Campos inválidos com o relógio adiantado: a recusa de hoje continua')]
    public function testCamposInvalidosNaoTiramARecusaDeHoje(): void
    {
        $envio = $this->ler(array_merge($this->fila($this->ms('+10 minutes'), $this->ms('-1 minute'), -660000), ['horaAncorada' => 'x']));

        self::assertSame(EnvioDaBatida::MENSAGEM_RELOGIO_ADIANTADO, $envio->recusaDaFila?->mensagem);
    }

    #[TestDox('Limite sobre o momento escolhido: ancorada há mais de 72 h recusa como fila vencida, mesmo com o aparelho dizendo outra hora')]
    public function testTetoSobreAAncorada(): void
    {
        $ancorada = $this->ms('-72 hours -1 second');
        $envio = $this->ler($this->fila($ancorada - 600000, $ancorada, 0));

        self::assertSame(DivergenciaDeHora::CASO_H2, $envio->divergenciaDeHora?->caso);
        self::assertNotNull($envio->recusaDaFila);
        self::assertSame(422, $envio->recusaDaFila->status);
        self::assertSame(
            'Esta batida ficou guardada sem internet por mais de 72 horas e não pode mais ser enviada. Peça o esquecimento de registro do dia.',
            $envio->recusaDaFila->mensagem
        );
    }

    #[TestDox('Limite sobre o momento escolhido: ancorada exatamente 72 h antes passa')]
    public function testTetoExatoSobreAAncorada(): void
    {
        $ancorada = $this->ms('-72 hours');
        $envio = $this->ler($this->fila($ancorada, $ancorada, 0));

        self::assertNull($envio->recusaDaFila);
        self::assertSame($ancorada, $this->emMs($envio->momento));
    }

    #[TestDox('Limite sobre o momento escolhido: a ancorada até 2 min à frente vira a chegada; além disso recusa como relógio adiantado')]
    public function testAncoradaAFrenteDaChegada(): void
    {
        $umMinuto = $this->ler($this->fila($this->ms('+1 minute'), $this->ms('+1 minute'), 0));
        self::assertNull($umMinuto->recusaDaFila);
        self::assertSame($this->chegada, $umMinuto->momento);

        $alem = $this->ler($this->fila($this->ms('+2 minutes +1 second'), $this->ms('+2 minutes +1 second'), 0));
        self::assertSame(EnvioDaBatida::MENSAGEM_RELOGIO_ADIANTADO, $alem->recusaDaFila?->mensagem);
    }

    #[TestDox('H3 com o aparelho 3 min à frente da chegada: vale a hora do aparelho e a recusa do relógio adiantado continua')]
    public function testH3AdiantadoRecusa(): void
    {
        $envio = $this->ler($this->fila($this->ms('+3 minutes'), $this->ms('-10 minutes'), 0));

        self::assertSame(DivergenciaDeHora::CASO_H3, $envio->divergenciaDeHora?->caso);
        self::assertSame(EnvioDaBatida::MENSAGEM_RELOGIO_ADIANTADO, $envio->recusaDaFila?->mensagem);
    }

    #[TestDox('Batida normal (sem semInternet) ignora os campos: vale a chegada, sem divergência')]
    public function testBatidaNormalIgnoraOsCampos(): void
    {
        $dados = $this->fila($this->ms('+10 minutes'), $this->ms('-30 minutes'), -600000);
        unset($dados['semInternet']);
        $envio = $this->ler($dados);

        self::assertFalse($envio->semInternet);
        self::assertSame($this->chegada, $envio->momento);
        self::assertNull($envio->divergenciaDeHora);
        self::assertNull($envio->recusaDaFila);
    }

    #[TestDox('A âncora não salva a batida da fila incompleta: sem a hora do aparelho, recusa como hoje')]
    public function testFilaIncompletaContinuaRecusada(): void
    {
        $envio = $this->ler(array_merge($this->fila($this->ms('-1 hour'), $this->ms('-1 hour'), 0), ['horaAparelho' => null]));

        self::assertSame(EnvioDaBatida::MENSAGEM_FILA_INCOMPLETA, $envio->recusaDoPedido?->mensagem);
    }

    #[TestDox('Gravar a batida pela ancorada: a hora da batida é a ancorada e a hora do aparelho fica a do aparelho')]
    public function testGravarEmPelaAncorada(): void
    {
        $ancorada = $this->ms('-30 minutes');
        $envio = $this->ler($this->fila($ancorada - 600000, $ancorada, 0));
        $registro = new RegistroPonto();

        $envio->gravarEm($registro);

        self::assertSame('2026-11-09 09:30:00', $registro->getDataHora()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-11-09 09:20:00', $registro->getHoraAparelho()?->format('Y-m-d H:i:s'));
        self::assertSame($this->chegada, $registro->getHoraChegada());
        self::assertTrue($registro->isEnviadaSemInternet());
    }

    #[TestDox('O detalhe da trilha da divergência: a batida, as horas (aparelho, ancorada, escolhida), o deslocamento, as diferenças, qual valeu e o caso')]
    public function testDetalheDaDivergencia(): void
    {
        $ancorada = $this->ms('-1 hour');
        $divergencia = new DivergenciaDeHora($ancorada + 600500, $ancorada, -600000, DivergenciaDeHora::CASO_H1, DivergenciaDeHora::VALEU_ANCORADA, $ancorada);
        $batida = (new RegistroPonto())
            ->setUser((new User())->setEmail('ana@teste.com')->setFullName('Ana'))
            ->setTipo('entrada')
            ->setDataHora(new \DateTimeImmutable('2026-11-09 09:00:00'))
            ->setEnviadaSemInternet(true);

        $detalhe = DetalheDaTrilhaDoPonto::daDivergenciaDeHora($batida, $divergencia);

        self::assertSame([
            'colaborador_id'                 => null,
            'colaborador'                    => 'Ana',
            'registro_id'                    => null,
            'tipo'                           => 'entrada',
            'data_hora'                      => '2026-11-09 09:00:00',
            'sem_internet'                   => true,
            'hora_aparelho'                  => '2026-11-09 09:10:00.500',
            'hora_ancorada'                  => '2026-11-09 09:00:00.000',
            'hora_escolhida'                 => '2026-11-09 09:00:00.000',
            'deslocamento_ms'                => -600000,
            'diferenca_do_aparelho_segundos' => 601,
            'diferenca_corrigida_segundos'   => 1,
            'diferenca_escolhida_segundos'   => 601,
            'valeu'                          => 'ancorada',
            'caso'                           => 'H1',
        ], $detalhe);
        self::assertSame('Ana: Entrada às 09:00:00 de 09/11/2026 · sem internet', DetalheDaTrilhaDoPonto::texto(AcaoDaTrilhaDoPonto::HoraDaBatidaDivergente->value, $detalhe));
    }

    #[TestDox('A ação nova da trilha tem código próprio, curto para a coluna, e rótulo')]
    public function testAcaoNovaDaTrilha(): void
    {
        self::assertSame('hora_da_batida_divergente', AcaoDaTrilhaDoPonto::HoraDaBatidaDivergente->value);
        self::assertLessThanOrEqual(40, strlen(AcaoDaTrilhaDoPonto::HoraDaBatidaDivergente->value), 'a coluna acao é VARCHAR(40)');
        self::assertSame('Hora da batida divergente', AcaoDaTrilhaDoPonto::rotuloDe('hora_da_batida_divergente'));
        self::assertDoesNotMatchRegularExpression('/[–—]/u', AcaoDaTrilhaDoPonto::HoraDaBatidaDivergente->rotulo());
    }

    /** @param array<mixed> $dados */
    private function ler(array $dados): EnvioLidoDaBatida
    {
        return (new EnvioDaBatida())->ler($dados, self::USUARIO, self::ESCRITORIO, $this->chegada);
    }

    /** @return array<string, mixed> */
    private function fila(int $horaAparelho, ?int $horaAncorada = null, ?int $deslocamento = null): array
    {
        $dados = ['tipo' => 'entrada', 'idEnvio' => self::ID, 'semInternet' => true, 'usuarioId' => self::USUARIO, 'escritorioId' => self::ESCRITORIO, 'horaAparelho' => $horaAparelho];
        if ($horaAncorada !== null) {
            $dados['horaAncorada'] = $horaAncorada;
        }
        if ($deslocamento !== null) {
            $dados['deslocamentoDoServidor'] = $deslocamento;
        }

        return $dados;
    }

    /** Uma hora em milissegundos, relativa à chegada. */
    private function ms(string $relativo): int
    {
        return $this->chegada->modify($relativo)->getTimestamp() * 1000;
    }

    private function emMs(?\DateTimeImmutable $instante): ?int
    {
        return $instante === null ? null : $instante->getTimestamp() * 1000 + intdiv((int) $instante->format('u'), 1000);
    }
}
