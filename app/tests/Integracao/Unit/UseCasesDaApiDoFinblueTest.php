<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\CursorDasPastas;
use App\Integracao\DTO\PedidoDePastasInput;
use App\Integracao\DTO\PedidoDeVinculoInput;
use App\Integracao\Entity\EstadoDaIntegracaoFinblue;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\CodigoDeVinculoInvalidoException;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Repository\PastasParaOFinblueRepository;
use App\Integracao\Service\CodigoDeVinculo;
use App\Integracao\Service\ContaDoEscritorioNoAr;
use App\Integracao\Service\TokenDoFinblue;
use App\Integracao\UseCase\DesvincularPeloFinblueUseCase;
use App\Integracao\UseCase\LerPastasParaOFinblueUseCase;
use App\Integracao\UseCase\VincularPeloFinblueUseCase;
use App\Pasta\Entity\Pasta;
use App\Repository\UserTenantRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Tenant\Repository\PedidoDeExclusaoDeContaRepository;
use App\Tenant\Service\BloqueioPorPedidoDeExclusao;
use App\Tenant\Service\RegraDosPrimarios;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** Os três pedidos do FinBlue: vincular (troca do código pelo token), ler pastas (página e cursor) e desvincular. */
#[CoversClass(VincularPeloFinblueUseCase::class)]
#[CoversClass(LerPastasParaOFinblueUseCase::class)]
#[CoversClass(DesvincularPeloFinblueUseCase::class)]
#[CoversClass(ContaDoEscritorioNoAr::class)]
final class UseCasesDaApiDoFinblueTest extends TestCase
{
    private IntegracaoFinblueRepository&MockObject $repo;
    private MockClock $relogio;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->repo = $this->createMock(IntegracaoFinblueRepository::class);
        $this->repo->method('emTransacao')->willReturnCallback(static fn (callable $acao): mixed => $acao());
        $this->relogio = new MockClock('2026-12-02 10:00:00', 'America/Sao_Paulo');
        $this->tenant = (new Tenant())->setName('Escritório X');
        $this->comId($this->tenant, 7);
    }

    #[TestDox('vincular: código certo e valendo devolve token de 64 hex; o banco recebe só o resumo, gravado no escritório da integração')]
    public function testVincular(): void
    {
        $integracao = $this->aguardando('ABCD2345');
        $this->repo->method('porCodigoParaTrocar')->with(CodigoDeVinculo::resumo('ABCD2345'))->willReturn($integracao);
        $escopo = new EscopoDeAuditoriaDePlataforma();
        $contaNaHora = null;
        // D6: vínculo novo pode ser outra conta do FinBlue, então as respostas dadas aos documentos somem junto.
        $documentos = $this->createMock(DocumentosParaOFinblueRepository::class);
        $documentos->expects(self::once())->method('esquecerRespostas')->with($this->tenant);
        $this->repo->expects(self::once())->method('salvar')->willReturnCallback(function () use ($escopo, &$contaNaHora): void {
            $contaNaHora = $escopo->contaAlvo();
        });

        $saida = (new VincularPeloFinblueUseCase($this->repo, $escopo, $this->relogio, $this->contaNoAr(), $documentos))->executar(PedidoDeVinculoInput::deCorpo('{"codigo":"abcd-2345","organizacao":{"id":"77","nome":"Org"}}'));

        self::assertSame(['token' => $saida->paraResposta()['token'], 'escritorio' => ['nome' => 'Escritório X']], $saida->paraResposta());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $saida->paraResposta()['token']);
        self::assertTrue($integracao->tokenConfere(TokenDoFinblue::resumo($saida->paraResposta()['token'])));
        self::assertSame(7, $contaNaHora);
    }

    #[TestDox('vincular: código fora do formato, desconhecido ou vencido dá CodigoDeVinculoInvalido e nada é gravado')]
    public function testVincularRecusado(): void
    {
        $vencido = $this->aguardando('ABCD2345');
        $this->repo->method('porCodigoParaTrocar')->willReturnOnConsecutiveCalls(null, $vencido);
        $this->repo->expects(self::never())->method('salvar');
        $documentos = $this->createMock(DocumentosParaOFinblueRepository::class);
        $documentos->expects(self::never())->method('esquecerRespostas');
        $useCase = new VincularPeloFinblueUseCase($this->repo, new EscopoDeAuditoriaDePlataforma(), $this->relogio, $this->contaNoAr(), $documentos);

        foreach (['0OI1', 'ZZZZ9999', 'ABCD2345'] as $i => $codigo) {
            if ($i === 2) {
                $this->relogio->sleep(600);
            }
            try {
                $useCase->executar(PedidoDeVinculoInput::deCorpo('{"codigo":"' . $codigo . '","organizacao":{"id":"1"}}'));
                self::fail('aceitou ' . $codigo);
            } catch (CodigoDeVinculoInvalidoException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('pastas: pede uma a mais para saber se há próxima; o cursor aponta a última da página e a consulta é registrada')]
    public function testPaginaComProximo(): void
    {
        $integracao = $this->vinculada();
        $pastas = $this->createMock(PastasParaOFinblueRepository::class);
        $pastas->expects(self::once())->method('pagina')->with($this->tenant, null, null, 3)->willReturn([$this->pasta(1), $this->pasta(2), $this->pasta(3)]);
        $this->repo->expects(self::once())->method('salvar');

        $r = (new LerPastasParaOFinblueUseCase($pastas, $this->repo, $this->relogio, $this->contaNoAr()))->executar($integracao, new PedidoDePastasInput(null, null, 2));

        self::assertSame([1, 2], array_column($r['pastas'], 'id'));
        self::assertSame(2, CursorDasPastas::decodificar((string) $r['proximo'])->id);
        self::assertSame('2026-12-02T10:00:00-03:00', $r['consultado_em']);
        self::assertSame(['nome' => 'Escritório X'], $r['escritorio']);
        self::assertSame(2, $integracao->getUltimaConsultaPastas());
    }

    #[TestDox('pastas: última página tem proximo nulo e, com cursor, a contagem soma à da página anterior')]
    public function testUltimaPagina(): void
    {
        $integracao = $this->vinculada();
        $integracao->registrarConsulta(2, false, $this->relogio->now());
        $pastas = $this->createStub(PastasParaOFinblueRepository::class);
        $pastas->method('pagina')->willReturn([$this->pasta(3)]);
        $cursor = new CursorDasPastas(new \DateTimeImmutable('2026-12-01 10:00:00'), 2);

        $r = (new LerPastasParaOFinblueUseCase($pastas, $this->repo, $this->relogio, $this->contaNoAr()))->executar($integracao, new PedidoDePastasInput(null, $cursor, 2));

        self::assertNull($r['proximo']);
        self::assertSame(3, $integracao->getUltimaConsultaPastas());
    }

    #[TestDox('conta do escritório suspensa (inativa) ou suspensa a pedido: vincular e pastas dão EscritorioForaDoAr, sem gravar, sem ler pasta e sem gastar o código')]
    public function testContaForaDoAr(): void
    {
        $pastas = $this->createMock(PastasParaOFinblueRepository::class);
        $pastas->expects(self::never())->method('pagina');
        $this->repo->expects(self::never())->method('salvar');
        $aguardando = $this->aguardando('ABCD2345');
        $this->repo->method('porCodigoParaTrocar')->willReturn($aguardando);
        $documentos = $this->createMock(DocumentosParaOFinblueRepository::class);
        $documentos->expects(self::never())->method('esquecerRespostas');

        foreach (['suspensa' => false, 'a pedido' => true] as $caso => $aPedido) {
            $this->tenant->setIsActive($aPedido);
            $vincular = new VincularPeloFinblueUseCase($this->repo, new EscopoDeAuditoriaDePlataforma(), $this->relogio, $this->contaNoAr($aPedido), $documentos);
            $ler = new LerPastasParaOFinblueUseCase($pastas, $this->repo, $this->relogio, $this->contaNoAr($aPedido));
            try {
                $vincular->executar(PedidoDeVinculoInput::deCorpo('{"codigo":"ABCD2345","organizacao":{"id":"1"}}'));
                self::fail('vinculou com a conta ' . $caso);
            } catch (EscritorioForaDoArException) {
                self::assertTrue($aguardando->codigoConfere(CodigoDeVinculo::resumo('ABCD2345')), 'o código não é gasto');
            }
            try {
                $ler->executar($this->vinculada(), new PedidoDePastasInput(null, null, 2));
                self::fail('leu pastas com a conta ' . $caso);
            } catch (EscritorioForaDoArException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('desvincular pelo FinBlue: estado desligado, token morto, gravado no escritório da integração')]
    public function testDesvincularPeloFinblue(): void
    {
        $integracao = $this->vinculada();
        $escopo = new EscopoDeAuditoriaDePlataforma();
        $contaNaHora = null;
        $this->repo->expects(self::once())->method('salvar')->willReturnCallback(function () use ($escopo, &$contaNaHora): void {
            $contaNaHora = $escopo->contaAlvo();
        });

        (new DesvincularPeloFinblueUseCase($this->repo, $escopo, $this->relogio))->executar($integracao);

        self::assertSame(EstadoDaIntegracaoFinblue::Desligado, $integracao->estadoEm($this->relogio->now()));
        self::assertFalse($integracao->tokenConfere('t'));
        self::assertSame(7, $contaNaHora);
    }

    /** A conferência de verdade, com o pedido de exclusão pendente (conta "suspensa a pedido") ou não. */
    private function contaNoAr(bool $suspensaAPedido = false): ContaDoEscritorioNoAr
    {
        $pedidos = $this->createStub(PedidoDeExclusaoDeContaRepository::class);
        $pedidos->method('existePendente')->willReturn($suspensaAPedido);

        return new ContaDoEscritorioNoAr(new BloqueioPorPedidoDeExclusao($pedidos, new RegraDosPrimarios($this->createStub(UserTenantRepository::class))));
    }

    private function aguardando(string $codigo): IntegracaoFinblue
    {
        $integracao = new IntegracaoFinblue($this->tenant);
        $integracao->gerarCodigo(CodigoDeVinculo::resumo($codigo), new User(), $this->relogio->now());

        return $integracao;
    }

    private function vinculada(): IntegracaoFinblue
    {
        $integracao = $this->aguardando('ABCD2345');
        $integracao->vincular('t', '1', 'Org', $this->relogio->now());

        return $integracao;
    }

    private function pasta(int $id): Pasta
    {
        $pasta = (new Pasta())->setNup('P-' . $id);
        $pasta->setTenant($this->tenant);
        $this->comId($pasta, $id);

        return $pasta;
    }

    private function comId(object $objeto, int $id): void
    {
        $prop = new \ReflectionProperty($objeto, 'id');
        $prop->setValue($objeto, $id);
    }
}
