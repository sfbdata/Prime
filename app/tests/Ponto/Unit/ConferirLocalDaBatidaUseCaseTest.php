<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\ConferenciaDeLocalOutput;
use App\Ponto\DTO\ConferirLocalDaBatidaInput;
use App\Ponto\Entity\ConferenciaDeLocal;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Enum\ResultadoDaConferenciaDeLocal;
use App\Ponto\Exception\ConferenciaDeLocalRecusadaException;
use App\Ponto\Model\LeituraDoGps;
use App\Ponto\Repository\ConferenciaDeLocalRepository;
use App\Ponto\Repository\RegistroPontoRepository;
use App\Ponto\Service\CercaDoPonto;
use App\Ponto\UseCase\ConferirLocalDaBatidaUseCase;
use App\Repository\SedeRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A conferência do local da batida aceita pela rede (spec `ponto-sem-gps-rede-do-escritorio.md` §5.2, V1 a V6), com os
 * repositórios do domínio mockados, a cerca de verdade e a trilha sobre um repositório falso. A sede fica em
 * (-23.55, -46.63) com raio de 100 m; a batida é das 10:00:00.
 */
#[CoversClass(ConferirLocalDaBatidaUseCase::class)]
#[CoversClass(ConferenciaDeLocal::class)]
#[CoversClass(LeituraDoGps::class)]
#[CoversClass(ConferenciaDeLocalRecusadaException::class)]
#[CoversClass(ConferenciaDeLocalOutput::class)]
#[Group('ponto')]
final class ConferirLocalDaBatidaUseCaseTest extends TestCase
{
    use TrilhaDoPontoDeTesteTrait;

    private const HORA_DA_BATIDA = '2026-12-08 10:00:00';

    private Tenant $escritorio;
    private User $ana;
    private Sede $sede;
    private RegistroPontoRepository&MockObject $batidas;
    private ConferenciaDeLocalRepository&MockObject $conferencias;

    /** @var list<ConferenciaDeLocal> */
    private array $gravadas = [];

