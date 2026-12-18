<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** A categoria do modelo na Meta (spec whatsapp-api-oficial-1812, §4.4). O valor é o nome da Meta. */
enum CategoriaDoModelo: string
{
    case Marketing = 'MARKETING';
    case Utilidade = 'UTILITY';
    case Autenticacao = 'AUTHENTICATION';

    public function rotulo(): string
    {
        return match ($this) {
            self::Marketing => 'Marketing',
            self::Utilidade => 'Utilidade',
            self::Autenticacao => 'Autenticação',
        };
    }

    /** O nome que a Meta manda; o que o BlueJus não conhece vira utilidade, a categoria dos avisos do escritório. */
    public static function daMeta(string $categoria): self
    {
        return self::tryFrom(strtoupper(trim($categoria))) ?? self::Utilidade;
    }
}
