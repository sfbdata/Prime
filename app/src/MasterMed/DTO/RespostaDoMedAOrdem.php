<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

/**
 * O que voltou do Med a uma ordem da API 2 (spec master-med 7.3): o status, o corpo cru (só para ler o resultado,
 * nunca gravado nem registrado) e o `Retry-After` em segundos, quando veio. Nulo no lugar dela = sem resposta (falha de
 * transporte ou tempo esgotado).
 */
final class RespostaDoMedAOrdem
{
    public function __construct(
        public readonly int $status,
        public readonly string $corpo,
        public readonly ?int $retryAfter = null,
    ) {
    }
}
