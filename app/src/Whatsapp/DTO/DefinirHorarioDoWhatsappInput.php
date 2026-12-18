<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/** Corpo de `whatsapp_conexao_horario`: os dias (`seg_sex`, `seg_sab`, `todos`) e o início e o fim em "HH:MM". */
final readonly class DefinirHorarioDoWhatsappInput
{
    public function __construct(
        public User $usuario,
        public Tenant $tenant,
        public string $dias,
        public string $inicio,
        public string $fim,
    ) {
    }

    /** @param array<mixed> $corpo o JSON recebido; campo ausente ou fora de texto vira vazio (e o caso de uso recusa) */
    public static function doCorpo(User $usuario, Tenant $tenant, array $corpo): self
    {
        $texto = static fn (string $chave): string => \is_string($corpo[$chave] ?? null) ? $corpo[$chave] : '';

        return new self($usuario, $tenant, $texto('dias'), $texto('inicio'), $texto('fim'));
    }
}
