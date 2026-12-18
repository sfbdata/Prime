<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/** O token de negócio que o Embedded Signup concedeu, trocado pelo `code` (`POST /oauth/access_token`). */
final readonly class ConexaoConcedida
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
    ) {
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['token' => '***'];
    }
}
