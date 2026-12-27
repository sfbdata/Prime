<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * Cada contato da campanha (spec §4.6). `entregue` e `lida` vêm do carimbo da Meta na mensagem: a contagem lê a
 * mensagem ligada ao destino, que é a fonte única dessa situação.
 */
enum SituacaoDoDestino: string
{
    case NaFila = 'na_fila';
    case Enviada = 'enviada';
    case Entregue = 'entregue';
    case Lida = 'lida';
    case Falha = 'falha';
    case Fora = 'fora';
}
