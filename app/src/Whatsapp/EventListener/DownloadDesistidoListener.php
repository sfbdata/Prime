<?php

declare(strict_types=1);

namespace App\Whatsapp\EventListener;

use App\Whatsapp\Message\BaixarMidiaDoWhatsapp;
use App\Whatsapp\UseCase\BaixarMidiaDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Quando a fila `whatsapp` desiste do download de uma mídia (`willRetry()` falso), o anexo deixa de ficar "baixando"
 * para sempre: vira `falha` e a trilha registra o motivo. Enquanto houver nova tentativa, nada muda.
 */
final class DownloadDesistidoListener
{
    public function __construct(
        private readonly BaixarMidiaDoWhatsappUseCase $baixar,
        private readonly ManagerRegistry $doctrine,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: WorkerMessageFailedEvent::class)]
    public function __invoke(WorkerMessageFailedEvent $evento): void
    {
        $mensagem = $evento->getEnvelope()->getMessage();
        if (!$mensagem instanceof BaixarMidiaDoWhatsapp || $evento->willRetry()) {
            return;
        }

        // A falha pode ter fechado o EntityManager (exceção dentro da transação); um novo serve para marcar a falha.
        $em = $this->doctrine->getManager();
        if ($em instanceof EntityManagerInterface && !$em->isOpen()) {
            $this->doctrine->resetManager();
        }
        try {
            $this->baixar->desistir($mensagem->anexoId);
        } catch (\Throwable $erro) {
            $this->logger->error('Anexo do WhatsApp não marcado como falha depois das tentativas.', ['anexo' => $mensagem->anexoId, 'erro' => $erro::class]);
        }
        $this->logger->warning('Download de mídia do WhatsApp desistido depois das tentativas.', ['anexo' => $mensagem->anexoId]);
    }
}
