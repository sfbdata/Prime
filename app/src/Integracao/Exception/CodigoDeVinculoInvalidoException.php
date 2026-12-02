<?php

declare(strict_types=1);

namespace App\Integracao\Exception;

/**
 * Código errado, vencido ou já usado na troca pelo token (contrato §4.1, `400 codigo_invalido`). A resposta não diz
 * qual dos três: quem chuta códigos não aprende nada com ela.
 */
final class CodigoDeVinculoInvalidoException extends \RuntimeException
{
}
