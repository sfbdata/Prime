<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** O arquivo recebido: ainda baixando da Meta, guardado no armazenamento, recusado ou perdido, ou apagado depois. */
enum SituacaoDoAnexo: string
{
    case Baixando = 'baixando';
    case Disponivel = 'disponivel';
    case Falha = 'falha';
    case Apagado = 'apagado';
}
