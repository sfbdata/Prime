<?php

declare(strict_types=1);

namespace App\Shared\Formato;

/**
 * A célula segura de um CSV com `;`: o que a planilha leria como fórmula (começa com `=`, `+`, `-`, `@`, tab ou CR) leva
 * `'` na frente, e o que tem separador, aspas ou quebra de linha vai entre aspas.
 */
final class CelulaDeCsv
{
    public const PERIGOSOS = ['=', '+', '-', '@', "\t", "\r"];

    public static function segura(string $valor): string
    {
        if ($valor !== '' && \in_array($valor[0], self::PERIGOSOS, true)) {
            $valor = "'" . $valor;
        }
        if (strpbrk($valor, ";\"\n\r") !== false) {
            $valor = '"' . str_replace('"', '""', $valor) . '"';
        }

        return $valor;
    }
}
