<?php

declare(strict_types=1);

namespace App\Whatsapp\EventListener;

use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\UseCase\EnviarMensagemDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Quando a fila `whatsapp` desiste de enviar uma resposta (`willRetry()` falso), a mensagem deixa de ficar "pendente"
 * para sempre: vira `falha`, com a frase para a tela. Enquanto houver nova tentativa, nada muda.
 */
final class EnvioDesistidoListener
{
    public function __construct(
        private readonly EnviarMensagemDoWhatsappUseCase $enviar,
        private readonly ManagerRegistry $doctrine,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: WorkerMessageFailedEvent::class)]
    public function __invoke(WorkerMessageFailedEvent $evento): void
    {
        $mensagem = $evento->getEnvelope()->getMessage();
        if (!$mensagem instanceof EnviarMensagemDoWhatsapp || $evento->willRetry()) {
            return;
        }

        // A falha pode ter fechado o EntityManager; um novo serve para marcar a falha.
        $em = $this->doctrine->getManager();
        if ($em instanceof EntityManagerInterface && !$em->isOpen()) {
            $this->doctrine->resetManager();
        }
        try {
            $this->enviar->desistir($mensagem->mensagemId);
        } catch (\Throwable $erro) {
            $this->logger->error('Resposta do WhatsApp não marcada como falha depois das tentativas.', ['mensagem' => $mensagem->mensagemId, 'erro' => $erro::class]);
        }
        $this->logger->warning('Envio de resposta do WhatsApp desistido depois das tentativas.', ['mensagem' => $mensagem->mensagemId]);
    }
}
