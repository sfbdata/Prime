<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Ponto\Enum\ResultadoDaConferenciaDeLocal;

/**
 * O resultado da conferência do local (spec `ponto-sem-gps-rede-do-escritorio.md` §5.2, V6 e V9): `conferido` ou
 * `divergente`, gravados, ou `incerta`, sem registro (a tela pode tentar de novo dentro do prazo).
 */
final readonly class ConferenciaDeLocalOutput
{
    public const INCERTA = 'incerta';

    private function __construct(public string $resultado)
    {
    }

    public static function gravada(ResultadoDaConferenciaDeLocal $resultado): self
    {
        return new self($resultado->value);
    }

    public static function incerta(): self
    {
        return new self(self::INCERTA);
    }

    /** @return array{resultado: string} o `data` da resposta (V9) */
    public function paraJson(): array
    {
        return ['resultado' => $this->resultado];
    }
}
