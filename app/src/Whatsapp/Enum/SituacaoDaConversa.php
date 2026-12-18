<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

enum SituacaoDaConversa: string
{
    case Aberta = 'aberta';
    case Finalizada = 'finalizada';
}
