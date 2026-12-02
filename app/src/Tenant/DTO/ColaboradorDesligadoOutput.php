<?php

declare(strict_types=1);

namespace App\Tenant\DTO;

/** Uma linha de "Desligados" na tela Colaboradores (desenho 20 VS 30.11.26): quem saiu da equipe, quando e por quê (motivo livre, D2 do M8.2). */
final class ColaboradorDesligadoOutput
{
    public function __construct(
        public readonly int $userId,
        public readonly string $nome,
        public readonly string $email,
        public readonly ?string $codigo,
        public readonly ?string $perfil,
        public readonly \DateTimeImmutable $saiuEm,
        public readonly ?string $motivo = null,
        // Nome do arquivo da foto do perfil (rota app_profile_foto_serve); nulo: a tela mostra as iniciais.
        public readonly ?string $foto = null,
    ) {
    }
}
