<?php

declare(strict_types=1);

namespace App\Tests\Recompensa\Unit;

use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\Recompensa\DTO\AlterarRepasseDoCaixaInput;
use App\Recompensa\DTO\AportarNoCaixaInput;
use App\Recompensa\Entity\MovimentoDoCaixa;
use App\Recompensa\Exception\RecompensaRecusada;
use App\Recompensa\Repository\MovimentoDoCaixaRepository;
use App\Recompensa\Service\ReceitaRecorrenteDoMes;
use App\Recompensa\UseCase\AlterarRepasseDoCaixaUseCase;
use App\Recompensa\UseCase\AportarNoCaixaUseCase;
use App\Recompensa\UseCase\ConsultarCaixaDeRecompensasUseCase;
use App\Recompensa\UseCase\RepassarReceitaDoMesUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Tests\Indicacao\Support\Pessoas;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AportarNoCaixaUseCase::class)]
#[CoversClass(RepassarReceitaDoMesUseCase::class)]
#[CoversClass(AlterarRepasseDoCaixaUseCase::class)]
#[CoversClass(ConsultarCaixaDeRecompensasUseCase::class)]
final class UseCasesDoCaixaDeRecompensasTest extends TestCase
{
    private const AGORA = '2026-12-01 12:00:00';

    private MockClock $relogio;
    private EscopoDeAuditoriaDePlataforma $escopo;
    /** @var list<MovimentoDoCaixa> */
    private array $salvos = [];
    /** @var list<bool> o escopo de plataforma estava ligado em cada gravação */
    private array $escopoNaGravacao = [];

    protected function setUp(): void
    {
        $this->relogio = new MockClock(new \DateTimeImmutable(self::AGORA));
        $this->escopo = new EscopoDeAuditoriaDePlataforma();
    }

    /** @param list<MovimentoDoCaixa> $ultimos */
    private function livro(int $saldo = 0, array $ultimos = []): MovimentoDoCaixaRepository
    {
        $repo = $this->createStub(MovimentoDoCaixaRepository::class);
        $repo->method('saldoCentavos')->willReturn($saldo);
        $repo->method('ultimos')->willReturn($ultimos);
        $repo->method('salvar')->willReturnCallback(function (MovimentoDoCaixa $m, bool $flush): void {
            self::assertTrue($flush);
            $this->escopoNaGravacao[] = $this->escopo->estaLigado();
            $this->salvos[] = $m;
        });

        return $repo;
    }

    private function configuracoes(?int $percentual): ConfiguracaoGlobalRepository
    {
        $repo = $this->createStub(ConfiguracaoGlobalRepository::class);
        $repo->method('repassePercentDoCaixa')->willReturn($percentual);

        return $repo;
    }

    private function receita(int $centavos): ReceitaRecorrenteDoMes
    {
        $fonte = $this->createStub(ReceitaRecorrenteDoMes::class);
        $fonte->method('centavos')->willReturn($centavos);

        return $fonte;
    }

    private function consultar(int $saldo = 0, ?int $percentual = null, int $receita = 0, array $ultimos = []): ConsultarCaixaDeRecompensasUseCase
    {
        return new ConsultarCaixaDeRecompensasUseCase($this->livro($saldo, $ultimos), $this->configuracoes($percentual), $this->receita($receita));
    }

    private function repassar(?int $percentual, int $receita): RepassarReceitaDoMesUseCase
    {
        $livro = $this->livro();

        return new RepassarReceitaDoMesUseCase($livro, new ConsultarCaixaDeRecompensasUseCase($livro, $this->configuracoes($percentual), $this->receita($receita)), $this->receita($receita), $this->escopo, $this->relogio);
    }

