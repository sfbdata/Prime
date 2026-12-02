<?php

declare(strict_types=1);

namespace App\Metricas\Enum;

/** O que a tabela `metrica_dia` conta (spec docs/specs/metricas-e-consentimento-login-v137.md §2). */
enum TipoDeMetrica: string
{
    case Acesso = 'acesso';
    case Tela = 'tela';
    case Erro = 'erro';
    case Conversao = 'conversao';
    case Origem = 'origem';

    /** Acesso e erro são só um total por dia: não têm chave. */
    public function temChave(): bool
    {
        return match ($this) {
            self::Acesso, self::Erro => false,
            default => true,
        };
    }
}
