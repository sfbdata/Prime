<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Estado de uma execução da conferência diária. Guardado como texto (sem ENUM do Postgres). */
enum EstadoDaConferencia: string
{
    case Rodando = 'rodando';
    case Boa = 'boa';
    case Abandonada = 'abandonada';
    case Falhou = 'falhou';
}
