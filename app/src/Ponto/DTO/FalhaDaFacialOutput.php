<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

/**
 * Uma linha do quadro da medição da facial no Master (M19.1, PR 5): o nome (do escritório ou da pessoa) e os contadores.
 * Nunca leva template, foto, IP, navegador nem dado demográfico.
 */
final readonly class FalhaDaFacialOutput
{
    public function __construct(
        public string $nome,
        public int $tentativas,
        public int $falhas,
    ) {
    }

    /** A taxa de falha em porcentagem, com uma casa. */
    public function taxa(): float
    {
        return $this->tentativas === 0 ? 0.0 : round($this->falhas * 100 / $this->tentativas, 1);
    }

    /** @return array{nome: string, tentativas: int, falhas: int, taxa: float} */
    public function paraArray(): array
    {
        return ['nome' => $this->nome, 'tentativas' => $this->tentativas, 'falhas' => $this->falhas, 'taxa' => $this->taxa()];
    }
}
