<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** O modelo de site que todo site novo do Med usa (aba Configurações globais). Guardado como texto. */
enum ModeloDeFabrica: string
{
    case Fabrica = 'fabrica';
    case Neutro = 'neutro';
}
