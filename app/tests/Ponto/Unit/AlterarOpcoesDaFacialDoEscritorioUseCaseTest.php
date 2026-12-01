<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Master\Repository\ContasDoSistemaRepository;
use App\Master\Repository\RecursoEstadoRepository;
use App\Master\Service\RecursosDoSistema;
use App\Master\Service\RegraDosMasters;
use App\Ponto\DTO\AlterarOpcoesDaFacialInput;
use App\Ponto\DTO\OpcoesDaFacialOutput;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Exception\FuncaoDoPontoRecusadaException;
use App\Ponto\Exception\OpcoesDaFacialRecusadasException;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\UseCase\AlterarOpcoesDaFacialDoEscritorioUseCase;
use App\Service\PermissionChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * As opções da facial do escritório (M19.1): "Uso da facial", "Guardar foto" e "Guardar fotos por". Recusas sempre
 * ANTES da transação; grava na linha que o repositório garantiu e travou; sem evento na trilha do Ponto (D5: só o
 * audit_log, que o flush grava).
 */
#[CoversClass(AlterarOpcoesDaFacialDoEscritorioUseCase::class)]
#[CoversClass(AlterarOpcoesDaFacialInput::class)]
#[CoversClass(OpcoesDaFacialOutput::class)]
#[Group('ponto')]
final class AlterarOpcoesDaFacialDoEscritorioUseCaseTest extends TestCase
{
    private Tenant $tenant;
    private User $quem;
    private ConfiguracaoDoPontoRepository&MockObject $configuracoes;

    protected function setUp(): void
    {
        $this->tenant = new Tenant();
        $this->quem = new User();
        $this->configuracoes = $this->createMock(ConfiguracaoDoPontoRepository::class);
    }

    #[TestDox('Sem a permissão de administrar o ponto: recusa (403) e não abre transação')]
    public function testSemPermissao(): void
    {
        $this->configuracoes->expects(self::never())->method('emTransacao');

        $this->recusaDaFuncao(FuncaoDoPontoRecusadaException::SEM_PERMISSAO, fn () => $this->casoDeUso(false)->executar($this->pedido(true, null, null)));
    }

    #[TestDox('Facial desligada pelo Master: as opções ficam travadas (422) e nada grava')]
    public function testTravadaPeloMaster(): void
    {
        $this->configuracoes->expects(self::never())->method('emTransacao');

        $this->recusaDaFuncao(FuncaoDoPontoRecusadaException::TRAVADA_PELO_MASTER, fn () => $this->casoDeUso(true, false)->executar($this->pedido(true, null, null)));
    }

    #[TestDox('Meses fora de 6, 12 ou 24: recusa (422) antes da transação')]
    public function testMesesForaDasOpcoes(): void
    {
        $this->configuracoes->expects(self::never())->method('emTransacao');

        foreach ([0, 3, 18, 36] as $meses) {
            try {
                $this->casoDeUso()->executar($this->pedido(null, null, $meses));
                self::fail('aceitou ' . $meses . ' meses');
            } catch (OpcoesDaFacialRecusadasException $e) {
                self::assertSame(OpcoesDaFacialRecusadasException::RECUSA_MESES_DA_FOTO, $e->getMessage());
            }
        }
    }

    #[TestDox('Grava o que veio no pedido, mantém o que não veio, carimba quem e quando e devolve o que ficou valendo')]
    public function testGravaParcial(): void
    {
        $this->emTransacaoRoda();
        $linha = new ConfiguracaoDoPonto($this->tenant);
        $this->configuracoes->expects(self::once())->method('garantidaETravada')->with($this->tenant)->willReturn($linha);
        $this->configuracoes->expects(self::once())->method('salvar')->with(self::identicalTo($linha), true);

        $saida = $this->casoDeUso()->executar($this->pedido(null, true, 24));

        self::assertSame(['obrigatoria' => false, 'foto' => true, 'fotoMeses' => 24], $saida->paraJson());
        self::assertSame(['ponto-facial-obrigatoria' => false, 'ponto-facial-foto' => true, 'ponto-facial-foto-meses' => 24], $linha->getChaves());
        self::assertSame($this->quem, $linha->getAtualizadoPor());
        self::assertSame('2026-12-01 10:00:00', $linha->getAtualizadoEm()->format('Y-m-d H:i:s'));
    }

