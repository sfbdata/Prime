<?php

declare(strict_types=1);

namespace App\Legal\Enum;

/** Como a pessoa respondeu ao aviso: Aceitar, Recusar ou Personalizar (a janela com as chaves). */
enum EscolhaDeCookies: string
{
    case Aceitou = 'aceitou';
    case Recusou = 'recusou';
    case Personalizou = 'personalizou';
}
