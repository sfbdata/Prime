<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * Pedido à API 1 sem assinatura válida (spec master-med 7.0). O Med recebe sempre o mesmo 401 assinatura_invalida;
 * o motivo específico só vai para o registro de segurança.
 */
final class AssinaturaDoMedRecusada extends \RuntimeException
{
    public const CHAVE_AUSENTE = 'chave_ausente';
    public const CHAVE_DESCONHECIDA = 'chave_desconhecida';
    public const CABECALHO_INVALIDO = 'cabecalho_invalido';
    public const FORA_DA_JANELA = 'fora_da_janela';
    public const ASSINATURA_ERRADA = 'assinatura_errada';

    public function __construct(public readonly string $motivo)
    {
        parent::__construct('Assinatura do Med recusada: ' . $motivo);
    }
}
