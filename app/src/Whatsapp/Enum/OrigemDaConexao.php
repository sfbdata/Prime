<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** Como o número foi conectado (spec whatsapp-api-oficial-1812, §2). */
enum OrigemDaConexao: string
{
    /** Embedded Signup da Meta, pelo próprio escritório (o caminho padrão, B1). */
    case CadastroMeta = 'cadastro_meta';

    /** Plano B: o Master da plataforma colou o token, o `waba_id` e o `phone_number_id`. */
    case Manual = 'manual';
}
