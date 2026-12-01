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
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Service\FuncoesDoPonto;
use App\Service\PermissionChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * As duas camadas das funções do Ponto (spec docs/specs/ponto-desenho-0811.md, E7, P95 e P96): vale o Global (Master)
 * E o Escritório; o Global desligado trava; chave sem registro em nenhuma camada nasce ligada.
 */
#[CoversClass(FuncoesDoPonto::class)]
#[Group('ponto')]
final class FuncoesDoPontoTest extends TestCase
{
    #[TestDox('Chave nova, sem registro em nenhuma camada, nasce ligada (P96)')]
    public function testChaveNovaNasceLigada(): void
    {
        $funcoes = $this->funcoes([], null);

        self::assertTrue($funcoes->liberadaPeloMaster(FuncoesDoPonto::GEO));
        self::assertTrue($funcoes->ligadaNoEscritorio(FuncoesDoPonto::GEO, new Tenant()));
        self::assertTrue($funcoes->vale(FuncoesDoPonto::GEO, new Tenant()));
    }

    #[TestDox('Global desligado: a função não vale, mesmo ligada no escritório')]
    public function testGlobalDesligadoVence(): void
    {
        $tenant = new Tenant();
        $configuracao = new ConfiguracaoDoPonto($tenant);
        $configuracao->definir(FuncoesDoPonto::GEO, true, new User(), new \DateTimeImmutable());

        $funcoes = $this->funcoes([FuncoesDoPonto::GEO => $this->desligada(FuncoesDoPonto::GEO)], $configuracao);

        self::assertFalse($funcoes->liberadaPeloMaster(FuncoesDoPonto::GEO));
        self::assertTrue($funcoes->ligadaNoEscritorio(FuncoesDoPonto::GEO, $tenant), 'o valor do escritório fica guardado');
        self::assertFalse($funcoes->vale(FuncoesDoPonto::GEO, $tenant));
    }

    #[TestDox('Global ligado e escritório desligado: a função não vale naquele escritório')]
    public function testEscritorioDesligado(): void
    {
        $tenant = new Tenant();
        $configuracao = new ConfiguracaoDoPonto($tenant);
        $configuracao->definir(FuncoesDoPonto::GEO, false, new User(), new \DateTimeImmutable());

        $funcoes = $this->funcoes([], $configuracao);

        self::assertTrue($funcoes->liberadaPeloMaster(FuncoesDoPonto::GEO));
        self::assertFalse($funcoes->vale(FuncoesDoPonto::GEO, $tenant));
    }

    #[TestDox('E8: a tela cheia, os sons e o lembrete nascem ligados (P96) e seguem as duas camadas')]
    public function testFuncoesDaE8NascemLigadas(): void
    {
        $tenant = new Tenant();
        $configuracao = new ConfiguracaoDoPonto($tenant);
        $configuracao->definir(FuncoesDoPonto::SONS, false, new User(), new \DateTimeImmutable());
        $funcoes = $this->funcoes([FuncoesDoPonto::LEMBRETE => $this->desligada(FuncoesDoPonto::LEMBRETE)], $configuracao);

        self::assertTrue($funcoes->vale(FuncoesDoPonto::ANIMACAO, $tenant), 'sem registro: ligada');
        self::assertFalse($funcoes->vale(FuncoesDoPonto::SONS, $tenant), 'desligada no escritório');
        self::assertFalse($funcoes->vale(FuncoesDoPonto::LEMBRETE, $tenant), 'desligada pelo Master');
        self::assertTrue($funcoes->ligadaNoEscritorio(FuncoesDoPonto::LEMBRETE, $tenant), 'o valor do escritório fica guardado');
    }

    #[TestDox('Linha do escritório sem a chave no mapa: ligada')]
    public function testLinhaSemAChave(): void
    {
        $tenant = new Tenant();
        $configuracao = new ConfiguracaoDoPonto($tenant);
        $configuracao->definir('outra', false, new User(), new \DateTimeImmutable());

        self::assertTrue($this->funcoes([], $configuracao)->vale(FuncoesDoPonto::GEO, $tenant));
    }

