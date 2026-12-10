<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Que tipo de diferença a conferência corrigiu. Guardado como texto (sem ENUM do Postgres). */
enum TipoDaCorrecao: string
{
    case Campo = 'campo';
    case Criado = 'criado';
    case Removido = 'removido';
}
