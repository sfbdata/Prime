<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O colaborador tentou assumir, deixar sem responsável, transferir, finalizar ou arquivar uma conversa aberta que outra
 * pessoa conduz (aviso V4 estendido às ações do 2.3): só o primário mexe no atendimento dos outros. Lida e não lida,
 * fixar e etiquetas continuam livres. A mensagem é a chave do catálogo; vira 403.
 */
final class AtendimentoDeOutraPessoaException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('whatsapp.recusa.atendimento_de_outro');
    }
}
