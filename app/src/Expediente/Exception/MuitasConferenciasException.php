<?php

declare(strict_types=1);

namespace App\Expediente\Exception;

/**
 * A pessoa estourou o limite de conferências dos 3 últimos dígitos do documento na Nova Pasta (10 em 15 minutos).
 * O controller responde 429 com a mensagem.
 */
final class MuitasConferenciasException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Muitas tentativas. Aguarde alguns minutos e tente de novo.');
    }
}
