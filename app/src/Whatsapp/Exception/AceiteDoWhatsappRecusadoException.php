<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O aceite da tela "Conectar WhatsApp" (F11 a F13, C02) não pôde ser gravado. A mensagem é a chave do catálogo
 * (`whatsapp.recusa.*`), traduzida por quem leva a recusa à tela. Vira 422.
 */
final class AceiteDoWhatsappRecusadoException extends \DomainException
{
    public static function numeroCurto(): self
    {
        return new self('whatsapp.recusa.numero');
    }

    public static function termosIncompletos(): self
    {
        return new self('whatsapp.recusa.termos');
    }

    public static function jaConectado(): self
    {
        return new self('whatsapp.recusa.ja_conectado');
    }
}
