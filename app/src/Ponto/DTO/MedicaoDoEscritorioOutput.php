<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

/** A medição da facial de um escritório (M19.1, PR 5): a soma das pessoas e a linha de cada uma. */
final readonly class MedicaoDoEscritorioOutput
{
    /** @param list<FalhaDaFacialOutput> $pessoas */
    public function __construct(
        public string $nome,
        public array $pessoas,
    ) {
    }

    public function total(): FalhaDaFacialOutput
    {
        return new FalhaDaFacialOutput(
            $this->nome,
            array_sum(array_map(static fn (FalhaDaFacialOutput $p): int => $p->tentativas, $this->pessoas)),
            array_sum(array_map(static fn (FalhaDaFacialOutput $p): int => $p->falhas, $this->pessoas)),
        );
    }

    /** @return array{nome: string, tentativas: int, falhas: int, taxa: float, pessoas: list<array{nome: string, tentativas: int, falhas: int, taxa: float}>} */
    public function paraArray(): array
    {
        return $this->total()->paraArray() + ['pessoas' => array_map(static fn (FalhaDaFacialOutput $p): array => $p->paraArray(), $this->pessoas)];
    }
}
