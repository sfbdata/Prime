<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** O registro exportado não existe no escritório, ou a pessoa não vê a conversa dele (B4): a rota responde 404. */
final class RegistroExportadoNaoEncontrado extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Registro exportado não encontrado.');
    }
}
