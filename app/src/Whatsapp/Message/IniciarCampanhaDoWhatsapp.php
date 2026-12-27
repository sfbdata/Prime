<?php

declare(strict_types=1);

namespace App\Whatsapp\Message;

/** A campanha agendada chegou na hora (ou voltou a esperar o horário de atendimento): começar a enviar. */
final readonly class IniciarCampanhaDoWhatsapp
{
    public function __construct(public int $campanhaId)
    {
    }
}
