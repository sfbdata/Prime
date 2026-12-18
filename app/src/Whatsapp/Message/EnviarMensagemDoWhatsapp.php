<?php

declare(strict_types=1);

namespace App\Whatsapp\Message;

/** Enviar à Meta uma mensagem do escritório já gravada como `pendente`. */
final readonly class EnviarMensagemDoWhatsapp
{
    public function __construct(public int $mensagemId)
    {
    }
}
