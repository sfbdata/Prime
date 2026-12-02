<?php

declare(strict_types=1);

namespace App\Integracao\Exception;

/** Parâmetro da leitura das pastas fora do formato (contrato §4.1, `400 parametro_invalido`, com o `campo`). */
final class ParametroDaApiInvalidoException extends \RuntimeException
{
    public function __construct(public readonly string $campo)
    {
        parent::__construct('Parâmetro inválido: ' . $campo);
    }
}
