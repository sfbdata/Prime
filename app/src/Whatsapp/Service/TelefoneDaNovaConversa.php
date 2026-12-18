<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Shared\Telefone\TelefoneE164;
use App\Shared\Telefone\TelefoneInvalidoException;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;

/** O telefone digitado na "Nova conversa", em E.164. O que não fecha vira a recusa com a frase simples da tela. */
final readonly class TelefoneDaNovaConversa
{
    public const INVALIDO = 'Informe o telefone com DDD, por exemplo +55 61 99999-8888.';

    public function __construct(private NormalizadorDeTelefone $normalizador)
    {
    }

    /** @throws PedidoRecusadoNoWhatsapp */
    public function normalizar(string $digitado): TelefoneE164
    {
        try {
            return $this->normalizador->normalizar($digitado);
        } catch (TelefoneInvalidoException) {
            throw new PedidoRecusadoNoWhatsapp(self::INVALIDO);
        }
    }
}
