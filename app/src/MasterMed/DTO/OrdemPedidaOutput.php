<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;

/** A ordem gravada: o identificador mandado ao Med e o estado depois da primeira tentativa de envio. */
final class OrdemPedidaOutput
{
    public function __construct(
        public readonly string $idDaOrdem,
        public readonly EstadoDaOrdem $estado,
    ) {
    }

    public static function fromEntity(MedOrdem $ordem): self
    {
        return new self($ordem->getIdDaOrdem(), $ordem->getEstado());
    }
}
