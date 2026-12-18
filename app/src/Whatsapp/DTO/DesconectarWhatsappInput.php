<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * Quem desconecta: o primário, pelo escritório da sessão ({@see peloPrimario()}), ou o Master, pelo painel, com o id do
 * escritório escolhido ({@see peloMaster()}). O caso de uso confere cada um pela própria regra.
 */
final readonly class DesconectarWhatsappInput
{
    private function __construct(
        public User $usuario,
        public ?Tenant $tenant,
        public ?int $tenantIdDoMaster,
    ) {
    }

    public static function peloPrimario(User $usuario, Tenant $tenant): self
    {
        return new self($usuario, $tenant, null);
    }

    public static function peloMaster(User $master, int $tenantId): self
    {
        return new self($master, null, $tenantId);
    }

    public function ehPeloMaster(): bool
    {
        return null !== $this->tenantIdDoMaster;
    }
}
