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
 * §5): grava a escolha na versão da jornada de hoje; sem a liberação do Master ou sem versão de hoje, recusa.
 */
#[CoversClass(AlterarAssinaturaComSelfieUseCase::class)]
#[Group('ponto')]
final class AlterarAssinaturaComSelfieUseCaseTest extends TestCase
{
    private JornadaColaboradorRepository&MockObject $jornadas;

    protected function setUp(): void
    {
        $this->jornadas = $this->createMock(JornadaColaboradorRepository::class);
    }

    #[TestDox('Grava a escolha explícita (ligada e desligada) na versão que vale hoje')]
    public function testGravaNaVersaoDeHoje(): void
    {
        $hoje = (new JornadaColaborador())->setAssinaturaComSelfie(null);
        $this->jornadas->method('findByUserETenant')->willReturn($hoje);
        $this->jornadas->expects(self::exactly(2))->method('gravar');
        $this->jornadas->expects(self::never())->method('salvar');

        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), true));
        self::assertTrue($hoje->getAssinaturaComSelfie());

        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), false));
        self::assertFalse($hoje->getAssinaturaComSelfie());
    }

    #[TestDox('Sem versão da jornada valendo hoje: recusa e não cria versão')]
    public function testSemJornadaRecusa(): void
    {
        $this->jornadas->method('findByUserETenant')->willReturn(null);
        $this->jornadas->expects(self::never())->method('gravar');
        $this->jornadas->expects(self::never())->method('salvar');

        $this->expectExceptionObject(new AssinaturaComSelfieRecusadaException(AssinaturaComSelfieRecusadaException::RECUSA_SEM_JORNADA));
        $this->sut(liberada: true)->executar(new AlterarAssinaturaComSelfieInput(new User(), new Tenant(), true));
    }

    #[TestDox('Sem a liberação do Master: recusa sem tocar na jornada')]
    public function testSemLiberacaoRecusa(): void
    {
        $hoje = new JornadaColaborador();
        $this->jornadas->method('findByUserETenant')->willReturn($hoje);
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
        $recursos = new RecursosDoSistema($estados, new MockClock('2026-11-09 10:00:00'), $this->createStub(Security::class), new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class)), new RequestStack(), new NullLogger());
        $funcoes = new FuncoesDoPonto($recursos, $this->createStub(ConfiguracaoDoPontoRepository::class), $this->createStub(PermissionChecker::class));

        return new AlterarAssinaturaComSelfieUseCase($this->jornadas, new AssinaturaComSelfie($funcoes, $this->jornadas));
    }
}
