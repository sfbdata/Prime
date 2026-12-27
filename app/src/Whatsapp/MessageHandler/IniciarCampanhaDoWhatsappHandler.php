<?php

declare(strict_types=1);

namespace App\Whatsapp\MessageHandler;

use App\Whatsapp\Message\IniciarCampanhaDoWhatsapp;
use App\Whatsapp\UseCase\IniciarCampanhaDoWhatsappUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class IniciarCampanhaDoWhatsappHandler
{
    public function __construct(private IniciarCampanhaDoWhatsappUseCase $iniciar)
    {
    }

    public function __invoke(IniciarCampanhaDoWhatsapp $mensagem): void
    {
        $this->iniciar->executar($mensagem->campanhaId);
    }
}
