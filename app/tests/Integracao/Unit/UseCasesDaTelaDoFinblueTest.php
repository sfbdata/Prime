<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Integracao\Entity\EstadoDaIntegracaoFinblue;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\AcaoDaIntegracaoInvalidaException;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\CodigoDeVinculo;
use App\Integracao\Service\HistoricoDaIntegracaoFinblue;
use App\Integracao\Service\PrimarioDoEscritorio;
use App\Integracao\Service\VisaoDaIntegracaoFinblue;
use App\Integracao\UseCase\CancelarCodigoDeVinculoUseCase;
use App\Integracao\UseCase\DesvincularDoFinblueUseCase;
use App\Integracao\UseCase\GerarCodigoDeVinculoUseCase;
use App\Integracao\UseCase\ObterIntegracaoFinblueUseCase;
use App\Integracao\UseCase\PedirSincronizacaoComFinblueUseCase;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;

/** Ações da seção INTEGRAÇÕES: só o primário; código gerado, cancelado, sincronização e desvincular. */
#[CoversClass(GerarCodigoDeVinculoUseCase::class)]
#[CoversClass(CancelarCodigoDeVinculoUseCase::class)]
#[CoversClass(PedirSincronizacaoComFinblueUseCase::class)]
#[CoversClass(DesvincularDoFinblueUseCase::class)]
#[CoversClass(ObterIntegracaoFinblueUseCase::class)]
#[CoversClass(PrimarioDoEscritorio::class)]
#[CoversClass(VisaoDaIntegracaoFinblue::class)]
final class UseCasesDaTelaDoFinblueTest extends TestCase
{
    private IntegracaoFinblueRepository&MockObject $repo;
    private UserTenantRepository&MockObject $vinculos;
    private MockClock $relogio;
    private Tenant $tenant;
    private User $usuario;

    protected function setUp(): void
    {
        $this->repo = $this->createMock(IntegracaoFinblueRepository::class);
        $this->repo->method('linhasDaAuditoria')->willReturn([]);
        $this->vinculos = $this->createMock(UserTenantRepository::class);
        $this->relogio = new MockClock('2026-12-02 10:00:00', 'America/Sao_Paulo');
        $this->tenant = (new Tenant())->setName('Escritório');
        $this->usuario = (new User())->setFullName('Ana')->setIsActive(true);
    }

    #[TestDox('gerar: cria a integração, grava só o resumo e devolve o código XXXX-XXXX com 600 segundos')]
    public function testGerarCodigo(): void
    {
        $this->comoPrimario(true);
        $this->repo->method('doEscritorio')->willReturn(null);
        $this->repo->method('existeCodigo')->willReturn(false);
        $gravada = null;
        $this->repo->expects(self::once())->method('salvar')->willReturnCallback(function (IntegracaoFinblue $i) use (&$gravada): void {
            $gravada = $i;
        });

        $saida = $this->gerar()->executar($this->tenant, $this->usuario);

        self::assertSame('aguardando', $saida->estado);
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', (string) $saida->codigo);
        self::assertSame(600, $saida->restam);
        self::assertInstanceOf(IntegracaoFinblue::class, $gravada);
        self::assertTrue($gravada->codigoConfere(CodigoDeVinculo::resumo((string) CodigoDeVinculo::normalizar((string) $saida->codigo))));
    }

    #[TestDox('gerar: código que já existe em outro escritório é sorteado de novo')]
    public function testGerarCodigoSorteiaDeNovo(): void
    {
        $this->comoPrimario(true);
        $this->repo->method('doEscritorio')->willReturn(null);
        $this->repo->expects(self::exactly(2))->method('existeCodigo')->willReturnOnConsecutiveCalls(true, false);

        $this->gerar()->executar($this->tenant, $this->usuario);
    }

