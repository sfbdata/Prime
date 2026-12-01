<?php

declare(strict_types=1);

namespace App\ServiceDesk\Exception;

/**
 * Pedido do Master sobre os serviços do Service Desk que a regra não aceita (vira 422). O `motivo` é a chave do
 * catálogo (`master.financeiro.sd.erro.<motivo>`) que o controller traduz.
 */
final class ServicoDoServiceDeskRecusado extends \DomainException
{
    public function __construct(public readonly string $motivo)
    {
        parent::__construct($motivo);
    }
}
