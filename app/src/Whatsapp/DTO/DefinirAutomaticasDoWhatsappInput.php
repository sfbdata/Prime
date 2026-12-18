<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * Corpo de `whatsapp_conexao_automaticas`: se cada mensagem automática fica ligada e o texto dela. Campo do tipo errado
 * chega nulo, e o caso de uso recusa com 422.
 */
final readonly class DefinirAutomaticasDoWhatsappInput
{
    public function __construct(
        public User $usuario,
        public Tenant $tenant,
        public ?bool $boasVindasLigada,
        public ?string $boasVindasTexto,
        public ?bool $ausenciaLigada,
        public ?string $ausenciaTexto,
    ) {
    }

    /** @param array<mixed> $corpo */
    public static function doCorpo(User $usuario, Tenant $tenant, array $corpo): self
    {
        $ligada = static fn (string $chave): ?bool => \is_bool($corpo[$chave] ?? null) ? $corpo[$chave] : null;
        $texto = static fn (string $chave): ?string => \is_string($corpo[$chave] ?? null) ? $corpo[$chave] : null;

        return new self($usuario, $tenant, $ligada('boasVindasLigada'), $texto('boasVindasTexto'), $ligada('ausenciaLigada'), $texto('ausenciaTexto'));
    }
}
