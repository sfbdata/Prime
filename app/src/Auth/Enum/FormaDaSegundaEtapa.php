<?php

declare(strict_types=1);

namespace App\Auth\Enum;

/**
 * Como a pessoa recebe o código da segunda etapa (spec entrada-google-apple-codigo-por-email, Parte 2): pelo aplicativo
 * autenticador (TOTP, o mais seguro) ou por e-mail, um código de seis dígitos a cada entrada. Coluna
 * `user.dois_fatores_metodo`; o padrão `aplicativo` mantém quem já ativou antes desta coluna.
 */
enum FormaDaSegundaEtapa: string
{
    case Aplicativo = 'aplicativo';
    case Email = 'email';
}
