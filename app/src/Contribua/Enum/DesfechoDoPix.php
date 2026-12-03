<?php

declare(strict_types=1);

namespace App\Contribua\Enum;

/** Como terminou a tentativa de encerrar um Pix recorrente que aguardava pagamento (ver `EncerramentoDoPix`). */
enum DesfechoDoPix: string
{
    /** O gateway confirmou que nada foi pago e o pedido foi cancelado (ou já estava cancelado sem pagamento). */
    case Cancelado = 'cancelado';
    /** Há pagamento (assinatura ativa ou mês pago): nada foi cancelado e o pedido foi atualizado. */
    case Pago = 'pago';
    /** Só quando quem chama respeita a autorização: o Pix já está autorizado no banco, então nada foi cancelado (a 1ª cobrança segue em confirmação). */
    case Autorizado = 'autorizado';
    /** Nenhuma das duas (ex.: inadimplente sem pagamento): o pedido segue como o gateway o informou. */
    case Outro = 'outro';
}
