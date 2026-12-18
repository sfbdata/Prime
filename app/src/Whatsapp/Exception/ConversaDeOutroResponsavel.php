<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O colaborador tentou responder ou anotar numa conversa aberta que outra pessoa conduz (aviso V4 do desenho): só o
 * primário escreve nela sem assumir. A mensagem é a frase para a tela.
 */
final class ConversaDeOutroResponsavel extends \RuntimeException
{
    public function __construct(string $responsavel)
    {
        parent::__construct(\sprintf('%s está conduzindo este atendimento. Fale com a pessoa antes de responder, para o cliente não receber duas respostas.', $responsavel));
    }
}
