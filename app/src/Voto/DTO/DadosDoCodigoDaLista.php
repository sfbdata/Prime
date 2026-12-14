<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** O que o código de validação da lista de presença carrega: de qual assembleia, quando saiu, quantos eram e o resumo. */
final readonly class DadosDoCodigoDaLista
{
    public function __construct(
        public int $assembleiaId,
        public \DateTimeImmutable $geradaEm,
        public bool $parcial,
        public int $participantes,
        /** Resumo do conteúdo, em hexadecimal ({@see \App\Voto\Service\CodigoDaListaDePresenca::resumir()}). */
        public string $resumo,
    ) {
    }
}
