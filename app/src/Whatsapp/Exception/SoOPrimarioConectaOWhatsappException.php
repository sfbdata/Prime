<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * Só o usuário primário do escritório (qualquer primário, não só o titular: B3 da spec whatsapp-api-oficial-1812) dá o
 * aceite e conecta o número. A mensagem é a chave do catálogo. Vira 403.
 */
final class SoOPrimarioConectaOWhatsappException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('whatsapp.recusa.so_primario');
    }
}
