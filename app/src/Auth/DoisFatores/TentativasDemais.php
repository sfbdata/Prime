<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

/** Passou do limite de códigos recusados (config/packages/dois_fatores.yaml, dois_fatores_por_usuario). */
final class TentativasDemais extends \RuntimeException
{
    public function __construct(public readonly int $minutos)
    {
        parent::__construct('Muitas tentativas na verificação em duas etapas.');
    }
}
