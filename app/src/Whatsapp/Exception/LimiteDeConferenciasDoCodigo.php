<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O usuário passou do limite de conferências do código do dia (F120). A mensagem é a chave do catálogo, traduzida por
 * quem leva a recusa à tela. Vira 429.
 */
final class LimiteDeConferenciasDoCodigo extends \DomainException
{
    public function __construct()
    {
        parent::__construct('whatsapp.codigo_do_dia.limite');
    }
}
