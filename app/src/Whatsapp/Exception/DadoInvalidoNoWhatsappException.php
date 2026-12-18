<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * Pedido recusado por dado inválido ou por estado que não permite a ação (nome de etiqueta vazio, atalho repetido,
 * atendimento já finalizado, transferência para quem não é da equipe). A mensagem é a chave do catálogo
 * `whatsapp.recusa.*`. Vira 422.
 */
final class DadoInvalidoNoWhatsappException extends \DomainException
{
    public function __construct(string $chave, ?\Throwable $anterior = null)
    {
        parent::__construct($chave, 0, $anterior);
    }
}
