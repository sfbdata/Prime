<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

use App\MasterMed\Entity\MedArtigo;

/**
 * O que o Master pede ao Med sobre um artigo pela tela (spec master-med 7.3): liberar ou bloquear. Cada ação é uma ordem da
 * lista fechada; o espelho só muda quando o Med manda o fato ou a conferência diária corrige.
 */
enum AcaoSobreOArtigo: string
{
    case Liberar = 'liberar';
    case Bloquear = 'bloquear';

    /** Todos os tipos de ordem que esta tela manda. */
    public const TIPOS_DE_ORDEM = ['artigo.liberar', 'artigo.bloquear'];

    public function tipoDaOrdem(): string
    {
        return 'artigo.' . $this->value;
    }

    /**
     * A ação cabe no artigo? Publicado, só bloquear; bloqueado, só liberar; em conferência, as duas. Rascunho é do médico:
     * nenhuma.
     */
    public function cabeEm(MedArtigo $artigo): bool
    {
        return match ($artigo->getSituacao()) {
            SituacaoDoArtigo::Publicado => $this === self::Bloquear,
            SituacaoDoArtigo::Bloqueado => $this === self::Liberar,
            SituacaoDoArtigo::EmConferencia => true,
            SituacaoDoArtigo::Rascunho => false,
        };
    }

    public static function doTipoDaOrdem(string $tipo): ?self
    {
        return str_starts_with($tipo, 'artigo.') ? self::tryFrom(substr($tipo, \strlen('artigo.'))) : null;
    }
}
