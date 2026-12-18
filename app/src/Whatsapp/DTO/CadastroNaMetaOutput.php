<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/** O que o SDK da Meta recebe para abrir o Embedded Signup: App ID, ID da configuração e versão da Graph API. */
final readonly class CadastroNaMetaOutput
{
    public function __construct(
        public string $appId,
        public string $configId,
        public string $versao,
    ) {
    }

    /** @return array{appId: string, configId: string, versao: string} */
    public function paraArray(): array
    {
        return ['appId' => $this->appId, 'configId' => $this->configId, 'versao' => $this->versao];
    }
}
