<?php

declare(strict_types=1);

namespace App\Tests\ServiceDesk\Unit;

use App\Entity\Auth\User;
use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\ServiceDesk\DTO\AlterarServicoDoServiceDeskInput;
use App\ServiceDesk\Entity\ServicoDoServiceDesk;
use App\ServiceDesk\Enum\ChaveDaCobranca;
use App\ServiceDesk\Enum\CobradoPor;
use App\ServiceDesk\Exception\ServicoDoServiceDeskNaoEncontrado;
use App\ServiceDesk\Exception\ServicoDoServiceDeskRecusado;
use App\ServiceDesk\Repository\MovimentoDeSaldoRepository;
use App\ServiceDesk\Repository\ServicoDoServiceDeskRepository;
use App\ServiceDesk\UseCase\AlterarCobrancaDoServiceDeskUseCase;
use App\ServiceDesk\UseCase\AlterarServicoDoServiceDeskUseCase;
use App\ServiceDesk\UseCase\ConsultarPainelDoServiceDeskUseCase;
use App\ServiceDesk\UseCase\CriarServicoDoServiceDeskUseCase;
use App\ServiceDesk\UseCase\ExcluirServicoDoServiceDeskUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AlterarCobrancaDoServiceDeskUseCase::class)]
#[CoversClass(ConsultarPainelDoServiceDeskUseCase::class)]
#[CoversClass(CriarServicoDoServiceDeskUseCase::class)]
#[CoversClass(AlterarServicoDoServiceDeskUseCase::class)]
#[CoversClass(ExcluirServicoDoServiceDeskUseCase::class)]
#[CoversClass(AlterarServicoDoServiceDeskInput::class)]
#[CoversClass(ConfiguracaoGlobal::class)]
final class ServicosDoServiceDeskUseCasesTest extends TestCase
{
    private function relogio(): MockClock
    {
        return new MockClock('2026-12-01 18:00:00');
    }

    /** @param array<string, mixed> $dados */
    private function movimentos(array $dados = []): MovimentoDeSaldoRepository
    {
        $repo = $this->createMock(MovimentoDeSaldoRepository::class);
        $repo->method('atendimentosCobradosParaOMaster')->willReturn($dados + ['faturadoCentavos' => 0, 'pagosNoMes' => 0, 'aReceberCentavos' => 0, 'aguardando' => 0, 'atendimentos' => []]);

        return $repo;
    }

    #[TestDox('sem linha ou sem a chave, o painel aplica o padrão: cobrar desligada e as outras quatro ligadas')]
    public function testPainelComPadrao(): void
    {
        $configs = $this->createMock(ConfiguracaoGlobalRepository::class);
        $configs->method('buscarUnica')->willReturn(null);
        $servicos = $this->createMock(ServicoDoServiceDeskRepository::class);
        $servicos->method('listar')->willReturn([new ServicoDoServiceDesk('A', 100, CobradoPor::Hora, true, 1), new ServicoDoServiceDesk('B', 0, CobradoPor::Mes, false, 2)]);

        $painel = (new ConsultarPainelDoServiceDeskUseCase($configs, $servicos, $this->movimentos(), $this->relogio()))->executar()->paraArray();
        self::assertSame([0, 0, 0, 0, 0, []], [$painel['faturadoCentavos'], $painel['pagosNoMes'], $painel['valorMedioCentavos'], $painel['aReceberCentavos'], $painel['aguardando'], $painel['atendimentos']]);

        self::assertSame(['cobrar' => false, 'pedirAceite' => true, 'cartao' => true, 'pix' => true, 'saldo' => true], $painel['chaves']);
        self::assertSame(1, $painel['ofertados']);
        self::assertSame(2, $painel['total']);
        self::assertSame(['id' => 0, 'nome' => 'A', 'valorCentavos' => 100, 'cobradoPor' => 'hora', 'ofertado' => true], $painel['servicos'][0]);
    }

    #[TestDox('a chave gravada vale sobre o padrão, e fica fora do catálogo da tela de configurações')]
    public function testChaveGravadaVale(): void
    {
        $linha = new ConfiguracaoGlobal();
        $linha->definirCobrancaDoServiceDesk('cobrar', true, null, new \DateTimeImmutable());
        $linha->definirCobrancaDoServiceDesk('pix', false, null, new \DateTimeImmutable());
        $configs = $this->createMock(ConfiguracaoGlobalRepository::class);
        $configs->method('buscarUnica')->willReturn($linha);
        $servicos = $this->createMock(ServicoDoServiceDeskRepository::class);

        $chaves = (new ConsultarPainelDoServiceDeskUseCase($configs, $servicos, $this->movimentos(), $this->relogio()))->executar()->chaves;

        self::assertTrue($chaves['cobrar']);
        self::assertFalse($chaves['pix']);
        self::assertTrue($chaves['cartao']);
        self::assertSame([], $linha->getValores());
        self::assertNull($linha->getCobrancaDoServiceDesk('saldo'));
    }

