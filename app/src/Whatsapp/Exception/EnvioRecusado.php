<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;

/** A guarda de envio segurou a mensagem (§9 O2): nada sai para a Meta. A mensagem é o texto para a tela. */
final class EnvioRecusado extends \RuntimeException
{
    public function __construct(public readonly MotivoDaRecusaDoEnvio $motivo)
    {
        parent::__construct($motivo->texto());
    }
}
