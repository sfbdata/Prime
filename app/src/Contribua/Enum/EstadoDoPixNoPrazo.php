<?php

declare(strict_types=1);

namespace App\Contribua\Enum;

/** O que a tela faz depois de pedir ao servidor para encerrar o Pix cujo tempo acabou. */
enum EstadoDoPixNoPrazo: string
{
    /** Ainda dentro do prazo (o relógio da tela adiantou): a contagem segue com os segundos do servidor. */
    case NoPrazo = 'no_prazo';
    /** O gateway confirmou que nada foi pago e o Pix foi cancelado: a tela diz "Nada foi cobrado". */
    case Encerrado = 'encerrado';
    /** Há pagamento: a tela mostra o estado de pagamento que já existe. */
    case Pago = 'pago';
    /** O gateway não respondeu (ou a situação não é clara): nada mudou, a tela não afirma nada e pergunta de novo. */
    case Indefinido = 'indefinido';
}