    #[TestDox('o mês corrente vai ao repositório no fuso de São Paulo, o valor médio é faturado / pagos e a data sai no dia de São Paulo')]
    public function testAtendimentosCobrados(): void
    {
        $repo = $this->createMock(MovimentoDeSaldoRepository::class);
        $repo->expects(self::once())->method('atendimentosCobradosParaOMaster')
            ->with(self::callback(function (\DateTimeImmutable $ini): bool {
                return '2026-12-01 00:00' === $ini->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i');
            }), self::callback(function (\DateTimeImmutable $fim): bool {
                return '2027-01-01 00:00' === $fim->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i');
            }), 50)
            ->willReturn(['faturadoCentavos' => 10_001, 'pagosNoMes' => 2, 'aReceberCentavos' => 5_000, 'aguardando' => 1, 'atendimentos' => [
                ['id' => 7, 'criadoEm' => new \DateTimeImmutable('2026-12-01 01:30:00', new \DateTimeZone('UTC')), 'conta' => 'Conta A', 'servico' => null, 'forma' => 'pix', 'valorCentavos' => 5_000, 'situacao' => 'aguardando'],
            ]]);
        $configs = $this->createMock(ConfiguracaoGlobalRepository::class);
        $servicos = $this->createMock(ServicoDoServiceDeskRepository::class);

        $painel = (new ConsultarPainelDoServiceDeskUseCase($configs, $servicos, $repo, new MockClock('2026-12-01 03:30:00', 'UTC')))->executar()->paraArray();

        self::assertSame(5_001, $painel['valorMedioCentavos'], '10001 / 2 arredondado');
        self::assertSame(['id' => 7, 'data' => '2026-11-30', 'conta' => 'Conta A', 'servico' => null, 'forma' => 'pix', 'valorCentavos' => 5_000, 'situacao' => 'aguardando'], $painel['atendimentos'][0]);
    }

