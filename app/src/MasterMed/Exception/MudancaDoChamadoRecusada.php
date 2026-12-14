<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * O pedido do Master sobre um chamado não pode seguir (spec master-med 4, regra 11; 7.3): chamado fora do espelho ou de
 * conta que não está viva, a ação não cabe na situação dele, o Med não está conectado, já há pedido aberto do chamado,
 * a conclusão veio sem confirmação ou as horas ou o valor da hora do orçamento estão fora do que se aceita. Nada é
 * gravado nem enviado.
 */
final class MudancaDoChamadoRecusada extends \DomainException
{
    public const CHAMADO_DESCONHECIDO = 'chamado_desconhecido';
    public const SITUACAO_NAO_PERMITE = 'situacao_nao_permite';
    public const MED_NAO_CONECTADO = 'med_nao_conectado';
    public const PEDIDO_ABERTO = 'pedido_aberto';
    public const CONCLUIR_SEM_CONFIRMACAO = 'concluir_sem_confirmacao';
    public const HORAS_INVALIDAS = 'horas_invalidas';
    public const VALOR_INVALIDO = 'valor_invalido';

    public function __construct(public readonly string $codigo)
    {
        parent::__construct('Pedido sobre o chamado do Med recusado: ' . $codigo);
    }
}
