<?php

declare(strict_types=1);

namespace App\Integracao\Service;

/**
 * O código de vínculo com o FinBlue (contrato §4.1, item 1): 8 caracteres de `A-Z` e `2-9`, sem 0, 1, I e O, mostrado
 * como `XXXX-XXXX`. Na troca, o hífen, os espaços e maiúsculas/minúsculas não importam: o FinBlue manda sem hífen e
 * em maiúsculas, e a pessoa pode digitar como vê na tela. Guardamos só o resumo SHA-256 do código já normalizado.
 */
final class CodigoDeVinculo
{
    public const ALFABETO = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const FORMATO = '/^[A-HJ-NP-Z2-9]{8}$/';

    /** Um código novo, sem hífen (8 caracteres sorteados com random_int). */
    public static function gerar(): string
    {
        $codigo = '';
        for ($i = 0; $i < 8; ++$i) {
            $codigo .= self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
        }

        return $codigo;
    }

    /** O código no formato guardado (8 caracteres, sem hífen, maiúsculo), ou nulo se não é um código possível. */
    public static function normalizar(string $digitado): ?string
    {
        $codigo = strtoupper((string) preg_replace('/[\s-]+/', '', $digitado));

        return preg_match(self::FORMATO, $codigo) === 1 ? $codigo : null;
    }

    public static function resumo(string $codigoNormalizado): string
    {
        return hash('sha256', $codigoNormalizado);
    }

    /** Como a tela mostra: `XXXX-XXXX`. */
    public static function paraExibir(string $codigoNormalizado): string
    {
        return substr($codigoNormalizado, 0, 4) . '-' . substr($codigoNormalizado, 4);
    }
}
