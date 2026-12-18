<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** A variável `WHATSAPP_CRYPTO_KEY` falta ou não tem 64 hexadecimais: o servidor não guarda nem lê token da Meta. */
final class WhatsappSemChave extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('A chave de cifra do WhatsApp não está configurada neste servidor.');
    }
}
