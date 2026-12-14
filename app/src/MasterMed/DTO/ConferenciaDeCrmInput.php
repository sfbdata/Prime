<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;

/** O clique em "Marcar como conferido" da conta `idNoMed`; `confirmadoSemRqe` é o "sim" da janela quando não há RQE. */
final class ConferenciaDeCrmInput
{
    public function __construct(
        public readonly int $idNoMed,
        public readonly User $conferidaPor,
        public readonly bool $confirmadoSemRqe = false,
    ) {
    }
}
