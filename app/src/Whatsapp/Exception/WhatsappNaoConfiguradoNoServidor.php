<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * Falta no servidor o que a conexão com a Meta precisa (`META_APP_ID`, `META_CONFIG_ID` ou a `WHATSAPP_CRYPTO_KEY`).
 * Nada é pedido à Meta nem gravado. Vira 503.
 */
final class WhatsappNaoConfiguradoNoServidor extends \RuntimeException
{
    public const CHAVE = 'whatsapp.conexao.recusa.nao_configurado';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
