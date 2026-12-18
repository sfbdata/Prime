<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

/**
 * Uma `entry` do aviso da Meta, já com o número de destino. Um corpo pode trazer entradas de escritórios diferentes:
 * cada uma é resolvida sozinha, pelo `phoneNumberId` e conferida pelo `wabaId` (spec §3.1, item 5).
 */
final readonly class EntradaDoAviso
{
    /**
     * @param list<MensagemRecebida> $mensagens
     * @param list<StatusRecebido>   $status
     */
    public function __construct(
        public string $wabaId,
        public string $phoneNumberId,
        public array $mensagens,
        public array $status,
    ) {
    }
}