    protected function setUp(): void
    {
        $this->escritorio = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->escritorio, 7);
        $this->ana = (new User())->setEmail('ana@teste.com')->setFullName('Ana');
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->ana, 70);
        $this->sede = (new Sede())->setNome('Sede Paulista')->setLatitude('-23.55')->setLongitude('-46.63')->setRaioPermitido(100);
        (new \ReflectionProperty(Sede::class, 'id'))->setValue($this->sede, 4);

        $this->batidas = $this->createMock(RegistroPontoRepository::class);
        $this->conferencias = $this->createMock(ConferenciaDeLocalRepository::class);
        $this->conferencias->method('gravar')->willReturnCallback(function (ConferenciaDeLocal $conferencia): bool {
            $this->gravadas[] = $conferencia;

            return true;
        });
    }

    #[TestDox('V3: 10 minutos exatos depois da batida ainda está no prazo; 10 minutos e 1 segundo, não')]
    public function testRegraDoPrazo(): void
    {
        $batida = new \DateTime(self::HORA_DA_BATIDA);

        self::assertTrue(ConferenciaDeLocal::dentroDoPrazo($batida, new \DateTimeImmutable('2026-12-08 10:00:00')));
        self::assertTrue(ConferenciaDeLocal::dentroDoPrazo($batida, new \DateTimeImmutable('2026-12-08 10:10:00')));
        self::assertFalse(ConferenciaDeLocal::dentroDoPrazo($batida, new \DateTimeImmutable('2026-12-08 10:10:01')));
        self::assertSame(10, ConferenciaDeLocal::PRAZO_EM_MINUTOS);
    }

    #[TestDox('V1: a batida que não é da pessoa ou do escritório (o repositório não acha) é 404, sem gravar nem consultar a conferência')]
    public function testBatidaDeOutraPessoaOuEscritorio(): void
    {
        $this->batidas->expects(self::once())->method('daPessoaPeloId')->with($this->ana, $this->escritorio, 31)->willReturn(null);
        $this->conferencias->expects(self::never())->method('existeDaBatida');

        $this->assertRecusa(ConferenciaDeLocalRecusadaException::RECUSA_NAO_ENCONTRADA, 404, $this->dentro());
    }

    #[TestDox('V2: a batida que não entrou pela rede é 404')]
    public function testBatidaQueNaoFoiPelaRede(): void
    {
        $this->batidas->method('daPessoaPeloId')->willReturn($this->batida(pelaRede: false));

        $this->assertRecusa(ConferenciaDeLocalRecusadaException::RECUSA_NAO_ENCONTRADA, 404, $this->dentro());
    }

    #[TestDox('V3: depois de 10 minutos da batida é 422 "O prazo para conferir o local desta batida terminou."')]
    public function testForaDoPrazo(): void
    {
        $this->batidas->method('daPessoaPeloId')->willReturn($this->batida());
        $this->conferencias->expects(self::never())->method('existeDaBatida');

        $this->assertRecusa(ConferenciaDeLocalRecusadaException::RECUSA_PRAZO_TERMINOU, 422, $this->dentro(), '2026-12-08 10:10:01');
    }

    #[TestDox('V4: a batida já conferida é 409 "O local desta batida já foi conferido."')]
    public function testJaConferida(): void
    {
        $this->batidas->method('daPessoaPeloId')->willReturn($this->batida());
        $this->conferencias->expects(self::once())->method('existeDaBatida')->with($this->escritorio, 31)->willReturn(true);

        $this->assertRecusa(ConferenciaDeLocalRecusadaException::RECUSA_JA_CONFERIDO, 409, $this->dentro());
    }

    /** @return iterable<string, array{array{mixed, mixed, mixed}, string}> */
    public static function leiturasInvalidas(): iterable
    {
        yield 'sem latitude' => [[null, -46.63, 10.0], ConferenciaDeLocalRecusadaException::RECUSA_COORDENADAS_INVALIDAS];
        yield 'longitude em texto' => [[-23.55, 'abc', 10.0], ConferenciaDeLocalRecusadaException::RECUSA_COORDENADAS_INVALIDAS];
        yield 'latitude fora da faixa' => [[91, -46.63, 10.0], ConferenciaDeLocalRecusadaException::RECUSA_COORDENADAS_FORA_DA_FAIXA];
        yield 'longitude fora da faixa' => [[-23.55, -181, 10.0], ConferenciaDeLocalRecusadaException::RECUSA_COORDENADAS_FORA_DA_FAIXA];
        yield 'sem precisão' => [[-23.55, -46.63, null], ConferenciaDeLocalRecusadaException::RECUSA_PRECISAO_INVALIDA];
        yield 'precisão zero' => [[-23.55, -46.63, 0], ConferenciaDeLocalRecusadaException::RECUSA_PRECISAO_INVALIDA];
        yield 'precisão negativa' => [[-23.55, -46.63, -5], ConferenciaDeLocalRecusadaException::RECUSA_PRECISAO_INVALIDA];
    }

    /** @param array{mixed, mixed, mixed} $leitura */
    #[DataProvider('leiturasInvalidas')]
    #[TestDox('V5: leitura inválida ($_dataName) é 422 com o texto da batida, sem gravar')]
    public function testLeituraInvalida(array $leitura, string $recusa): void
    {
        $this->batidas->method('daPessoaPeloId')->willReturn($this->batida());

        $this->assertRecusa($recusa, 422, $leitura);
    }

    #[TestDox('V6: dentro da sede grava "conferido", com a sede, a distância, a leitura e a hora do servidor, e o evento "Local da batida conferido"')]
    public function testDentroGravaConferido(): void
    {
        $batida = $this->batida();
        $this->batidas->method('daPessoaPeloId')->willReturn($batida);

        $saida = $this->useCase('2026-12-08 10:10:00')->executar($this->pedido($this->dentro()));

        self::assertSame(['resultado' => 'conferido'], $saida->paraJson());
        self::assertCount(1, $this->gravadas);
        $gravada = $this->gravadas[0];
        self::assertSame(
            [$this->escritorio, $batida, $this->ana, ResultadoDaConferenciaDeLocal::Conferido, '-23.55000000', '-46.63000000', '12.50', 0, $this->sede, '2026-12-08 10:10:00'],
            [$gravada->getTenant(), $gravada->getRegistroPonto(), $gravada->getUser(), $gravada->getResultado(), $gravada->getLatitude(), $gravada->getLongitude(), $gravada->getPrecisaoGps(), $gravada->getDistanciaMetros(), $gravada->getSede(), $gravada->getLidaEm()->format('Y-m-d H:i:s')],
        );
        self::assertSame([['local_da_batida_conferido', 7, 70, [
            'colaborador_id' => 70, 'colaborador' => 'Ana', 'registro_id' => 31, 'resultado' => 'conferido', 'sede_id' => 4, 'sede' => 'Sede Paulista', 'distancia' => 0,
        ]]], $this->eventos());
    }

    #[TestDox('V6: fora com certeza grava "divergente", com a sede mais próxima e a distância, e o evento "Local da batida divergente"')]
    public function testForaGravaDivergente(): void
    {
        $this->batidas->method('daPessoaPeloId')->willReturn($this->batida());

        $saida = $this->useCase()->executar($this->pedido([-23.56, -46.63, 10.0]));

        self::assertSame(['resultado' => 'divergente'], $saida->paraJson());
        self::assertSame(ResultadoDaConferenciaDeLocal::Divergente, $this->gravadas[0]->getResultado());
        self::assertSame($this->sede, $this->gravadas[0]->getSede());
        $eventos = $this->eventos();
        self::assertSame('local_da_batida_divergente', $eventos[0][0]);
        self::assertSame(['resultado' => 'divergente', 'sede_id' => 4, 'distancia' => 1112], array_intersect_key($eventos[0][3], ['resultado' => 0, 'sede_id' => 0, 'distancia' => 0]));
    }

    #[TestDox('V6: o escritório sem sede válida fica "divergente", sem sede e sem distância')]
    public function testSemSedeValidaGravaDivergenteSemSede(): void
    {
        $this->batidas->method('daPessoaPeloId')->willReturn($this->batida());

        $saida = $this->useCase(sedes: [])->executar($this->pedido($this->dentro()));

        self::assertSame('divergente', $saida->resultado);
        self::assertNull($this->gravadas[0]->getSede());
        self::assertNull($this->gravadas[0]->getDistanciaMetros());
    }

    #[TestDox('V6: a leitura incerta responde "incerta" e não grava nada, nem na trilha')]
    public function testIncertaNaoGrava(): void
    {
        $this->batidas->method('daPessoaPeloId')->willReturn($this->batida());

        $saida = $this->useCase()->executar($this->pedido([-23.5518, -46.63, 150.0]));

        self::assertSame(['resultado' => 'incerta'], $saida->paraJson());
        self::assertSame([], $this->gravadas);
        self::assertSame([], $this->eventosDaTrilha);
    }

    #[TestDox('V7: quem perde a corrida para a única do banco recebe o 409 e não grava evento')]
    public function testPerdeuACorridaParaAUnica(): void
    {
        $this->batidas->method('daPessoaPeloId')->willReturn($this->batida());
        $conferencias = $this->createMock(ConferenciaDeLocalRepository::class);
        $conferencias->method('existeDaBatida')->willReturn(false);
        $conferencias->expects(self::once())->method('gravar')->willReturn(false);
        $this->conferencias = $conferencias;

        $this->assertRecusa(ConferenciaDeLocalRecusadaException::RECUSA_JA_CONFERIDO, 409, $this->dentro());
    }

    /** @param array{mixed, mixed, mixed} $leitura */
    private function assertRecusa(string $recusa, int $status, array $leitura, string $agora = '2026-12-08 10:05:00'): void
    {
        try {
            $this->useCase($agora)->executar($this->pedido($leitura));
            self::fail('Devia recusar.');
        } catch (ConferenciaDeLocalRecusadaException $recusada) {
            self::assertSame([$recusa, $status], [$recusada->getMessage(), $recusada->status]);
        }
        self::assertSame([], $this->gravadas, 'a recusa não grava a conferência');
        self::assertSame([], $this->eventosDaTrilha, 'a recusa não grava evento');
    }

    /** @param list<Sede>|null $sedes */
    private function useCase(string $agora = '2026-12-08 10:05:00', ?array $sedes = null): ConferirLocalDaBatidaUseCase
    {
        $repositorioDasSedes = $this->createStub(SedeRepository::class);
        $repositorioDasSedes->method('ativasDoEscritorio')->willReturn($sedes ?? [$this->sede]);

        return new ConferirLocalDaBatidaUseCase($this->batidas, $this->conferencias, $repositorioDasSedes, new CercaDoPonto(), $this->trilhaDeTeste(), new MockClock(new \DateTimeImmutable($agora)));   // no fuso da batida
    }

    /** @param array{mixed, mixed, mixed} $leitura */
    private function pedido(array $leitura): ConferirLocalDaBatidaInput
    {
        return ConferirLocalDaBatidaInput::doCorpo($this->ana, $this->escritorio, 31, ['latitude' => $leitura[0], 'longitude' => $leitura[1], 'precisaoGps' => $leitura[2]]);
    }

    /** @return array{float, float, float} a posição na sede, com 12,5 m de precisão */
    private function dentro(): array
    {
        return [-23.55, -46.63, 12.5];
    }

    private function batida(bool $pelaRede = true): RegistroPonto
    {
        $batida = (new RegistroPonto())->setUser($this->ana)->setTenant($this->escritorio)->setDataHora(new \DateTime(self::HORA_DA_BATIDA))->setValidadaPelaRede($pelaRede);
        (new \ReflectionProperty(RegistroPonto::class, 'id'))->setValue($batida, 31);

        return $batida;
    }

    /** @return list<array{0: string, 1: int, 2: ?int, 3: array<string, mixed>}> ação, escritório, autor e detalhe */
    private function eventos(): array
    {
        return array_map(static fn (array $linha): array => [$linha['acao'], $linha['tenant_id'], $linha['autor_id'], $linha['detalhe']], $this->eventosDaTrilha);
    }
}
