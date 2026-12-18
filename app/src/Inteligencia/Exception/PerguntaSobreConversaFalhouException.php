<?php

declare(strict_types=1);

namespace App\Inteligencia\Exception;

/**
 * O provedor não respondeu ao "Perguntar ao Claude" no WhatsApp (PR 2.7): indisponível, falha da chamada ou resposta
 * inválida. A análise já foi gravada (`falhou` ou `indisponivel`) e conta na cota. A mensagem é fixa: nunca o texto do
 * pedido nem o corpo do erro.
 */
final class PerguntaSobreConversaFalhouException extends \RuntimeException
{
    public const MENSAGEM = 'A IA não conseguiu responder agora. Tente de novo em instantes.';

    public function __construct(?\Throwable $anterior = null)
    {
        parent::__construct(self::MENSAGEM, 0, $anterior);
    }
}
