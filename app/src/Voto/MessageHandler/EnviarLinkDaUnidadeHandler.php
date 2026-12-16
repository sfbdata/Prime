<?php

declare(strict_types=1);

namespace App\Voto\MessageHandler;

use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\UseCase\EnviarLinkDaUnidadeUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class EnviarLinkDaUnidadeHandler
{
    public function __construct(private readonly EnviarLinkDaUnidadeUseCase $enviar)
    {
    }

    public function __invoke(EnviarLinkDaUnidade $mensagem): void
    {
        $this->enviar->executar($mensagem);
    }
}
