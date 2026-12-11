<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Se a agenda da conta está aberta ao público. Guardado como texto (sem ENUM do Postgres). */
enum SituacaoDaAgenda: string
{
    case Aberta = 'aberta';
    case Fechada = 'fechada';
}
