<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\Entity\Auth\User;
use App\MasterMed\DTO\ArquivoCsvDoMed;
use App\MasterMed\Enum\AcaoDeExportacao;
use App\MasterMed\Repository\AuditoriaDasExportacoesDoMedRepository;
use App\MasterMed\Service\LeitorDasContasParaExportar;
use App\MasterMed\Service\MontadorDoCsvDasContasDoMed;

/**
 * "Exportar CSV" do rodapé de Contas (desenho 21, L691-694; spec master-med 3): todas as contas vivas, sem depender do
 * filtro da tela. Registra a exportação (`med_lista`, só a quantidade) antes de devolver o arquivo: se o registro falha, o
 * arquivo não sai. Quem dispara: o Master do BlueJus ou o Master Med.
 */
final class ExportarContasDoMedEmCsvUseCase
{
    public function __construct(
        private readonly LeitorDasContasParaExportar $leitor,
        private readonly MontadorDoCsvDasContasDoMed $montador,
        private readonly AuditoriaDasExportacoesDoMedRepository $auditoria,
    ) {
    }

    public function executar(User $autor, \DateTimeImmutable $agora): ArquivoCsvDoMed
    {
        $contas = $this->leitor->todas();
        $arquivo = $this->montador->lista($contas);
        $this->auditoria->registrar(AcaoDeExportacao::Lista, $autor, $agora, linhas: \count($contas));

        return $arquivo;
    }
}
