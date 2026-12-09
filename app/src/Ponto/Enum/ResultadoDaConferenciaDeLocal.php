<?php

declare(strict_types=1);

namespace App\Ponto\Enum;

/**
 * O que a conferência do local de uma batida aceita pela rede do escritório gravou (spec
 * `ponto-sem-gps-rede-do-escritorio.md` §5.1, F1): a leitura do GPS que chegou depois caiu dentro de alguma sede
 * (`conferido`) ou com certeza fora de todas (`divergente`). A leitura incerta não grava nada (V6).
 */
enum ResultadoDaConferenciaDeLocal: string
{
    case Conferido = 'conferido';
    case Divergente = 'divergente';
}
