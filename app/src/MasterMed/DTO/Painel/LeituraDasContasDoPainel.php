<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;

/** O que o painel, o Relatório e as exportações leem das contas vivas: as contas, as inscrições, os totais e o armazenamento. */
final readonly class LeituraDasContasDoPainel
{
    /**
     * @param list<MedConta>                                        $contas
     * @param array<int, list<MedInscricao>>                        $inscricoesPorConta id interno da conta => inscrições, da menor para a maior id
     * @param array<int, array{atendimentos: int, documentos: int}> $totais
     * @param array<int, int>                                       $armazenamento      bytes do mês mais recente, por id interno da conta
     */
    public function __construct(
        public array $contas,
        public array $inscricoesPorConta,
        public array $totais,
        public array $armazenamento,
    ) {
    }
}
