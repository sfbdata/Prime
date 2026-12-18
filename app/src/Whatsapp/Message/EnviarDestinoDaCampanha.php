<?php

declare(strict_types=1);

namespace App\Whatsapp\Message;

/** Enviar o modelo da campanha a um contato da fila (spec §3.2). O worker confere tudo de novo na hora. */
final readonly class EnviarDestinoDaCampanha
{
    public function __construct(public int $destinoId)
    {
    }
}
