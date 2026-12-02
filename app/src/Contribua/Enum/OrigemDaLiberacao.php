<?php

declare(strict_types=1);

namespace App\Contribua\Enum;

/**
 * Quem liberou as opções de espaço extra do escritório (desenho Contribua 14 e 15/11; regras da versão 136).
 * `Master` (pedido aprovado pelo Master ou pela liberação automática) e `Auto` (uso em 97%) valem pelas horas de
 * exibição da configuração, contadas de `opcoesLiberadasEm`. `Fechada`: a compra foi concluída e as opções voltaram a
 * ficar recolhidas; para ver de novo, o escritório solicita mais espaço.
 */
enum OrigemDaLiberacao: string
{
    case Master = 'master';
    case Auto = 'auto';
    case Fechada = 'fechada';
}
