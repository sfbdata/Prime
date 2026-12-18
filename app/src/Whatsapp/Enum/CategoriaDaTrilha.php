<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * As categorias da trilha de auditoria do WhatsApp, as mesmas do filtro do desenho (`CAT`): o valor é o código curto
 * que a coluna guarda, o rótulo é o texto do filtro.
 */
enum CategoriaDaTrilha: string
{
    case Apagamento = 'apag';
    case Exportacao = 'exp';
    case Importacao = 'imp';
    case Download = 'down';
    case Encaminhamento = 'enc';
    case Bloqueio = 'bloq';
    case Envio = 'env';
    case Responsavel = 'resp';
    case Pasta = 'pasta';
    case Configuracao = 'conf';
    case Geral = 'geral';
}
