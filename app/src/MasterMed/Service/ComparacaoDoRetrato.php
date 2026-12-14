<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

/**
 * Compara um registro do espelho com o do retrato do Med, campo a campo, pelos nomes do contrato (spec master-med 8).
 * Devolve só os NOMES dos campos que diferem, nunca os valores.
 */
final class ComparacaoDoRetrato
{
    /**
     * @param array<string, mixed> $noEspelho os campos comparados, com o valor no formato do contrato
     * @param array<string, mixed> $noRetrato os `dados` do item, já na lista fechada
     *
     * @return list<string>
     */
    public static function camposDiferentes(array $noEspelho, array $noRetrato): array
    {
        $diferentes = [];
        foreach ($noEspelho as $campo => $valor) {
            if (!\array_key_exists($campo, $noRetrato) || $noRetrato[$campo] !== $valor) {
                $diferentes[] = $campo;
            }
        }

        return $diferentes;
    }
}
