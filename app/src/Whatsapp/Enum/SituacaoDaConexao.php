<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** Situação do número do escritório na Meta (spec whatsapp-api-oficial-1812, §4.1). */
enum SituacaoDaConexao: string
{
    /** O aceite foi dado e o cadastro na Meta ainda não terminou. */
    case Conectando = 'conectando';

    /** Número registrado, token guardado e webhooks assinados. */
    case Conectada = 'conectada';

    /** Desconectada pelo escritório: o token foi apagado, as conversas ficam. */
    case Desconectada = 'desconectada';

    /** A Meta restringiu ou travou a conta (aviso `account_update`). */
    case Suspensa = 'suspensa';
}
