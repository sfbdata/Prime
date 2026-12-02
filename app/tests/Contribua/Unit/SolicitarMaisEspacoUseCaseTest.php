<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit;

use App\Contribua\DTO\PedidoDeEspacoDoEscritorioView;
use App\Contribua\Entity\ConfiguracaoDoEspaco;
use App\Contribua\Entity\EspacoDoEscritorio;
use App\Contribua\Entity\PedidoDeEspaco;
use App\Contribua\Enum\OrigemDaLiberacao;
use App\Contribua\Event\EspacoExtraFoiSolicitado;
use App\Contribua\Event\EventosDoEspacoAposConfirmar;
use App\Contribua\Repository\ConfiguracaoDoEspacoRepository;
use App\Contribua\Repository\EspacoDoEscritorioRepository;
use App\Contribua\Repository\PedidoDeEspacoRepository;
use App\Contribua\Enum\SituacaoDoPedidoDeEspaco;
use App\Contribua\Service\AvisoAoMaster;
use App\Contribua\UseCase\SolicitarMaisEspacoUseCase;
use App\Contribua\UseCase\VerPedidoDeEspacoDoEscritorioUseCase;
use App\Repository\UserRepository;
use App\Repository\UserTenantRepository;
use App\Service\NotificacaoService;
use App\Tests\Contribua\Doubles\CriaSituacaoDoEspaco;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[CoversClass(SolicitarMaisEspacoUseCase::class)]
#[CoversClass(VerPedidoDeEspacoDoEscritorioUseCase::class)]
#[CoversClass(PedidoDeEspaco::class)]
final class SolicitarMaisEspacoUseCaseTest extends TestCase
{
    use CriaSituacaoDoEspaco;

    /** @var list<object> */
    private array $despachados = [];

    /** Espaço gravado pela liberação automática (null se não gravou). */
    private ?EspacoDoEscritorio $espacoGravado = null;

    /** Quantas vezes o aviso ao Master foi pedido (a lista de Masters é vazia, então conta a consulta). */
    private int $avisosAoMaster = 0;

    #[TestDox('O primário pede: grava uso e limite do momento, responde "Pedido enviado" e despacha o evento depois do flush')]
    public function testPrimarioPede(): void
    {
        $gravado = null;
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->method('pendenteDoEscritorio')->willReturn(null);
        $pedidos->expects(self::once())->method('salvar')->willReturnCallback(static function (PedidoDeEspaco $p) use (&$gravado): void {
            (new \ReflectionProperty(PedidoDeEspaco::class, 'id'))->setValue($p, 31);
            $gravado = $p;
        });
        $useCase = $this->useCase($pedidos, $this->gb(4), null, $eventos);

        self::assertSame('Pedido enviado', $useCase->executar($this->quemDeTeste(primario: true), 50, '  Vamos digitalizar tudo  '));
        $this->confirmar($eventos);

        self::assertSame([50, 'Vamos digitalizar tudo', $this->gb(4), $this->gb(10), true], [$gravado->getGbDesejado(), $gravado->getMotivo(), $gravado->getUsoBytes(), $gravado->getLimiteBytes(), $gravado->estaPendente()]);
        self::assertSame(7, (int) $gravado->getTenant()->getId());
        self::assertCount(1, $this->despachados);
        self::assertInstanceOf(EspacoExtraFoiSolicitado::class, $this->despachados[0]);
        self::assertSame([31, 7, 50, 55], [$this->despachados[0]->pedidoId, $this->despachados[0]->tenantId, $this->despachados[0]->gbDesejado, $this->despachados[0]->pedidoPorUserId]);
    }

    #[TestDox('O Master também pode pedir; quem não é primário nem Master é recusado sem gravar')]
    public function testQuemPode(): void
    {
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->method('pendenteDoEscritorio')->willReturn(null);
        $pedidos->expects(self::once())->method('salvar');
        $useCase = $this->useCase($pedidos, $this->gb(4), null, $eventos);

        self::assertSame('Pedido enviado', $useCase->executar($this->quemDeTeste(primario: false, master: true), 20, null));

        $this->expectExceptionMessage('Quem pede mais espaço é o usuário primário do escritório.');
        $useCase->executar($this->quemDeTeste(primario: false), 20, null);
    }