    #[TestDox('chave que não é das cinco lança exceção na entidade')]
    public function testChaveDesconhecida(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ConfiguracaoGlobal())->definirCobrancaDoServiceDesk('outra', true, null, new \DateTimeImmutable());
    }

    #[TestDox('alterar a cobrança grava a chave com quem e quando, numa linha nova, dentro do escopo de plataforma')]
    public function testAlterarCobranca(): void
    {
        $master = new User();
        $escopo = new EscopoDeAuditoriaDePlataforma();
        $configs = $this->createMock(ConfiguracaoGlobalRepository::class);
        $configs->method('buscarUnica')->willReturn(null);
        $salva = null;
        $configs->expects(self::once())->method('salvar')->willReturnCallback(function (ConfiguracaoGlobal $l, bool $flush) use (&$salva, $escopo): void {
            self::assertTrue($flush);
            self::assertTrue($escopo->estaLigado(), 'o flush acontece no escopo de plataforma');
            $salva = $l;
        });

        (new AlterarCobrancaDoServiceDeskUseCase($configs, $escopo, $this->relogio()))->executar(ChaveDaCobranca::Cobrar, true, $master);

        self::assertTrue($salva->getCobrancaDoServiceDesk('cobrar'));
        self::assertSame($master, $salva->getAlteradoPor());
        self::assertFalse($escopo->estaLigado());
    }

    #[TestDox('criar: "Novo serviço", valor zero, serviço fechado, fora da oferta, no fim da lista')]
    public function testCriar(): void
    {
        $servicos = $this->createMock(ServicoDoServiceDeskRepository::class);
        $servicos->method('proximaOrdem')->willReturn(6);
        $servicos->expects(self::once())->method('salvar')->with(self::isInstanceOf(ServicoDoServiceDesk::class), true);

        $novo = (new CriarServicoDoServiceDeskUseCase($servicos, new EscopoDeAuditoriaDePlataforma(), $this->relogio()))->executar();

        self::assertSame('Novo serviço', $novo->getNome());
        self::assertSame(0, $novo->getValorCentavos());
        self::assertSame(CobradoPor::Servico, $novo->getCobradoPor());
        self::assertFalse($novo->isOfertado());
        self::assertSame(6, $novo->getOrdem());
    }

    #[TestDox('alterar: só o que veio muda; nome em branco mantém o anterior')]
    public function testAlterarParcial(): void
    {
        $s = new ServicoDoServiceDesk('Hora técnica', 12_000, CobradoPor::Hora, true, 2);
        $servicos = $this->createMock(ServicoDoServiceDeskRepository::class);
        $servicos->method('buscar')->willReturn($s);
        $servicos->expects(self::exactly(2))->method('salvar');
        $sut = new AlterarServicoDoServiceDeskUseCase($servicos, new EscopoDeAuditoriaDePlataforma(), $this->relogio());

        $sut->executar(AlterarServicoDoServiceDeskInput::doJson(null, 1, ['nome' => '   ', 'valorCentavos' => 15_050]));
        self::assertSame('Hora técnica', $s->getNome());
        self::assertSame(15_050, $s->getValorCentavos());
        self::assertSame(CobradoPor::Hora, $s->getCobradoPor());

        $sut->executar(AlterarServicoDoServiceDeskInput::doJson(null, 1, ['nome' => ' Consultoria ', 'cobradoPor' => 'mes', 'ofertado' => false]));
        self::assertSame('Consultoria', $s->getNome());
        self::assertSame(CobradoPor::Mes, $s->getCobradoPor());
        self::assertFalse($s->isOfertado());
        self::assertSame(15_050, $s->getValorCentavos());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function pedidosRecusados(): iterable
    {
        yield 'valor negativo' => [['valorCentavos' => -1], 'valor_invalido'];
        yield 'valor acima do teto' => [['valorCentavos' => 10_000_001], 'valor_invalido'];
        yield 'valor texto' => [['valorCentavos' => '12'], 'valor_invalido'];
        yield 'valor decimal' => [['valorCentavos' => 12.5], 'valor_invalido'];
        yield 'nome com 121 caracteres' => [['nome' => str_repeat('a', 121)], 'nome_longo'];
        yield 'nome que não é texto' => [['nome' => 5], 'nome_invalido'];
        yield 'unidade desconhecida' => [['cobradoPor' => 'dia'], 'cobrado_por_invalido'];
        yield 'oferta que não é booleano' => [['ofertado' => 'sim'], 'oferta_invalida'];
    }

    /**
     * @param array<string, mixed> $corpo
     */
    #[TestDox('pedido recusado não grava nada, nem o que estava certo no mesmo corpo')]
    #[\PHPUnit\Framework\Attributes\DataProvider('pedidosRecusados')]
    public function testRecusa(array $corpo, string $motivo): void
    {
        $s = new ServicoDoServiceDesk('Hora técnica', 12_000, CobradoPor::Hora, true, 2);
        $servicos = $this->createMock(ServicoDoServiceDeskRepository::class);
        $servicos->method('buscar')->willReturn($s);
        $servicos->expects(self::never())->method('salvar');

        try {
            (new AlterarServicoDoServiceDeskUseCase($servicos, new EscopoDeAuditoriaDePlataforma(), $this->relogio()))
                ->executar(AlterarServicoDoServiceDeskInput::doJson(null, 1, $corpo + ['ofertado' => false]));
            self::fail('devia recusar');
        } catch (ServicoDoServiceDeskRecusado $e) {
            self::assertSame($motivo, $e->motivo);
        }
        self::assertSame('Hora técnica', $s->getNome());
        self::assertTrue($s->isOfertado());
        self::assertSame(12_000, $s->getValorCentavos());
    }

    #[TestDox('serviço que não existe: alterar e excluir lançam "não encontrado"')]
    public function testNaoEncontrado(): void
    {
        $servicos = $this->createMock(ServicoDoServiceDeskRepository::class);
        $servicos->method('buscar')->willReturn(null);
        $servicos->expects(self::never())->method('remover');
        $escopo = new EscopoDeAuditoriaDePlataforma();

        foreach ([
            fn () => (new AlterarServicoDoServiceDeskUseCase($servicos, $escopo, $this->relogio()))->executar(new AlterarServicoDoServiceDeskInput(null, 9)),
            fn () => (new ExcluirServicoDoServiceDeskUseCase($servicos, $escopo))->executar(9),
        ] as $acao) {
            try {
                $acao();
                self::fail('devia lançar');
            } catch (ServicoDoServiceDeskNaoEncontrado) {
                self::assertTrue(true);
            }
        }
    }

    #[TestDox('excluir remove com flush dentro do escopo de plataforma')]
    public function testExcluir(): void
    {
        $s = new ServicoDoServiceDesk('X', 0, CobradoPor::Mes, false, 1);
        $escopo = new EscopoDeAuditoriaDePlataforma();
        $servicos = $this->createMock(ServicoDoServiceDeskRepository::class);
        $servicos->method('buscar')->willReturn($s);
        $servicos->expects(self::once())->method('remover')->willReturnCallback(function (ServicoDoServiceDesk $r, bool $flush) use ($s, $escopo): void {
            self::assertSame($s, $r);
            self::assertTrue($flush);
            self::assertTrue($escopo->estaLigado());
        });

        (new ExcluirServicoDoServiceDeskUseCase($servicos, $escopo))->executar(1);
    }
}
