<?php

declare(strict_types=1);

namespace App\Recompensa\Enum;

/**
 * Os dois avisos do mês que o Master manda a partir do extrato (desenho 05 Perfis 1.2 VS 03.11.26, L443 e L1074-1075):
 * "saldo que aumentou" e "sem indicação no mês". O valor é o que vai na URL.
 */
enum TipoDeAvisoDeRecompensa: string
{
    case Aumentou = 'aumentou';
    case SemIndicacao = 'sem_indicacao';
}
