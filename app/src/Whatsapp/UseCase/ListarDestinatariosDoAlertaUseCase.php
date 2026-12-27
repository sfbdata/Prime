<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\PublicoDoAlertaOutput;
use App\Whatsapp\Exception\AlertaRecusado;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\PublicoDoAlerta;

/** "Escolher quem recebe" (F122): os clientes elegíveis, por nome, e quantos ficaram de fora. Só do primário (§5). */
final readonly class ListarDestinatariosDoAlertaUseCase
{
    public function __construct(
        private PrimarioDoWhatsapp $primario,
        private PublicoDoAlerta $publico,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant): PublicoDoAlertaOutput
    {
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            throw AlertaRecusado::soPrimario();
        }

        return $this->publico->doEscritorio($tenant);
    }
}
