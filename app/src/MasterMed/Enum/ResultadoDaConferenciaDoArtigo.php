<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/**
 * O resultado da conferência automática de publicidade médica (CFM 2.336/2023) que o Med manda do artigo. O espelho guarda
 * o código como veio (até 40 caracteres); código fora desta lista vira texto neutro na tela, nunca o código cru.
 */
enum ResultadoDaConferenciaDoArtigo: string
{
    case Aprovado = 'aprovado';
    case ARevisar = 'a_revisar';
    case Reprovado = 'reprovado';

    /** Liberar um artigo com este resultado pede o aviso na janela: a decisão continua sendo do Master. */
    public function pedeAvisoAoLiberar(): bool
    {
        return $this === self::ARevisar || $this === self::Reprovado;
    }
}
