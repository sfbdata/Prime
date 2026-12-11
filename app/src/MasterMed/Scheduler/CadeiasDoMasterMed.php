<?php

declare(strict_types=1);

namespace App\MasterMed\Scheduler;

use App\MasterMed\Message\ProcessarOrdensDoMed;
use App\Shared\Scheduler\CadeiaRecorrente;
use App\Shared\Scheduler\VoltaRecorrente;

/**
 * As varreduras do Master Med no schedule `cadeias`: o reenvio e a expiração das ordens ao Med (spec master-med 7.2(b)),
 * a cada 60 s, na fila `async`.
 */
final class CadeiasDoMasterMed implements CadeiaRecorrente
{
    public const TRANSPORT = 'async';

    public const INTERVALO_DAS_ORDENS = 60;

    public function mensagens(): iterable
    {
        yield VoltaRecorrente::aCada(self::INTERVALO_DAS_ORDENS, new ProcessarOrdensDoMed(), self::TRANSPORT);
    }
}
