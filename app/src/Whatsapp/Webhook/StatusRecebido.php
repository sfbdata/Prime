<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

use App\Whatsapp\Enum\SituacaoDaMensagem;

/** Um carimbo de uma mensagem nossa (enviada, entregue, lida ou falha), com o erro da Meta quando falhou. */
final readonly class StatusRecebido
{
    public function __construct(
        public string $wamid,
        public SituacaoDaMensagem $situacao,
        public \DateTimeImmutable $momento,
        public ?int $erroCodigo,
        public ?string $erroTexto,
    ) {
    }

    /** O id do evento na idempotência: o mesmo `wamid` recebe vários status, um de cada (§4.2, `id_evento`). */
    public function idDoEvento(): string
    {
        return $this->wamid . ':' . $this->situacao->value;
    }
}
