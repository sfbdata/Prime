<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** A conversa não existe no escritório ou a pessoa não a vê (B4): a rota responde 404, sem dizer qual dos dois. */
final class ConversaNaoEncontrada extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Conversa não encontrada.');
    }
}
