<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** O escritório não tem número conectado: nada vai para a Meta. */
final class WhatsappDesconectado extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('O WhatsApp do escritório não está conectado.');
    }
}
