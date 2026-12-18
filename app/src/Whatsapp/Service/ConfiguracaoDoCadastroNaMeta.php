<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * O que o SDK da Meta precisa no navegador para abrir o Embedded Signup (spec whatsapp-api-oficial-1812, §2.1): o App
 * ID e o ID da configuração (`META_APP_ID` e `META_CONFIG_ID`). Os dois são públicos por natureza (vão ao navegador);
 * o App Secret nunca passa por aqui.
 */
final readonly class ConfiguracaoDoCadastroNaMeta
{
    public function __construct(
        #[Autowire(env: 'default::META_APP_ID')]
        private ?string $appId,
        #[Autowire(env: 'default::META_CONFIG_ID')]
        private ?string $configId,
    ) {
    }

    /** Os dois identificadores preenchidos, só com dígitos (o formato dos IDs da Meta). */
    public function configurado(): bool
    {
        return 1 === preg_match('/^\d{1,32}\z/', (string) $this->appId) && 1 === preg_match('/^\d{1,32}\z/', (string) $this->configId);
    }

    public function appId(): string
    {
        return (string) $this->appId;
    }

    public function configId(): string
    {
        return (string) $this->configId;
    }
}
