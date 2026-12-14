<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Situação da indicação de um médico por outro (spec master-med 8, `indicacao.criada`). Guardado como texto. */
enum SituacaoDaIndicacao: string
{
    case ConviteEnviado = 'convite_enviado';
    case ContaCriada = 'conta_criada';
}
