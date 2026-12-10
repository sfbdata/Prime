<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Modalidade de atendimento informada pela conta. Guardado como texto (sem ENUM do Postgres). */
enum ModalidadeDoAtendimento: string
{
    case Presencial = 'presencial';
    case Telemedicina = 'telemedicina';
    case AsDuas = 'as_duas';
}
