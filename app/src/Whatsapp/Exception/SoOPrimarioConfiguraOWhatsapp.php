<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * As ações da aba Conexão (conectar, desconectar, horário, mensagens automáticas, nome e foto do perfil) são só do
 * usuário primário do escritório: qualquer primário, não só o titular (B3 da spec whatsapp-api-oficial-1812, §5). A
 * mensagem é a chave do catálogo. Vira 403.
 */
final class SoOPrimarioConfiguraOWhatsapp extends \RuntimeException
{
    public const CHAVE = 'whatsapp.conexao.recusa.so_primario';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
