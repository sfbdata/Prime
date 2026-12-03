<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Shared\Service\DigitoVerificador;
use App\Validator\Cnpj;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * O CNPJ da entidade da assembleia (opcional): grava as 14 posições sem máscara (números, ou letras maiúsculas e
 * números no formato novo) e exibe com a máscara. Os dígitos verificadores
 * saem do validador do sistema ({@see Cnpj}), o mesmo do cadastro do escritório.
 */
final class CnpjDaEntidade
{
    public function __construct(private readonly ValidatorInterface $validador)
    {
    }

    /** Vazio vira null; com valor, tira a máscara e recusa o que não for um CNPJ válido. */
    public function normalizar(?string $informado): ?string
    {
        $informado = trim((string) $informado);
        if ('' === $informado) {
            return null;
        }
        $cnpj = DigitoVerificador::cnpjSemMascara($informado);
        if (14 !== \strlen($cnpj) || 0 !== \count($this->validador->validate($cnpj, new Cnpj()))) {
            throw new OperacaoInvalidaNaAssembleiaException('Informe um CNPJ válido, com 14 números ou letras, ou deixe em branco.');
        }

        return $cnpj;
    }

    public static function somenteDigitos(string $texto): string
    {
        return (string) preg_replace('/\D/', '', $texto);
    }

    /** "00.000.000/0000-00" para as 14 posições sem máscara; qualquer outra coisa volta como veio. */
    public static function formatar(?string $cnpj): string
    {
        $cnpj = (string) $cnpj;
        if (1 !== preg_match('/^[0-9A-Z]{12}\d{2}$/', $cnpj)) {
            return $cnpj;
        }

        return substr($cnpj, 0, 2) . '.' . substr($cnpj, 2, 3) . '.' . substr($cnpj, 5, 3) . '/' . substr($cnpj, 8, 4) . '-' . substr($cnpj, 12, 2);
    }
}
