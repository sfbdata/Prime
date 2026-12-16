<?php

declare(strict_types=1);

namespace App\Expediente\DTO;

/** A seção "Arquivos com esse nome": uma página, o total contado até o teto e onde a próxima começa. */
final readonly class ArquivosAchadosOutput
{
    /** @param list<ArquivoAchadoOutput> $arquivos */
    public function __construct(
        public array $arquivos = [],
        public int $mostrados = 0,
        public int $total = 0,
        public bool $passouDoTeto = false,
        public ?int $proximo = null,
    ) {
    }

    /** "1000+" quando há mais do que o teto da contagem. */
    public function totalEscrito(): string
    {
        return $this->total . ($this->passouDoTeto ? '+' : '');
    }
}
