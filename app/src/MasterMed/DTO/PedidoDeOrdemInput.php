<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;
use App\MasterMed\Entity\MedChamado;

/**
 * O pedido de uma ordem do Master ao Med (spec master-med 7.3), montado pela tela (P5 em diante). `dados` segue a
 * lista fechada do tipo ({@see \App\MasterMed\Service\ListaFechadaDasOrdens}), que o UseCase confere antes de gravar.
 */
final class PedidoDeOrdemInput
{
    /** @param array<array-key, mixed> $dados */
    public function __construct(
        public readonly string $tipo,
        public readonly ?int $idDaContaNoMed,
        public readonly array $dados,
        public readonly User $pedidaPor,
        /** Só nas ordens sobre um chamado: ele guarda a ordem como a última dele, na mesma gravação. */
        public readonly ?MedChamado $chamado = null,
    ) {
    }
}
