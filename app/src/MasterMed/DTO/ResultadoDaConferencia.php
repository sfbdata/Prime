<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Entity\MedConferenciaDiaria;
use App\MasterMed\Enum\EstadoDaConferencia;

/**
 * O que a conferência diária deixou para o comando (spec master-med 7.2(a)): se o Med está conectado, como terminou,
 * o motivo curto, os números e quantas conferências antigas a retenção apagou.
 */
final class ResultadoDaConferencia
{
    public function __construct(
        public readonly bool $conectada,
        public readonly ?EstadoDaConferencia $estado,
        public readonly ?string $motivo,
        public readonly int $itensLidos,
        public readonly int $correcoes,
        public readonly int $apagadas,
    ) {
    }

    public static function semConexao(int $apagadas): self
    {
        return new self(false, null, null, 0, 0, $apagadas);
    }

    public static function da(MedConferenciaDiaria $conferencia, int $apagadas): self
    {
        return new self(true, $conferencia->getEstado(), $conferencia->getMotivo(), $conferencia->getItensLidos(), $conferencia->getCorrecoes(), $apagadas);
    }
}
