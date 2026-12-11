<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A leitura do corpo de uma resposta do Med com teto de tamanho (spec master-med 7.3), comum às ordens
 * ({@see EnviadorDeOrdensAoMed}, 4 KiB) e ao retrato da conferência diária ({@see LeitorDoRetratoDoMed}, 4 MiB).
 * `Content-Length` declarado acima do teto nem é lido; sem o cabeçalho (resposta em pedaços), lê pedaço a pedaço e
 * cancela ao passar do teto. Peça sem estado: quem chama traz o cliente, a resposta e o teto.
 */
final class LeituraLimitadaDaResposta
{
    /**
     * O corpo, só até o teto; nulo quando a resposta passou dele (declarada ou lida), já cancelada.
     *
     * @param array<string, list<string>> $cabecalhos
     */
    public static function corpo(HttpClientInterface $http, ResponseInterface $resposta, array $cabecalhos, int $teto): ?string
    {
        if (self::declaradaGrande($cabecalhos, $teto)) {
            $resposta->cancel();

            return null;
        }
        $corpo = '';
        foreach ($http->stream($resposta) as $pedaco) {
            $corpo .= $pedaco->getContent();
            if (\strlen($corpo) > $teto) {
                $resposta->cancel();

                return null;
            }
        }

        return $corpo;
    }

    /**
     * Verdadeiro quando o `Content-Length` declarado passa do teto ou não é um número.
     *
     * @param array<string, list<string>> $cabecalhos
     */
    public static function declaradaGrande(array $cabecalhos, int $teto): bool
    {
        $declarado = trim($cabecalhos['content-length'][0] ?? '');

        return $declarado !== '' && (preg_match('/^\d{1,12}$/D', $declarado) !== 1 || (int) $declarado > $teto);
    }
}
