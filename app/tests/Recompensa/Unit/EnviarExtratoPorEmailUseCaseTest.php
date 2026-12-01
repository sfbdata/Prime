<?php

declare(strict_types=1);

namespace App\Tests\Recompensa\Unit;

use App\Recompensa\Exception\IndicadorNaoEncontrado;
use App\Recompensa\Exception\RecompensaRecusada;
use App\Recompensa\Repository\LancamentoDeRecompensaRepository;
use App\Recompensa\Service\AuditoriaDeAvisosDeRecompensa;
use App\Recompensa\Service\EmailsDeRecompensa;
use App\Recompensa\UseCase\ConsultarExtratoDeRecompensasUseCase;
use App\Recompensa\UseCase\EnviarExtratoPorEmailUseCase;
use App\Tests\Indicacao\Support\Pessoas;
use App\Tests\Recompensa\Support\PainelDeRecompensasDeTeste as P;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(EnviarExtratoPorEmailUseCase::class)]
final class EnviarExtratoPorEmailUseCaseTest extends TestCase
{
    /** @param list<array{user_id: int, nome: string, email: string, escritorio: ?string, envios: int}> $indicadores */
    private function caso(array $indicadores, EmailsDeRecompensa $emails, ?AuditoriaDeAvisosDeRecompensa $auditoria = null): EnviarExtratoPorEmailUseCase
    {
        $painel = P::criar(fn (string $classe): object => $this->createStub($classe), new MockClock('2026-12-15 12:00:00'), $indicadores, [P::conta(1, '2026-10-01 10:00:00')]);
        $repo = $this->createStub(LancamentoDeRecompensaRepository::class);
        $repo->method('doExtrato')->willReturn([]);

        return new EnviarExtratoPorEmailUseCase($painel, new ConsultarExtratoDeRecompensasUseCase($repo), $emails, $auditoria ?? $this->createStub(AuditoriaDeAvisosDeRecompensa::class));
    }

    #[TestDox('manda o extrato ao e-mail do indicador com o saldo dele, audita e devolve o endereço')]
    public function testEnvia(): void
    {
        $emails = $this->createMock(EmailsDeRecompensa::class);
        $emails->expects(self::once())->method('extrato')->with('Ana', 'ana@exemplo.com', self::isInt(), [])->willReturn(true);
        $master = Pessoas::master();
        $auditoria = $this->createMock(AuditoriaDeAvisosDeRecompensa::class);
        $auditoria->expects(self::once())->method('registrar')->with(AuditoriaDeAvisosDeRecompensa::EXTRATO_POR_EMAIL, '1', ['enfileirado' => true], $master);

        self::assertSame('ana@exemplo.com', $this->caso([P::indicador(1, 'Ana', 'ana@exemplo.com')], $emails, $auditoria)->executar(1, $master));
    }

    #[TestDox('indicador sem e-mail: recusa com a frase do desenho, não manda nem audita')]
    public function testSemEmail(): void
    {
        $emails = $this->createMock(EmailsDeRecompensa::class);
        $emails->expects(self::never())->method('extrato');
        $auditoria = $this->createMock(AuditoriaDeAvisosDeRecompensa::class);
        $auditoria->expects(self::never())->method('registrar');

        $this->expectException(RecompensaRecusada::class);
        $this->expectExceptionMessage('Este indicador não tem e-mail.');
        $this->caso([P::indicador(1, 'Ana', '  ')], $emails, $auditoria)->executar(1, Pessoas::master());
    }

    #[TestDox('e-mail recusado pelo Carteiro (inválido): recusa e não audita')]
    public function testEmailInvalido(): void
    {
        $emails = $this->createStub(EmailsDeRecompensa::class);
        $emails->method('extrato')->willReturn(false);
        $auditoria = $this->createMock(AuditoriaDeAvisosDeRecompensa::class);
        $auditoria->expects(self::never())->method('registrar');

        $this->expectException(RecompensaRecusada::class);
        $this->expectExceptionMessage(EnviarExtratoPorEmailUseCase::EMAIL_INVALIDO);
        $this->caso([P::indicador(1, 'Ana', 'ana-sem-arroba')], $emails, $auditoria)->executar(1, Pessoas::master());
    }

    #[TestDox('quem nunca indicou (ou foi apagado da lista) dá indicador não encontrado, sem mandar nada')]
    public function testNaoEncontrado(): void
    {
        $emails = $this->createMock(EmailsDeRecompensa::class);
        $emails->expects(self::never())->method('extrato');

        $this->expectException(IndicadorNaoEncontrado::class);
        $this->caso([P::indicador(1, 'Ana', 'ana@exemplo.com')], $emails)->executar(99, Pessoas::master());
    }
}
