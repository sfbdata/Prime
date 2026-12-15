<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * O que a página pública mostra de uma lista de presença autêntica. Nunca nome, CPF nem voto de ninguém. Total, geração e
 * "parcial" vêm do próprio código; entidade, assembleia e data, do cadastro de hoje.
 */
final readonly class ListaDePresencaValidada
{
    public function __construct(
        public \DateTimeImmutable $geradaEm,
        public bool $parcial,
        public int $participantes,
        /** null: a assembleia ou o histórico dela foi excluído depois, e não há com o que comparar. */
        public ?string $assembleia = null,
        public string $entidade = '',
        public ?\DateTimeImmutable $data = null,
        public bool $simulacao = false,
        /** A lista de hoje já não é a que foi gerada. */
        public bool $mudou = false,
    ) {
    }
}
