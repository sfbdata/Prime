<?php

declare(strict_types=1);

namespace App\Auth\DTO;

/**
 * O passo 1 da ativação: a chave em base32, o endereço `otpauth://` e o nome da conta no aplicativo
 * ("BlueJus: e-mail"). É a única vez em que o segredo sai do servidor; depois da ativação ele nunca volta à tela.
 */
final readonly class AtivacaoDoisFatoresOutput
{
    public function __construct(
        #[\SensitiveParameter]
        public string $chave,
        #[\SensitiveParameter]
        public string $endereco,
        public string $nomeDaConta,
    ) {
    }
}