    #[TestDox('M16.1: a assinatura com selfie nasce DESLIGADA no escritório (sem linha ou linha sem a chave), liberada no Global, e liga quando o escritório escolhe')]
    public function testAssinaturaComSelfieNasceDesligadaNoEscritorio(): void
    {
        $tenant = new Tenant();
        $semAChave = new ConfiguracaoDoPonto($tenant);
        $semAChave->definir(FuncoesDoPonto::GEO, false, new User(), new \DateTimeImmutable());
        $ligada = new ConfiguracaoDoPonto($tenant);
        $ligada->definir(FuncoesDoPonto::ASSINATURA_COM_SELFIE, true, new User(), new \DateTimeImmutable());

        self::assertTrue($this->funcoes([], null)->liberadaPeloMaster(FuncoesDoPonto::ASSINATURA_COM_SELFIE), 'o Global nasce ligado, como os outros');
        self::assertFalse($this->funcoes([], null)->ligadaNoEscritorio(FuncoesDoPonto::ASSINATURA_COM_SELFIE, $tenant), 'sem linha');
        self::assertFalse($this->funcoes([], $semAChave)->ligadaNoEscritorio(FuncoesDoPonto::ASSINATURA_COM_SELFIE, $tenant), 'linha sem a chave');
        self::assertFalse($semAChave->estaLigada(FuncoesDoPonto::ASSINATURA_COM_SELFIE));
        self::assertTrue($semAChave->estaLigada(FuncoesDoPonto::ANIMACAO), 'as outras chaves continuam nascendo ligadas');
        self::assertTrue($this->funcoes([], $ligada)->vale(FuncoesDoPonto::ASSINATURA_COM_SELFIE, $tenant));
        self::assertSame(
            ['titulo' => 'Assinatura da folha com selfie e localização', 'icone' => 'bi-camera', 'ajuda' => 'Para assinar a folha, o colaborador tira uma selfie e registra a localização. Vale como padrão do escritório; em Colaboradores dá para ligar ou desligar por pessoa.'],
            FuncoesDoPonto::COM_CAMADA_ESCRITORIO[FuncoesDoPonto::ASSINATURA_COM_SELFIE],
            'título, ícone e ajuda do FEATS (L438)',
        );
    }

    #[TestDox('A camada Escritório: a tela cheia e os sons (E8), o comprovante (E15), a geolocalização (E7), o lembrete (E8), os alertas de intervalo (E11) e o aceite da folha (E16), na ordem do desenho; quem configura é admin.ponto.manage no escritório')]
    public function testCamadaEPermissao(): void
    {
        self::assertTrue($this->funcoes([], null)->temCamadaEscritorio('ponto-geo'));
        self::assertTrue($this->funcoes([], null)->temCamadaEscritorio('ponto-comprovante'));
        self::assertTrue($this->funcoes([], null)->temCamadaEscritorio('ponto-aceite'));
        self::assertFalse($this->funcoes([], null)->temCamadaEscritorio('ponto'));
        self::assertTrue($this->funcoes([], null)->temCamadaEscritorio('ponto-facial'), 'a facial (M19.1) depois da geolocalização');
        self::assertFalse($this->funcoes([], null)->temCamadaEscritorio('ponto-biometria'));
        self::assertTrue($this->funcoes([], null)->temCamadaEscritorio('ponto-alertas'));
        self::assertSame(['ponto-animacao', 'ponto-sons', 'ponto-comprovante', 'ponto-geo', 'ponto-facial', 'ponto-lembrete', 'ponto-alertas', 'ponto-aceite', 'ponto-assinatura-selfie'], array_keys(FuncoesDoPonto::COM_CAMADA_ESCRITORIO), 'a ordem do FEATS do desenho (L414 a L423, a selfie da M16.1 por último)');
        self::assertSame(
            [FuncoesDoPonto::ANIMACAO, FuncoesDoPonto::SONS, FuncoesDoPonto::LEMBRETE],
            ['ponto-animacao', 'ponto-sons', 'ponto-lembrete'],
        );
        self::assertSame(
            ['titulo' => 'Aceite mensal da folha', 'icone' => 'bi-pen', 'ajuda' => 'O colaborador confirma ou registra ressalva na folha fechada.'],
            FuncoesDoPonto::COM_CAMADA_ESCRITORIO['ponto-aceite'],
            'título, ícone e ajuda do FEATS (L422)',
        );

        $quem = new User();
        $tenant = new Tenant();
        $permissoes = $this->createMock(PermissionChecker::class);
        $permissoes->expects(self::once())->method('canAdminister')->with($quem, $tenant, 'admin.ponto.manage')->willReturn(true);

        self::assertTrue($this->funcoes([], null, $permissoes)->podeConfigurar($quem, $tenant));
    }

    /** @param array<string, RecursoEstado> $gravados */
    private function funcoes(array $gravados, ?ConfiguracaoDoPonto $configuracao, ?PermissionChecker $permissoes = null): FuncoesDoPonto
    {
        $estados = $this->createStub(RecursoEstadoRepository::class);
        $estados->method('todosPorChave')->willReturn($gravados);
        $recursos = new RecursosDoSistema(
            $estados,
            new MockClock('2026-11-09 10:00:00'),
            $this->createStub(Security::class),
            new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class)),
            new RequestStack(),
            new NullLogger(),
        );
        $configuracoes = $this->createStub(ConfiguracaoDoPontoRepository::class);
        $configuracoes->method('doTenant')->willReturn($configuracao);

        return new FuncoesDoPonto($recursos, $configuracoes, $permissoes ?? $this->createStub(PermissionChecker::class));
    }

    private function desligada(string $chave): RecursoEstado
    {
        $estado = new RecursoEstado($chave);
        $estado->desativar(null, null, null, new \DateTimeImmutable('2026-11-01'));

        return $estado;
    }
}
