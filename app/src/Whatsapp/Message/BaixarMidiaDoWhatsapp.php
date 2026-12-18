<?php

declare(strict_types=1);

namespace App\Whatsapp\Message;

/** Baixar da Meta o arquivo de um anexo recebido e guardá-lo no armazenamento. */
final readonly class BaixarMidiaDoWhatsapp
{
    public function __construct(public int $anexoId)
    {
    }
}
