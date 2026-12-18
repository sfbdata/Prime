<?php

declare(strict_types=1);

namespace App\Whatsapp\MessageHandler;

use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\UseCase\EnviarMensagemDoWhatsappUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class EnviarMensagemDoWhatsappHandler
{
    public function __construct(private EnviarMensagemDoWhatsappUseCase $enviar)
    {
    }

    public function __invoke(EnviarMensagemDoWhatsapp $mensagem): void
    {
        $this->enviar->executar($mensagem->mensagemId);
    }
}
