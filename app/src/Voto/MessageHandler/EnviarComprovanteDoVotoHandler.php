<?php

declare(strict_types=1);

namespace App\Voto\MessageHandler;

use App\Voto\Message\EnviarComprovanteDoVoto;
use App\Voto\UseCase\EnviarComprovanteDoVotoUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class EnviarComprovanteDoVotoHandler
{
    public function __construct(private readonly EnviarComprovanteDoVotoUseCase $enviar)
    {
    }

    public function __invoke(EnviarComprovanteDoVoto $mensagem): void
    {
        $this->enviar->executar($mensagem->participacaoId);
    }
}
