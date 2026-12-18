<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/** Corpo de `whatsapp_conexao_nome`: o nome que o contato passa a ver, de 3 a 120 caracteres. */
final readonly class PedirNomeDoPerfilInput
{
    public function __construct(
        public User $usuario,
        public Tenant $tenant,
        public string $nome,
    ) {
    }

    /** @param array<mixed> $corpo */
    public static function doCorpo(User $usuario, Tenant $tenant, array $corpo): self
    {
        return new self($usuario, $tenant, \is_string($corpo['nome'] ?? null) ? $corpo['nome'] : '');
    }
}
