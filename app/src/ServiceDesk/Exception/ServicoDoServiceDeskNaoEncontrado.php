<?php

declare(strict_types=1);

namespace App\ServiceDesk\Exception;

/** O serviço do Service Desk pedido não existe (vira 404). */
final class ServicoDoServiceDeskNaoEncontrado extends \DomainException
{
}
