<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

/** O arquivo que veio numa mensagem: só a referência da Meta. Os bytes são baixados depois, no worker. */
final readonly class MidiaRecebida
{
    public function __construct(
        public string $mediaId,
        public string $mime,
        public ?string $nomeDoArquivo,
        public ?string $sha256,
    ) {
    }
}
