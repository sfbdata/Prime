<?php

declare(strict_types=1);

namespace App\Shared\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * As cinco variáveis do WhatsApp pela API oficial da Meta (spec whatsapp-api-oficial-1812, §3.3), lidas do ambiente com
 * os mesmos nomes que o cofre do token, o cliente da Meta e o cadastro na Meta leem. Só o `app:conferir-segredos` usa:
 * para conferir, nunca para imprimir. Vazias = WhatsApp desligado neste servidor.
 */
final readonly class SegredosDoWhatsappNoAmbiente
{
    public function __construct(
        #[Autowire(env: 'default::WHATSAPP_CRYPTO_KEY')]
        #[\SensitiveParameter]
        private ?string $chaveDeCifra = null,
        #[Autowire(env: 'default::META_APP_ID')]
        private ?string $appId = null,
        #[Autowire(env: 'default::META_APP_SECRET')]
        #[\SensitiveParameter]
        private ?string $segredoDoApp = null,
        #[Autowire(env: 'default::META_CONFIG_ID')]
        private ?string $configId = null,
        #[Autowire(env: 'default::WHATSAPP_VERIFY_TOKEN')]
        #[\SensitiveParameter]
        private ?string $tokenDeVerificacao = null,
    ) {
    }

    /** @return array<string, string> NOME => valor, na ordem de {@see ConferenteDeSegredos::VARIAVEIS_DO_WHATSAPP} */
    public function valores(): array
    {
        return [
            'WHATSAPP_CRYPTO_KEY' => (string) $this->chaveDeCifra,
            'META_APP_ID' => (string) $this->appId,
            'META_APP_SECRET' => (string) $this->segredoDoApp,
            'META_CONFIG_ID' => (string) $this->configId,
            'WHATSAPP_VERIFY_TOKEN' => (string) $this->tokenDeVerificacao,
        ];
    }

    /** O valor nunca aparece num dump. */
    public function __debugInfo(): array
    {
        return ['valores' => '***'];
    }
}
