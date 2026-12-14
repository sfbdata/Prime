<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** As três exportações do painel do Master Med, como vão ao `audit_log` (coluna `action`, no máximo 10 caracteres). */
enum AcaoDeExportacao: string
{
    case Conta = 'med_export';
    case Lista = 'med_lista';
    case Relatorio = 'med_relat';

    /** @return list<string> */
    public static function valores(): array
    {
        return array_map(static fn (self $acao): string => $acao->value, self::cases());
    }
}
