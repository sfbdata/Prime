<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\Entity\Auth\User;
use App\MasterMed\DTO\RelatorioDeContasDoMed;
use App\MasterMed\Enum\AcaoDeExportacao;
use App\MasterMed\Repository\AuditoriaDasExportacoesDoMedRepository;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\LeitorDasContasParaExportar;

/**
 * O "Relatório" do topo do painel (desenho 21, `relatorio()`, L725-730; spec master-med 3): as contas vivas para a
 * página de impressão, com quem gerou e quando. Registra a geração (`med_relat`, só a quantidade) antes de devolver: se o
 * registro falha, o relatório não sai.
 */
final class GerarRelatorioDeContasDoMedUseCase
{
    public function __construct(
        private readonly LeitorDasContasParaExportar $leitor,
        private readonly AuditoriaDasExportacoesDoMedRepository $auditoria,
    ) {
    }

    public function executar(User $autor, \DateTimeImmutable $agora): RelatorioDeContasDoMed
    {
        $contas = $this->leitor->todas();
        $this->auditoria->registrar(AcaoDeExportacao::Relatorio, $autor, $agora, linhas: \count($contas));

        return new RelatorioDeContasDoMed(trim((string) $autor->getFullName()), InstanteDoMed::noFusoDoSistema($agora), $contas);
    }
}
