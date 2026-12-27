<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Envio\FilaDaCampanha;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Repository\CampanhaDoWhatsappRepository;
use App\Whatsapp\Repository\DestinoDaCampanhaRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Pausar, retomar e cancelar um envio (aba Envios, desenho 22). Só o primário (§5).
 *
 * - Pausar: o worker para de mandar; quem estava na fila continua na fila.
 * - Retomar: os que estão na fila entram de novo com o ritmo (a mensagem que já estava na fila e chega depois acha o
 *   contato fora da fila e não faz nada). Sem ninguém na fila, a campanha conclui.
 * - Cancelar: o que não saiu não sai mais; o que já saiu fica registrado ("Campanha cancelada. O que já saiu
 *   permanece registrado.").
 *
 * A campanha fica travada enquanto muda, para não cruzar com o worker.
 */
final readonly class ControlarCampanhaDoWhatsappUseCase
{
    public const CANCELADA = 'Campanha cancelada. O que já saiu permanece registrado.';

    public function __construct(
        private EntityManagerInterface $em,
        private CampanhaDoWhatsappRepository $campanhas,
        private DestinoDaCampanhaRepository $destinos,
        private FilaDaCampanha $fila,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    public function pausar(User $usuario, Tenant $tenant, int $campanhaId): CampanhaDoWhatsapp
    {
        return $this->mudar($usuario, $tenant, $campanhaId, 'campanha_pausada', static fn (CampanhaDoWhatsapp $c): bool => $c->pausar(), 'Só um envio em andamento pode ser pausado.');
    }

    public function retomar(User $usuario, Tenant $tenant, int $campanhaId): CampanhaDoWhatsapp
    {
        return $this->mudar($usuario, $tenant, $campanhaId, 'campanha_retomada', function (CampanhaDoWhatsapp $c): bool {
            if (!$c->retomar()) {
                return false;
            }
            if (0 === $this->fila->enfileirar($c)) {
                $c->concluir($this->agora());
            }

            return true;
        }, 'Só um envio pausado pode ser retomado.');
    }

    public function cancelar(User $usuario, Tenant $tenant, int $campanhaId): CampanhaDoWhatsapp
    {
        return $this->mudar($usuario, $tenant, $campanhaId, 'campanha_cancelada', fn (CampanhaDoWhatsapp $c): bool => $c->cancelar($this->agora()), 'Este envio já terminou.');
    }

    /** @param \Closure(CampanhaDoWhatsapp): bool $mudanca */
    private function mudar(User $usuario, Tenant $tenant, int $campanhaId, string $acao, \Closure $mudanca, string $recusa): CampanhaDoWhatsapp
    {
        $this->primario->exigir($usuario, $tenant);
        if (null === $this->campanhas->doEscritorioPorId($tenant, $campanhaId)) {
            throw new PedidoRecusadoNoWhatsapp('Envio não encontrado.');
        }

        // A mudança é feita na campanha travada e relida. Não mudou: nada é gravado, e a recusa sai depois da
        // transação (exceção dentro dela fecha o EntityManager da requisição).
        $campanha = $this->em->wrapInTransaction(function () use ($usuario, $tenant, $campanhaId, $acao, $mudanca): ?CampanhaDoWhatsapp {
            $campanha = $this->campanhas->travada($campanhaId);
            if (null === $campanha || !$mudanca($campanha)) {
                return null;
            }
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Envio, $acao, [
                'campanha_id' => $campanha->getId(),
                'na_fila' => $this->destinos->quantosNaFila($campanha),
            ], $usuario);
            $this->em->flush();

            return $campanha;
        });

        return $campanha ?? throw new PedidoRecusadoNoWhatsapp($recusa);
    }

    private function agora(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->relogio->now());
    }
}