    #[TestDox('quem não é primário recebe SemPermissao em todas as ações, e nada é gravado')]
    public function testSoPrimario(): void
    {
        $this->comoPrimario(false);
        $this->repo->expects(self::never())->method('salvar');
        $acoes = [
            fn () => $this->gerar()->executar($this->tenant, $this->usuario),
            fn () => (new CancelarCodigoDeVinculoUseCase($this->primario(), $this->repo, $this->visao(), $this->relogio))->executar($this->tenant, $this->usuario),
            fn () => (new PedirSincronizacaoComFinblueUseCase($this->primario(), $this->repo, $this->visao(), $this->relogio))->executar($this->tenant, $this->usuario),
            fn () => (new DesvincularDoFinblueUseCase($this->primario(), $this->repo, $this->visao(), $this->relogio))->executar($this->tenant, $this->usuario),
            fn () => (new ObterIntegracaoFinblueUseCase($this->primario(), $this->repo, $this->visao()))->executar($this->tenant, $this->usuario),
        ];
        foreach ($acoes as $acao) {
            try {
                $acao();
                self::fail('passou sem ser primário');
            } catch (SemPermissaoNaIntegracaoException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('sem vínculo ativo no escritório também não passa')]
    public function testSemVinculo(): void
    {
        $this->vinculos->method('findAtivoPorUserETenant')->willReturn(null);

        $this->expectException(SemPermissaoNaIntegracaoException::class);
        $this->gerar()->executar($this->tenant, $this->usuario);
    }

    #[TestDox('obter sem integração gravada: desligada, sem código, "Ainda não consultou"')]
    public function testObterSemIntegracao(): void
    {
        $this->comoPrimario(true);
        $this->repo->method('doEscritorio')->willReturn(null);

        $saida = (new ObterIntegracaoFinblueUseCase($this->primario(), $this->repo, $this->visao()))->executar($this->tenant, $this->usuario);

        self::assertSame('desligado', $saida->estado);
        self::assertNull($saida->codigo);
        self::assertSame('menu.usuario.configuracoes.finblue.ainda_nao_consultou', $saida->ultimaConsulta);
    }

    #[TestDox('cancelar, sincronizar e desvincular fora do estado viram AcaoDaIntegracaoInvalida (409 na tela)')]
    public function testForaDoEstado(): void
    {
        $this->comoPrimario(true);
        $this->repo->method('doEscritorio')->willReturn(new IntegracaoFinblue($this->tenant));
        $acoes = [
            fn () => (new CancelarCodigoDeVinculoUseCase($this->primario(), $this->repo, $this->visao(), $this->relogio))->executar($this->tenant, $this->usuario),
            fn () => (new PedirSincronizacaoComFinblueUseCase($this->primario(), $this->repo, $this->visao(), $this->relogio))->executar($this->tenant, $this->usuario),
            fn () => (new DesvincularDoFinblueUseCase($this->primario(), $this->repo, $this->visao(), $this->relogio))->executar($this->tenant, $this->usuario),
        ];
        foreach ($acoes as $acao) {
            try {
                $acao();
                self::fail('aceitou fora do estado');
            } catch (AcaoDaIntegracaoInvalidaException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('desvincular pela tela: estado desligado e token morto')]
    public function testDesvincular(): void
    {
        $this->comoPrimario(true);
        $integracao = new IntegracaoFinblue($this->tenant);
        $integracao->gerarCodigo('r', $this->usuario, $this->relogio->now());
        $integracao->vincular('t', '1', 'Org', $this->relogio->now());
        $this->repo->method('doEscritorio')->willReturn($integracao);
        $this->repo->expects(self::once())->method('salvar');

        $saida = (new DesvincularDoFinblueUseCase($this->primario(), $this->repo, $this->visao(), $this->relogio))->executar($this->tenant, $this->usuario);

        self::assertSame(EstadoDaIntegracaoFinblue::Desligado->value, $saida->estado);
        self::assertFalse($integracao->tokenConfere('t'));
    }

    private function comoPrimario(bool $primario): void
    {
        $perfil = (new TenantRole())->setIsSystem($primario);
        $vinculo = new UserTenant($this->usuario, $this->tenant);
        $vinculo->setTenantRole($perfil);
        $this->vinculos->method('findAtivoPorUserETenant')->willReturn($vinculo);
    }

    private function primario(): PrimarioDoEscritorio
    {
        return new PrimarioDoEscritorio($this->vinculos, new RegraDosPrimarios($this->vinculos));
    }

    private function visao(): VisaoDaIntegracaoFinblue
    {
        $tradutor = new IdentityTranslator();

        return new VisaoDaIntegracaoFinblue($this->repo, new HistoricoDaIntegracaoFinblue($tradutor), $tradutor, $this->relogio);
    }

    private function gerar(): GerarCodigoDeVinculoUseCase
    {
        return new GerarCodigoDeVinculoUseCase($this->primario(), $this->repo, $this->visao(), $this->relogio);
    }
}
