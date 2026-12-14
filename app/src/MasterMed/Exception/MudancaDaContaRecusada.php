<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * O pedido do Master sobre uma conta não pode seguir (spec master-med 4, regra 2): conta fora do espelho ou morta, a
 * ação não cabe na situação, o Med não está conectado ou já há pedido aberto para a conta. Nada é gravado nem enviado.
 */
final class MudancaDaContaRecusada extends \DomainException
{
    public const CONTA_DESCONHECIDA = 'conta_desconhecida';
    public const SITUACAO_NAO_PERMITE = 'situacao_nao_permite';
    public const MED_NAO_CONECTADO = 'med_nao_conectado';
    public const PEDIDO_ABERTO = 'pedido_aberto';
    public const EXCLUIR_SEM_CONFIRMACAO = 'excluir_sem_confirmacao';
    public const SUSPENDER_SEM_CONFIRMACAO = 'suspender_sem_confirmacao';

    public function __construct(public readonly string $codigo)
    {
        parent::__construct('Pedido sobre a conta do Med recusado: ' . $codigo);
    }
}
