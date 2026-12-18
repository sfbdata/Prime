<?php

declare(strict_types=1);

namespace App\Whatsapp\Message;

/**
 * O corpo bruto de um aviso da Meta cuja assinatura já conferiu. O webhook só grava isto na fila e responde 200; quem
 * lê, separa por escritório e grava é o worker (`ProcessarAvisoDaMetaHandler`).
 */
final readonly class ProcessarAvisoDaMeta
{
    public function __construct(public string $corpo)
    {
    }
}
