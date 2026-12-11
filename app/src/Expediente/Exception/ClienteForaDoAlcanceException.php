<?php

declare(strict_types=1);

namespace App\Expediente\Exception;

/**
 * O cliente escolhido na Nova Pasta não é do escritório da pessoa ou ela não tem permissão de ver cliente (o escopo do
 * acesso restrito não conta aqui, regra do dono de 11/12/2026). Para quem pergunta é sempre "não encontrado": o sistema não diz qual dos casos foi.
 */
final class ClienteForaDoAlcanceException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Cliente não encontrado.');
    }
}
