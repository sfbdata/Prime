<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** A mensagem não existe no escritório ou a pessoa não vê a conversa dela (B4): a rota responde 404, sem dizer qual. */
final class MensagemNaoEncontrada extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Mensagem não encontrada.');
    }
}
