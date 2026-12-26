<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * A conversa está ligada a uma pasta com processo em segredo de justiça: nada dela sai para a IA, como a própria pasta
 * (regra 4 da Inteligência). A rota responde 409, sem dizer o número do processo.
 */
final class ConversaComSegredoDeJustica extends \RuntimeException
{
    public const MOTIVO = 'contexto_bloqueado';

    public function __construct()
    {
        parent::__construct('Esta conversa está ligada a uma pasta com processo em segredo de justiça: a IA não lê o conteúdo dela.');
    }
}
