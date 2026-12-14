<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Tipo do chamado aberto no Med (spec master-med 8, `chamado.aberto`). Só o ajuste personalizado tem orçamento. */
enum TipoDoChamado: string
{
    case Duvida = 'duvida';
    case Problema = 'problema';
    case AjustePersonalizado = 'ajuste_personalizado';
}
