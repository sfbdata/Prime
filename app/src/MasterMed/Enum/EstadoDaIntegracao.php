<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Estado da ligação com o Med. Guardado como texto (sem ENUM do Postgres). */
enum EstadoDaIntegracao: string
{
    case SemConexao = 'sem_conexao';
    case Ativa = 'ativa';
    case EmTroca = 'em_troca';
    case Desativada = 'desativada';
}
