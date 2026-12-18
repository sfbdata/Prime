<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * As credenciais de UMA chamada à Graph API em nome de um escritório: montadas pelo
 * {@see \App\Whatsapp\Service\CofreDoWhatsapp::acessoDe()} a partir da conexão, usadas e descartadas. O token nunca sai
 * daqui para log, DTO de tela ou exceção (o `__debugInfo` o esconde).
 */
final readonly class AcessoAMeta
{
    public function __construct(
        public string $phoneNumberId,
        public string $wabaId,
        #[\SensitiveParameter]
        public string $token,
    ) {
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['phoneNumberId' => $this->phoneNumberId, 'wabaId' => $this->wabaId, 'token' => '***'];
    }
}
