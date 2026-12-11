<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

/**
 * O passo pedido não vale no estado da conta: ativar quem já tem a verificação, confirmar sem ter começado, desativar
 * ou gerar códigos sem a verificação ativa. O controller traduz pelo `motivo`.
 */
final class ForaDeOrdem extends \DomainException
{
    public const JA_ATIVA = 'ja_ativa';
    public const NAO_ATIVA = 'nao_ativa';
    public const SEM_ATIVACAO = 'sem_ativacao';

    public function __construct(public readonly string $motivo)
    {
        parent::__construct('Passo da verificação em duas etapas fora de ordem: ' . $motivo . '.');
    }
}
