<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** O que a mesa conseguiu fazer num conjunto de pautas: quantas deram certo e, das outras, qual foi e por quê. */
final readonly class ResultadoDoLoteDePautas
{
    /** @param list<array{pauta: string, motivo: string}> $falhas */
    public function __construct(
        public int $feitas,
        public array $falhas = [],
    ) {
    }

    /** "Reforma do telhado" (Esta pauta já foi aberta.); "Taxa extra" (...) */
    public function falhasEmTexto(): string
    {
        return implode('; ', array_map(static fn (array $f): string => sprintf('"%s" (%s)', $f['pauta'], $f['motivo']), $this->falhas));
    }
}
