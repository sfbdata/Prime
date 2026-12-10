<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** O que o Prime fez com a mensagem recebida do Med. Guardado como texto (sem ENUM do Postgres). */
enum ResultadoDoFato: string
{
    case Aceito = 'aceito';
    case Recusado = 'recusado';
    case Repetido = 'repetido';
}
