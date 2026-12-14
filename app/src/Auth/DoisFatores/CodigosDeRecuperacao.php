<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Entity\Auth\User;
use ParagonIE\ConstantTime\Base32;

/**
 * Códigos de recuperação da verificação em duas etapas: oito, no formato `XXXX-XXXX` (base32 de 5 bytes, 40 bits),
 * mostrados uma vez só. O banco guarda só o resumo HMAC-SHA256, nunca o código: 40 bits cairiam por força bruta num
 * resumo sem chave se o banco vazasse.
 *
 * A chave do HMAC é derivada (HKDF, rótulo próprio) da mesma chave do servidor que cifra os segredos
 * (`SYNC_CRYPTO_KEY`), nunca a chave crua. Sem a chave, lança (falha fechada). O resumo leva o id do usuário:
 * copiado para a linha de outro, não vale lá.
 */
final class CodigosDeRecuperacao
{
    public const QUANTOS = 8;
    private const ROTULO_DA_CHAVE = 'bluejus:duas-etapas:codigos-de-recuperacao';
    private const LETRAS = 8;

    public function __construct(
        #[\SensitiveParameter] private readonly string $syncCryptoKey,
    ) {
    }

    /** @return array{visiveis: list<string>, resumos: list<string>} */
    public function gerar(User $usuario): array
    {
        $visiveis = [];
        $resumos = [];
        for ($i = 0; $i < self::QUANTOS; ++$i) {
            $codigo = substr(Base32::encodeUpperUnpadded(random_bytes(5)), 0, self::LETRAS);
            $visiveis[] = substr($codigo, 0, 4) . '-' . substr($codigo, 4);
            $resumos[] = $this->resumo($usuario, $codigo);
        }

        return ['visiveis' => $visiveis, 'resumos' => $resumos];
    }

    /** Resumo do que a pessoa digitou: maiúsculas ou minúsculas, com ou sem o hífen e os espaços. Null fora do formato. */
    public function resumoDe(User $usuario, #[\SensitiveParameter] string $digitado): ?string
    {
        $codigo = preg_replace('/[^A-Z0-9]/', '', strtoupper($digitado)) ?? '';

        return self::LETRAS === \strlen($codigo) ? $this->resumo($usuario, $codigo) : null;
    }

    private function resumo(User $usuario, #[\SensitiveParameter] string $codigo): string
    {
        $id = $usuario->getId();
        if (null === $id) {
            throw new \LogicException('Usuário sem id não tem códigos de recuperação.');
        }

        return hash_hmac('sha256', 'usuario:' . $id . ':codigo-de-recuperacao:' . $codigo, $this->chave());
    }

    private function chave(): string
    {
        $mestra = base64_decode($this->syncCryptoKey, true);
        if (false === $mestra || SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($mestra)) {
            throw new \RuntimeException('SYNC_CRYPTO_KEY ausente ou inválida: os códigos de recuperação não são gerados.');
        }

        return hash_hkdf('sha256', $mestra, 32, self::ROTULO_DA_CHAVE);
    }
}
