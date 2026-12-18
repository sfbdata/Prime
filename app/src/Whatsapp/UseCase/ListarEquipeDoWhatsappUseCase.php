<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\MembroDaEquipeOutput;
use App\Whatsapp\Service\EquipeDoWhatsapp;

/** Quem pode receber uma conversa no modal "Transferir atendimento" (vínculo ativo e acesso ao WhatsApp). */
final readonly class ListarEquipeDoWhatsappUseCase
{
    public function __construct(private EquipeDoWhatsapp $equipe)
    {
    }

    /** @return list<MembroDaEquipeOutput> */
    public function executar(Tenant $tenant): array
    {
        return array_map(
            static fn (User $u): MembroDaEquipeOutput => MembroDaEquipeOutput::doUsuario($u),
            $this->equipe->quemPodeReceber($tenant),
        );
    }
}
