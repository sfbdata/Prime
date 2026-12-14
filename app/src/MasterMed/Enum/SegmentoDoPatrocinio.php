<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/**
 * Os segmentos de quem patrocina o espaço (spec master-med 4 regra 17; desenho 21, "Segmento (Farmácia, Hospital,
 * Laboratório)"). O valor é o texto que vai ao Med em `patrocinio.publicar` (`segmento`, até 60 caracteres).
 */
enum SegmentoDoPatrocinio: string
{
    case Farmacia = 'Farmácia';
    case Hospital = 'Hospital';
    case Laboratorio = 'Laboratório';
}
