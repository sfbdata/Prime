<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * O pedido do Master sobre um artigo não pode seguir (spec master-med 4, regra 15; 7.3): artigo fora do espelho, rascunho
 * ou de conta que não está viva, a ação não cabe na situação dele, o Med não está conectado, já há pedido aberto do
 * artigo ou o motivo do bloqueio está fora da lista. Nada é gravado nem enviado.
 */
final class MudancaDoArtigoRecusada extends \DomainException
{
    public const ARTIGO_DESCONHECIDO = 'artigo_desconhecido';
    public const SITUACAO_NAO_PERMITE = 'situacao_nao_permite';
    public const MED_NAO_CONECTADO = 'med_nao_conectado';
    public const PEDIDO_ABERTO = 'pedido_aberto';
    public const MOTIVO_INVALIDO = 'motivo_invalido';

    public function __construct(public readonly string $codigo)
    {
        parent::__construct('Pedido sobre o artigo do Med recusado: ' . $codigo);
    }
}
