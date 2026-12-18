<?php

declare(strict_types=1);

namespace App\Whatsapp\MessageHandler;

use App\Whatsapp\Message\BaixarMidiaDoWhatsapp;
use App\Whatsapp\UseCase\BaixarMidiaDoWhatsappUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class BaixarMidiaDoWhatsappHandler
{
    public function __construct(private BaixarMidiaDoWhatsappUseCase $baixar)
    {
    }

    public function __invoke(BaixarMidiaDoWhatsapp $mensagem): void
    {
        $this->baixar->executar($mensagem->anexoId);
    }
}
