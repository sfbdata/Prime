<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * A ordem cita uma conta do Med que o espelho não tem (spec master-med 7.3). Nada é gravado nem enviado: o Master só
 * manda ordem para conta que o painel mostra.
 */
final class ContaDoMedDesconhecida extends \DomainException
{
    public function __construct(public readonly int $idNoMed)
    {
        parent::__construct('Conta do Med desconhecida no espelho.');
    }
}
