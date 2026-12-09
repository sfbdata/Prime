<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * O pedido da conferência do local de uma batida (`POST /ponto/batida/{id}/conferencia`, spec
 * `ponto-sem-gps-rede-do-escritorio.md` §5.2): a pessoa e o escritório da sessão, o id da batida e a leitura do GPS como
 * veio no corpo JSON. A leitura só é validada na sua vez (V5), depois das regras da batida (V1 a V4).
 */
final readonly class ConferirLocalDaBatidaInput
{
    public function __construct(
        public User $pessoa,
        public Tenant $escritorio,
        public int $batidaId,
        public mixed $latitude,
        public mixed $longitude,
        public mixed $precisaoGps,
    ) {
    }

    /** @param array<mixed> $corpo o JSON do pedido; sem objeto, vazio (a leitura sai inválida em V5) */
    public static function doCorpo(User $pessoa, Tenant $escritorio, int $batidaId, array $corpo): self
    {
        return new self($pessoa, $escritorio, $batidaId, $corpo['latitude'] ?? null, $corpo['longitude'] ?? null, $corpo['precisaoGps'] ?? null);
    }
}
