<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Exception\ParametroDaApiInvalidoException;

/** Leitura dos parâmetros da query string da API do FinBlue, com a recusa do contrato (`parametro_invalido` e o campo). */
final class ParametroDaConsulta
{
    /** O maior id que a coluna `integer` do banco guarda: acima dele, a consulta estouraria em vez de não achar nada. */
    public const ID_MAXIMO = 2147483647;

    /**
     * O texto do parâmetro, ou nulo quando ausente. Parâmetro repetido (`?limite[]=`) é recusado.
     *
     * @param array<string, mixed> $consulta
     *
     * @throws ParametroDaApiInvalidoException
     */
    public static function texto(array $consulta, string $campo): ?string
    {
        if (!array_key_exists($campo, $consulta)) {
            return null;
        }
        if (!is_string($consulta[$campo])) {
            throw new ParametroDaApiInvalidoException($campo);
        }

        return $consulta[$campo];
    }

    /**
     * @param array<string, mixed> $consulta
     *
     * @throws ParametroDaApiInvalidoException fora de 1 a `$maximo`
     */
    public static function limite(array $consulta, int $padrao, int $maximo): int
    {
        $texto = self::texto($consulta, 'limite');
        if ($texto === null) {
            return $padrao;
        }
        if (preg_match('/^\d{1,4}$/', $texto) !== 1 || (int) $texto < 1 || (int) $texto > $maximo) {
            throw new ParametroDaApiInvalidoException('limite');
        }

        return (int) $texto;
    }
}
