<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** O que a campanha é (spec §4.6): o envio em massa da aba Envios, ou o alerta (PR do Push, depois). */
enum TipoDeCampanha: string
{
    case Envio = 'envio';
    case Alerta = 'alerta';
}
