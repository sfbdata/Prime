<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * Duas pessoas responderam ao mesmo tempo a conversa sem responsável: a primeira assumiu, e a segunda recebe esta
 * recusa (409) sem que a resposta dela seja gravada ou enviada. A mensagem é a frase para a tela.
 */
final class ConversaJaAssumida extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Outra pessoa já assumiu este atendimento. Atualize a conversa antes de responder, para o cliente não receber duas respostas.');
    }
}
