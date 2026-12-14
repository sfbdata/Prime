<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/**
 * O selo da linha do patrocínio na aba Patrocínio e publicidade (desenho 21, V.pub). "No ar" é o que o Med confirmou e já
 * começou; "Programado" é o desligado ou o ligado com início no futuro; "Encerrado" é o que já passou do fim (sem ele a
 * tela diria "No ar" do que acabou).
 */
enum SeloDoPatrocinio: string
{
    case NoAr = 'no_ar';
    case Programado = 'programado';
    case Encerrado = 'encerrado';

    /** A classe do selo do desenho: `ok`, `az` ou `ci`. */
    public function classe(): string
    {
        return match ($this) {
            self::NoAr => 'ok',
            self::Programado => 'az',
            self::Encerrado => 'ci',
        };
    }
}
