<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;
use App\MasterMed\Enum\AcaoSobreAConta;

/** O clique do Master em suspender, reativar ou excluir a conta `idNoMed` (a tela monta; o UseCase confere tudo). */
final class PedidoDeMudancaDaContaInput
{
    public function __construct(
        public readonly AcaoSobreAConta $acao,
        public readonly int $idNoMed,
        public readonly User $pedidaPor,
        /** O Master confirmou na janela (suspender e excluir exigem; reativar não). */
        public readonly bool $confirmada = false,
    ) {
    }
}
