<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * Onde baixar uma mídia que o cliente mandou (`GET /{media_id}`). A URL vale 5 minutos; para outra, peça de novo pelo
 * mesmo `mediaId`. O `sha256` e o tamanho são os que a Meta informa: quem baixa confere.
 */
final readonly class MidiaNaMeta
{
    public function __construct(
        public string $mediaId,
        public string $url,
        public string $mime,
        public ?string $sha256,
        public ?int $tamanhoBytes,
    ) {
    }
}
