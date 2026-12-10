<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Por onde a confirmação da ordem chegou. Guardado como texto (sem ENUM do Postgres). */
enum ViaDoResultado: string
{
    case Resposta = 'resposta';
    case Fato = 'fato';
    case Conferencia = 'conferencia';
}
