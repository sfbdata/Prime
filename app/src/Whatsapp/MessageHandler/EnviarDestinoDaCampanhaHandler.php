<?php

declare(strict_types=1);

namespace App\Whatsapp\MessageHandler;

use App\Whatsapp\Message\EnviarDestinoDaCampanha;
use App\Whatsapp\UseCase\EnviarDestinoDaCampanhaUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class EnviarDestinoDaCampanhaHandler
{
    public function __construct(private EnviarDestinoDaCampanhaUseCase $enviar)
    {
    }

    public function __invoke(EnviarDestinoDaCampanha $mensagem): void
    {
        $this->enviar->executar($mensagem->destinoId);
    }
}
