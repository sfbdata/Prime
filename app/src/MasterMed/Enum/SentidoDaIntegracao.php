<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Sentido da chave da ligação com o Med. Guardado como texto (sem ENUM do Postgres). */
enum SentidoDaIntegracao: string
{
    case Fatos = 'fatos';
    case Ordens = 'ordens';
}
