<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** Se o escritório pode mandar mensagem ativa (fora da janela de 24 horas) ao contato. */
enum SituacaoDoConsentimento: string
{
    case Sem = 'sem';
    case Concedido = 'concedido';
    case Retirado = 'retirado';
}
