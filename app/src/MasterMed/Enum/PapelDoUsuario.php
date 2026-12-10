<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Papel do usuário dentro da conta no Med. Guardado como texto (sem ENUM do Postgres). */
enum PapelDoUsuario: string
{
    case Titular = 'titular';
    case Secretaria = 'secretaria';
}
