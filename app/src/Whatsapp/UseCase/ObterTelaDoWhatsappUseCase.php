<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\TelaDoWhatsappOutput;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;

/** A conexão do escritório da sessão e se quem olha é primário (mostra ou não o botão F13). Só leitura. */
final class ObterTelaDoWhatsappUseCase
{
    public function __construct(
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly PrimarioDoWhatsapp $primario,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant): TelaDoWhatsappOutput
    {
        return TelaDoWhatsappOutput::de($this->conexoes->doEscritorio($tenant), $this->primario->ehPrimario($usuario, $tenant));
    }
}
