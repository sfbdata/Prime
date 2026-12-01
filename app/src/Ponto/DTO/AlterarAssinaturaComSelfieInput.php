<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * Ligar ou desligar, na aba Jornada, a assinatura da folha com selfie e localização de uma pessoa num escritório (spec
 * ponto-folha-code128-e-selfie, M16.1, §5). A escolha é sempre explícita: "segue o escritório" é só quem nunca mexeu.
 */
final class AlterarAssinaturaComSelfieInput
{
    public function __construct(
        public readonly User $pessoa,
        public readonly Tenant $escritorio,
        public readonly bool $ligada,
    ) {
    }
}
