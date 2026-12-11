<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Guarda os `dados` da ordem do Master cifrados (sodium secretbox) na coluna `med_ordem.dados` (spec master-med 7.1,
 * auditoria de 11/12): o banco e o audit_log só veem o cifrado. A chave deriva do `kernel.secret` com rótulo próprio,
 * como o {@see \App\Contribua\Service\CofreDaChavePixDaCampanha}.
 */
final class CofreDasOrdensDoMed
{
    private const ROTULO = 'master-med-ordem';

    public function __construct(
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private readonly string $segredo,
    ) {
    }

    public function cifrar(string $texto): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($texto, $nonce, $this->chave()));
    }

    /** Nulo quando o texto guardado não abre (adulterado, ou o segredo do servidor mudou). */
    public function decifrar(string $cifrado): ?string
    {
        $bruto = base64_decode($cifrado, true);
        if ($bruto === false || \strlen($bruto) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $nonce = substr($bruto, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $puro = sodium_crypto_secretbox_open(substr($bruto, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $this->chave());

        return $puro === false ? null : $puro;
    }

    private function chave(): string
    {
        return sodium_crypto_generichash(self::ROTULO . $this->segredo, '', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
