<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** De onde veio o registro: a declaração de quem cadastrou, a planilha importada, o pedido do cliente ou a palavra-chave (SAIR). */
enum OrigemDoConsentimento: string
{
    case Declaracao = 'declaracao';
    case Importacao = 'importacao';
    case PedidoDoCliente = 'pedido_do_cliente';
    case PalavraChave = 'palavra_chave';
}
