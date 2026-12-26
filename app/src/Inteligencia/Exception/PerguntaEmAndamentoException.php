<?php

declare(strict_types=1);

namespace App\Inteligencia\Exception;

/**
 * Já há uma pergunta sendo respondida nesta conversa do WhatsApp (PR 2.7). O controller responde 409; nada é gravado
 * nem conta no limitador.
 */
final class PerguntaEmAndamentoException extends \DomainException
{
    public const MOTIVO = 'pergunta_em_andamento';

    public function __construct()
    {
        parent::__construct('Já existe uma pergunta em andamento nesta conversa. Aguarde a resposta.');
    }

    public function motivo(): string
    {
        return self::MOTIVO;
    }
}
