<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Seção do retrato do Med lida pela conferência diária. Guardado como texto (sem ENUM do Postgres). */
enum SecaoDaConferencia: string
{
    case Contas = 'contas';
    case Usuarios = 'usuarios';
    case Inscricoes = 'inscricoes';
    case Consumo = 'consumo';
    case Chamados = 'chamados';
    case Artigos = 'artigos';
    case Indicacoes = 'indicacoes';
}
