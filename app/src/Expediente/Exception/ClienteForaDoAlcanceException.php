<?php

declare(strict_types=1);

namespace App\Expediente\Exception;

/**
 * O cliente escolhido na Nova Pasta não é do escritório da pessoa, está fora do escopo de quem tem acesso restrito ou a
 * pessoa não pode vê-lo. Para quem pergunta é sempre "não encontrado": o sistema não diz qual dos casos foi.
 */
final class ClienteForaDoAlcanceException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Cliente não encontrado.');
    }
}
