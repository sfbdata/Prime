<?php

declare(strict_types=1);

namespace App\Cliente\Service;

/**
 * O CPF ou o CNPJ sem o final, para a lista de clientes da Nova Pasta (M1, decisão do Samuel em 10/12/2026, com o
 * exemplo `123.456.7**-**`): os 4 últimos caracteres ficam escondidos, `123.456.7**-**` e `12.345.678/00**-**`. Quem
 * escolhe o cliente digita os 3 últimos dígitos e o servidor é quem confere; por isso o documento inteiro nunca vai ao
 * navegador, e o que aparece não entrega a resposta.
 *
 * Recebe a chave do cliente (`Cliente::getDocumento()`: só dígitos, ou o CNPJ com letras em maiúsculas). Chave que não
 * tem o tamanho de CPF (11) nem de CNPJ (14) não é mostrada.
 */
final class DocumentoParcial
{
    public const ESCONDIDOS = 4;

    private function __construct()
    {
    }

    public static function de(?string $documento): string
    {
        $documento ??= '';
        $tamanho = \strlen($documento);
        if ($tamanho !== 11 && $tamanho !== 14) {
            return '';
        }
        $visivel = substr($documento, 0, $tamanho - self::ESCONDIDOS) . str_repeat('*', self::ESCONDIDOS);

        return $tamanho === 11
            ? sprintf('%s.%s.%s-%s', substr($visivel, 0, 3), substr($visivel, 3, 3), substr($visivel, 6, 3), substr($visivel, 9, 2))
            : sprintf('%s.%s.%s/%s-%s', substr($visivel, 0, 2), substr($visivel, 2, 3), substr($visivel, 5, 3), substr($visivel, 8, 4), substr($visivel, 12, 2));
    }

    /** `CPF`, `CNPJ` ou vazio, pelo tamanho da chave. */
    public static function tipo(?string $documento): string
    {
        return match (\strlen($documento ?? '')) {
            11 => 'CPF',
            14 => 'CNPJ',
            default => '',
        };
    }
}
