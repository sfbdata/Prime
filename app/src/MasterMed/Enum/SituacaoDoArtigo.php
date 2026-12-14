<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/**
 * Situação do artigo no Med (spec master-med 4 regra 15 e 8). Guardado como texto (sem ENUM do Postgres). O rascunho nunca
 * sai do Med; se chegar, é guardado e não aparece na tela.
 */
enum SituacaoDoArtigo: string
{
    case Rascunho = 'rascunho';
    case EmConferencia = 'em_conferencia';
    case Publicado = 'publicado';
    case Bloqueado = 'bloqueado';

    /** O artigo aparece na aba Artigos e conteúdo (o rascunho é do médico e fica fora). */
    public function apareceNaTela(): bool
    {
        return $this !== self::Rascunho;
    }
}
