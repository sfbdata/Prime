<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Estado da ordem do Master enviada ao Med. Guardado como texto (sem ENUM do Postgres). */
enum EstadoDaOrdem: string
{
    case Pendente = 'pendente';
    case Entregue = 'entregue';
    case Confirmada = 'confirmada';
    case Recusada = 'recusada';
    case Expirada = 'expirada';
}
