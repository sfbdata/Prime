<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Profile\DTO\ContratoPelaFichaInput;
use App\Profile\Entity\VinculoNoEscritorio;
use App\Profile\Enum\VinculoColaborador;
use App\Profile\Repository\VinculoNoEscritorioRepository;
use App\Profile\UseCase\AlterarContratoPelaFichaUseCase;
use App\Entity\Audit\AuditLog;
use App\Repository\AuditLogRepository;
use App\Tenant\Service\HistoricoDaFicha;
use Symfony\Component\HttpFoundation\RequestStack;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(AlterarContratoPelaFichaUseCase::class)]
#[CoversClass(ContratoPelaFichaInput::class)]
final class AlterarContratoPelaFichaUseCaseTest extends TestCase
{
    private VinculoNoEscritorioRepository&MockObject $vinculos;
    private AuditLogRepository&MockObject $auditoria;
    private AlterarContratoPelaFichaUseCase $sut;
    private UserTenant $userTenant;
    private User $ator;

    protected function setUp(): void
    {
        $this->vinculos   = $this->createMock(VinculoNoEscritorioRepository::class);
        $this->auditoria  = $this->createMock(AuditLogRepository::class);
        $this->sut        = new AlterarContratoPelaFichaUseCase($this->vinculos, new HistoricoDaFicha($this->auditoria, new RequestStack()));
        $this->userTenant = new UserTenant(new User(), new Tenant());
        $this->ator       = new User();
    }

    /** @param list<string> $campos */
    private function esperaHistorico(array $campos): void
    {
        $this->auditoria->expects($this->once())->method('registrar')
            ->with($this->callback(static fn (AuditLog $l): bool => $l->getAction() === HistoricoDaFicha::DADOS_PESSOAIS
                && array_keys($l->getChanges()['diff']['changes']) === $campos));
    }

    private function vinculoPj(): VinculoNoEscritorio
    {
        $vinculo = new VinculoNoEscritorio(new Tenant(), new User());
        $vinculo->definirTipo(VinculoColaborador::Pj);
        $vinculo->definirContratoInicio(new \DateTimeImmutable('2021-01-01'));
        $vinculo->definirCnpj('12345678000190');

        return $vinculo;
    }

    #[TestDox('grava admissão, início e CNPJ enviados e registra os três no histórico da ficha')]
    public function testGravaOsTresERegistra(): void
    {
        $vinculo = $this->vinculoPj();
        $this->vinculos->method('doUsuarioNoEscritorio')->willReturn($vinculo);
        $this->vinculos->expects($this->once())->method('salvar')->with($vinculo);
        $this->esperaHistorico(['dataAdmissao', 'contratoInicio', 'cnpj']);

        $this->sut->executar($this->ator, $this->userTenant, new ContratoPelaFichaInput(
            true,
            new \DateTimeImmutable('2024-02-10'),
            true,
            new \DateTimeImmutable('2026-03-01'),
            true,
            '11.222.333/0001-81',
        ));

        self::assertSame('2024-02-10', $this->userTenant->getDataAdmissao()?->format('Y-m-d'));
        self::assertSame('2026-03-01', $vinculo->getContratoInicio()?->format('Y-m-d'));
        self::assertSame('11222333000181', $vinculo->getCnpj());
    }

    #[TestDox('campo não enviado não apaga o valor gravado e nada vai ao histórico')]
    public function testCampoNaoEnviadoNaoApaga(): void
    {
        $vinculo = $this->vinculoPj();
        $this->userTenant->setDataAdmissao(new \DateTimeImmutable('2020-05-04'));
        $this->vinculos->method('doUsuarioNoEscritorio')->willReturn($vinculo);
        $this->vinculos->expects($this->never())->method('salvar');
        $this->auditoria->expects($this->never())->method('registrar');

        $this->sut->executar($this->ator, $this->userTenant, new ContratoPelaFichaInput());

        self::assertSame('2020-05-04', $this->userTenant->getDataAdmissao()?->format('Y-m-d'));
        self::assertSame('2021-01-01', $vinculo->getContratoInicio()?->format('Y-m-d'));
        self::assertSame('12345678000190', $vinculo->getCnpj());
    }

    #[TestDox('enviado vazio apaga de propósito, e só o campo que mudou entra no histórico')]
    public function testEnviadoVazioApagaEHistoricoSoDoQueMudou(): void
    {
        $vinculo = $this->vinculoPj();
        $this->vinculos->method('doUsuarioNoEscritorio')->willReturn($vinculo);
        $this->esperaHistorico(['cnpj']);

        $this->sut->executar($this->ator, $this->userTenant, new ContratoPelaFichaInput(
            enviouContratoInicio: true,
            contratoInicio: new \DateTimeImmutable('2021-01-01'),
            enviouCnpj: true,
            cnpj: '',
        ));

        self::assertNull($vinculo->getCnpj());
        self::assertSame('2021-01-01', $vinculo->getContratoInicio()?->format('Y-m-d'));
    }

    #[TestDox('sem linha de vínculo, cria a linha ao gravar o início do contrato')]
    public function testCriaALinhaDoVinculo(): void
    {
        $this->vinculos->method('doUsuarioNoEscritorio')->willReturn(null);
        $criado = new \stdClass();
        $criado->valor = null;
        $this->vinculos->expects($this->once())->method('salvar')
            ->willReturnCallback(static function (VinculoNoEscritorio $v) use ($criado): void {
                $criado->valor = $v;
            });

        $this->sut->executar($this->ator, $this->userTenant, new ContratoPelaFichaInput(
            enviouContratoInicio: true,
            contratoInicio: new \DateTimeImmutable('2026-03-01'),
        ));

        self::assertSame('2026-03-01', $criado->valor?->getContratoInicio()?->format('Y-m-d'));
    }
}
