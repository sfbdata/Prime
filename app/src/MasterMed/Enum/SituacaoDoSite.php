<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Situação do site público da conta no Med. Guardado como texto (sem ENUM do Postgres). */
enum SituacaoDoSite: string
{
    case Publicado = 'publicado';
    case Retido = 'retido';
    case ForaDoAr = 'fora_do_ar';
}
