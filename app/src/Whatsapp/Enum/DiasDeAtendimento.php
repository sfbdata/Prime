<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** Dias do horário de atendimento (C07 do desenho). */
enum DiasDeAtendimento: string
{
    case SegundaASexta = 'seg_sex';
    case SegundaASabado = 'seg_sab';
    case Todos = 'todos';

    /** O dia da semana (1 = segunda, 7 = domingo, como `DateTimeInterface::format('N')`) está no atendimento? */
    public function inclui(int $diaDaSemana): bool
    {
        return match ($this) {
            self::SegundaASexta => $diaDaSemana >= 1 && $diaDaSemana <= 5,
            self::SegundaASabado => $diaDaSemana >= 1 && $diaDaSemana <= 6,
            self::Todos => $diaDaSemana >= 1 && $diaDaSemana <= 7,
        };
    }
}
