<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * Já existe conversa com o telefone informado (409): a "Nova conversa" não cria outra nem envia nada. O `conversaId` só
 * vem quando a pessoa pode ver a conversa (B4); senão fica nulo, para a tela não vazar o id de um atendimento alheio.
 * A mensagem é a frase para a tela.
 */
final class ConversaJaExisteNoWhatsapp extends \RuntimeException
{
    public function __construct(public readonly ?int $conversaId)
    {
        parent::__construct(null === $conversaId
            ? 'Já existe uma conversa com este telefone, e ela está com outra pessoa da equipe.'
            : 'Já existe uma conversa com este telefone. Vamos abri-la para você.');
    }
}
