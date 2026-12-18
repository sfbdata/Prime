<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O pedido não pode ser atendido como veio (modelo com nome inválido, variável sem exemplo, bloqueio fora da janela,
 * a Meta recusou). A mensagem é o texto para a tela, em linguagem simples.
 */
final class PedidoRecusadoNoWhatsapp extends \RuntimeException
{
}
