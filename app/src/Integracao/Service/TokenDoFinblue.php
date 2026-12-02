<?php

declare(strict_types=1);

namespace App\Integracao\Service;

/**
 * A credencial do FinBlue (contrato §4.1): 32 bytes de `random_bytes`, devolvidos uma vez em 64 caracteres hex
 * minúsculos. O BlueJus guarda só o resumo SHA-256; o token viaja em `Authorization: Bearer <token>`.
 */
final class TokenDoFinblue
{
    private const CABECALHO = '/^Bearer\s+([0-9a-fA-F]{64})$/';

    public static function gerar(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** O token do cabeçalho Authorization, ou nulo quando não há cabeçalho ou ele não tem o formato do contrato. */
    public static function doCabecalho(?string $authorization): ?string
    {
        if ($authorization === null || preg_match(self::CABECALHO, trim($authorization), $achado) !== 1) {
            return null;
        }

        return strtolower($achado[1]);
    }

    public static function resumo(string $token): string
    {
        return hash('sha256', $token);
    }
}
