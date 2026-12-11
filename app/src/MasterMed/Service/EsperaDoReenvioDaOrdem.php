<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

/**
 * Quanto esperar antes de mandar de novo uma ordem que o Med não recebeu (spec master-med 7.2(b), "intervalo
 * crescente"): 60 s vezes 2 elevado a (tentativas menos 1), com teto de 1 h. No 429, vale o maior entre isso e o
 * `Retry-After` do Med (em segundos), também com teto de 1 h.
 */
final class EsperaDoReenvioDaOrdem
{
    public const PRIMEIRA = 60;

    public const TETO = 3600;

    /** @param int $tentativas quantas falharam, contando a de agora (1 na primeira falha) */
    public static function segundos(int $tentativas, ?int $retryAfter = null): int
    {
        $expoente = min(max($tentativas, 1) - 1, 6);
        $espera = min(self::PRIMEIRA * (2 ** $expoente), self::TETO);
        if ($retryAfter !== null && $retryAfter > 0) {
            $espera = max($espera, min($retryAfter, self::TETO));
        }

        return $espera;
    }
}
