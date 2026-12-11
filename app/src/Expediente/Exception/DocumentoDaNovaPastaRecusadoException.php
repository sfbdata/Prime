<?php

declare(strict_types=1);

namespace App\Expediente\Exception;

/** O documento digitado na Nova Pasta não pode virar o cliente da pasta; `status` é o código HTTP da recusa. */
final class DocumentoDaNovaPastaRecusadoException extends \DomainException
{
    public function __construct(string $mensagem, public readonly int $status = 422)
    {
        parent::__construct($mensagem);
    }
}
