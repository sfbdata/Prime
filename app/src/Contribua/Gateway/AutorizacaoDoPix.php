<?php

declare(strict_types=1);

namespace App\Contribua\Gateway;

/**
 * Situação da autorização do Pix Automático no banco do pagador (Asaas: CREATED, ACTIVE, CANCELLED, REFUSED,
 * EXPIRED). Não muda a situação da assinatura: sem autorização ativa, as mensalidades chegam como Pix comum.
 */
enum AutorizacaoDoPix: string
{
    case Criada = 'criada';
    case Ativa = 'ativa';
    case Cancelada = 'cancelada';
    case Recusada = 'recusada';
    case Expirada = 'expirada';
}
