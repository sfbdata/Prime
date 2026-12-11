<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Situação da conta do médico no Med. Guardado como texto (sem ENUM do Postgres). */
enum SituacaoDaConta: string
{
    case EmTeste = 'em_teste';
    case Ativa = 'ativa';
    case Suspensa = 'suspensa';
    case ExcluidaEmQuarentena = 'excluida_em_quarentena';
    case Eliminada = 'eliminada';
}
