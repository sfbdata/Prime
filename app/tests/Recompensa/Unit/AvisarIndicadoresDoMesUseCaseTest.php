<?php

declare(strict_types=1);

namespace App\Tests\Recompensa\Unit;

use App\Recompensa\DTO\IndicadorDeRecompensaOutput;
use App\Recompensa\Enum\TipoDeAvisoDeRecompensa;
use App\Recompensa\Service\AuditoriaDeAvisosDeRecompensa;
use App\Recompensa\Service\DestinatariosDoAvisoDoMes;
use App\Recompensa\Service\EmailsDeRecompensa;
use App\Recompensa\UseCase\AvisarIndicadoresDoMesUseCase;
use App\Tests\Indicacao\Support\Pessoas;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(AvisarIndicadoresDoMesUseCase::class)]
final class AvisarIndicadoresDoMesUseCaseTest extends TestCase
{
    private function indicador(int $id, string $nome, int $saldo): IndicadorDeRecompensaOutput
    {
        return new IndicadorDeRecompensaOutput($id, $nome, $nome . '@exemplo.com', null, 1, 1, 1, 0, 1, 1000, $saldo, 0, 'liberado', null, true, false, 0, [], 0);
    }

    /** @param list<IndicadorDeRecompensaOutput> $lista */
    private function destinatarios(array $lista): DestinatariosDoAvisoDoMes
    {
        $destinatarios = $this->createStub(DestinatariosDoAvisoDoMes::class);
        $destinatarios->method('de')->willReturn($lista);

        return $destinatarios;
    }

    #[TestDox('a prévia só conta, sem mandar nem auditar nada')]
    public function testPrevia(): void
    {
        $emails = $this->createMock(EmailsDeRecompensa::class);
        $emails->expects(self::never())->method('aviso');
        $auditoria = $this->createMock(AuditoriaDeAvisosDeRecompensa::class);
        $auditoria->expects(self::never())->method('registrar');
        $caso = new AvisarIndicadoresDoMesUseCase($this->destinatarios([$this->indicador(1, 'ana', 500), $this->indicador(2, 'bia', 0)]), $emails, $auditoria);

        self::assertSame(2, $caso->contar(TipoDeAvisoDeRecompensa::Aumentou));
    }

    #[TestDox('manda um e-mail por destinatário, com o saldo dele, e conta só os que entraram na fila; a auditoria leva os números')]
    public function testEnvia(): void
    {
        $enviados = [];
        $emails = $this->createMock(EmailsDeRecompensa::class);
        $emails->method('aviso')->willReturnCallback(function (TipoDeAvisoDeRecompensa $tipo, string $nome, string $email, int $saldo) use (&$enviados): bool {
            $enviados[] = [$tipo, $nome, $email, $saldo];

            return $nome !== 'bia'; // a Bia se descadastrou da lista: não entra na fila
        });
        $master = Pessoas::master();
        $auditoria = $this->createMock(AuditoriaDeAvisosDeRecompensa::class);
        $auditoria->expects(self::once())->method('registrar')->with(
            AuditoriaDeAvisosDeRecompensa::AVISO_EM_MASSA,
            null,
            ['tipo' => 'sem_indicacao', 'destinatarios' => 2, 'enfileirados' => 1],
            $master,
        );
        $caso = new AvisarIndicadoresDoMesUseCase($this->destinatarios([$this->indicador(1, 'ana', 500), $this->indicador(2, 'bia', 0)]), $emails, $auditoria);

        self::assertSame(1, $caso->executar(TipoDeAvisoDeRecompensa::SemIndicacao, $master));
        self::assertSame([[TipoDeAvisoDeRecompensa::SemIndicacao, 'ana', 'ana@exemplo.com', 500], [TipoDeAvisoDeRecompensa::SemIndicacao, 'bia', 'bia@exemplo.com', 0]], $enviados);
    }

    #[TestDox('sem destinatário nada é enviado e devolve zero')]
    public function testVazio(): void
    {
        $emails = $this->createMock(EmailsDeRecompensa::class);
        $emails->expects(self::never())->method('aviso');
        $caso = new AvisarIndicadoresDoMesUseCase($this->destinatarios([]), $emails, $this->createStub(AuditoriaDeAvisosDeRecompensa::class));

        self::assertSame(0, $caso->executar(TipoDeAvisoDeRecompensa::Aumentou, Pessoas::master()));
    }
}
