<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use App\Entity\Tenant\Tenant;

/** Pelo id: o token do convite só existe no link do e-mail (achado de auditoria interna F4). */
readonly class RevogarConviteInput
{
    public function __construct(
        public int $conviteId,
        /** O escritório dono do convite; nulo é o convite de plataforma, que não tem escritório. */
        public ?Tenant $tenant = null,
    ) {}
}
