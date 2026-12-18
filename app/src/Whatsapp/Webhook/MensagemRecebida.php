<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

use App\Whatsapp\Enum\TipoDeMensagem;

/**
 * Uma mensagem do cliente, já lida do aviso da Meta. `telefone` é o `wa_id` como veio (só dígitos, sem o +) e `bsuid`
 * o identificador que a Meta passou a mandar em 2026; ao menos um dos dois existe.
 */
final readonly class MensagemRecebida
{
    /**
     * @param list<array{nome: string, telefones: list<string>}>|null $contatos cartões de contato (`type = contacts`)
     */
    public function __construct(
        public string $wamid,
        public ?string $telefone,
        public ?string $bsuid,
        public ?string $nomeNoWhatsapp,
        public \DateTimeImmutable $momento,
        public TipoDeMensagem $tipo,
        public ?string $texto,
        public ?MidiaRecebida $midia,
        public ?string $respondeAWamid,
        public bool $encaminhada,
        public ?array $contatos,
    ) {
    }

    /** O id do evento na idempotência do webhook (§3.1, item 6). */
    public function idDoEvento(): string
    {
        return $this->wamid;
    }
}
