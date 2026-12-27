<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * A pasta pedida não serve para a conversa: não existe no escritório ou o cadeado a esconde de quem pede (404, sem
 * dizer qual dos dois), a pessoa a vê mas não pode movimentá-la (403), ou a conversa ainda não tem pasta (422). A
 * mensagem é a frase para a tela; `status` é a resposta HTTP.
 */
final class PastaRecusadaNaConversa extends \RuntimeException
{
    private function __construct(string $mensagem, public readonly int $status)
    {
        parent::__construct($mensagem);
    }

    public static function naoEncontrada(): self
    {
        return new self('Pasta não encontrada.', 404);
    }

    public static function semMovimentar(): self
    {
        return new self('Você não pode movimentar esta pasta. Peça acesso a quem cuida dela.', 403);
    }

    public static function semPasta(): self
    {
        return new self('Vincule a conversa a uma pasta primeiro.', 422);
    }
}
