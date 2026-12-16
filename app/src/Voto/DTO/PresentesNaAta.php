<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** A seção "Presentes" da ata e da minuta (spec docs/specs/voto-presenca-1612.md, seção 9). Sem hora de ninguém. */
final readonly class PresentesNaAta
{
    /**
     * @param list<PresencaPorPauta> $porPauta as votações abertas que valem, na ordem da assembleia
     * @param list<PresenteNaLista>  $nomes    em ordem alfabética, sem CPF; só para quem vê a relação de votantes, com a
     *                                         assembleia terminada. Vazio para os demais
     */
    public function __construct(
        public int $total,
        public int $aptas,
        public array $porPauta,
        public array $nomes = [],
    ) {
    }

    public function soComAPauta(int $pautaId): self
    {
        return new self($this->total, $this->aptas, array_values(array_filter($this->porPauta, static fn (PresencaPorPauta $p): bool => $p->pautaId === $pautaId)), $this->nomes);
    }
}