    #[TestDox('Um pendente por escritório: o segundo pedido é recusado')]
    public function testUmPendente(): void
    {
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->method('pendenteDoEscritorio')->willReturn($this->pedido());
        $pedidos->expects(self::never())->method('salvar');

        $this->expectExceptionMessage('Já existe um pedido de espaço em análise para o seu escritório.');
        $this->useCase($pedidos, $this->gb(4), null, $eventos)->executar($this->quemDeTeste(primario: true), 20, null);
    }

    #[TestDox('Só 20, 50 ou 100 GB; motivo acima de 300 caracteres é recusado')]
    #[DataProvider('pedidosInvalidos')]
    public function testValidacoes(int $gb, ?string $motivo, string $mensagem): void
    {
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->method('pendenteDoEscritorio')->willReturn(null);
        $pedidos->expects(self::never())->method('salvar');

        $this->expectExceptionMessage($mensagem);
        $this->useCase($pedidos, $this->gb(4), null, $eventos)->executar($this->quemDeTeste(primario: true), $gb, $motivo);
    }

    /** @return iterable<string, array{int, ?string, string}> */
    public static function pedidosInvalidos(): iterable
    {
        yield 'faixa fora da lista' => [30, null, 'Escolha 20, 50 ou 100 GB.'];
        yield 'motivo grande' => [20, str_repeat('a', 301), 'O motivo pode ter até 300 caracteres.'];
    }

    #[TestDox('Com as opções já liberadas (Master ou 97% de uso) o pedido é recusado')]
    public function testJaLiberadas(): void
    {
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->expects(self::never())->method('salvar');
        $useCase = $this->useCase($pedidos, $this->gb(9.8), null, $eventos);

        $this->expectExceptionMessage('As opções de espaço extra já estão liberadas para o seu escritório.');
        $useCase->executar($this->quemDeTeste(primario: true), 20, null);
    }

