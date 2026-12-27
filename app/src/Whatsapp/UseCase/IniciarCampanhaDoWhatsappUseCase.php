<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDaCampanha;
use App\Whatsapp\Envio\FilaDaCampanha;
use App\Whatsapp\Repository\CampanhaDoWhatsappRepository;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * A campanha agendada chegou na hora (o worker recebe a mensagem com espera que `FilaDaCampanha::agendarInicio` pôs).
 *
 * 1. A campanha é travada; se não está mais agendada (cancelada, ou a mensagem chegou duas vezes), nada acontece.
 * 2. Ainda antes da hora, ou fora do horário de atendimento do escritório: volta a esperar a próxima abertura.
 * 3. Outra campanha do escritório ainda está na fila (enviando ou pausada): tenta de novo em 5 minutos, porque o
 *    escritório tem uma fila por vez.
 * 4. Senão passa a enviar, a trilha registra e os contatos entram na fila com o ritmo. A fila `whatsapp` mora no
 *    mesmo banco (doctrine://default): as mensagens entram na mesma transação, e nada fica pela metade.
 */
final readonly class IniciarCampanhaDoWhatsappUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private CampanhaDoWhatsappRepository $campanhas,
        private FilaDaCampanha $fila,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    public function executar(int $campanhaId): void
    {
        $this->em->wrapInTransaction(fn () => $this->iniciar($campanhaId));
    }

    private function iniciar(int $campanhaId): void
    {
        $campanha = $this->campanhas->travada($campanhaId);
        if (null === $campanha || SituacaoDaCampanha::Agendada !== $campanha->getSituacao()) {
            return;
        }
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $quando = max($agora, $campanha->getAgendadaPara() ?? $agora);
        if ($this->fila->proximaAbertura($campanha->getTenant(), $quando) > $agora) {
            $this->fila->agendarInicio($campanha, $quando, $agora);

            return;
        }
        $this->campanhas->travarAFilaDoEscritorio($campanha->getTenant());
        $outra = $this->campanhas->ativaDoEscritorio($campanha->getTenant());
        if (null !== $outra && $outra !== $campanha) {
            $this->fila->adiarInicio($campanha, FilaDaCampanha::ESPERA_DA_OUTRA_MS);

            return;
        }
        $campanha->iniciar($agora);
        $this->trilha->acrescentar($campanha->getTenant(), CategoriaDaTrilha::Envio, 'campanha_iniciada', ['campanha_id' => $campanha->getId(), 'total' => $campanha->getTotal()]);
        $this->em->flush();
        $this->fila->enfileirar($campanha);
    }
}
