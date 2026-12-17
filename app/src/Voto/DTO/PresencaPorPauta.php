<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** "Votaram em cada pauta" da lista de presença e da ata: só números, nunca quem. */
final readonly class PresencaPorPauta
{
    public function __construct(
        public int $pautaId,
        public string $pauta,
        public int $votaram,
        /** Os presentes que a pauta aceita (pauta só de alguns blocos não conta os demais). */
        public int $presentes,
    ) {
    }
}
