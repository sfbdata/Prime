<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

/**
 * O código digitado não vale (errado, vencido ou já usado). Lançado dentro da transação para desfazer tudo o que ela
 * já fez (inclusive o fim das séries de "Manter conectado"): código errado não muda nada na conta.
 */
final class CodigoRecusado extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Código da verificação em duas etapas recusado.');
    }
}
