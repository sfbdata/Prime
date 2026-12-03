<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Ponto\DTO\FalhaDaFacialOutput;
use App\Ponto\DTO\MedicaoDoEscritorioOutput;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Repository\MedicaoDaFacialRepository;
use App\Ponto\UseCase\ConsultarMedicaoDaFacialUseCase;
use App\Ponto\UseCase\ZerarMedicaoDaFacialUseCase;
use App\Repository\AuditLogRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A medição da facial no Master (M19.1, PR 5): a taxa por escritório e por pessoa, e a zeragem com a trilha. */
#[CoversClass(ConsultarMedicaoDaFacialUseCase::class)]
#[CoversClass(ZerarMedicaoDaFacialUseCase::class)]
#[CoversClass(MedicaoDoEscritorioOutput::class)]
#[CoversClass(FalhaDaFacialOutput::class)]
#[Group('ponto')]
final class MedicaoDaFacialUseCasesTest extends TestCase
{
    #[TestDox('Agrupa pelo id do escritório (dois com o mesmo nome não se misturam) e calcula a taxa com uma casa')]
    public function testConsultar(): void
    {
        $repositorio = $this->createStub(MedicaoDaFacialRepository::class);
        $repositorio->method('porPessoa')->willReturn([
            ['escritorioId' => 1, 'escritorio' => 'Silva', 'pessoa' => 'Ana', 'tentativas' => 3, 'falhas' => 1],
            ['escritorioId' => 1, 'escritorio' => 'Silva', 'pessoa' => 'Bia', 'tentativas' => 1, 'falhas' => 1],
            ['escritorioId' => 2, 'escritorio' => 'Silva', 'pessoa' => 'Caio', 'tentativas' => 5, 'falhas' => 0],
        ]);

        $saida = (new ConsultarMedicaoDaFacialUseCase($repositorio))->executar();

        self::assertSame([
            ['nome' => 'Silva', 'tentativas' => 4, 'falhas' => 2, 'taxa' => 50.0, 'pessoas' => [
                ['nome' => 'Ana', 'tentativas' => 3, 'falhas' => 1, 'taxa' => 33.3],
                ['nome' => 'Bia', 'tentativas' => 1, 'falhas' => 1, 'taxa' => 100.0],
            ]],
            ['nome' => 'Silva', 'tentativas' => 5, 'falhas' => 0, 'taxa' => 0.0, 'pessoas' => [
                ['nome' => 'Caio', 'tentativas' => 5, 'falhas' => 0, 'taxa' => 0.0],
            ]],
        ], array_map(static fn (MedicaoDoEscritorioOutput $e): array => $e->paraArray(), $saida));
        self::assertSame(0.0, (new FalhaDaFacialOutput('Sem tentativa', 0, 0))->taxa());
    }

    #[TestDox('Zerar grava uma linha na trilha, sem escritório, com quem zerou e quantos cadastros')]
    public function testZerar(): void
    {
        $auditoria = $this->createMock(AuditLogRepository::class);
        $auditoria->expects(self::once())->method('registrar')->with(self::callback(static fn (AuditLog $l): bool => $l->getAction() === 'fac_zerar'
            && $l->getEntityClass() === CadastroFacialDoPonto::class
            && $l->getTenantId() === null
            && $l->getActorEmail() === 'master@teste.com'
            && $l->getChanges() === ['cadastros' => 4]));

        self::assertSame(4, (new ZerarMedicaoDaFacialUseCase($this->repositorioQueZera(4), $auditoria))->executar((new User())->setEmail('master@teste.com')));
    }

    #[TestDox('Nada a zerar: nada na trilha')]
    public function testNadaAZerar(): void
    {
        $auditoria = $this->createMock(AuditLogRepository::class);
        $auditoria->expects(self::never())->method('registrar');

        self::assertSame(0, (new ZerarMedicaoDaFacialUseCase($this->repositorioQueZera(0), $auditoria))->executar(new User()));
    }

    private function repositorioQueZera(int $quantos): MedicaoDaFacialRepository
    {
        $repositorio = $this->createStub(MedicaoDaFacialRepository::class);
        $repositorio->method('emTransacao')->willReturnCallback(static fn (\Closure $trabalho): mixed => $trabalho());
        $repositorio->method('zerar')->willReturn($quantos);

        return $repositorio;
    }
}
