<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

enum TipoDeConsentimento: string
{
    case Concedido = 'concedido';
    case Retirado = 'retirado';
}
