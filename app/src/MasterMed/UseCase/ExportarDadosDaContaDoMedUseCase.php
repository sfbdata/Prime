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
 * "Exportar os dados desta conta (portabilidade)" (desenho 21, L657-667; spec master-med 4, regra 2): os metadados de uma
 * conta viva em CSV de duas colunas. Registra a exportação (`med_export`, com o id interno da conta, sem nenhum valor)
 * antes de devolver o arquivo: se o registro falha, o arquivo não sai. Conta que não existe ou não está viva: `null` e
 * nada registrado.
 */
final class ExportarDadosDaContaDoMedUseCase
{
    public function __construct(
        private readonly LeitorDasContasParaExportar $leitor,
        private readonly MontadorDoCsvDasContasDoMed $montador,
        private readonly AuditoriaDasExportacoesDoMedRepository $auditoria,
    ) {
    }

    public function executar(int $idNoMed, User $autor, \DateTimeImmutable $agora): ?ArquivoCsvDoMed
    {
        $conta = $this->leitor->daConta($idNoMed);
        if ($conta === null) {
            return null;
        }
        $arquivo = $this->montador->daConta($conta);
        $this->auditoria->registrar(AcaoDeExportacao::Conta, $autor, $agora, idDaConta: $conta->id);

        return $arquivo;
    }
}
