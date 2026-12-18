<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** Apagar as mensagens de um contato a pedido dele (B6) é só do usuário primário do escritório. Vira 403. */
final class SoOPrimarioApagaAsMensagens extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Só o usuário primário do escritório apaga as mensagens de um contato.');
    }
}