    #[TestDox('Repetir o que já vale (os padrões, numa linha recém-garantida): nada grava')]
    public function testSemMudancaNaoGrava(): void
    {
        $this->emTransacaoRoda();
        $linha = new ConfiguracaoDoPonto($this->tenant);
        $this->configuracoes->method('garantidaETravada')->willReturn($linha);
        $this->configuracoes->expects(self::never())->method('salvar');

        self::assertSame(['obrigatoria' => false, 'foto' => false, 'fotoMeses' => 12], $this->casoDeUso()->executar($this->pedido(false, false, 12))->paraJson());
        self::assertSame([[], null], [$linha->getChaves(), $linha->getAtualizadoPor()]);
    }

    #[TestDox('O corpo JSON: pelo menos uma das três opções, cada uma no tipo certo; o escritório é o da sessão')]
    public function testCorpoDoPedido(): void
    {
        foreach ([[], ['outra' => true], ['obrigatoria' => 'sim'], ['foto' => 1], ['fotoMeses' => '12'], ['fotoMeses' => 12.0], ['obrigatoria' => null]] as $corpo) {
            self::assertNull(AlterarOpcoesDaFacialInput::doJson($this->quem, $this->tenant, $corpo), json_encode($corpo, \JSON_THROW_ON_ERROR));
        }
        $pedido = AlterarOpcoesDaFacialInput::doJson($this->quem, $this->tenant, ['obrigatoria' => true, 'tenant' => 99]);
        self::assertNotNull($pedido);
        self::assertSame([$this->tenant, true, null, null], [$pedido->tenant, $pedido->obrigatoria, $pedido->guardaFoto, $pedido->mesesDaFoto]);
        self::assertSame(['obrigatoria' => false, 'foto' => false, 'fotoMeses' => 12], OpcoesDaFacialOutput::daConfiguracao(null)->paraJson(), 'sem linha, os padrões');
    }

    private function emTransacaoRoda(): void
    {
        $this->configuracoes->method('emTransacao')->willReturnCallback(static fn (\Closure $trabalho): mixed => $trabalho());
    }

    private function pedido(?bool $obrigatoria, ?bool $foto, ?int $meses): AlterarOpcoesDaFacialInput
    {
        return new AlterarOpcoesDaFacialInput($this->quem, $this->tenant, $obrigatoria, $foto, $meses);
    }

    private function casoDeUso(bool $podeConfigurar = true, bool $globalLigado = true): AlterarOpcoesDaFacialDoEscritorioUseCase
    {
        $estados = $this->createStub(RecursoEstadoRepository::class);
        $gravados = [];
        if (!$globalLigado) {
            $gravados['ponto-facial'] = new RecursoEstado('ponto-facial');
            $gravados['ponto-facial']->desativar(null, null, null, new \DateTimeImmutable('2026-11-01'));
        }
        $estados->method('todosPorChave')->willReturn($gravados);
        $relogio = new MockClock('2026-12-01 10:00:00');
        $recursos = new RecursosDoSistema($estados, $relogio, $this->createStub(Security::class), new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class)), new RequestStack(), new NullLogger());
        $permissoes = $this->createStub(PermissionChecker::class);
        $permissoes->method('canAdminister')->willReturn($podeConfigurar);

        return new AlterarOpcoesDaFacialDoEscritorioUseCase(new FuncoesDoPonto($recursos, $this->configuracoes, $permissoes), $this->configuracoes, $relogio);
    }

    private function recusaDaFuncao(string $motivo, \Closure $acao): void
    {
        try {
            $acao();
            self::fail('esperava a recusa ' . $motivo);
        } catch (FuncaoDoPontoRecusadaException $e) {
            self::assertSame($motivo, $e->motivo);
        }
    }
}
