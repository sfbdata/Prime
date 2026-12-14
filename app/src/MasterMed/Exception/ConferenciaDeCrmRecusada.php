<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * "Marcar como conferido" não pode seguir (spec master-med 4, regra 16): conta fora do espelho ou morta, conta
 * suspensa, sem inscrição principal, já conferida, ou sem RQE e sem a confirmação do Master. Nada é gravado.
 */
final class ConferenciaDeCrmRecusada extends \DomainException
{
    public const CONTA_DESCONHECIDA = 'conta_desconhecida';
    public const CONTA_SUSPENSA = 'conta_suspensa';
    public const SEM_INSCRICAO = 'sem_inscricao';
    public const JA_CONFERIDA = 'ja_conferida';
    public const SEM_RQE_SEM_CONFIRMACAO = 'sem_rqe_sem_confirmacao';

    public function __construct(public readonly string $codigo)
    {
        parent::__construct('Conferência de CRM recusada: ' . $codigo);
    }
}
