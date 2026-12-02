<?php

declare(strict_types=1);

namespace App\Contribua\Enum;

/**
 * Como a assinatura de espaço é paga (desenho 08 v136, "Forma de pagamento"): cartão pela página do gateway ou Pix
 * recorrente (Pix Automático, spec contribua-pix-automatico-m12-1).
 */
enum FormaDePagamentoDoEspaco: string
{
    case Cartao = 'cartao';
    case Pix = 'pix';
}
