<?php

declare(strict_types=1);

namespace App\Integracao\Entity;

/**
 * Os três estados do vínculo com o FinBlue (spec configuracoes-m8-secoes-e-finblue §4): sem vínculo, com código de
 * vínculo gerado e ainda não usado, e vinculado (o FinBlue tem um token que vale).
 */
enum EstadoDaIntegracaoFinblue: string
{
    case Desligado = 'desligado';
    case Aguardando = 'aguardando';
    case Vinculado = 'vinculado';
}
