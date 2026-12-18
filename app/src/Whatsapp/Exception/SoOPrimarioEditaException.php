<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * Criar, editar e excluir respostas rápidas é só do usuário primário do escritório (B9 da spec
 * whatsapp-api-oficial-1812; qualquer primário, B3). Usar as respostas é de todos. A mensagem é a chave do catálogo.
 * Vira 403.
 */
final class SoOPrimarioEditaException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('whatsapp.recusa.so_primario_edita');
    }
}
