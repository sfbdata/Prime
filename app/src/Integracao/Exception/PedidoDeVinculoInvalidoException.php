<?php

declare(strict_types=1);

namespace App\Integracao\Exception;

/** Corpo da troca do código sem `codigo` ou sem `organizacao.id` (contrato §4.1, `400 pedido_invalido`). */
final class PedidoDeVinculoInvalidoException extends \RuntimeException
{
}
