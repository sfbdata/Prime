<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Situação do usuário dentro da conta no Med. Guardado como texto (sem ENUM do Postgres). */
enum SituacaoDoUsuario: string
{
    case Ativo = 'ativo';
    case Inativo = 'inativo';
    case Removido = 'removido';
}