    #[TestDox('aporte: grava uma entrada com o valor, a origem e quem aportou, no escopo de plataforma')]
    public function testAporte(): void
    {
        $master = Pessoas::master();
        (new AportarNoCaixaUseCase($this->livro(), $this->escopo, $this->relogio))->executar(AportarNoCaixaInput::doJson($master, ['valor' => '1.500,00', 'descricao' => 'Verba de marketing']));

        self::assertCount(1, $this->salvos);
        $m = $this->salvos[0];
        self::assertSame(['entrada', 'aporte', 150000, 'Verba de marketing', $master], [$m->getTipo(), $m->getOrigem(), $m->getValorCentavos(), $m->getDescricao(), $m->getCriadoPor()]);
        self::assertEquals(new \DateTimeImmutable(self::AGORA), $m->getCriadoEm());
        self::assertSame([true], $this->escopoNaGravacao);
        self::assertFalse($this->escopo->estaLigado(), 'o escopo fecha depois da gravação');
    }

    #[TestDox('aporte sem origem grava "Aporte do Master"')]
    public function testAporteComOrigemPadrao(): void
    {
        (new AportarNoCaixaUseCase($this->livro(), $this->escopo, $this->relogio))->executar(AportarNoCaixaInput::doJson(null, ['valor' => '10']));

        self::assertSame('Aporte do Master', $this->salvos[0]->getDescricao());
    }

    #[TestDox('aporte com origem de mais de 255 caracteres recusa e não grava nada')]
    public function testAporteComOrigemLonga(): void
    {
        try {
            (new AportarNoCaixaUseCase($this->livro(), $this->escopo, $this->relogio))->executar(AportarNoCaixaInput::doJson(null, ['valor' => '10', 'descricao' => str_repeat('a', 256)]));
            self::fail('devia recusar');
        } catch (RecompensaRecusada) {
            self::assertSame([], $this->salvos);
        }
    }

    /** @return iterable<string, array{?int, int, int, string}> percentual gravado, receita, repasse e descrição */
    public static function repasses(): iterable
    {
        yield 'padrão de 20%' => [null, 100000, 20000, '20% da receita do mês'];
        yield 'percentual gravado' => [35, 100000, 35000, '35% da receita do mês'];
        yield 'arredonda para cima' => [10, 1005, 101, '10% da receita do mês'];
        yield 'cem por cento' => [100, 12345, 12345, '100% da receita do mês'];
    }

    #[DataProvider('repasses')]
    #[TestDox('repasse: o servidor calcula round(receita x percentual / 100) e grava uma entrada receita_do_mes')]
    public function testRepasse(?int $percentual, int $receita, int $repasse, string $descricao): void
    {
        $master = Pessoas::master();
        $this->repassar($percentual, $receita)->executar($master);

        self::assertCount(1, $this->salvos);
        $m = $this->salvos[0];
        self::assertSame(['entrada', 'receita_do_mes', $repasse, $descricao, $master], [$m->getTipo(), $m->getOrigem(), $m->getValorCentavos(), $m->getDescricao(), $m->getCriadoPor()]);
        self::assertSame([true], $this->escopoNaGravacao);
    }

    /** @return iterable<string, array{?int, int}> */
    public static function repassesZerados(): iterable
    {
        yield 'sem receita' => [null, 0];
        yield 'percentual zero' => [0, 100000];
        yield 'receita minúscula' => [10, 4];
    }

    #[DataProvider('repassesZerados')]
    #[TestDox('repasse zero (sem receita, percentual 0) recusa com "Sem receita no mês para repassar." e não grava')]
    public function testRepasseZerado(?int $percentual, int $receita): void
    {
        try {
            $this->repassar($percentual, $receita)->executar(Pessoas::master());
            self::fail('devia recusar');
        } catch (RecompensaRecusada $e) {
            self::assertSame('Sem receita no mês para repassar.', $e->getMessage());
            self::assertSame([], $this->salvos);
        }
    }

    #[TestDox('percentual: grava na linha única de configurações (criando-a), com quem e quando, no escopo de plataforma')]
    public function testAlteraOPercentual(): void
    {
        $salvo = null;
        $repo = $this->createStub(ConfiguracaoGlobalRepository::class);
        $repo->method('buscarUnica')->willReturn(null);
        $repo->method('salvar')->willReturnCallback(function (ConfiguracaoGlobal $c, bool $flush) use (&$salvo): void {
            self::assertTrue($flush);
            $this->escopoNaGravacao[] = $this->escopo->estaLigado();
            $salvo = $c;
        });
        $master = Pessoas::master();

        (new AlterarRepasseDoCaixaUseCase($repo, $this->escopo, $this->relogio))->executar(AlterarRepasseDoCaixaInput::doJson($master, ['percentual' => 35]));

        self::assertInstanceOf(ConfiguracaoGlobal::class, $salvo);
        self::assertSame(35, $salvo->getRepassePercentDoCaixa());
        self::assertSame($master, $salvo->getAlteradoPor());
        self::assertSame([true], $this->escopoNaGravacao);
    }

