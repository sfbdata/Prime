<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Tipo da inscrição (CRM) do médico. Guardado como texto (sem ENUM do Postgres). */
enum TipoDaInscricao: string
{
    case Principal = 'principal';
    case Secundaria = 'secundaria';
}
