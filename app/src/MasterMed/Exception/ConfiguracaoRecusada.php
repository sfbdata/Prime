<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/** As configurações globais do Med não podem ser salvas: um valor fora da lista fechada ou domínio inválido. Nada é gravado. */
final class ConfiguracaoRecusada extends \DomainException
{
    public const DOMINIO = 'dominio';
    public const MODELO = 'modelo';
    public const ARMAZENAMENTO = 'armazenamento';
    public const USUARIOS = 'usuarios';
    public const AGENDA = 'agenda';
    public const TRAVAS = 'travas';

    public function __construct(public readonly string $codigo)
    {
        parent::__construct('Configuração do Med recusada: ' . $codigo);
    }
}