    #[TestDox('percentual gravado convive com as outras chaves e não aparece nos campos do catálogo')]
    public function testPercentualForaDoCatalogo(): void
    {
        $linha = new ConfiguracaoGlobal();
        self::assertNull($linha->getRepassePercentDoCaixa());
        $linha->definirRepassePercentDoCaixa(0, null, new \DateTimeImmutable(self::AGORA));

        self::assertSame(0, $linha->getRepassePercentDoCaixa());
        self::assertSame([], $linha->getValores(), 'o prefixo indicacao. fica fora do catálogo');
        self::assertSame('indicacao.repassePercent', ConfiguracaoGlobal::chaveDoRepassePercentDoCaixa());
    }

    #[TestDox('consulta: saldo, a pagar, falta, repasse que o botão faria e o percentual padrão de 20')]
    public function testConsultaComPadrao(): void
    {
        $c = $this->consultar(saldo: 5000, receita: 80000)->executar(9000);

        self::assertSame([5000, 9000, true, 20, 80000, 16000], [$c->saldoCentavos, $c->aPagarCentavos, $c->falta(), $c->percentual, $c->receitaCentavos, $c->repasseCentavos]);
    }

    #[TestDox('consulta: saldo igual ao a pagar não é falta; saldo maior também não')]
    public function testSemFalta(): void
    {
        self::assertFalse($this->consultar(saldo: 9000)->executar(9000)->falta());
        self::assertFalse($this->consultar(saldo: 9001)->executar(9000)->falta());
        self::assertTrue($this->consultar(saldo: 8999)->executar(9000)->falta());
        self::assertFalse($this->consultar(saldo: 0)->executar(0)->falta());
    }

    #[TestDox('consulta: devolve o JSON do desenho com os movimentos (data, descrição, tipo e valor)')]
    public function testConsultaEmArray(): void
    {
        $entrada = MovimentoDoCaixa::aporte(10000, null, null, new \DateTimeImmutable('2026-11-30 09:00:00'));
        $saida = MovimentoDoCaixa::pagamento(2500, Pessoas::usuario(3), 'Bia', null, new \DateTimeImmutable('2026-12-01 10:00:00'));

        $d = $this->consultar(saldo: 7500, percentual: 10, receita: 50000, ultimos: [$saida, $entrada])->executar(1000)->paraArray();

        self::assertSame(['saldoCentavos', 'aPagarCentavos', 'falta', 'pct', 'receitaCentavos', 'repasseCentavos', 'movimentos'], array_keys($d));
        self::assertSame([7500, 1000, false, 10, 50000, 5000], [$d['saldoCentavos'], $d['aPagarCentavos'], $d['falta'], $d['pct'], $d['receitaCentavos'], $d['repasseCentavos']]);
        self::assertSame([
            ['em' => (new \DateTimeImmutable('2026-12-01 10:00:00'))->format(\DATE_ATOM), 'descricao' => 'Pagamento a Bia', 'tipo' => 'saida', 'valorCentavos' => 2500],
            ['em' => (new \DateTimeImmutable('2026-11-30 09:00:00'))->format(\DATE_ATOM), 'descricao' => 'Aporte do Master', 'tipo' => 'entrada', 'valorCentavos' => 10000],
        ], $d['movimentos']);
    }

    #[TestDox('consulta: percentual gravado acima de 100 (dado estranho) cai no padrão')]
    public function testPercentualInvalidoNoBanco(): void
    {
        self::assertSame(20, $this->consultar(percentual: 250)->percentual());
        self::assertSame(0, $this->consultar(percentual: 0)->percentual());
    }
}
