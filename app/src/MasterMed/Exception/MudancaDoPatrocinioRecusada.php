<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * O pedido do Master para ligar ou desligar um patrocínio não pode seguir (spec master-med 4, regra 17; 7.3): patrocínio
 * fora do cadastro, a ação não cabe na situação dele (ligar o que já está no ar ou já encerrou, desligar o que não está
 * no ar), o Med não está conectado ou já há pedido aberto do patrocínio. Nada é gravado nem enviado.
 */
final class MudancaDoPatrocinioRecusada extends \DomainException
{
    public const PATROCINIO_DESCONHECIDO = 'patrocinio_desconhecido';
    public const SITUACAO_NAO_PERMITE = 'situacao_nao_permite';
    public const MED_NAO_CONECTADO = 'med_nao_conectado';
    public const PEDIDO_ABERTO = 'pedido_aberto';

    public function __construct(public readonly string $codigo)
    {
        parent::__construct('Pedido sobre o patrocínio do Med recusado: ' . $codigo);
    }
}
