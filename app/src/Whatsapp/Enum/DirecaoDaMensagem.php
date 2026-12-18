<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** Balão do cliente, nosso ou nota interna da equipe (spec §4.2, `whatsapp_mensagem.direcao`). */
enum DirecaoDaMensagem: string
{
    case Entrada = 'entrada';
    case Saida = 'saida';
    case Nota = 'nota';
}
