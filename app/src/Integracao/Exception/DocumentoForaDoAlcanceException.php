<?php

declare(strict_types=1);

namespace App\Integracao\Exception;

/**
 * O documento pedido pelo FinBlue não existe ou não pode sair (outro escritório, lixeira, cadeado, segredo de justiça,
 * chave desligada, outra categoria, arquivo ausente). Vira um 404 só, igual para todos os casos: o motivo nunca vai ao
 * FinBlue, porque revelaria que a pasta tem cadeado ou segredo.
 */
final class DocumentoForaDoAlcanceException extends \RuntimeException
{
}
