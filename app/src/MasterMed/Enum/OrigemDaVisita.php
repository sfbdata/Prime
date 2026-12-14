<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/**
 * De onde veio a visita ao site do médico (spec master-med 8, `site.visitas_do_dia`). Guardado como texto. A ordem dos
 * casos é a ordem fixa de desempate na aba Métricas. A tela traduz `google` para "busca".
 */
enum OrigemDaVisita: string
{
    case Site = 'site';
    case Instagram = 'instagram';
    case Whatsapp = 'whatsapp';
    case Google = 'google';
    case Facebook = 'facebook';
    case Outro = 'outro';
}
