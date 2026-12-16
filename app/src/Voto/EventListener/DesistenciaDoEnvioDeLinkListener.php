<?php

declare(strict_types=1);

namespace App\Voto\EventListener;

use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Quando a fila desiste de uma mensagem {@see EnviarLinkDaUnidade} (as tentativas acabaram), grava `desistiu` no
 * histórico: é o que a tela conta como "falhou" definitivo. Enquanto a fila ainda vai tentar de novo (`willRetry`), nada.
 * Nunca derruba o worker; só ids no log.
 */
final class DesistenciaDoEnvioDeLinkListener
{
    public function __construct(
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function aoFalhar(WorkerMessageFailedEvent $evento): void
    {
        $mensagem = $evento->getEnvelope()->getMessage();
        if (!$mensagem instanceof EnviarLinkDaUnidade || $evento->willRetry()) {
            return;
        }
        try {
            $this->em->clear();
            $this->historico->registrarPorId(
                $mensagem->tenantId,
                $mensagem->assembleiaId,
                $mensagem->unidadeId,
                HistoricoDoEnvioDeLinks::MODO_TODOS,
                HistoricoDoEnvioDeLinks::DESISTIU,
                $mensagem->solicitanteId,
                $this->historico->emailDe($mensagem->solicitanteId),
            );
            $this->em->flush();
        } catch (\Throwable $erro) {
            $this->logger->error('Voto: desistência do envio do link não gravada.', ['unidade' => $mensagem->unidadeId, 'erro' => $erro::class]);
        }
    }
}
