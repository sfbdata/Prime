<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

/** A resposta `200` de `POST /api/finblue/vincular` (contrato §4.1, item 1). O token só aparece aqui. */
final class VinculoComFinblueOutput
{
    public function __construct(
        public readonly string $token,
        public readonly string $escritorioNome,
    ) {
    }

    /** @return array{token: string, escritorio: array{nome: string}} */
    public function paraResposta(): array
    {
        return ['token' => $this->token, 'escritorio' => ['nome' => $this->escritorioNome]];
    }
}
