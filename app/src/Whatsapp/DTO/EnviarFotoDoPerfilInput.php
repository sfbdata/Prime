<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Multipart de `whatsapp_conexao_foto`: o campo `arquivo` (JPEG ou PNG, até 5 MB); nulo quando não veio. */
final readonly class EnviarFotoDoPerfilInput
{
    public function __construct(
        public User $usuario,
        public Tenant $tenant,
        public ?UploadedFile $arquivo,
    ) {
    }
}
