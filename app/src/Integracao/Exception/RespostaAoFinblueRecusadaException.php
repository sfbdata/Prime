<?php

declare(strict_types=1);

namespace App\Integracao\Exception;

/**
 * O documento não está esperando a resposta que chegou a "Enviar ao FinBlue?": a chave foi desligada, a pasta ganhou cadeado, o
 * nome ou a categoria mudou, ou outra pessoa respondeu antes. O controller responde 422 e nada é gravado.
 */
final class RespostaAoFinblueRecusadaException extends \DomainException
{
}
