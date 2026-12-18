<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

use App\Whatsapp\Enum\TipoDeMensagem;

/**
 * Uma mensagem do cliente, já lida do aviso da Meta. `telefone` é o `wa_id` como veio (só dígitos, sem o +) e `bsuid`
 * o identificador que a Meta passou a mandar em 2026; ao menos um dos dois existe. O que ela traz, conforme o tipo,
 * fica nas propriedades vindas do `ConteudoDaMensagem`.
 */
final readonly class MensagemRecebida
{
    public TipoDeMensagem $tipo;

    public ?string $texto;

    public ?MidiaRecebida $midia;

    /** @var list<array{nome: string, telefones: list<string>}>|null cartões de contato (`type = contacts`) */
    public ?array $contatos;

    /** @var array{latitude: float, longitude: float, nome: ?string, endereco: ?string}|null o lugar (`type = location`) */
    public ?array $localizacao;

    /** O wamid da mensagem a que a reação se refere (`type = reaction`, B10). */
    public ?string $reageAWamid;

    public function __construct(
        public string $wamid,
        public ?string $telefone,
        public ?string $bsuid,
        public ?string $nomeNoWhatsapp,
        public \DateTimeImmutable $momento,
        ConteudoDaMensagem $conteudo,
        public ?string $respondeAWamid = null,
        public bool $encaminhada = false,
    ) {
        $this->tipo = $conteudo->tipo;
        $this->texto = $conteudo->texto;
        $this->midia = $conteudo->midia;
        $this->contatos = $conteudo->contatos;
        $this->localizacao = $conteudo->localizacao;
        $this->reageAWamid = $conteudo->reageAWamid;
    }

    /** O id do evento na idempotência do webhook (§3.1, item 6). */
    public function idDoEvento(): string
    {
        return $this->wamid;
    }
}