    #[TestDox('Situação do escritório: nenhum, pendente com GB e data, liberado com origem (liberação vale mais que pendente)')]
    public function testSituacaoDoEscritorio(): void
    {
        $semPedido = $this->createStub(PedidoDeEspacoRepository::class);
        $nenhum = (new VerPedidoDeEspacoDoEscritorioUseCase($semPedido, $this->situacaoDeTeste($this->gb(2))))->executar($this->quemDeTeste(primario: true));
        self::assertSame(PedidoDeEspacoDoEscritorioView::NENHUM, $nenhum->estado);

        $comPendente = $this->createStub(PedidoDeEspacoRepository::class);
        $comPendente->method('pendenteDoEscritorio')->willReturn($this->pedido());
        $pendente = (new VerPedidoDeEspacoDoEscritorioUseCase($comPendente, $this->situacaoDeTeste($this->gb(2))))->executar($this->quemDeTeste(primario: true));
        self::assertTrue($pendente->pendente());
        self::assertSame(50, $pendente->gbDesejado);
        self::assertNotNull($pendente->pedidoEm);

        $espaco = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable());
        $liberado = (new VerPedidoDeEspacoDoEscritorioUseCase($comPendente, $this->situacaoDeTeste($this->gb(2), $espaco)))->executar($this->quemDeTeste(primario: true));
        self::assertTrue($liberado->liberado());
        self::assertSame(OrigemDaLiberacao::Master, $liberado->liberadaPor);
    }

    #[TestDox('Liberação automática ligada: o pedido nasce liberado, o espaço recebe a liberação do Master e não há aviso nem evento')]
    public function testLiberacaoAutomatica(): void
    {
        $gravado = null;
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->method('pendenteDoEscritorio')->willReturn(null);
        $pedidos->expects(self::once())->method('salvar')->willReturnCallback(static function (PedidoDeEspaco $p) use (&$gravado): void {
            $gravado = $p;
        });
        $relogio = new MockClock('2026-12-02 10:00:00 UTC');
        $useCase = $this->useCase($pedidos, $this->gb(4), null, $eventos, true, $relogio);

        self::assertSame('Opções liberadas', $useCase->executar($this->quemDeTeste(primario: true), 50, null));
        self::assertSame(SolicitarMaisEspacoUseCase::OPCOES_LIBERADAS, 'Opções liberadas');
        $this->confirmar($eventos);

        self::assertSame(SituacaoDoPedidoDeEspaco::Liberado, $gravado->getSituacao());
        self::assertNull($gravado->getDecididoPor(), 'ninguém decidiu: foi automático');
        self::assertNotNull($this->espacoGravado);
        self::assertSame(OrigemDaLiberacao::Master, $this->espacoGravado->getOpcoesLiberadasPor());
        self::assertSame(strtotime('2026-12-02 10:00:00 UTC'), $this->espacoGravado->getOpcoesLiberadasEm()->getTimestamp());
        self::assertSame([], $this->despachados, 'sem evento EspacoExtraFoiSolicitado');
        self::assertSame(0, $this->avisosAoMaster, 'sem aviso ao Master');
    }

    #[TestDox('Clique duplo na liberação automática: a trava relê a liberação do primeiro, recusa o segundo, não grava pedido nem reinicia o prazo')]
    public function testCliqueDuploNaLiberacaoAutomatica(): void
    {
        $primeiraLiberacao = new \DateTimeImmutable('2026-12-02 09:59:00 UTC');
        $espacoRelido = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $espacoRelido->liberarOpcoes(OrigemDaLiberacao::Master, $primeiraLiberacao);
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->expects(self::never())->method('salvar');
        // A situação lida ANTES da trava ainda não vê a liberação (o outro clique gravou no meio).
        $useCase = $this->useCase($pedidos, $this->gb(4), null, $eventos, true, new MockClock('2026-12-02 10:00:00 UTC'), $espacoRelido);

        try {
            $useCase->executar($this->quemDeTeste(primario: true), 50, null);
            self::fail('Devia recusar o segundo clique');
        } catch (\DomainException $e) {
            self::assertSame('As opções de espaço extra já estão liberadas para o seu escritório.', $e->getMessage());
        }
        self::assertSame($primeiraLiberacao->getTimestamp(), $espacoRelido->getOpcoesLiberadasEm()->getTimestamp(), 'o prazo não reinicia');
        self::assertSame([], $this->despachados);
    }

    #[TestDox('Liberação automática com a liberação anterior já vencida: libera de novo e renova o prazo')]
    public function testLiberacaoAutomaticaDepoisDoPrazo(): void
    {
        $espacoRelido = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $espacoRelido->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable('2026-12-01 08:00:00 UTC'));
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->method('pendenteDoEscritorio')->willReturn(null);
        $pedidos->expects(self::once())->method('salvar');

        $useCase = $this->useCase($pedidos, $this->gb(4), null, $eventos, true, new MockClock('2026-12-02 10:00:00 UTC'), $espacoRelido);

        self::assertSame('Opções liberadas', $useCase->executar($this->quemDeTeste(primario: true), 20, null));
        self::assertSame(strtotime('2026-12-02 10:00:00 UTC'), $espacoRelido->getOpcoesLiberadasEm()->getTimestamp());
    }

    #[TestDox('Pedido pendente de antes da chave ligada: é ELE que sai liberado (o novo não é gravado) e o espaço é liberado')]
    public function testPendenteAntigoSaiLiberadoComAChaveLigada(): void
    {
        $antigo = $this->pedido();
        $salvos = [];
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->method('pendenteDoEscritorio')->willReturn($antigo);
        $pedidos->expects(self::once())->method('recarregar')->with($antigo);
        $pedidos->expects(self::once())->method('salvar')->willReturnCallback(static function (PedidoDeEspaco $p) use (&$salvos): void {
            $salvos[] = $p;
        });

        $useCase = $this->useCase($pedidos, $this->gb(4), null, $eventos, true, new MockClock('2026-12-02 10:00:00 UTC'));

        self::assertSame('Opções liberadas', $useCase->executar($this->quemDeTeste(primario: true), 20, null));
        self::assertSame([$antigo], $salvos, 'só o pendente antigo é gravado, não um pedido novo');
        self::assertSame(SituacaoDoPedidoDeEspaco::Liberado, $antigo->getSituacao());
        self::assertNull($antigo->getDecididoPor());
        self::assertSame(50, $antigo->getGbDesejado(), 'o pedido liberado é o antigo, com a estimativa que o escritório já tinha dado');
        self::assertSame(OrigemDaLiberacao::Master, $this->espacoGravado?->getOpcoesLiberadasPor());
    }

    #[TestDox('Liberação desligada: o aviso ao Master é pedido e o espaço não é tocado')]
    public function testLiberacaoDesligadaAvisaOMaster(): void
    {
        $pedidos = $this->createMock(PedidoDeEspacoRepository::class);
        $pedidos->method('pendenteDoEscritorio')->willReturn(null);
        $pedidos->expects(self::once())->method('salvar');

        self::assertSame('Pedido enviado', $this->useCase($pedidos, $this->gb(4), null, $eventos)->executar($this->quemDeTeste(primario: true), 20, null));
        self::assertSame(1, $this->avisosAoMaster);
        self::assertNull($this->espacoGravado);
    }

    private function pedido(): PedidoDeEspaco
    {
        return new PedidoDeEspaco($this->escritorioDeTeste(), null, 50, null, $this->gb(2), $this->gb(10));
    }

    private function useCase(PedidoDeEspacoRepository $pedidos, int $bytes, ?EspacoDoEscritorio $espaco, ?EventosDoEspacoAposConfirmar &$eventos, bool $liberacaoAutomatica = false, ?MockClock $relogio = null, ?EspacoDoEscritorio $espacoNaTrava = null): SolicitarMaisEspacoUseCase
    {
        // A trava do escritório roda o trabalho na hora (a concorrência se prova no banco, não aqui).
        $pedidos->method('emTransacaoTravada')->willReturnCallback(static fn (int $tenantId, \Closure $trabalho): mixed => $trabalho());
        $despachante = $this->createStub(EventDispatcherInterface::class);
        $despachante->method('dispatch')->willReturnCallback(function (object $e): object {
            $this->despachados[] = $e;

            return $e;
        });
        $eventos = new EventosDoEspacoAposConfirmar($despachante);
        $usuarios = $this->createStub(UserRepository::class);
        $usuarios->method('findComPapelGlobal')->willReturnCallback(function (): array {
            ++$this->avisosAoMaster;

            return [];
        });
        $aviso = new AvisoAoMaster($usuarios, $this->createStub(UserTenantRepository::class), $this->createStub(NotificacaoService::class), new NullLogger());
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/contribua');

        $configuracao = new ConfiguracaoDoEspaco();
        $configuracao->definirCompraDeEspaco($liberacaoAutomatica, 24);
        $configuracoes = $this->createStub(ConfiguracaoDoEspacoRepository::class);
        $configuracoes->method('atual')->willReturn($configuracao);
        // `espacoNaTrava` = o que a trava relê do banco (pode ser mais novo que o lido antes dela pela situação).
        $espacos = $this->createStub(EspacoDoEscritorioRepository::class);
        $espacos->method('doTenant')->willReturn($espacoNaTrava);
        $espacos->method('doTenantOuNovo')->willReturnCallback(fn (int $tenantId): EspacoDoEscritorio => $this->espacoGravado = new EspacoDoEscritorio($this->escritorioDeTeste($tenantId), $this->planosDeTeste()->free()));

        return new SolicitarMaisEspacoUseCase($pedidos, $this->situacaoDeTeste($bytes, $espaco), $aviso, $urls, $eventos, $relogio ?? new MockClock(), $configuracoes, $espacos, $this->planosDeTeste());
    }

    private function confirmar(EventosDoEspacoAposConfirmar $eventos): void
    {
        $eventos->aoResponder(new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST, new Response()));
    }
}
