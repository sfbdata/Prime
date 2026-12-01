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
use App\Ponto\DTO\AlterarAssinaturaComSelfieInput;
use App\Ponto\Entity\JornadaColaborador;
use App\Ponto\Exception\AssinaturaComSelfieRecusadaException;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Repository\JornadaColaboradorRepository;
use App\Ponto\Service\AssinaturaComSelfie;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\Service\HistoricoDeJornadas;
use App\Ponto\UseCase\AlterarAssinaturaComSelfieUseCase;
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
 * A chave "Assinatura da folha com selfie e localização" da aba Jornada (spec ponto-folha-code128-e-selfie, M16.1,
 * §3 e §5): grava a escolha na versão da jornada de hoje e nas futuras, sem mexer nas passadas; sem a liberação do
 * Master ou sem versão de hoje nem futura, recusa.
 */
#[CoversClass(AlterarAssinaturaComSelfieUseCase::class)]
#[Group('ponto')]
final class AlterarAssinaturaComSelfieUseCaseTest extends TestCase
{
    private const AGORA = '2026-11-09 10:00:00';

    private JornadaColaboradorRepository&MockObject $jornadas;

    protected function setUp(): void
    {
        $this->jornadas = $this->createMock(JornadaColaboradorRepository::class);
    }

    #[TestDox('Grava a escolha explícita (ligada e desligada) na versão que vale hoje e na futura; a passada não muda')]
    public function testGravaNaVersaoDeHojeENaFutura(): void
    {
        $passada = self::versao('2026-01-01');
        $hoje = self::versao('2026-06-01');
        $futura = self::versao('2026-12-01');
        $this->comVersoes($passada, $hoje, $futura);
        $this->jornadas->expects(self::exactly(2))->method('gravar');
        $this->jornadas->expects(self::never())->method('salvar');

        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), true));
        self::assertTrue($hoje->getAssinaturaComSelfie());
        self::assertTrue($futura->getAssinaturaComSelfie());
        self::assertNull($passada->getAssinaturaComSelfie());

        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), false));
        self::assertFalse($hoje->getAssinaturaComSelfie());
        self::assertFalse($futura->getAssinaturaComSelfie());
        self::assertNull($passada->getAssinaturaComSelfie());
    }

    #[TestDox('A versão que começa hoje é a de hoje: grava nela e a anterior não muda')]
    public function testVersaoQueComecaHoje(): void
    {
        $passada = self::versao('2026-01-01');
        $hoje = self::versao('2026-11-09');
        $this->comVersoes($passada, $hoje);
        $this->jornadas->expects(self::once())->method('gravar');

        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), true));
        self::assertTrue($hoje->getAssinaturaComSelfie());
        self::assertNull($passada->getAssinaturaComSelfie());
    }

    #[TestDox('Só com versão futura (agendada): grava nela')]
    public function testSoVersaoFutura(): void
    {
        $futura = self::versao('2026-12-01');
        $this->comVersoes($futura);
        $this->jornadas->expects(self::once())->method('gravar');
        $this->jornadas->expects(self::never())->method('salvar');

        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), true));
        self::assertTrue($futura->getAssinaturaComSelfie());
    }

    #[TestDox('Primeira versão no futuro marcada para cobrir os dias anteriores, e outra depois: grava nas duas')]
    public function testFuturaQueCobreOsDiasAnteriores(): void
    {
        $primeira = self::versao('2026-12-01')->setCobreDiasAnteriores(true);
        $seguinte = self::versao('2027-01-01');
        $this->comVersoes($primeira, $seguinte);
        $this->jornadas->expects(self::once())->method('gravar');
        $this->jornadas->expects(self::never())->method('salvar');

        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), false));
        self::assertFalse($primeira->getAssinaturaComSelfie());
        self::assertFalse($seguinte->getAssinaturaComSelfie());
    }

    #[TestDox('Sem nenhuma versão da jornada: recusa e não cria versão')]
    public function testSemJornadaRecusa(): void
    {
        $this->jornadas->method('historicoDe')->willReturn(null);
        $this->jornadas->expects(self::never())->method('gravar');
        $this->jornadas->expects(self::never())->method('salvar');

        $this->expectExceptionObject(new AssinaturaComSelfieRecusadaException(AssinaturaComSelfieRecusadaException::RECUSA_SEM_JORNADA));
        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), true));
    }

    #[TestDox('Sem a liberação do Master: recusa sem tocar na jornada')]
    public function testSemLiberacaoRecusa(): void
    {
        $hoje = self::versao('2026-06-01');
        $this->comVersoes($hoje);
        $this->jornadas->expects(self::never())->method('gravar');

        try {
            $this->sut(liberada: false)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), true));
            self::fail('deveria recusar');
        } catch (AssinaturaComSelfieRecusadaException $recusa) {
            self::assertSame('ponto_servidor.recusa.assinatura_com_selfie.nao_liberada', $recusa->chave());
        }
        self::assertNull($hoje->getAssinaturaComSelfie());
    }

    private function sut(bool $liberada): AlterarAssinaturaComSelfieUseCase
    {
        $estados = $this->createStub(RecursoEstadoRepository::class);
        $gravados = [];
        if (!$liberada) {
            $gravados[FuncoesDoPonto::ASSINATURA_COM_SELFIE] = new RecursoEstado(FuncoesDoPonto::ASSINATURA_COM_SELFIE);
            $gravados[FuncoesDoPonto::ASSINATURA_COM_SELFIE]->desativar(null, null, null, new \DateTimeImmutable('2026-11-01'));
        }
        $estados->method('todosPorChave')->willReturn($gravados);
        $recursos = new RecursosDoSistema($estados, new MockClock(self::AGORA), $this->createStub(Security::class), new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class)), new RequestStack(), new NullLogger());
        $funcoes = new FuncoesDoPonto($recursos, $this->createStub(ConfiguracaoDoPontoRepository::class), $this->createStub(PermissionChecker::class));

        return new AlterarAssinaturaComSelfieUseCase($this->jornadas, new AssinaturaComSelfie($funcoes, $this->jornadas), new MockClock(self::AGORA));
    }

    private function comVersoes(JornadaColaborador ...$versoes): void
    {
        $this->jornadas->method('historicoDe')->willReturn(HistoricoDeJornadas::das($versoes));
    }

    /** Versão sem escolha própria (segue o escritório), valendo a partir da data. */
    private static function versao(string $valeAPartirDe): JornadaColaborador
    {
        return (new JornadaColaborador())->setValeAPartirDe(new \DateTimeImmutable($valeAPartirDe))->setAssinaturaComSelfie(null);
    }
}
