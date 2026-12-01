<?php

declare(strict_types=1);

namespace App\ServiceDesk\Enum;

/**
 * Como um serviço do Service Desk é cobrado (desenho 05 Perfis 1.2 VS 03.11.26, aba Service Desk): por chamado, por
 * hora, por serviço fechado ou por mês. O valor gravado é o da coluna `cobrado_por`; o rótulo da tela sai do catálogo
 * (`master.financeiro.sd.cobrado.<valor>`).
 */
enum CobradoPor: string
{
    case Chamado = 'chamado';
    case Hora = 'hora';
    case Servico = 'servico';
    case Mes = 'mes';
}
