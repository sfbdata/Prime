<?php

declare(strict_types=1);

namespace App\Tenant\DTO;

/** Uma linha de "Desligados" na tela Colaboradores (desenho 20 VS 30.11.26): quem saiu da equipe e quando. */
final class ColaboradorDesligadoOutput
{
    public function __construct(
        public readonly int $userId,
        public readonly string $nome,
        public readonly string $email,
        public readonly ?string $codigo,
        public readonly ?string $perfil,
        public readonly \DateTimeImmutable $saiuEm,
    ) {
    }
}
